<?php

use app\common\agent\AgentContext;
use modules\cms\agent\service\LanguageAgentService;

$properties = [
    ['name' => 'source', 'type' => 'string', 'description' => '已启用的源语言编码，中文通常为 cn', 'required' => true],
    ['name' => 'target', 'type' => 'string', 'description' => '已启用的目标语言编码，英文通常为 en', 'required' => true],
    ['name' => 'include_settings', 'type' => 'boolean', 'description' => '是否同时复制缺失的站点和公司信息，默认 true；已有配置不覆盖'],
    ['name' => 'include_content', 'type' => 'boolean', 'description' => '是否同时复制文章和单页正文，默认 true；用户只要栏目时必须填 false，并将 include_settings 填 false'],
    ['name' => 'source_scode', 'type' => 'string', 'description' => '可选：源语言的栏目编号 scode，只复制此栏目、子栏目及必要父栏目；范围外的副栏目须已有目标语言对应栏目，否则停止。留空复制全部，每次最多 2000 条内容'],
];
return [
    'guidelines' => '语言复制先查语言，再调用预览。用户只要求复制栏目时，include_content=false 且 include_settings=false；不要擅自复制文章或配置。说明新增数量、跳过数量、源编码补齐情况以及 warnings。acode 是语言编码；scode 是全表唯一的栏目编号，新增目标栏目生成新的 scode，已有对应栏目则使用其 scode；aucode 才是源和目标共享的语言统一编码。不得声称中英文栏目共用相同 scode。父栏目 pcode、文章 scode 和副栏目 subscode 都映射到目标栏目。预览发现栏目层级、内容归属、历史副本或副栏目关联冲突时，说明具体问题并停止，不猜测关联、不删除副栏目、不绕过预览。只有相同 aucode 且栏目关联正确的内容才会跳过，不能保证识别未建立统一编码的所有历史副本。使用预览的 snapshot 和完全相同的源、目标、范围、include_content、include_settings 申请复制审批。复制原文不会自动翻译，新增内容是草稿；绝不覆盖目标已有内容或配置。此工具只支持栏目、文章、单页及可选的缺失站点/公司配置，不包含轮播图、友情链接和自定义标签。表单定义共用，无需复制。用户要求复制后翻译时优先使用 cms_language_task_preview 和 cms_language_task_start，copy_first=true，只要求栏目时 kind=categories；一次确认整项后台任务，不再逐批确认。文件导入尚未接入 Agent。',
    'tools' => [
        [
            'name' => 'cms_language_list', 'label' => '查询站点语言', 'description' => '列出 CMS 语言编码、名称和启用状态；复制前据此确定 cn、en 等实际编码。',
            'permission' => 'cms.area/index', 'properties' => [],
            'handler' => static fn (AgentContext $context, array $input): array => (new LanguageAgentService())->languages(),
        ],
        [
            'name' => 'cms_language_copy_preview', 'label' => '预览语言复制', 'description' => '预览跨语言栏目、文章、单页及可选的缺失站点/公司配置复制，校验栏目层级、内容归属和副栏目映射；返回数量、编号规则、警告和 snapshot，不写入数据。',
            'permission' => 'cms.content/index', 'properties' => $properties,
            'handler' => static fn (AgentContext $context, array $input): array => (new LanguageAgentService())->preview($context, $input['source'], $input['target'], $input['include_settings'] ?? true, $input['source_scode'] ?? '', $input['include_content'] ?? true),
        ],
        [
            'name' => 'cms_language_copy', 'label' => '复制语言内容', 'description' => '按预览快照复制原文，新增栏目生成新 scode，对应记录共享 aucode；重建父栏目、主副栏目和扩展数据关联，保留图片说明，跳过关联正确的已有内容。冲突停止；新增内容为草稿，不翻译、不覆盖配置；需审批。',
            'permission' => 'cms.content/copy', 'approval' => true,
            'properties' => array_merge($properties, [['name' => 'snapshot', 'type' => 'string', 'description' => '预览工具返回的 snapshot；数据发生变化时需重新预览', 'required' => true]]),
            'approval_display' => static fn (AgentContext $context, array $input): array => (new LanguageAgentService())->approvalDisplay($context, $input),
            'handler' => static fn (AgentContext $context, array $input): array => (new LanguageAgentService())->copy($context, $input['source'], $input['target'], $input['snapshot'], $input['include_settings'] ?? true, $input['source_scode'] ?? '', $input['include_content'] ?? true),
        ],
    ],
];
