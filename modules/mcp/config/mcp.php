<?php

/**
 * MCP 接入默认配置。
 * 安装时复制到项目 config/mcp.php；站点可自行调整，插件升级不会覆盖。
 */
return [
    // 静态开关，数据库 mcp_setting.enabled 为第二道开关，任一关闭即停用端点。
    'enabled' => true,

    // 支持的协议版本，按优先级从新到旧；客户端请求更高版本时回落到列表首个。
    'protocol_versions' => ['2025-06-18', '2025-03-26', '2024-11-05'],

    // 服务端信息
    'server_name' => 'badoucms-mcp',
    'server_title' => 'BadouCMS MCP',

    'expose' => [
        // 只有命中这些前缀的工具才可能被 MCP 看到，默认拒绝其它全部工具。
        'allow' => ['cms_', 'attachment_', 'system_', 'dashboard_', 'module_capabilities'],
        // 精确名称或前缀，优先级高于 allow；源码、插件管理、账号与建表类能力不进 MCP。
        'deny' => [
            'source_', 'module_install', 'module_uninstall', 'module_upgrade', 'module_config',
            'module_toggle', 'module_import', 'module_store', 'module_list', 'module_info',
            'module_tables', 'admin_', 'user_', 'menu_rule_', 'crud_', 'log_tail',
            'admin_log_search', 'attachment_delete', 'tabledesign_',
        ],
    ],

    // 名称里出现这些动作词即视为写操作；工具自带 approval 时同样按写操作处理。
    'write_verbs' => [
        'create', 'update', 'delete', 'publish', 'copy', 'translate', 'save', 'start',
        'generate', 'install', 'uninstall', 'upgrade', 'toggle', 'rollback', 'move',
        'import', 'upload', 'edit',
    ],

    'limits' => [
        // 请求体上限（字节）
        'body' => 262144,
        // 单次返回给模型的内容上限（字节），超出后只返回摘要
        'result' => 262144,
        // tools/list 每页条数；默认一次返回全部工具，避免部分客户端不跟随游标
        'page' => 200,
        // 单次可注册的工具上限
        'tools' => 300,
        // 单次请求允许的 JSON-RPC 批量条数
        'batch' => 10,
        // 单次工具执行超时（秒），仅用于结果提示，不强制中断请求
        'seconds' => 30,
        // 令牌默认每分钟请求上限
        'rate' => 120,
        // 审计中保留的参数长度与单个字符串上限
        'audit_input' => 2048,
        'text' => 100000,
    ],

    // 两阶段确认令牌有效期（秒）
    'confirm_ttl' => 600,

    // 审计保留天数，0 表示不自动清理
    'audit_days' => 90,

    // 是否允许用 ?token= 传令牌，默认关闭：URL 更容易进入日志和浏览器历史。
    'allow_query_token' => false,

    // 反向代理场景由站点自行开启；开启后以 X-Forwarded-For 判断来源 IP。
    'trust_proxy' => false,

    // 未生成 config/mcp-secret.php 时的兜底 pepper，留空表示强制要求密钥文件。
    'pepper' => '',
];
