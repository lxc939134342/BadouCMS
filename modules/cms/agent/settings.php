<?php

use app\common\agent\AgentContext;
use modules\cms\agent\service\SettingsAgentService;

// 两类配置沿用相同的读取、添加和修改流程，字段定义与 Service 的校验共用。
$tools = [];
foreach (['site' => '站点信息', 'company' => '公司信息'] as $type => $label) {
    $properties = [['name' => 'language', 'type' => 'string', 'description' => '读取配置结果的 language', 'required' => true]];
    foreach (SettingsAgentService::FIELDS[$type] as $name => [$description, $length]) {
        $properties[] = ['name' => $name, 'type' => 'string', 'description' => $description . '，最多 ' . $length . ' 字；仅传需要保存的字段'];
    }
    $tools[] = [
        'name' => 'cms_' . $type . '_read', 'label' => '读取' . $label,
        'description' => '读取当前后台语言的' . $label . '及可编辑字段。exists=false 时使用添加工具，否则使用修改工具。',
        'permission' => 'cms.' . $type . '/index', 'properties' => [],
        'handler' => static fn (AgentContext $context, array $input): array => (new SettingsAgentService())->read($type),
    ];
    foreach (['create' => '添加', 'update' => '修改'] as $action => $verb) {
        $tools[] = [
            'name' => 'cms_' . $type . '_' . $action, 'label' => $verb . $label,
            'description' => $verb . '当前后台语言的' . $label . '。先读取配置确认语言和是否存在；仅保存明确提供的字段，不清空未提供的字段。',
            'permission' => 'cms.' . $type . '/' . ($action === 'create' ? 'add' : 'edit'),
            'approval' => true, 'properties' => $properties,
            'handler' => static fn (AgentContext $context, array $input): array =>
                (new SettingsAgentService())->save($context, $type, $input, $action === 'create'),
        ];
    }
}
return ['guidelines' => '修改或添加站点、公司信息前先读取，language 使用读取结果。只提交用户明确要求修改的字段；手机号、邮箱、备案号等不得编造。添加和修改均须审批。', 'tools' => $tools];
