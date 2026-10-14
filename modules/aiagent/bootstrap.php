<?php

use app\common\library\AdminAuth;
use modules\aiagent\library\Runtime;
use think\facade\{Log, View};

// 旧后台没有页面钩子，通过响应中间件插入入口，保留用户的后台模板。
app()->middleware->add(static function ($request, \Closure $next) {
    $response = $next($request);
    if (!Runtime::enabled() || !$request->isGet() || $request->isAjax()
        || app()->http->getName() !== 'admin'
        || strtolower($request->controller()) !== 'index' || strtolower($request->action()) !== 'index'
        || $response->getCode() !== 200
        || stripos((string)$response->getHeader('Content-Type'), 'text/html') === false) {
        return $response;
    }
    $content = $response->getContent();
    $position = strripos($content, '</body>');
    if ($position === false || str_contains($content, 'id="badou-agent-launcher"')) return $response;

    try {
        $auth = AdminAuth::instance();
        if (!$auth->isLogin() || !$auth->check('agent/index')) return $response;
        $launcher = View::fetch(__DIR__ . '/view/launcher.html', ['auth' => $auth]);
        $content = substr_replace($content, $launcher, $position, 0);
        $response->content($content);
        if ($response->getHeader('Content-Length') !== null) {
            $response->header(['Content-Length' => (string)strlen($content)]);
        }
    } catch (\Throwable $e) {
        // 入口渲染失败保留原页面，避免兼容入口影响后台访问。
        Log::error('AI 助手兼容入口渲染失败：{message}', ['message' => $e->getMessage()]);
    }
    return $response;
});
