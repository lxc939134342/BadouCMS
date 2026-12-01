<?php

namespace modules\aiagent;

use app\common\agent\command\TaskWorker;
use app\common\library\AdminAuth;
use modules\aiagent\library\Runtime;
use modules\aiagent\model\Installation;
use think\Console;
use think\facade\{Event, View};

class Aiagent
{
    public function AppInit(): bool
    {
        // 全站启动只登记入口；AI 依赖在使用时检查，避免影响安装和其他模块。
        $launcher = static function (array $params): string {
            if (!Runtime::enabled()) {
                return '';
            }
            $auth = $params['auth'] ?? null;
            if (!$auth) {
                // 部分后台模板调用头部钩子时不传 auth，回退到当前会话，入口不依赖模板改版。
                try {
                    $auth = AdminAuth::instance();
                } catch (\Throwable $e) {
                    return '';
                }
                if (!$auth->isLogin()) {
                    return '';
                }
            }
            if (!$auth->check('agent/index')) {
                return '';
            }
            return View::fetch(__DIR__ . '/view/launcher.html', ['auth' => $auth]);
        };
        // 入口跟随管理员昵称菜单显示，不进入左侧抽屉；缺少钩子的模板由 bootstrap 降级插入。
        Event::listen('admin_top_end', $launcher);
        if (!Runtime::hasHeaderHook()) {
            include_once __DIR__ . '/bootstrap.php';
        }
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            Console::starting(static function (Console $console): void {
                $console->addCommands([TaskWorker::class]);
            });
        }
        return true;
    }

    public function install(): bool
    {
        Installation::installSchema();
        Installation::ensureMenu();
        Installation::installConfig();
        return true;
    }

    public function enable(): bool
    {
        $this->install();
        // 旧框架不会登记 config，补上归属后禁用、打包时才能收回配置。
        $config = \badou\Server::config('aiagent');
        \badou\Server::config('aiagent', ['files' => array_values(array_unique(array_merge(
            (array)($config['files'] ?? []), ['config/agent.php']
        )))]);
        Installation::setMenuEnabled(true);
        return true;
    }

    public function disable(): bool
    {
        Installation::collectConfig();
        Installation::setMenuEnabled(false);
        return true;
    }

    public function uninstall(): bool
    {
        Installation::collectConfig();
        // 卸载只移除入口；会话、审批、任务与代码备份保留，重新安装可继续使用。
        Installation::removeMenu();
        return true;
    }

    public function upgrade(): bool
    {
        return $this->install();
    }
}
