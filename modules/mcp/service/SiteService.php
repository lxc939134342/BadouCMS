<?php

namespace modules\mcp\service;

use app\admin\model\cms\Area;
use app\common\agent\AgentContext;

/**
 * 站点只读上下文，供 MCP 资源使用。
 * 所有查询都做降级处理：CMS 未启用或表不存在时返回可用性说明，而不是让端点报错。
 */
class SiteService
{
    public function info(): array
    {
        $config = get_sys_config();
        $languages = [];

        try {
            foreach (Area::where('status', 1)->field('acode,name,is_default')->order('is_default desc,id asc')->select() as $row) {
                $languages[] = [
                    'acode'   => (string)$row->acode,
                    'name'    => (string)$row->name,
                    'default' => (int)$row->is_default === 1,
                ];
            }
        } catch (\Throwable $e) {
            // 语言表缺失时只返回站点基础信息
        }

        return [
            'site_name'        => (string)($config['site_name'] ?? ''),
            'version'          => (string)config('badouadmin.version'),
            'languages'        => $languages,
            'default_language' => $this->defaultLanguage($languages),
        ];
    }

    public function defaultLanguage(array $languages = []): string
    {
        if ($languages === []) {
            $languages = $this->info()['languages'];
        }
        foreach ($languages as $item) {
            if (!empty($item['default'])) {
                return (string)$item['acode'];
            }
        }
        if (isset($languages[0]['acode'])) {
            return (string)$languages[0]['acode'];
        }
        return (string)(config('lang.default_lang') ?? 'cn');
    }

    /** 栏目树摘要：写文章前必须知道 scode，这个资源能显著降低模型猜测参数的概率。 */
    public function categories(AgentContext $context): array
    {
        if (!class_exists(\modules\cms\agent\service\CategoryAgentService::class)) {
            return ['available' => false, 'message' => 'CMS 插件未启用，无法读取栏目'];
        }
        if (!$context->auth->check('cms.content_sort/index', $context->adminId)) {
            return ['available' => false, 'message' => '当前令牌绑定的账号没有栏目查看权限'];
        }

        try {
            $data = (new \modules\cms\agent\service\CategoryAgentService())->search('', 50);
        } catch (\Throwable $e) {
            return ['available' => false, 'message' => '读取栏目失败'];
        }

        return ['available' => true] + $data;
    }
}
