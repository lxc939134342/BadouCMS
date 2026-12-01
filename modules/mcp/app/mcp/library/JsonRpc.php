<?php

namespace app\mcp\library;

use modules\mcp\exception\McpException;

/**
 * JSON-RPC 2.0 编解码。
 * 只做协议层校验，不接触数据库和业务；批量上限由调用方配置。
 */
final class JsonRpc
{
    public const PARSE_ERROR      = -32700;
    public const INVALID_REQUEST  = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS   = -32602;
    public const INTERNAL_ERROR   = -32603;

    /**
     * 解析请求体。
     *
     * @return array<int, array{id: mixed, method: string, params: array, notification: bool}>
     */
    public static function decode(string $body, int $maxBytes, int $maxBatch): array
    {
        if (trim($body) === '') {
            throw new McpException('invalid_request', '请求体为空', 400, self::INVALID_REQUEST);
        }
        if (strlen($body) > $maxBytes) {
            throw new McpException('request_too_large', '请求体超过 ' . $maxBytes . ' 字节限制', 413, self::INVALID_REQUEST);
        }

        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new McpException('parse_error', 'JSON 解析失败', 400, self::PARSE_ERROR);
        }

        if (!is_array($data)) {
            throw new McpException('invalid_request', '请求必须是 JSON-RPC 对象', 400, self::INVALID_REQUEST);
        }

        $isBatch = array_is_list($data);
        if ($isBatch && $data === []) {
            throw new McpException('invalid_request', '批量请求不能为空', 400, self::INVALID_REQUEST);
        }
        if ($isBatch && count($data) > $maxBatch) {
            throw new McpException('invalid_request', '批量请求最多 ' . $maxBatch . ' 条', 400, self::INVALID_REQUEST);
        }

        $calls = [];
        foreach ($isBatch ? $data : [$data] as $item) {
            $calls[] = self::normalize($item);
        }

        return $calls;
    }

    public static function result($id, array|object $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    public static function error($id, int $code, string $message, $data = null): array
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null && $data !== []) {
            $error['data'] = $data;
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
    }

    private static function normalize($item): array
    {
        if (!is_array($item) || array_is_list($item)) {
            throw new McpException('invalid_request', '批量请求中的每一行必须是非空对象', 400, self::INVALID_REQUEST);
        }
        if (($item['jsonrpc'] ?? null) !== '2.0') {
            throw new McpException('invalid_request', 'jsonrpc 字段必须为 2.0', 400, self::INVALID_REQUEST);
        }

        $method = $item['method'] ?? null;
        if (!is_string($method) || $method === '' || strlen($method) > 100
            || !preg_match('#^[a-zA-Z0-9/_.\-]+$#', $method)) {
            throw new McpException('invalid_request', 'method 无效', 400, self::INVALID_REQUEST);
        }

        $params = $item['params'] ?? [];
        if (!is_array($params) || array_is_list($params)) {
            // 规范允许省略 params，但提供时必须是对象
            if (!($params === [] || ($params === null))) {
                throw new McpException('invalid_params', 'params 必须是对象', 400, self::INVALID_PARAMS);
            }
            $params = [];
        }

        $hasId = array_key_exists('id', $item);
        $id = $item['id'] ?? null;
        if ($hasId && $id !== null && !is_string($id) && !is_int($id)) {
            throw new McpException('invalid_request', 'id 必须是字符串或整数', 400, self::INVALID_REQUEST);
        }

        return [
            'id'           => $id,
            'method'       => $method,
            'params'       => $params,
            'notification' => !$hasId || $id === null,
        ];
    }
}
