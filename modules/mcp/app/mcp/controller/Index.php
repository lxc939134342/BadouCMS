<?php

namespace app\mcp\controller;

use app\BaseController;
use app\mcp\library\Protocol;
use think\Response;

/**
 * MCP 端点入口。
 * 地址：https://站点域名/mcp（app_express 已开启，无需额外路由）。
 * 所有安全校验、鉴权和协议处理都在 library/Protocol 内完成，控制器保持最薄。
 */
class Index extends BaseController
{
    public function index(): Response
    {
        return (new Protocol())->handle($this->request);
    }
}
