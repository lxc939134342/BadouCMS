<?php

namespace app\mcp\library;

use modules\mcp\exception\McpException;
use modules\mcp\service\TokenService;
use think\Request;

/**
 * 端点级安全校验：在解析 JSON 和查库之前拒绝非法请求。
 *
 * 这里专门处理“本机 Agent”场景：
 * - 回环地址允许使用 http，公网地址必须 https；
 * - 可一键开启“仅本机”，从网络层直接拒绝外部来源；
 * - 校验 Host 与 Origin，避免 DNS rebinding 把本机服务暴露给网页。
 */
final class Guard
{
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    public static function assert(Request $request, array $settings, array $config): void
    {
        if ((string)($settings['mcp_enabled'] ?? '1') !== '1') {
            throw new McpException('disabled', 'MCP 接入已在后台停用', 503, JsonRpc::INTERNAL_ERROR);
        }

        if (strtoupper((string)$request->method()) !== 'POST') {
            throw new McpException(
                'method_not_allowed',
                'MCP 端点只接受 POST 的 JSON-RPC 请求',
                405,
                JsonRpc::INVALID_REQUEST,
                ['allow' => 'POST']
            );
        }

        $tokens = new TokenService();
        $ip = $tokens->clientIp($request);
        $loopback = $tokens->isLocalRequest($request);

        if ((string)($settings['mcp_loopback_only'] ?? '0') === '1' && !$loopback) {
            throw new McpException('forbidden', '已开启“仅本机访问”，拒绝来源 ' . $ip, 403, -32002);
        }

        // 本机 Agent 常用 http://127.0.0.1，公网访问一律要求 HTTPS。
        $insecureAllowed = $loopback && (string)($settings['mcp_allow_insecure_localhost'] ?? '1') === '1';
        if (!$request->isSsl() && !$insecureAllowed) {
            throw new McpException('https_required', 'MCP 必须通过 HTTPS 访问，避免令牌在传输中泄露', 403, -32002);
        }

        if (!self::hostAllowed($request, $settings)) {
            throw new McpException(
                'host_not_allowed',
                '当前 Host 不在允许列表，请在后台「MCP 接入 → 连接指引」中补充允许访问的域名',
                421,
                -32002
            );
        }

        self::assertOrigin($request, $settings);

        $type = strtolower((string)$request->header('content-type', ''));
        if (!str_contains($type, 'application/json')) {
            throw new McpException('unsupported_media_type', 'Content-Type 必须为 application/json', 415, JsonRpc::INVALID_REQUEST);
        }

        $limit = (int)($config['limits']['body'] ?? 262144);
        if ((int)$request->server('CONTENT_LENGTH', 0) > $limit) {
            throw new McpException('request_too_large', '请求体超过 ' . $limit . ' 字节限制', 413, JsonRpc::INVALID_REQUEST);
        }
    }

    /** 首次安装还没有登记域名时先放行，后台连接指引会提示补全。 */
    public static function hostAllowed(Request $request, array $settings): bool
    {
        $host = strtolower((string)$request->host(true));
        if ($host === '') {
            return false;
        }
        if (in_array($host, self::LOOPBACK_HOSTS, true)) {
            return true;
        }

        $allowed = self::hostList($settings);
        return $allowed === [] || in_array($host, $allowed, true);
    }

    public static function hostList(array $settings): array
    {
        $raw = (string)($settings['mcp_allowed_hosts'] ?? '') . ',' . (string)($settings['mcp_site_host'] ?? '');
        $list = [];

        foreach (preg_split('/[\s,]+/', $raw) ?: [] as $item) {
            $item = strtolower(trim($item));
            if ($item === '') {
                continue;
            }
            $item = (string)preg_replace('#^[a-z]+://#', '', $item);
            $item = rtrim($item, '/');
            if (!str_starts_with($item, '[') && str_contains($item, ':')) {
                $item = (string)strstr($item, ':', true);
            }
            if ($item !== '') {
                $list[] = $item;
            }
        }

        return array_values(array_unique($list));
    }

    /** 浏览器发起的跨站请求一定会带 Origin；不在白名单内直接拒绝。 */
    private static function assertOrigin(Request $request, array $settings): void
    {
        $origin = trim((string)$request->header('origin', ''));
        if ($origin === '') {
            return;
        }

        $parts = parse_url($origin);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new McpException('origin_not_allowed', 'Origin 头无效', 403, -32002);
        }

        $host = strtolower((string)$parts['host']);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true) && in_array($scheme, ['http', 'https'], true)) {
            return;
        }
        if ($scheme === 'https' && in_array($host, self::hostList($settings), true)) {
            return;
        }

        throw new McpException('origin_not_allowed', '不允许来自 ' . $origin . ' 的浏览器请求', 403, -32002);
    }
}
