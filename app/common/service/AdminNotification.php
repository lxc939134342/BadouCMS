<?php

namespace app\common\service;

use think\facade\Event;

/** 框架统一汇总插件待办，完成状态由各插件的业务数据维护。 */
class AdminNotification
{
    public function snapshot(int $adminId, string $hostName): array
    {
        if ($adminId <= 0) return ['items' => [], 'count' => 0];
        $providers = Event::trigger('admin_notifications', ['admin_id' => $adminId]);
        $items = [];
        $totalCount = 0;
        foreach ((array)$providers as $provider) {
            if (!is_array($provider)) continue;
            $providerCount = array_key_exists('count', $provider) ? max(0, (int)$provider['count']) : 0;
            foreach ((array)($provider['items'] ?? []) as $item) {
                if (!is_array($item)) continue;
                $url = trim((string)($item['url'] ?? ''));
                $host = parse_url($url, PHP_URL_HOST);
                if ($url === '' || preg_match('#^(?:javascript:|data:)#i', $url)
                    || ($host !== null && strcasecmp((string)$host, (string)$hostName) !== 0)
                    || ($host === null && !str_starts_with($url, '/'))) continue;
                $items[] = [
                    'id' => mb_substr((string)($item['id'] ?? ''), 0, 100),
                    'source' => mb_substr((string)($item['source'] ?? $provider['source'] ?? ''), 0, 40),
                    'title' => mb_substr((string)($item['title'] ?? '待处理事项'), 0, 100),
                    'content' => mb_substr((string)($item['content'] ?? ''), 0, 240),
                    'url' => $url,
                    'menu' => mb_substr((string)($item['menu'] ?? ''), 0, 240),
                    'time' => (int)($item['time'] ?? 0),
                    'count' => max(1, (int)($item['count'] ?? 1)),
                ];
                if (!array_key_exists('count', $provider)) $providerCount += max(1, (int)($item['count'] ?? 1));
            }
            $totalCount += $providerCount;
        }
        usort($items, static fn($a, $b) => $b['time'] <=> $a['time']);
        return ['items' => array_slice($items, 0, 30), 'count' => $totalCount];
    }
}
