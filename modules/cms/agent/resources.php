<?php

use app\common\agent\AgentContext;
use modules\cms\agent\service\ResourceAgentService;

$tools = [];
foreach (ResourceAgentService::RESOURCES as $resource => [$class, $label, $node, $localized, $fields]) {
    $actions = ['search', 'read', 'create', 'update', 'delete'];
    if ($resource === 'article') $actions = ['update', 'delete', 'read_detail', 'list'];
    if ($resource === 'single') $actions = ['search', 'read', 'update'];
    if ($resource === 'category') $actions = ['delete'];
    if ($resource === 'comment') $actions = ['search', 'read', 'update', 'delete'];
    foreach ($actions as $action) {
        $toolAction = $action;
        if ($action === 'read_detail') $action = 'read';
        if ($action === 'list') $action = 'search';
        $permission = ['search' => 'index', 'read' => 'index', 'create' => 'add', 'update' => 'edit', 'delete' => 'del'][$action];
        if ($resource === 'comment' && $action === 'update') $permission = 'review';
        $properties = [];
        if ($action === 'search') $properties = [
            ['name' => 'keyword', 'type' => 'string', 'description' => '名称或标题关键词，默认空字符串'],
            ['name' => 'page', 'type' => 'integer', 'description' => '页码，默认 1'],
            ['name' => 'limit', 'type' => 'integer', 'description' => '每页条数，最多 50'],
        ];
        if (!in_array($action, ['search', 'create'], true)) $properties[] = ['name' => 'id', 'type' => 'integer', 'description' => '查询返回的数据库 id，栏目删除也使用 id 而非 scode', 'required' => true];
        if (in_array($action, ['update', 'delete'], true)) $properties[] = ['name' => 'snapshot', 'type' => 'string', 'description' => '必须先读取详情，原样传入返回的 snapshot', 'required' => true];
        if ($localized && !in_array($action, ['search', 'read'], true)) $properties[] = ['name' => 'language', 'type' => 'string', 'description' => '当前后台语言编码，来自查询结果', 'required' => true];
        if (in_array($action, ['create', 'update'], true)) $properties[] = ['name' => 'fields', 'type' => 'object', 'description' => '仅填写要新增或修改的字段。允许字段及文字最大长度（0 表示非负整数）：' . json_encode($fields, JSON_UNESCAPED_UNICODE) . '。省略字段保留原值。', 'required' => true];
        $tools[] = [
            'name' => 'cms_' . $resource . '_' . $toolAction,
            'label' => ['search' => '查询', 'read' => '读取', 'create' => '添加', 'update' => '修改', 'delete' => '删除'][$action] . $label,
            'description' => $label . '后台' . $action . '操作。查询返回字段白名单；更新或删除必须先读取详情获取 snapshot。' . ($resource === 'category' ? '单页栏目删除会同时删除单页正文；非空列表栏目须先删除内容与子栏目。' : '') . ($resource === 'comment' ? '修改只支持 status=1 通过或 0 禁用。' : ''),
            'permission' => $node . '/' . $permission,
            'approval' => !in_array($action, ['search', 'read'], true),
            'properties' => $properties,
            'handler' => static fn (AgentContext $context, array $input): array => (new ResourceAgentService())->run($context, $resource, $action, $input),
        ];
    }
}
return ['guidelines' => 'CMS 资源管理先查询唯一目标再读取；新增、修改和删除使用专用工具，fields 只包含用户明确要求的白名单字段。修改和删除必须携带读取结果的 snapshot。栏目删除使用数据库 id，并先 cms_category_read 获取 snapshot。单页随栏目创建，单页正文使用 cms_single_read/update。评论仅支持查询、审核和删除，不代替会员伪造评论。扩展字段类型编号先读取模型定义，不猜测。所有写操作待批准并成功后才能报告完成。', 'tools' => $tools];
