<?php

namespace modules\mcp\service;

use modules\mcp\model\McpToken;

/**
 * 生成八斗助手（DeepSeek Harness 宿主）需要的接入配置。
 *
 * 助手的 DSH 使用 --profile web 启动，用户补丁层固定在
 * <userData>/dsh-web-home/profiles/web/cordis.patch.yml，
 * 该文件会被热加载，所以写入一个 @deepseek-ai/dsh-mcp-client 条目即可生效。
 */
class HelperService
{
    // DSH 对 serverName 的要求：字母数字下划线短横线，1～32 位
    public const SERVER_NAME = 'badoucms';

    public const PROFILE_PATH = '~/BadouCMSData/app/dsh-web-home/profiles/web/cordis.patch.yml';

    /**
     * 生成可直接追加到用户补丁层的 YAML 片段。
     * 字段与 @deepseek-ai/dsh-mcp-client 的 Config 严格对齐。
     */
    public function patch(string $endpoint, string $token, string $serverName = self::SERVER_NAME): string
    {
        $serverName = $this->serverName($serverName);
        $endpoint = $this->endpoint($endpoint);
        $token = trim($token);
        if (!preg_match('/^bd_mcp_[A-Za-z0-9]{20,80}$/', $token)) {
            throw new \InvalidArgumentException('令牌格式不正确');
        }

        return implode("\n", [
            '# >>> BadouCMS MCP (' . $serverName . ')',
            '- insert:',
            '    - id: mcp-' . $serverName,
            '      name: "@deepseek-ai/dsh-mcp-client"',
            '      config:',
            '        serverName: ' . $serverName,
            '        transport: streamable-http',
            '        url: "' . $endpoint . '"',
            '        headers:',
            '          Authorization: "Bearer ' . $token . '"',
            '        failOnStartupError: false',
            '        reconnect:',
            '          enabled: true',
            '          initialDelayMs: 1000',
            '          maxDelayMs: 30000',
            '          maxAttempts: 10',
            '# <<< BadouCMS MCP (' . $serverName . ')',
        ]);
    }

    /**
     * 为“八斗助手”生成一次性令牌：默认只读、内容域，避免一键接入后 AI 直接改站点。
     *
     * @return array{token: McpToken, plain: string}
     */
    public function createToken(int $adminId, string $siteHost): array
    {
        $name = '八斗助手 · ' . ($siteHost !== '' ? $siteHost : '站点');
        if (mb_strlen($name) > 50) {
            $name = mb_substr($name, 0, 50);
        }

        return (new TokenService())->create([
            'name'        => $name,
            'scopes'      => ['cms', 'system'],
            'allow_write' => 0,
            'local_only'  => 0,
            'rate_limit'  => 120,
            'expire_days' => 0,
        ], $adminId);
    }

    /** 本机同步脚本的命令示例，供用户在桌面端执行。 */
    public function syncCommand(string $endpoint, string $token): string
    {
        return 'node helper-mcp-sync.mjs --url "' . $this->endpoint($endpoint) . '" --token "' . trim($token) . '"';
    }

    public function profilePath(): string
    {
        return self::PROFILE_PATH;
    }

    private function serverName(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]/', '-', $name) ?: self::SERVER_NAME;
        return substr($name, 0, 32);
    }

    private function endpoint(string $endpoint): string
    {
        $endpoint = trim($endpoint);
        if (!preg_match('#^https?://[^\s"\'<>]+$#', $endpoint)) {
            throw new \InvalidArgumentException('端点地址不合法');
        }

        $parts = parse_url($endpoint);
        $host = strtolower((string)($parts['host'] ?? ''));
        $loopback = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (($parts['scheme'] ?? '') !== 'https' && !$loopback) {
            throw new \InvalidArgumentException('公网端点必须使用 HTTPS');
        }

        return $endpoint;
    }
}
