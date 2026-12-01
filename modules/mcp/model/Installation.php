<?php

namespace modules\mcp\model;

use app\admin\model\AdminRule;
use app\common\library\Menu;
use badou\Server;
use think\facade\Cache;

/**
 * 插件安装、菜单与密钥维护。
 * 所有步骤都是幂等的：重复执行不会重建已有配置，也不会覆盖已签发的令牌。
 */
class Installation
{
    // 菜单与权限节点，与后台控制器动作一一对应
    public const ACTIONS = [
        'index'      => ['查看令牌', 1],
        'add'        => ['新增令牌', 2],
        'edit'       => ['编辑令牌', 2],
        'del'        => ['删除令牌', 2],
        'multi'      => ['批量更新', 2],
        'rotate'     => ['重置令牌', 2],
        'log'        => ['查看调用日志', 1],
        'tools'      => ['查看工具目录', 1],
        'tooltoggle' => ['启停工具', 2],
        'guide'      => ['查看连接指引', 1],
        'setting'    => ['保存安全设置', 2],
        'health'     => ['运行自检', 2],
        'helper'     => ['生成助手配置', 2],
        'helpersync' => ['下载助手同步脚本', 2],
    ];

    // 需要在左侧菜单显示的子页面；其余动作只作为权限节点
    public const MENUS = [
        'index' => ['令牌管理', 'fa fa-key'],
        'tools' => ['工具目录', 'fa fa-cubes'],
        'log'   => ['调用日志', 'fa fa-list-alt'],
        'guide' => ['连接指引', 'fa fa-plug'],
    ];

    public static function install(): void
    {
        Server::importsql('mcp', null, true);
        self::installConfig();
        self::installSecret();
        self::ensureMenu();
    }

    public static function installConfig(): void
    {
        $source = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'mcp.php';
        $target = root_path() . 'config' . DIRECTORY_SEPARATOR . 'mcp.php';
        if (!is_file($source)) {
            throw new \RuntimeException('MCP 插件安装包缺少 config/mcp.php');
        }
        if (is_file($target)) {
            // 站点已调整过配置时保留原文件，避免升级覆盖用户策略。
            return;
        }
        if (!self::ensureDir(dirname($target)) || !copy($source, $target)) {
            throw new \RuntimeException('无法写入 config/mcp.php，请检查目录权限');
        }
    }

    /**
     * 生成令牌摘要使用的 pepper。
     * 单独存放在一个文件中，不随 config/mcp.php 一起提交或复制。
     */
    public static function installSecret(): void
    {
        $target = root_path() . 'config' . DIRECTORY_SEPARATOR . 'mcp-secret.php';
        if (is_file($target)) {
            return;
        }
        if (!self::ensureDir(dirname($target))) {
            throw new \RuntimeException('无法创建 config 目录');
        }

        $content = "<?php\n\n// 由 MCP 插件安装时生成，请勿修改；删除后所有令牌立即失效。\nreturn [\n    'pepper' => '"
            . bin2hex(random_bytes(32)) . "',\n];\n";
        if (file_put_contents($target, $content) === false) {
            throw new \RuntimeException('无法写入 config/mcp-secret.php，请检查目录权限');
        }
        @chmod($target, 0600);
    }

    public static function ensureMenu(): void
    {
        if (!AdminRule::getByName('mcp')) {
            Menu::create([[
                'name'   => 'mcp',
                'title'  => 'MCP 接入',
                'icon'   => 'fa fa-plug',
                'url'    => 'mcp/index',
                'type'   => 1,
                'ismenu' => 1,
                'weigh'  => 95,
            ]]);
        }

        $parent = AdminRule::getByName('mcp');
        $parentId = $parent ? (int)$parent['id'] : 0;
        // 父级只作为分组，不挂 URL，避免和“令牌管理”打开两个标签页
        if ($parent && ((string)$parent['url'] !== '' || (string)$parent['type'] !== '0')) {
            AdminRule::update(['url' => '', 'type' => 0], ['id' => $parentId]);
        }

        foreach (self::ACTIONS as $action => [$title, $type]) {
            $name = 'mcp/' . $action;
            $menu = self::MENUS[$action] ?? null;
            $data = [
                'name'   => $name,
                'title'  => $menu ? $menu[0] : $title,
                'icon'   => $menu ? $menu[1] : 'fa fa-circle-o',
                'url'    => $name,
                'type'   => $type,
                'ismenu' => $menu ? 1 : 0,
                'pid'    => $parentId,
            ];

            $rule = AdminRule::getByName($name);
            if (!$rule) {
                AdminRule::create($data);
                continue;
            }

            // 只在结构变化时更新，避免覆盖管理员手动停用的状态
            $changed = (int)$rule['ismenu'] !== $data['ismenu']
                || (string)$rule['title'] !== $data['title']
                || (string)$rule['url'] !== $data['url']
                || (int)$rule['pid'] !== $parentId
                || (int)$rule['type'] !== (int)$data['type']
                || (string)$rule['icon'] !== $data['icon'];
            if ($changed) {
                AdminRule::update($data, ['id' => (int)$rule['id']]);
            }
        }

        Cache::delete('__menu__');
    }

    public static function setMenuEnabled(bool $enabled): void
    {
        $enabled ? Menu::enable('mcp') : Menu::disable('mcp');
        Cache::delete('__menu__');
    }

    public static function removeMenu(): void
    {
        Menu::delete('mcp');
        Cache::delete('__menu__');
    }

    private static function ensureDir(string $dir): bool
    {
        return is_dir($dir) || @mkdir($dir, 0755, true) || is_dir($dir);
    }
}
