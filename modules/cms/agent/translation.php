<?php

use app\common\agent\AgentContext;
use modules\cms\agent\service\TranslationAgentService;
use NeuronAI\Tools\{ArrayProperty, ObjectProperty, PropertyType, ToolProperty};

// 嵌套参数类型来自 AI 助手插件附带的 NeuronAI，CMS 本身不依赖它：
// 未启用 AI 助手时只跳过本组工具，不能让整个 CMS 工具注册失败。
if (!class_exists(ArrayProperty::class)) {
    return ['guidelines' => '', 'tools' => []];
}

$properties = [
    ['name' => 'source', 'type' => 'string', 'description' => '源语言编码，先查询站点语言', 'required' => true],
    ['name' => 'target', 'type' => 'string', 'description' => '目标语言编码，先查询站点语言', 'required' => true],
    ['name' => 'kind', 'type' => 'string', 'enum' => ['categories', 'contents'], 'description' => 'categories 翻译栏目；contents 翻译文章和单页；默认 categories'],
    ['name' => 'source_scode', 'type' => 'string', 'description' => '可选源栏目编号，仅处理此栏目和子栏目；留空处理全部栏目'],
    ['name' => 'after_id', 'type' => 'integer', 'description' => '第一批填 0；下一批填上批返回的 next_after_id'],
    ['name' => 'limit', 'type' => 'integer', 'description' => '每批记录数，默认 10，最多 10；每批总计最多 24000 字'],
    ['name' => 'repair_mixed', 'type' => 'boolean', 'description' => '补译英文目标字段中仍含中文的文字，保留已有英文。用户要求补译时填 true；默认 false，保护已有不同内容；仅对 en / en-* 目标生效'],
];
return [
    'guidelines' => '批量翻译默认使用 cms_language_task_preview 和 cms_language_task_start 整项后台任务，不使用逐批审批。以下流程仅在用户明确要求逐条审核译文时使用。只要求栏目时 kind=categories，不翻译正文或配置。先读取 cms_language_translation_preview，将 items.fields 翻译为目标语言，然后以相同 source、target、kind、source_scode、after_id、limit、repair_mixed、snapshot 和完整 items（仅 id、fields）调用 cms_language_translate，等待界面批准。纯字母不等于英文，按实际文字判断；已有目标语言部分、品牌、数字、HTML 标签及属性、图片和链接保留，不编造无意义字符串的含义，无需改变的值原样返回。默认保护已有不同内容，不能称为已识别英文；用户要求补译英文中残留的中文时，读取和保存均设置 repair_mixed=true，翻译目标当前文字并保留已有英文。已发布内容不修改。skipped_items 有具体 ID、标题和中文原因，按实际返回解释，不猜测未返回记录。保存原样内容只记为已检查及跳过，saved=0 不能声称保存了新译文。复制后翻译须等复制成功再读取，不能用复制前快照。has_more=true 时用 next_after_id 读下一批，每批重新生成快照及审批；尚有批次或保存失败不得声称全部完成。成功写入已保存为草稿，不存在另一次后台审批。超长正文停止，不截断。配置、扩展字段、图片说明和文件内文翻译尚未接入。',
    'tools' => [
        [
            'name' => 'cms_language_translation_preview', 'label' => '读取待翻译内容',
            'description' => '读取跨语言关联的栏目或草稿文章/单页，返回待处理字段、目标记录 id、snapshot 及跳过明细。不修改 CMS 业务记录。默认保护已有不同内容；repair_mixed=true 可补译英文目标中的中文。纯字母不直接当作英文，由模型判断 items.fields。',
            'permission' => 'cms.content_sort/index', 'properties' => $properties,
            'handler' => static fn (AgentContext $context, array $input): array => (new TranslationAgentService())->preview($context, $input),
        ],
        [
            'name' => 'cms_language_translate', 'label' => '保存翻译',
            'description' => '审批后将模型生成的译文保存到目标语言栏目或草稿内容。需先读取翻译预览，以同一批参数、snapshot 和 items 提交；只改允许的文字，保持层级、编号、图片、链接及发布状态。',
            'permission' => 'cms.content_sort/edit', 'approval' => true,
            'approval_validate' => static function (AgentContext $context, array $input): void {
                // 参数或快照失效属于模型需要纠正的问题，不能先进入无法批准的审批。
                (new TranslationAgentService())->approvalDisplay($context, $input);
            },
            'properties' => array_merge($properties, [
                ['name' => 'snapshot', 'type' => 'string', 'description' => '本批翻译预览返回的 snapshot', 'required' => true],
                new ArrayProperty('items', '完整译文数组，例如 [{"id":12,"fields":{"name":"News","title":"Latest News"}}]；id 和字段名必须与预览相同，fields 的值填目标语言译文', true,
                    new ObjectProperty('translation', properties: [
                        new ToolProperty('id', PropertyType::INTEGER, '翻译预览返回的目标记录 id', true),
                        new ObjectProperty('fields', '只提交本条预览中出现的字段，每个值填目标语言译文', true, properties: array_map(
                            static fn ($field) => new ToolProperty($field, PropertyType::STRING, '字段的目标语言译文'),
                            ['name', 'title', 'subtitle', 'keywords', 'description', 'content'])),
                    ]), minItems: 1, maxItems: 10),
            ]),
            'approval_display' => static fn (AgentContext $context, array $input): array => (new TranslationAgentService())->approvalDisplay($context, $input),
            'handler' => static fn (AgentContext $context, array $input): array => (new TranslationAgentService())->translate($context, $input),
        ],
    ],
];
