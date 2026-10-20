<?php

// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006-2016 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------
// [ 安装文件 ]
// 建议安装完成后移除此文件
// 定义应用目录

// 加载框架引导文件

namespace think;

use RuntimeException;
use Throwable;

error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
ini_set('display_errors', '0');

try {
    // 在加载 Composer 前检查版本，避免平台检查直接终止，无法显示安装提示。
    if (PHP_VERSION_ID < 80100) {
        throw new RuntimeException('安装需要 PHP 8.1 或更高版本，当前版本为 ' . PHP_VERSION . '。请切换网站所用的 PHP 版本并重启 PHP 服务。');
    }
    if (PHP_INT_SIZE !== 8) {
        throw new RuntimeException('安装需要 64 位 PHP，请切换网站所用的 PHP 环境。');
    }
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('缺少依赖文件 vendor/autoload.php。请重新下载完整程序包；源码部署时可在项目根目录执行 composer install 安装依赖。');
    }
    require $autoload;
    // 执行HTTP应用并响应
    $app = new App();
    $http = $app->http;
    $route = $app->route;
    $route->rule('/', '\badou\install\Install::index');
    $response = $http->run();
    $response->send();

    $http->end($response);
} catch (Throwable $e) {
    // 框架可能尚未启动，使用 PHP 错误日志保留原始异常。
    error_log('[BadouCMS Install] ' . $e);
    http_response_code(500);
    header('Content-Type:text/html;charset=utf-8');
    $message = htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = <<<EOF
安装启动失败：{$message}<br>查看文档：<a href="https://www.badoucms.com/install.html" target="_blank" rel="noopener noreferrer">安装说明</a>
EOF;
    die($html);
}
