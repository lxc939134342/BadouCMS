<?php

namespace modules\mcp\service;

use modules\mcp\model\McpLog;
use think\facade\Log;

/**
 * 调用审计。
 * 只增不改，写入失败不影响工具执行；参数先脱敏再入库。
 */
class AuditService
{
    public function record(array $data): void
    {
        try {
            McpLog::create([
                'token_id'      => (int)($data['token_id'] ?? 0),
                'admin_id'      => (int)($data['admin_id'] ?? 0),
                'trace_id'      => mb_substr((string)($data['trace_id'] ?? ''), 0, 32),
                'method'        => mb_substr((string)($data['method'] ?? ''), 0, 50),
                'tool'          => mb_substr((string)($data['tool'] ?? ''), 0, 64),
                'status'        => mb_substr((string)($data['status'] ?? ''), 0, 20),
                'error_code'    => mb_substr((string)($data['error_code'] ?? ''), 0, 30),
                'input'         => $this->redact($data['input'] ?? []),
                'result_digest' => mb_substr((string)($data['result_digest'] ?? ''), 0, 64),
                'duration_ms'   => max(0, (int)($data['duration_ms'] ?? 0)),
                'ip'            => mb_substr((string)($data['ip'] ?? ''), 0, 50),
                'ua'            => mb_substr((string)($data['ua'] ?? ''), 0, 200),
            ]);
        } catch (\Throwable $e) {
            Log::warning('MCP 审计写入失败：{message}', ['message' => $e->getMessage()]);
        }
    }

    /** 移除敏感字段并截断，避免正文和令牌进入审计表。 */
    public function redact($input): string
    {
        if (!is_array($input)) {
            return '';
        }

        $clean = [];
        foreach ($input as $key => $value) {
            $key = (string)$key;
            if (preg_match('/token|passw|secret|credential|api[_-]?key/i', $key)) {
                $clean[$key] = '***';
                continue;
            }
            if (is_string($value)) {
                $clean[$key] = mb_substr(strip_tags($value), 0, 300);
                continue;
            }
            if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $clean[$key] = $value;
                continue;
            }
            if (is_array($value)) {
                $clean[$key] = '[' . count($value) . ' 项]';
                continue;
            }
            $clean[$key] = gettype($value);
        }

        $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
        $limit = max(256, (int)(config('mcp.limits.audit_input') ?? 2048));
        return mb_strcut($json === false ? '' : $json, 0, $limit);
    }

    public function digest($result): string
    {
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return hash('sha256', $json === false ? '' : $json);
    }
}
