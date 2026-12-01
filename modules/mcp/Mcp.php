<?php

namespace modules\mcp;

use modules\mcp\model\Installation;

/**
 * MCP 接入插件入口。
 * 端点由 app/mcp 应用提供，本类只负责安装、启停和菜单。
 */
class Mcp
{
    public function AppInit(): bool
    {
        // 端点不依赖全局钩子；这里保持空实现，避免影响其它插件启动顺序。
        return true;
    }

    public function install(): bool
    {
        Installation::install();
        return true;
    }

    public function upgrade(): bool
    {
        Installation::install();
        return true;
    }

    public function enable(): bool
    {
        Installation::installSecret();
        Installation::setMenuEnabled(true);
        return true;
    }

    public function disable(): bool
    {
        Installation::setMenuEnabled(false);
        return true;
    }

    public function uninstall(): bool
    {
        // 只移除菜单，保留令牌与审计记录：卸载插件不应让历史操作无从追溯。
        Installation::removeMenu();
        return true;
    }
}
