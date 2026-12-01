<?php

namespace modules\mcp\model;

use think\facade\Cache;
use think\Model;

/**
 * 工具全局开关与调用统计。
 * 只有被管理员显式关闭过的工具才会落库，默认值由代码决定，避免工具升级后需要补数据。
 */
class McpTool extends Model
{
    protected $name = 'mcp_tool';

    protected $autoWriteTimestamp = 'int';

    protected $createTime = false;

    protected $updateTime = 'update_time';

    protected $type = [
        'enabled'        => 'integer',
        'write'          => 'integer',
        'call_count'     => 'integer',
        'error_count'    => 'integer',
        'last_call_time' => 'integer',
        'update_time'    => 'integer',
    ];

    private const CACHE_KEY = 'mcp:tool:enabled';

    /** 返回 name => enabled 的映射，缓存 60 秒，减少每次请求的查询。 */
    public static function enabledMap(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        $map = [];
        foreach (self::field('name,enabled')->select() as $row) {
            $map[(string)$row->name] = (int)$row->enabled === 1;
        }
        Cache::set(self::CACHE_KEY, $map, 60);
        return $map;
    }

    public static function setEnabled(string $name, bool $enabled): void
    {
        $row = self::where('name', $name)->find();
        if ($row) {
            $row->save(['enabled' => $enabled ? 1 : 0]);
        } else {
            self::create(['name' => $name, 'module' => 'core', 'enabled' => $enabled ? 1 : 0]);
        }
        Cache::delete(self::CACHE_KEY);
    }

    /** 记录调用次数；统计失败不影响工具执行。 */
    public static function countCall(string $name, bool $write, bool $error): void
    {
        try {
            $row = self::where('name', $name)->find();
            if (!$row) {
                self::create(['name' => $name, 'module' => 'core', 'enabled' => 1, 'write' => $write ? 1 : 0,
                    'call_count' => 1, 'error_count' => $error ? 1 : 0, 'last_call_time' => time()]);
                return;
            }
            $row->save([
                'write'          => $write ? 1 : 0,
                'call_count'     => (int)$row->call_count + 1,
                'error_count'    => (int)$row->error_count + ($error ? 1 : 0),
                'last_call_time' => time(),
            ]);
        } catch (\Throwable $e) {
            // 统计是辅助能力，失败不能影响调用结果。
        }
    }
}
