<?php

namespace modules\mcp\model;

use think\Model;

/**
 * MCP 访问令牌。
 * 表中只保存摘要，明文令牌仅在创建和重置的响应中出现一次。
 */
class McpToken extends Model
{
    // 表名（不含前缀）
    protected $name = 'mcp_token';

    protected $autoWriteTimestamp = 'int';

    protected $createTime = 'create_time';

    protected $updateTime = 'update_time';

    // 摘要不进入列表和接口输出，避免审计界面二次泄露。
    protected $hidden = ['token_hash'];

    protected $type = [
        'admin_id'       => 'integer',
        'allow_write'    => 'integer',
        'local_only'     => 'integer',
        'rate_limit'     => 'integer',
        'expire_time'    => 'integer',
        'last_used_time' => 'integer',
        'create_time'    => 'integer',
        'update_time'    => 'integer',
    ];

    /** 只按摘要查询，未启用或已过期的令牌一并排除。 */
    public static function findByHash(string $hash): ?self
    {
        if ($hash === '') {
            return null;
        }
        return self::where('token_hash', $hash)->where('status', 'normal')->find();
    }

    public function scopeList(): array
    {
        return self::splitList((string)$this->getAttr('scopes'));
    }

    public function allowTools(): array
    {
        return self::jsonList($this->getAttr('tool_allow'));
    }

    public function denyTools(): array
    {
        return self::jsonList($this->getAttr('tool_deny'));
    }

    public function ipList(): array
    {
        return self::splitList((string)$this->getAttr('ip_allow'));
    }

    public function isExpired(int $now = 0): bool
    {
        $expire = (int)$this->getAttr('expire_time');
        return $expire > 0 && $expire <= ($now ?: time());
    }

    public function isWriteAllowed(): bool
    {
        return (int)$this->getAttr('allow_write') === 1;
    }

    public function isLocalOnly(): bool
    {
        return (int)$this->getAttr('local_only') === 1;
    }

    private static function splitList(string $value): array
    {
        $items = array_map('trim', explode(',', $value));
        return array_values(array_filter($items, static fn ($item) => $item !== ''));
    }

    private static function jsonList($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter($value, 'is_string'));
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
