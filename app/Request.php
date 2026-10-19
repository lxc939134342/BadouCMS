<?php
namespace app;

// 应用请求对象类
class Request extends \think\Request
{
    /**
     * 全局过滤规则
     * app/common.php 的 filter 函数
     */
    protected $filter = 'filter';

    /**
     * CDN 回源为 HTTP、但外部访问地址已配置为 HTTPS 时，
     * 按外部访问协议生成带域名的 URL。
     */
    public function isSsl(): bool
    {
        if (parent::isSsl()) {
            return true;
        }

        return strtolower((string) parse_url((string) config('badouadmin.app_url'), PHP_URL_SCHEME)) === 'https';
    }

    /**
     * 复用当前 Session 中的令牌，避免同页面多次生成导致前端持有旧令牌。
     * 令牌为空时才生成新值，返回值即 Session 中保存的值。
     */
    public function buildToken(string $name = '__token__', $type = 'md5'): string
    {
        $session = $this->session ?: \think\facade\Session::class;
        $token = (string) $session::get($name);

        if ($token === '') {
            $type = is_callable($type) ? $type : 'md5';
            $token = call_user_func($type, $this->server('REQUEST_TIME_FLOAT'));
            $session::set($name, $token);
        }

        return $token;
    }
}
