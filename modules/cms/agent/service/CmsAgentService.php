<?php

namespace modules\cms\agent\service;

use app\admin\model\cms\Area;
use app\common\agent\AgentContext;
use think\facade\Cache;
use think\facade\Db;

/** CMS 工具共用的语言、输入校验和写入锁，不保存当前请求身份。 */
abstract class CmsAgentService
{
    protected function language(?string $expected = null): string
    {
        $language = get_backend_lang();
        if ($expected !== null && $expected !== $language) throw new \DomainException('后台语言已变化，请重新查询并确认操作的语言');
        if (!Area::where('acode', $language)->where('status', 1)->find()) throw new \DomainException('当前后台语言不存在或尚未启用');
        return $language;
    }

    protected function text(mixed $value, string $label, int $length, bool $required = false, bool $html = false): string
    {
        if (!is_string($value)) throw new \DomainException($label . '必须是文字');
        $value = trim($value);
        if (mb_strlen($value) > $length) throw new \DomainException($label . '最多 ' . $length . ' 字');
        $value = strip_only_php($value);
        $value = trim($html ? xss_clean($value) : strip_tags($value));
        if ($required && $value === '') throw new \DomainException('请填写' . $label);
        return $value;
    }

    protected function fields(array $input, array $allowed): void
    {
        $unknown = array_diff(array_keys($input), $allowed);
        if ($unknown !== []) throw new \DomainException('不支持的字段：' . implode('、', $unknown));
    }

    protected function permit(AgentContext $context, string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            if (!$context->auth->check($permission, $context->adminId)) throw new \DomainException('当前账号没有权限：' . $permission);
        }
    }

    /** MyISAM 和建表操作不能只依赖事务；串行处理 Agent 写入，编号与重复检查在锁内完成。 */
    protected function write(AgentContext $context, callable $action): array
    {
        $context->control?->check(true);
        $connection = config('database.connections.' . config('database.default'));
        $key = 'cms_agent_' . substr(hash('sha256', ($connection['database'] ?? '') . ':' . ($connection['prefix'] ?? '') . ':' . $context->tenantId), 0, 48);
        $lock = Db::query('SELECT GET_LOCK(:lock_key, 3) AS acquired', ['lock_key' => $key], true);
        if ((int)($lock[0]['acquired'] ?? 0) !== 1) throw new \DomainException('CMS 正在执行其他写入，请稍后重试');
        try {
            $context->control?->check(true);
            return $action();
        } finally {
            Db::query('SELECT RELEASE_LOCK(:lock_key)', ['lock_key' => $key], true);
            Cache::tag('cms_cache')->clear();
        }
    }
}
