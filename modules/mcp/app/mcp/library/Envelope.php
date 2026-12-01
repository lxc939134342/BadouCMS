<?php

namespace app\mcp\library;

/**
 * 结果信封。
 * 业务 handler 继续返回普通数组，由这里统一成 {ok,data,meta}，让不同 Agent 拿到同样的结构。
 */
final class Envelope
{
    public static function ok($data, array $meta = []): array
    {
        return ['ok' => true, 'data' => $data, 'meta' => $meta];
    }

    public static function fail(string $code, string $message, array $extra = [], array $meta = []): array
    {
        return [
            'ok'    => false,
            'error' => ['code' => $code, 'message' => $message] + $extra,
            'meta'  => $meta,
        ];
    }

    /** 转成 MCP tools/call 的 result：文本给所有客户端，结构化内容给支持的客户端。 */
    public static function tool(array $payload, int $limit): array
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            $payload = self::fail('encoding_error', '结果无法序列化为 JSON');
            $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE);
        }

        if (strlen($json) > $limit) {
            $payload = [
                'ok'        => false,
                'truncated' => true,
                'error'     => [
                    'code'    => 'result_too_large',
                    'message' => '结果超过 ' . $limit . ' 字节，请缩小查询范围或减少 limit 后重试',
                ],
                'meta'      => $payload['meta'] ?? [],
            ];
            $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return [
            'content'           => [['type' => 'text', 'text' => $json]],
            'structuredContent' => $payload,
            'isError'           => ($payload['ok'] ?? true) === false,
        ];
    }
}
