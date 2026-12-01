<?php

namespace app\mcp\library;

use app\common\agent\AgentContext;
use app\common\agent\AgentToolExecutor;
use modules\mcp\exception\McpException;
use modules\mcp\model\McpToken;
use modules\mcp\model\McpTool;
use modules\mcp\service\AuditService;
use modules\mcp\service\ConfirmService;
use modules\mcp\service\PolicyService;
use modules\mcp\service\SettingService;
use modules\mcp\service\SiteService;
use modules\mcp\service\TokenService;
use think\facade\Cache;
use think\facade\Log;
use think\Request;
use think\Response;

/**
 * MCP 协议实现：initialize / tools / resources / prompts。
 *
 * 设计要点：
 * - 无状态：不返回 Mcp-Session-Id，每个请求独立鉴权，适合 php-fpm 与多台 Web 服务器；
 * - 不经过 Neuron：外部 Agent 自己负责模型循环，这里只做工具列举与执行；
 * - 写操作走两阶段确认，读操作直接执行。
 */
class Protocol
{
    private array $config;

    private array $settings;

    private string $traceId = '';

    private string $ip = '';

    private float $started = 0.0;

    private string $defaultLanguage = '';

    private ?Request $request = null;

    private ?McpToken $token = null;

    private ?AgentContext $context = null;

    private AuditService $audit;

    /** @var array<string, array> */
    private array $definitions = [];

    private bool $definitionsLoaded = false;

    public function __construct()
    {
        $this->config = (array)config('mcp');
        $this->settings = SettingService::all();
        $this->audit = new AuditService();
    }

    public function handle(Request $request): Response
    {
        $this->request = $request;
        $this->traceId = bin2hex(random_bytes(16));
        $this->started = microtime(true);

        try {
            Guard::assert($request, $this->settings, $this->config);

            $tokens = new TokenService();
            [$token, $admin] = $tokens->authenticate($request);
            $this->ip = $tokens->clientIp($request);
            $tokens->rateLimit($token, $this->ip);
            $tokens->touch($token, $this->ip);

            $this->token = $token;
            $this->context = $tokens->context($token, $admin);
            $this->defaultLanguage = (string)$token->getAttr('acode') ?: (new SiteService())->defaultLanguage();

            $raw = (string)$request->getContent();
            // 批量请求即使只有一条，也按数组响应；先从原文判断，避免通知被过滤后丢失批量语义。
            $isBatch = str_starts_with(ltrim($raw), '[');
            $calls = JsonRpc::decode(
                $raw,
                (int)($this->config['limits']['body'] ?? 262144),
                (int)($this->config['limits']['batch'] ?? 10)
            );
            if ($calls === []) {
                return $this->accepted();
            }

            $responses = [];
            foreach ($calls as $call) {
                if ($call['notification']) {
                    continue;
                }
                $responses[] = $this->dispatch($call);
            }
            if ($responses === []) {
                return $this->accepted();
            }

            return $this->json($isBatch ? $responses : $responses[0]);
        } catch (McpException $e) {
            return $this->failure($e);
        } catch (\Throwable $e) {
            Log::error('MCP 请求处理异常：{class} {message}', ['class' => $e::class, 'message' => $e->getMessage()]);
            return $this->failure(new McpException('internal', '服务内部错误', 500, JsonRpc::INTERNAL_ERROR));
        }
    }

    private function dispatch(array $call): array
    {
        try {
            $result = match ($call['method']) {
                'initialize'               => $this->initialize($call['params']),
                'ping'                     => new \stdClass(),
                'tools/list'               => $this->toolsList($call['params']),
                'tools/call'               => $this->toolsCall($call['params']),
                'resources/list'           => ['resources' => Resources::list()],
                'resources/templates/list' => ['resourceTemplates' => []],
                'resources/read'           => $this->resourcesRead($call['params']),
                'prompts/list'             => ['prompts' => Prompts::definitions()],
                'prompts/get'              => $this->promptsGet($call['params']),
                'logging/setLevel'         => new \stdClass(),
                'completion/complete'      => ['completion' => ['values' => [], 'total' => 0, 'hasMore' => false]],
                default                    => throw new McpException(
                    'method_not_found',
                    '不支持的 MCP 方法：' . $call['method'],
                    200,
                    JsonRpc::METHOD_NOT_FOUND
                ),
            };

            return JsonRpc::result($call['id'], $result);
        } catch (McpException $e) {
            return JsonRpc::error($call['id'], $e->rpcCode, $e->getMessage(), ['code' => $e->errorCode]);
        } catch (\Throwable $e) {
            Log::error('MCP 方法执行异常：{method} {message}', ['method' => $call['method'], 'message' => $e->getMessage()]);
            return JsonRpc::error($call['id'], JsonRpc::INTERNAL_ERROR, '服务内部错误', ['code' => 'internal']);
        }
    }

