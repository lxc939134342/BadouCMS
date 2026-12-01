<?php

namespace app\mcp\library;

use app\admin\model\Admin;
use app\common\library\AdminAuth;

/**
 * MCP 请求的管理员身份。
 *
 * 只复用 RBAC 判定，不写 session、不产生后台登录态：
 * AdminAuth 的 check()/getRuleIds()/getGroups() 都只按 uid 查库，
 * 所以这里只要把 id、username、nickname 等字段从内存记录返回即可。
 */
class McpAuth extends AdminAuth
{
    private array $admin = [];

    private bool $authenticated = false;

    public static function fromAdmin(Admin $admin): self
    {
        $auth = new self();
        $auth->logined = true;
        $auth->authenticated = true;
        $auth->admin = $admin->toArray();
        return $auth;
    }

    /**
     * 工具与业务 Service 会读 id / username / nickname / status，
     * 父类实现读的是 session，这里统一改为读取令牌绑定的管理员记录。
     */
    public function __get($name)
    {
        return $this->admin[$name] ?? null;
    }

    public function isLogin()
    {
        return $this->authenticated;
    }
}
