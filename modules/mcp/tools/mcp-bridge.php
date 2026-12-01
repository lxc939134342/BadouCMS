#!/usr/bin/env php
<?php

/**
 * MCP stdio 桥接脚本。
 *
 * 用途：只支持 stdio 的客户端（部分桌面 Agent）通过本脚本访问站点的 HTTP 端点。
 * 安全约定：
 * 1. 令牌只从环境变量或 0600 权限的文件读取，不接受命令行参数，避免出现在 ps 输出中；
 * 2. 只在回环地址上允许 http，其它地址必须是 https；
 * 3. 不跟随重定向，避免令牌被转发到第三方地址；
 * 4. 默认校验 TLS 证书，不提供“跳过校验”的开关。
 *
 * 用法：
 *   BADOU_MCP_URL=https://example.com/mcp BADOU_MCP_TOKEN=bd_mcp_xxx php mcp-bridge.php
 * 或：
 *   BADOU_MCP_URL=... BADOU_MCP_TOKEN_FILE=/path/token php mcp-bridge.php
 */

$url = trim((string)getenv('BADOU_MCP_URL'));
$token = trim((string)getenv('BADOU_MCP_TOKEN'));
$tokenFile = trim((string)getenv('BADOU_MCP_TOKEN_FILE'));

if ($token === '' && $tokenFile !== '') {
    if (!is_file($tokenFile) || !is_readable($tokenFile)) {
        fwrite(STDERR, "[mcp-bridge] 令牌文件不可读：{$tokenFile}\n");
        exit(1);
    }
    if ((fileperms($tokenFile) & 0777) & 0077) {
        fwrite(STDERR, "[mcp-bridge] 令牌文件权限过于宽松，请执行 chmod 600 {$tokenFile}\n");
        exit(1);
    }
    $token = trim((string)file_get_contents($tokenFile));
}

if ($url === '' || $token === '') {
    fwrite(STDERR, "[mcp-bridge] 缺少 BADOU_MCP_URL 或 BADOU_MCP_TOKEN\n");
    exit(1);
}

$parts = parse_url($url);
$scheme = strtolower((string)($parts['scheme'] ?? ''));
$host = strtolower((string)($parts['host'] ?? ''));
$loopback = in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);

if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
    fwrite(STDERR, "[mcp-bridge] BADOU_MCP_URL 必须是 http(s) 地址\n");
    exit(1);
}
if ($scheme === 'http' && !$loopback) {
    fwrite(STDERR, "[mcp-bridge] 非本机地址必须使用 https，避免令牌在传输中泄露\n");
    exit(1);
}

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }

    // 客户端只应发送 JSON-RPC；非 JSON 直接回错误，避免把任意内容转发到站点。
    if (json_decode($line, true) === null) {
        fwrite(STDOUT, json_encode([
            'jsonrpc' => '2.0',
            'id'      => null,
            'error'   => ['code' => -32700, 'message' => 'bridge: 请求不是合法 JSON'],
        ], JSON_UNESCAPED_UNICODE) . "\n");
        fflush(STDOUT);
        continue;
    }

    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_POST              => true,
        CURLOPT_POSTFIELDS        => $line,
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_FOLLOWLOCATION    => false,
        CURLOPT_CONNECTTIMEOUT    => 10,
        CURLOPT_TIMEOUT           => 180,
        CURLOPT_SSL_VERIFYPEER    => true,
        CURLOPT_SSL_VERIFYHOST    => 2,
        CURLOPT_HTTPHEADER        => [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'Authorization: Bearer ' . $token,
            'User-Agent: badoucms-mcp-bridge/1.0',
        ],
    ]);

    $body = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);

    if ($body === false) {
        fwrite(STDERR, "[mcp-bridge] 请求失败：{$error}\n");
        fwrite(STDOUT, json_encode([
            'jsonrpc' => '2.0',
            'id'      => null,
            'error'   => ['code' => -32603, 'message' => 'bridge: 无法连接站点端点'],
        ], JSON_UNESCAPED_UNICODE) . "\n");
        fflush(STDOUT);
        continue;
    }

    // 通知类请求返回 202 且没有响应体，按 MCP 规范不回写任何内容
    if ($status === 202 || trim((string)$body) === '') {
        continue;
    }

    $payload = (string)$body;
    if (str_contains($payload, 'data:')) {
        // 兼容返回 SSE 的服务器：取最后一条 data 行
        foreach (explode("\n", $payload) as $row) {
            $row = trim($row);
            if (str_starts_with($row, 'data:')) {
                $candidate = trim(substr($row, 5));
                if ($candidate !== '' && json_decode($candidate, true) !== null) {
                    $payload = $candidate;
                }
            }
        }
    }

    fwrite(STDOUT, $payload . "\n");
    fflush(STDOUT);
}