    private function initialize(array $params): array
    {
        $requested = (string)($params['protocolVersion'] ?? '');
        $versions = array_values((array)($this->config['protocol_versions'] ?? ['2025-06-18']));
        $version = in_array($requested, $versions, true) ? $requested : (string)($versions[0] ?? '2025-06-18');

        return [
            'protocolVersion' => $version,
            'capabilities'    => [
                'tools'     => ['listChanged' => false],
                'resources' => ['subscribe' => false, 'listChanged' => false],
                'prompts'   => ['listChanged' => false],
                'logging'   => new \stdClass(),
            ],
            'serverInfo'   => [
                'name'    => (string)($this->config['server_name'] ?? 'badoucms-mcp'),
                'title'   => (string)($this->config['server_title'] ?? 'BadouCMS MCP'),
                'version' => '1.0.0',
            ],
            // 客户端会把这段文字放进系统提示，统一不同 AI 工具的行为
            'instructions' => Conventions::text(),
        ];
    }

    private function toolsList(array $params): array
    {
        $tools = array_values($this->definitions());
        $page = max(1, min(200, (int)($this->config['limits']['page'] ?? 50)));
        $offset = $this->cursorOffset((string)($params['cursor'] ?? ''));

        $items = [];
        foreach (array_slice($tools, $offset, $page) as $tool) {
            $items[] = $this->descriptor($tool);
        }

        $result = ['tools' => $items];
        if ($offset + $page < count($tools)) {
            $result['nextCursor'] = base64_encode((string)($offset + $page));
        }

        return $result;
    }

    private function descriptor(array $tool): array
    {
        $policy = new PolicyService();
        $write = (bool)($tool['mcp_write'] ?? false);

        $description = trim((string)($tool['description'] ?? ''));
        $description .= $write
            ? "\n\n写操作：首次调用返回预览和确认令牌，用户同意后携带 _confirm 再调用一次才会执行。"
            : "\n\n只读操作：不会修改站点数据。";

        return [
            'name'        => (string)$tool['name'],
            'title'       => (string)($tool['label'] ?? $tool['name']),
            'description' => $description,
            'inputSchema' => Schema::build($tool),
            'annotations' => $policy->annotations($tool),
        ];
    }

