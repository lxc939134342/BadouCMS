<?php

namespace modules\mcp;

use app\admin\model\AdminRule;
use app\admin\model\Config as ConfigModel;
use app\common\library\Menu;
use badou\Server;
use think\facade\Cache;
use think\facade\Db;

/**
 * MCP 接入插件入口。
 * 端点由 app/mcp 应用提供，本类只负责安装、启停、菜单与运行期设置的初始化。
 */
class Mcp
{
    // 协议参数默认值：安装时写进框架的 config/mcp.php，之后以文件为准
    private const DEFAULTS = [
        'enabled'           => true,
        'protocol_versions' => ['2025-06-18', '2025-03-26', '2024-11-05'],
        'server_name'       => 'badoucms-mcp',
        'server_title'      => 'BadouCMS MCP',
        'expose'            => [
            'allow' => ['cms_', 'attachment_', 'system_', 'dashboard_', 'module_capabilities'],
            'deny'  => [
                'source_', 'module_install', 'module_uninstall', 'module_upgrade', 'module_config',
                'module_toggle', 'module_import', 'module_store', 'module_list', 'module_info',
                'module_tables', 'admin_', 'user_', 'menu_rule_', 'crud_', 'log_tail',
                'admin_log_search', 'attachment_delete', 'tabledesign_',
            ],
        ],
        'write_verbs' => [
            'create', 'update', 'delete', 'publish', 'copy', 'translate', 'save', 'start',
            'generate', 'install', 'uninstall', 'upgrade', 'toggle', 'rollback', 'move',
            'import', 'upload', 'edit',
        ],
        'limits' => [
            'body'        => 262144,
            'result'      => 262144,
            'page'        => 200,
            'tools'       => 300,
            'batch'       => 10,
            'seconds'     => 30,
            'rate'        => 120,
            'audit_input' => 2048,
            'text'        => 100000,
        ],
        'confirm_ttl'       => 600,
        'audit_days'        => 90,
        'allow_query_token' => false,
        'trust_proxy'       => false,
    ];

    // 权限节点，与后台控制器动作一一对应：[标题, 类型]
    private const ACTIONS = [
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

    // 左侧菜单里的子页面；其余动作只作为权限节点
    private const MENUS = [
        'index' => ['令牌管理', 'fa fa-key'],
        'tools' => ['工具目录', 'fa fa-cubes'],
        'log'   => ['调用日志', 'fa fa-list-alt'],
        'guide' => ['连接指引', 'fa fa-plug'],
    ];

    public function AppInit(): bool
    {
        // 端点不依赖全局钩子；这里保持空实现，避免影响其它插件启动顺序。
        return true;
    }

    public function install(): bool
    {
        Server::importsql('mcp', null, true);
        $this->importLegacySettings();
        $this->installSettings();
        $this->installConfigFile();
        $this->ensureMenu();

        return true;
    }

    public function upgrade(): bool
    {
        return $this->install();
    }

    /** 框架启用插件时会传 ['force' => bool]，这里不需要，保持签名兼容。 */
    public function enable(array $options = []): bool
    {
        $this->installSettings();
        $this->setMenuEnabled(true);

        return true;
    }

    public function disable(): bool
    {
        $this->setMenuEnabled(false);

        return true;
    }

    public function uninstall(): bool
    {
        // 只移除菜单与配置项，保留令牌与审计记录：卸载插件不应让历史操作无从追溯。
        Menu::delete('mcp');
        Cache::delete('__menu__');
        (new ConfigModel())->delGroup('mcp');
        Db::name('config')->where('group', 'mcp')->delete();
        ConfigModel::clearCache();

        return true;
    }

    /**
     * 运行期设置写进框架配置表（配置组 mcp）：缺的键补默认值，已有的不覆盖。
     */
    private function installSettings(): void
    {
        $model = new ConfigModel();
        $model->setGroup('mcp', 'MCP 接入');
        $model->setSysConfig(include __DIR__ . '/config.php', false);
        ConfigModel::clearCache();

        if (strlen((string)get_sys_config('mcp_pepper', 'mcp')) >= 32) {
            return;
        }

        // 只写 pepper 这一行，不能把整份默认值覆盖回去
        (new ConfigModel())->setSysConfig([[
            'name' => 'mcp_pepper', 'title' => '令牌密钥', 'type' => 'string', 'group' => 'mcp',
            'content' => [], 'value' => bin2hex(random_bytes(32)), 'rule' => '', 'tip' => '', 'extend' => '',
        ]], true);
        ConfigModel::clearCache();
    }

    /**
     * 旧版本把设置存在 mcp_setting 表，迁移到框架配置组后把旧表删掉。
     */
    private function importLegacySettings(): void
    {
        try {
            $rows = Db::name('mcp_setting')->select()->toArray();
        } catch (\Throwable $e) {
            return; // 新站点没有这张表
        }

        $map = [
            'enabled' => 'mcp_enabled', 'site_host' => 'mcp_site_host', 'allowed_hosts' => 'mcp_allowed_hosts',
            'loopback_only' => 'mcp_loopback_only', 'allow_insecure_localhost' => 'mcp_allow_insecure_localhost',
            'audit_days' => 'mcp_audit_days', 'pepper' => 'mcp_pepper',
        ];
        $existing = (array)get_sys_config('', 'mcp');
        $insert = [];
        foreach ($rows as $row) {
            $target = $map[(string)$row['name']] ?? '';
            $value = (string)$row['value'];
            if ($target === '' || $value === '' || (string)($existing[$target] ?? '') !== '') {
                continue;
            }
            $insert[] = [
                'name' => $target, 'title' => '', 'type' => 'string', 'group' => 'mcp',
                'content' => [], 'value' => $value, 'rule' => '', 'tip' => '', 'extend' => '',
            ];
        }
        if ($insert !== []) {
            (new ConfigModel())->setSysConfig($insert, true);
            ConfigModel::clearCache();
        }

        try {
            Db::execute('DROP TABLE IF EXISTS `' . config('database.connections.mysql.prefix') . 'mcp_setting`');
        } catch (\Throwable $e) {
            // 删除失败不影响运行，后续也不再读这张表
        }
    }

    /**
     * 协议参数配置文件写在框架的 config/mcp.php：只在缺失时生成，站点改过就不再动。
     */
    private function installConfigFile(): void
    {
        $target = root_path() . 'config' . DIRECTORY_SEPARATOR . 'mcp.php';
        if (is_file($target)) {
            return;
        }
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建 config 目录');
        }

        $comment = "<?php\n\n// MCP 接入协议参数，安装时生成；站点可修改，重新启用插件不会覆盖。\n"
            . "// 运行期开关（启用端点、域名、仅本机、审计天数）在后台“连接指引”里改，存在配置组 mcp。\n"
            . "return ";
        if (file_put_contents($target, $comment . var_export(self::DEFAULTS, true) . ";\n") === false) {
            throw new \RuntimeException('无法写入 config/mcp.php，请检查目录权限');
        }
        @chmod($target, 0644);
    }

    private function ensureMenu(): void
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

    private function setMenuEnabled(bool $enabled): void
    {
        $enabled ? Menu::enable('mcp') : Menu::disable('mcp');
        Cache::delete('__menu__');
    }
}
