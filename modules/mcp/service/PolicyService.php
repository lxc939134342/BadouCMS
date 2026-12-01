<?php

namespace modules\mcp\service;

use app\common\agent\AgentContext;
use app\common\agent\AgentToolExecutor;
use app\common\agent\AgentToolRegistry;
use modules\mcp\exception\McpException;
use modules\mcp\model\McpToken;
use modules\mcp\model\McpTool;

/**
 * 工具暴露策略。
 *
 * 四道闸门中的第 ②③ 道在这里实现：
 * ② 全局暴露策略（前缀白名单 + 黑名单 + 后台开关）
 * ③ 令牌范围（业务域、是否允许写、工具白名单/黑名单）
 * 第 ④ 道（管理员权限节点、插件启用状态）仍由 AgentToolExecutor 判定，不在这里复制。
 */
class PolicyService
{
    // 名称里出现这些动作词视为破坏性操作，用于 MCP annotations
    private const DESTRUCTIVE = [
        'delete', 'publish', 'uninstall', 'rollback', 'toggle', 'install', 'upgrade', 'move', 'update',
    ];

    /**
     * 读取当前令牌可见的工具定义。
     *
     * @return array<string, array>
     */
    public function definitions(AgentContext $context): array
    {
        // 工具注册中心在核心，但工具执行依赖 AI 助手插件注册的 NeuronAI，缺插件时端点必须明确报错。
        if (!class_exists(\modules\aiagent\library\Runtime::class)) {
            throw new McpException(
                'dependency_missing',
                'MCP 依赖「AI 后台助手」插件提供工具执行器与 NeuronAI 依赖，请先安装该插件',
                503,
                -32603
            );
        }

        if (!\modules\aiagent\library\Runtime::enabled()) {
            throw new McpException('dependency_disabled', '「AI 后台助手」插件已停用，MCP 暂不可用，请先启用它', 503, -32603);
        }

        try {
            \modules\aiagent\library\Runtime::boot();
        } catch (\Throwable $e) {
            throw new McpException('dependency_error', 'AI 助手运行环境不完整：' . $e->getMessage(), 503, -32603);
        }

        try {
            $definitions = (new AgentToolRegistry())->available($context, new AgentToolExecutor(), 'admin');
        } catch (\Throwable $e) {
            throw new McpException('registry_error', '读取工具清单失败：' . $e->getMessage(), 500, -32603);
        }

        // 注册中心返回的是列表，这里统一改成 名称 => 定义，后续查找和过滤都以此为准。
        $normalized = [];
        foreach ($definitions as $tool) {
            if (is_array($tool) && isset($tool['name'])) {
                $normalized[(string)$tool['name']] = $tool;
            }
        }

        $limit = max(1, (int)(config('mcp.limits.tools') ?? 300));
        return array_slice($normalized, 0, $limit, true);
    }

    /**
     * 按全局策略与令牌范围过滤。
     *
     * @param array<string, array> $definitions
     * @return array<string, array>
     */
    public function filter(array $definitions, McpToken $token): array
    {
        $enabledMap = McpTool::enabledMap();
        $result = [];

        foreach ($definitions as $key => $tool) {
            $name = (string)($tool['name'] ?? $key);
            if ($name === '' || !$this->globallyAllowed($name)) {
                continue;
            }
            if (array_key_exists($name, $enabledMap) && $enabledMap[$name] === false) {
                continue;
            }

            $write = $this->isWrite($tool);
            if (!$this->scopeAllowed($token, $name, $write)) {
                continue;
            }

            $tool['mcp_write'] = $write;
            $result[$name] = $tool;
        }

        ksort($result);
        return $result;
    }

    /** 前缀白名单 + 前缀黑名单，黑名单优先。 */
    public function globallyAllowed(string $name): bool
    {
        foreach ((array)(config('mcp.expose.deny') ?? []) as $rule) {
            if (is_string($rule) && $rule !== '' && str_starts_with($name, $rule)) {
                return false;
            }
        }
        foreach ((array)(config('mcp.expose.allow') ?? []) as $rule) {
            if (is_string($rule) && $rule !== '' && str_starts_with($name, $rule)) {
                return true;
            }
        }
        return false;
    }

    public function isWrite(array $tool): bool
    {
        if (($tool['approval'] ?? false) !== false) {
            return true;
        }

        $name = (string)($tool['name'] ?? '');
        foreach ((array)(config('mcp.write_verbs') ?? []) as $verb) {
            if (!is_string($verb) || $verb === '') {
                continue;
            }
            if ($name === $verb || str_ends_with($name, '_' . $verb)) {
                return true;
            }
        }
        return false;
    }

    /** 工具默认归属的业务域：cms_ 开头是内容域，其余是系统域。 */
    public function domain(string $name): string
    {
        return str_starts_with($name, 'cms_') ? 'cms' : 'system';
    }

    public function scopeAllowed(McpToken $token, string $name, bool $write): bool
    {
        if (!in_array($this->domain($name), $token->scopeList(), true)) {
            return false;
        }
        if ($write && !$token->isWriteAllowed()) {
            return false;
        }

        $deny = $token->denyTools();
        if (in_array($name, $deny, true)) {
            return false;
        }

        $allow = $token->allowTools();
        return $allow === [] || in_array($name, $allow, true);
    }

    /** MCP 标准注解，客户端可据此决定是否自动放行只读调用。 */
    public function annotations(array $tool): array
    {
        $write = (bool)($tool['mcp_write'] ?? $this->isWrite($tool));
        $name = (string)($tool['name'] ?? '');

        $destructive = false;
        foreach (self::DESTRUCTIVE as $verb) {
            if ($name === $verb || str_ends_with($name, '_' . $verb)) {
                $destructive = true;
                break;
            }
        }

        return [
            'readOnlyHint'    => !$write,
            'destructiveHint' => $write && $destructive,
            'idempotentHint'  => !$write,
            'openWorldHint'   => false,
        ];
    }
}
