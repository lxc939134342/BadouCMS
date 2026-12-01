<?php

use think\facade\Event;
use think\facade\Route;

// 按需取消下方注释，可为 CMS 首页添加 custom-home 路由。
// 通过已有事件扩展路由，无须修改插件原有的路由文件。
/*
Event::listen('cms_route_before', function () {
    Route::get('custom-home', 'cms.index/index');
});
*/
