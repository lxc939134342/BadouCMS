#!/usr/bin/env php
<?php

/**
 * 本地安装脚本（不经过插件市场时使用）。
 *
 * 作用：把插件包里的 app/、config/ 复制到项目根目录，写入 .modulerc，
 * 然后建表并注册后台菜单。重复执行是幂等的，不会覆盖已有 config/mcp.php 和密钥。
 *
 * 用法：php modules/mcp/bin/install.php
 */

$root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
$moduleDir = $root . 'modules' . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR;

if (!is_file($root . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php')) {
    fwrite(STDERR, "未找到 vendor/autoload.php，请在项目根目录执行\n");
    exit(1);
}
if (!is_dir($moduleDir)) {
    fwrite(STDERR, "未找到插件目录：{$moduleDir}\n");
    exit(1);
}

require $root . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

if (!defined('MODULE_PATH')) {
    define('MODULE_PATH', $root . 'modules' . DIRECTORY_SEPARATOR);
}

$copied = [];
foreach (['app', 'config', 'public'] as $dir) {
    $source = $moduleDir . $dir;
    if (!is_dir($source)) {
        continue;
    }
    copyTree($source, $root . $dir, $root, $copied);
}

file_put_contents($moduleDir . '.modulerc', json_encode(['files' => $copied], JSON_UNESCAPED_SLASHES));
echo "已复制 " . count($copied) . " 个文件到项目根目录\n";

// 标记插件为已启用，后台插件列表据此显示状态
$infoFile = $moduleDir . 'info.ini';
$info = @parse_ini_file($infoFile);
if (is_array($info)) {
    $info['state'] = 1;
    $lines = [];
    foreach ($info as $key => $value) {
        $lines[] = $key . ' = ' . $value;
    }
    file_put_contents($infoFile, implode("\n", $lines) . "\n");
}

$app = new think\App($root);
$app->initialize();

// Server::importsql() 直接使用已建立的 PDO；CLI 下先查询一次让连接就绪。
try {
    think\facade\Db::query('select 1');
} catch (Throwable $e) {
    fwrite(STDERR, "数据库连接失败：" . $e->getMessage() . "\n");
    exit(1);
}

try {
    (new modules\mcp\Mcp())->install();
} catch (Throwable $e) {
    fwrite(STDERR, "安装失败：" . $e->getMessage() . "\n");
    exit(1);
}

echo "安装完成：\n";
echo "  端点      " . (getenv('BADOU_MCP_ENDPOINT') ?: 'https://你的域名/mcp') . "\n";
echo "  后台入口  系统 → MCP 接入\n";
echo "  密钥文件  config/mcp-secret.php（请勿提交到代码仓库）\n";

/**
 * 递归复制并记录相对路径，供 .modulerc 回收使用。
 */
function copyTree(string $source, string $target, string $root, array &$copied): void
{
    if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
        throw new RuntimeException("无法创建目录：{$target}");
    }

    foreach (scandir($source) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $from = $source . DIRECTORY_SEPARATOR . $item;
        $to = $target . DIRECTORY_SEPARATOR . $item;

        if (is_dir($from)) {
            copyTree($from, $to, $root, $copied);
            continue;
        }

        if (!copy($from, $to)) {
            throw new RuntimeException("复制失败：{$from}");
        }
        $copied[] = str_replace('\\', '/', substr($to, strlen($root)));
    }
}