    private function toolsCall(array $params): array
    {
        $name = (string)($params['name'] ?? '');
        $args = $params['arguments'] ?? [];

        if ($name === '' || !is_array($args) || (array_is_list($args) && $args !== [])) {
            throw new McpException('invalid_params', 'tools/call 需要 name 与 arguments 对象', 200, JsonRpc::INVALID_PARAMS);
        }

        $tool = $this->definitions()[$name] ?? null;
        if ($tool === null) {
            throw new McpException('tool_not_found', '工具不存在或未对当前令牌开放：' . $name, 200, JsonRpc::INVALID_PARAMS);
        }

        $write = (bool)($tool['mcp_write'] ?? false);
        $confirm = '';
        if (array_key_exists('_confirm', $args)) {
            $confirm = (string)$args['_confirm'];
            unset($args['_confirm']);
        }
        $idempotency = '';
        if (array_key_exists('_idempotency_key', $args)) {
            $idempotency = mb_substr((string)$args['_idempotency_key'], 0, 64);
            unset($args['_idempotency_key']);
        }

        $args = $this->withLanguage($tool, $args);

        $invalid = Schema::validate($tool, $args);
        if ($invalid !== null) {
            return $this->toolFailure($name, 'invalid_argument', $invalid, $args, $this->started);
        }

        $executor = new AgentToolExecutor();

        // 第一次调用写工具：只预览，不执行
        if ($write && $confirm === '') {
            try {
                $executor->validateApproval($tool, $this->context, $args, null, true);
            } catch (\DomainException $e) {
                return $this->toolFailure($name, $this->domainCode($e), $e->getMessage(), $args, $this->started);
            } catch (\Throwable $e) {
                return $this->toolFailure($name, 'conflict', '预检失败：' . $e->getMessage(), $args, $this->started);
            }

            $issued = (new ConfirmService())->issue($this->token, $name, $args);
            $envelope = [
                'ok'     => true,
                'status' => 'approval_required',
                'data'   => [
                    'tool'    => $name,
                    'preview' => $this->preview($tool, $args),
                    'confirm' => $issued,
                    'message' => '该操作会修改站点数据。请把 preview 告诉用户，用户确认后用相同参数加 _confirm 再调用一次。',
                ],
                'meta'   => $this->meta($name, $this->started),
            ];

            $this->audit('approval_required', $name, $args, $envelope, $this->started);
            return Envelope::tool($envelope, $this->resultLimit());
        }

        if ($write) {
            try {
                (new ConfirmService())->verify($this->token, $name, $args, $confirm);
            } catch (McpException $e) {
                return $this->toolFailure($name, $e->errorCode, $e->getMessage(), $args, $this->started);
            }
        }

        $idempotencyKey = '';
        if ($write && $idempotency !== '') {
            $idempotencyKey = 'mcp:idem:' . (int)$this->token->id . ':' . md5($name . '|' . $idempotency);
            $cached = Cache::get($idempotencyKey);
            if (is_array($cached)) {
                return Envelope::tool($cached, $this->resultLimit());
            }
        }

        $started = microtime(true);
        try {
            $result = $executor->execute($tool, $this->context, $args);
        } catch (\DomainException $e) {
            McpTool::countCall($name, $write, true);
            return $this->toolFailure($name, $this->domainCode($e), $e->getMessage(), $args, $started);
        } catch (\Throwable $e) {
            Log::error('MCP 工具执行失败：{tool} {message}', ['tool' => $name, 'message' => $e->getMessage()]);
            McpTool::countCall($name, $write, true);
            return $this->toolFailure($name, 'internal', '工具执行失败，请查看后台日志', $args, $started);
        }

        $envelope = Envelope::ok($result, $this->meta($name, $started));
        if ($idempotencyKey !== '') {
            Cache::set($idempotencyKey, $envelope, 600);
        }

        $this->audit('ok', $name, $args, $envelope, $started);
        McpTool::countCall($name, $write, false);

        return Envelope::tool($envelope, $this->resultLimit());
    }

    private function resourcesRead(array $params): array
    {
        $uri = (string)($params['uri'] ?? '');
        if ($uri === '') {
            throw new McpException('invalid_params', 'resources/read 需要 uri', 200, JsonRpc::INVALID_PARAMS);
        }

        $resource = Resources::read($uri, $this->context);

        return [
            'contents' => [[
                'uri'      => $uri,
                'mimeType' => $resource['mimeType'],
                'text'     => $resource['text'],
            ]],
        ];
    }

