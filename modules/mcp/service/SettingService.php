<?php

namespace modules\mcp\service;

use modules\mcp\model\McpSetting;
use think\facade\Cache;

/**
 * 运行时安全设置。
 * 用户可以在后台调整允许访问的域名、是否仅本机，不必修改服务器上的 PHP 文件。
 */
class SettingService
{
    private const CACHE_KEY = 'mcp:setting:all';

    // 缺省值与 install.sql 的初始记录保持一致
    private const DEFAULTS = [
        'enabled'                   => '1',
        'site_host'                 => '',
        'allowed_hosts'             => '',
        'loopback_only'             => '0',
        'allow_insecure_localhost'  => '1',
        'audit_days'                => '90',
    ];

    public static function all(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        $map = self::DEFAULTS;
        try {
            foreach (McpSetting::select() as $row) {
                $name = (string)$row->name;
                if (array_key_exists($name, $map)) {
                    $map[$name] = (string)$row->value;
                }
            }
        } catch (\Throwable $e) {
            // 数据表尚未建好时按默认值运行，端点仍可给出明确错误。
        }

        Cache::set(self::CACHE_KEY, $map, 60);
        return $map;
    }

    public static function get(string $name, string $default = ''): string
    {
        return self::all()[$name] ?? $default;
    }

    public static function bool(string $name): bool
    {
        return self::get($name) === '1';
    }

    /** 只接受白名单键，布尔值统一存 0/1。 */
    public static function save(array $values): void
    {
        $allowed = array_keys(self::DEFAULTS);
        foreach ($values as $name => $value) {
            if (!in_array($name, $allowed, true)) {
                continue;
            }
            $value = is_bool($value) ? ($value ? '1' : '0') : (string)$value;
            $row = McpSetting::where('name', $name)->find();
            if ($row) {
                $row->save(['value' => $value, 'update_time' => time()]);
                continue;
            }
            $row = new McpSetting();
            $row->name = $name;
            $row->value = $value;
            $row->update_time = time();
            $row->save();
        }

        Cache::delete(self::CACHE_KEY);
    }

    public static function flush(): void
    {
        Cache::delete(self::CACHE_KEY);
    }
}
