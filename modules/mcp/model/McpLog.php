<?php

namespace modules\mcp\model;

use think\Model;

/**
 * MCP 调用审计。
 * 只增不改，写入失败不影响业务响应。
 */
class McpLog extends Model
{
    protected $name = 'mcp_log';

    protected $autoWriteTimestamp = 'int';

    protected $createTime = 'create_time';

    protected $updateTime = false;

    protected $type = [
        'token_id'    => 'integer',
        'admin_id'    => 'integer',
        'duration_ms' => 'integer',
        'create_time' => 'integer',
    ];
}
