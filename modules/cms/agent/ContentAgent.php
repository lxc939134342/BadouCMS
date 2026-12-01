<?php

namespace modules\cms\agent;

use app\common\agent\BaseAgent;

/** CMS 专属助手不接触会员、插件管理或代码工具。 */
class ContentAgent extends BaseAgent
{
    protected function scene(): string { return 'cms.content'; }
    protected function toolModules(): array { return ['core', 'cms']; }

    protected function coreTools(): array
    {
        return ['attachment_search', 'attachment_read_text', 'cms_article_search', 'cms_article_read', 'cms_site_read', 'cms_company_read', 'cms_form_search'];
    }

    protected function instructions(): string
    {
        return parent::instructions() . '你是 CMS 助手，协助管理文章、栏目、站点与公司信息、自定义表单，以及跨语言复制。'
            . '写操作先查询确定目标和当前语言，再申请审批；工具成功返回后才能报告已完成。';
    }
}
