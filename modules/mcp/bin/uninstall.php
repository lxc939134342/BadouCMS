#!/usr/bin/env php
<?php

/**
 * 本地卸载脚本：移除安装时复制到项目根目录的文件并注销菜单。
 *
 * 安全约定：
 * 1. 只删除 .modulerc 中记录、且位于 app/ 前缀下的文件；
 * 2. 保留 config/mcp.php 与 config/mcp-secret.php，避免误删用户策略和令牌密钥；
 * 3. 数据库表与令牌、审计记录一律保留，需要清理请手动执行。
 *
 * 用法：php modules/mcp/bin/uninstall.php
 */

$root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
$moduleDir = $root . 'modules' . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR;
$manifestFile = $moduleDir . '.modulerc';

if (!is_file($root . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php')) {
    fwrite(STDERR, "未找到 vendor/autoload.php\n");
    exit(1);
}

require $root . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

if (!defined('MODULE_PATH')) {
    define('MODULE_PATH', $root . 'modules' . DIRECTORY_SEPARATOR);
}

$manifest = is_file($manifestFile) ? json_decode((string)file_get_contents($manifestFile), true) : [];
$files = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];
$keep = ['config/mcp.php', 'config/mcp-secret.php'];

$removed = 0;
$dirs = [];
foreach ($files as $file) {
    $file = str_replace('\\', '/', (string)$file);
    if (!str_starts_with($file, 'app/') && $file !== 'public/mcp.php') {
        continue;
    }
    if (str_contains($file, '..')) {
        continue;
    }
    $path = $root . str_replace('/', DIRECTORY_SEPARATOR, $file);
    if (is_file($path)) {
        @unlink($path);
        $removed++;
    }
    $dirs[] = dirname($path);
}

foreach (array_unique($dirs) as $dir) {
    @rmdir($dir);
}

$app = new think\App($root);
$app->initialize();

try {
    (new modules\mcp\Mcp())->uninstall();
} catch (Throwable $e) {
    fwrite(STDERR, "移除菜单失败：" . $e->getMessage() . "\n");
}

$infoFile = $moduleDir . 'info.ini';
$info = @parse_ini_file($infoFile);
if (is_array($info)) {
    $info['state'] = 0;
    $lines = [];
    foreach ($info as $key => $value) {
        $lines[] = $key . ' = ' . $value;
    }
    file_put_contents($infoFile, implode("\n", $lines) . "\n");
}

echo "已移除 {$removed} 个文件，保留配置文件与数据表\n";
echo "保留项：" . implode('、', $keep) . " 以及 mcp_token / mcp_log / mcp_tool / mcp_setting 表\n";
