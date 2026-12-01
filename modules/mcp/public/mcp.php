<?php

/**
 * MCP 独立入口（可选）。
 * 仅当站点伪静态无法把 /mcp 交给 index.php 时使用，地址为 https://站点域名/mcp.php。
 * 这里直接调用协议实现，不经过多应用路由，避免入口文件名被当成控制器。
 */

use app\mcp\library\Protocol;
use think\App;

require __DIR__ . '/../vendor/autoload.php';

if (!is_file(dirname(__DIR__) . '/public/install.lock')) {
    header('HTTP/1.1 503 Service Unavailable');
    exit('站点尚未完成安装');
}

$app = new App();
$app->initialize();

$response = (new Protocol())->handle($app->request);
$response->send();
