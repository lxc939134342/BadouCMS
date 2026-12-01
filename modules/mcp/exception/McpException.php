<?php

namespace modules\mcp\exception;

/**
 * MCP 业务异常：同时携带协议错误码、业务错误码和 HTTP 状态码。
 * 服务层只描述“为什么失败”，由协议层决定如何在 JSON-RPC 中呈现。
 */
class McpException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 400,
        public readonly int $rpcCode = -32600,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function retryAfter(): int
    {
        return (int)($this->extra['retry_after'] ?? 0);
    }
}
