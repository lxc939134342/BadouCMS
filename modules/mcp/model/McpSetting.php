<?php

namespace modules\mcp\model;

use think\Model;

/**
 * 运行时安全设置。
 * 放在数据库里，用户调整允许访问的域名、是否仅本机时不必修改服务器文件。
 */
class McpSetting extends Model
{
    protected $name = 'mcp_setting';

    protected $autoWriteTimestamp = false;

    protected $pk = 'name';

    protected $type = [
        'update_time' => 'integer',
    ];
}
