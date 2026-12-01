<?php

namespace modules\mcp\service;

use modules\mcp\exception\McpException;
use modules\mcp\model\McpToken;
use think\facade\Cache;

/**
 * 写操作的两阶段确认。
 *
 * MCP 没有后台审批弹窗，因此第一次调用只返回预览和一次性令牌；
 * 模型把预览转述给用户，用户同意后携带 _confirm 再调用一次才真正执行。
 * 令牌绑定账号、工具名和参数摘要，参数一旦变化立即失效，避免“批准 A 执行 B”。
 */
class ConfirmService
{
    public function __construct(private ?TokenService $tokenService = null)
    {
    }

    public function issue(McpToken $token, string $tool, array $args): array
    {
        $ttl = max(60, min(3600, (int)(config('mcp.confirm_ttl') ?? 600)));
        $payload = [
            'v' => 1,
            't' => (int)$token->id,
            'h' => $this->argsHash($tool, $args),
            'e' => time() + $ttl,
            'n' => bin2hex(random_bytes(9)),
        ];

        $body = $this->encode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $sign = hash_hmac('sha256', $body, $this->tokens()->pepper());
        Cache::set('mcp:confirm:' . $payload['n'], $payload, $ttl);

        return [
            'token'      => $body . '.' . $sign,
            'expires_in' => $ttl,
            'argument'   => '_confirm',
        ];
    }

    public function verify(McpToken $token, string $tool, array $args, string $value): void
    {
        $value = trim($value);
        if ($value === '' || !str_contains($value, '.')) {
            throw new McpException('approval_invalid', '确认令牌格式不正确，请重新发起该操作', 400, -32602);
        }

        [$body, $sign] = explode('.', $value, 2);
        $expected = hash_hmac('sha256', $body, $this->tokens()->pepper());
        if (!hash_equals($expected, $sign)) {
            throw new McpException('approval_invalid', '确认令牌校验失败，请重新发起该操作', 400, -32602);
        }

        $decoded = $this->decode($body);
        $payload = $decoded === '' ? null : json_decode($decoded, true);
        if (!is_array($payload) || (int)($payload['v'] ?? 0) !== 1) {
            throw new McpException('approval_invalid', '确认令牌内容无效，请重新发起该操作', 400, -32602);
        }
        if ((int)($payload['t'] ?? 0) !== (int)$token->id) {
            throw new McpException('approval_invalid', '确认令牌不属于当前访问令牌', 400, -32602);
        }
        if ((int)($payload['e'] ?? 0) < time()) {
            throw new McpException('approval_expired', '确认已过期，请重新发起该操作并向用户展示新的预览', 400, -32602);
        }
        if (!hash_equals((string)($payload['h'] ?? ''), $this->argsHash($tool, $args))) {
            throw new McpException('approval_mismatch', '参数与确认时不一致，请重新发起该操作', 400, -32602);
        }

        $cacheKey = 'mcp:confirm:' . (string)($payload['n'] ?? '');
        if (!is_array(Cache::get($cacheKey))) {
            throw new McpException('approval_used', '确认已使用或已失效，请重新发起该操作', 400, -32602);
        }
        // 一次性消费：同一确认令牌不能执行第二次
        Cache::delete($cacheKey);
    }

    public function argsHash(string $tool, array $args): string
    {
        unset($args['_confirm'], $args['_idempotency_key']);
        return hash('sha256', $tool . '|' . $this->canonical($args));
    }

    /** 递归排序键名后序列化，保证同样的参数得到同样的摘要。 */
    public function canonical($data): string
    {
        if (is_array($data)) {
            $isList = array_is_list($data);
            foreach ($data as $key => $value) {
                $data[$key] = $this->canonical($value);
            }
            if (!$isList) {
                ksort($data);
            }
            return json_encode($data, JSON_UNESCAPED_UNICODE) ?: '[]';
        }
        if (is_bool($data)) {
            return $data ? 'true' : 'false';
        }
        if ($data === null) {
            return 'null';
        }
        if (is_scalar($data)) {
            return (string)$data;
        }
        return '';
    }

    private function tokens(): TokenService
    {
        return $this->tokenService ??= new TokenService();
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function decode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $decoded = base64_decode($padded, true);
        return $decoded === false ? '' : $decoded;
    }
}