    private function promptsGet(array $params): array
    {
        $name = (string)($params['name'] ?? '');
        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments)) {
            $arguments = [];
        }

        $prompt = Prompts::get($name, $arguments);
        if ($prompt === null) {
            throw new McpException('prompt_not_found', '提示词不存在：' . $name, 200, JsonRpc::INVALID_PARAMS);
        }

        return $prompt;
    }

    private function preview(array $tool, array $args): array
    {
        $detail = null;
        if (isset($tool['approval_display']) && is_callable($tool['approval_display'])) {
            try {
                $detail = ($tool['approval_display'])($this->context, $args);
            } catch (\Throwable $e) {
                // 预览失败不影响签发确认令牌，仍可展示参数摘要
                $detail = null;
            }
        }

        return [
            'tool'      => (string)$tool['name'],
            'label'     => (string)($tool['label'] ?? $tool['name']),
            'reason'    => is_string($tool['approval'] ?? false) ? (string)$tool['approval'] : '该操作会修改站点数据',
            'detail'    => $detail,
            'arguments' => $this->safeArguments($args),
        ];
    }

    private function safeArguments(array $args): array
    {
        $result = [];
        foreach ($args as $key => $value) {
            if (preg_match('/token|passw|secret/i', (string)$key)) {
                $result[$key] = '***';
                continue;
            }
            if (is_string($value)) {
                $result[$key] = mb_substr($value, 0, 200);
                continue;
            }
            $result[$key] = is_array($value) ? '[' . count($value) . ' 项]' : $value;
        }
        return $result;
    }

    /** 工具声明了 language 但模型没填时，用令牌或站点默认语言兜底。 */
    private function withLanguage(array $tool, array $args): array
    {
        foreach ($tool['properties'] ?? [] as $property) {
            if (($property['name'] ?? '') !== 'language') {
                continue;
            }
            if (!array_key_exists('language', $args) || $args['language'] === '' || $args['language'] === null) {
                if ($this->defaultLanguage !== '') {
                    $args['language'] = $this->defaultLanguage;
                }
            }
            break;
        }
        return $args;
    }

    private function toolFailure(string $tool, string $code, string $message, array $args, float $started): array
    {
        $envelope = Envelope::fail($code, $message, [], $this->meta($tool, $started));
        $this->audit($code === 'permission_denied' ? 'denied' : 'error', $tool, $args, $envelope, $started, $code);
        return Envelope::tool($envelope, $this->resultLimit());
    }

    private function domainCode(\DomainException $e): string
    {
        $message = $e->getMessage();
        if (str_contains($message, '权限')) {
            return 'permission_denied';
        }
        if (str_contains($message, '不存在') || str_contains($message, '找不到')) {
            return 'not_found';
        }
        return 'invalid_argument';
    }

    private function meta(string $tool, float $started): array
    {
        return [
            'tool'        => $tool,
            'version'     => '1.0.0',
            'language'    => $this->defaultLanguage,
            'trace_id'    => $this->traceId,
            'duration_ms' => (int)round((microtime(true) - $started) * 1000),
        ];
    }

    private function audit(string $status, string $tool, array $args, array $envelope, float $started, string $errorCode = ''): void
    {
        if ($this->token === null || $this->request === null) {
            return;
        }

        $this->audit->record([
            'token_id'      => (int)$this->token->id,
            'admin_id'      => (int)$this->token->admin_id,
            'trace_id'      => $this->traceId,
            'method'        => 'tools/call',
            'tool'          => $tool,
            'status'        => $status,
            'error_code'    => $errorCode,
            'input'         => $args,
            'result_digest' => $this->audit->digest($envelope),
            'duration_ms'   => (int)round((microtime(true) - $started) * 1000),
            'ip'            => $this->ip,
            'ua'            => (string)$this->request->header('user-agent', ''),
        ]);
    }

    /** @return array<string, array> */
    private function definitions(): array
    {
        if ($this->definitionsLoaded) {
            return $this->definitions;
        }

        $policy = new PolicyService();
        $this->definitions = $policy->filter($policy->definitions($this->context), $this->token);
        $this->definitionsLoaded = true;

        return $this->definitions;
    }

    private function resultLimit(): int
    {
        return max(4096, (int)($this->config['limits']['result'] ?? 262144));
    }

    private function cursorOffset(string $cursor): int
    {
        if ($cursor === '') {
            return 0;
        }
        $decoded = base64_decode($cursor, true);
        if ($decoded === false || !preg_match('/^\d{1,6}$/', $decoded)) {
            throw new McpException('invalid_params', 'cursor 无效', 200, JsonRpc::INVALID_PARAMS);
        }
        return (int)$decoded;
    }

    private function json($body, int $status = 200, array $headers = []): Response
    {
        return Response::create($body, 'json', $status)->header($headers + [
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function accepted(): Response
    {
        return Response::create('', 'html', 202)->header([
            'Cache-Control'  => 'no-store',
            'Content-Length' => '0',
        ]);
    }

    private function failure(McpException $e): Response
    {
        $headers = [];
        if ($e->httpStatus === 401) {
            $headers['WWW-Authenticate'] = 'Bearer realm="badoucms-mcp"';
        }
        if ($e->retryAfter() > 0) {
            $headers['Retry-After'] = (string)$e->retryAfter();
        }
        if (isset($e->extra['allow'])) {
            $headers['Allow'] = (string)$e->extra['allow'];
        }

        $data = ['code' => $e->errorCode];
        if ($e->retryAfter() > 0) {
            $data['retry_after'] = $e->retryAfter();
        }

        return $this->json(JsonRpc::error(null, $e->rpcCode, $e->getMessage(), $data), $e->httpStatus, $headers);
    }
}
