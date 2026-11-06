<?php

// +----------------------------------------------------------------------
// | BADOUCMS [ 八斗网站系统 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2024-2030 http://doc.ldcode.com.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: lande <939134342@qq.com>
// +----------------------------------------------------------------------

namespace app\admin\controller;

use app\admin\model\Adminlog;
use app\admin\model\AdminRule;
use app\common\controller\Backend;
use think\facade\Config;
use think\facade\Event;
use think\facade\Log;

class Index extends Backend
{
    protected $noNeedLogin = ['login'];
    protected $noNeedRight = ['index', 'logout','adminConfig', 'notifications'];

    public function index()
    {
        if ($this->request->isAjax()) {
            $menus = $this->auth->getMenus($this->auth->id);
            return json($menus);
        }
        return $this->view->fetch();
    }

    public function adminConfig()
    {
        $dashboard_id = AdminRule::where('name', 'dashboard')->value('id');
        $adminConfig = [
            "logo" => [
                "title" => get_sys_config('site_name'),
                "image" => "/assets/images/logo.png"
            ],
            "menu" => [
                "data" => (string)url('/index/index'),
                "method" => "GET",
                "accordion" => true,
                "collapse" => false,
                "control" => false,
                "controlWidth" => 500,
                "select" => $dashboard_id,
                "async" => true
            ],
            "tab" => [
                "enable" => true,
                "keepState" => true,
                "session" => true,
                "preload" => false,
                "max" => "30",
                "index" => [
                    "id" => (string)$dashboard_id,
                    "href" => (string)url('/dashboard', [], false, true),
                    "title" => __('Dashboard'),
                    "hash" => 'dashboard'
                ]
            ],
            "theme" => [
                "defaultColor" => "1",
                "defaultMenu" => "dark-theme",
                "defaultHeader" => "light-theme",
                "allowCustom" => true,
                "banner" => false,
                "dark" => false
            ],
            "colors" => [
                [
                    "id" => "1",
                    "color" => "#ff6c02",
                    "second" => "#fdf6ec"
                ],
                [
                    "id" => "2",
                    "color" => "#67c23a",
                    "second" => "#f0f9eb"
                ],
                [
                    "id" => "3",
                    "color" => "#2d8cf0",
                    "second" => "#ecf5ff"
                ],
                [
                    "id" => "4",
                    "color" => "#f56c6c",
                    "second" => "#fef0f0"
                ],
                [
                    "id" => "5",
                    "color" => "#4e73df",
                    "second" => "#ecf5ff"
                ],
            ],
            "other" => [
                "keepLoad" => "500",
                "autoHead" => false,
                "footer" => false
            ],
            "header" => [
                "message" => false
            ]
        ];
        return response($adminConfig, 200, [], 'json');
    }

    /** 框架级消息入口，提供方只接收当前登录管理员身份。 */
    public function notifications()
    {
        try {
            $data = (new \app\common\service\AdminNotification())->snapshot((int)$this->auth->id, (string)$this->request->host());
        } catch (\Throwable $e) {
            Log::error('后台消息汇总失败：{message}', ['message' => $e->getMessage()]);
            $this->error('消息暂时无法加载，请稍后重试');
        }
        $this->success('', '', $data);
    }

    public function login()
    {
        $url = $this->request->get('url', '', 'url_clean');
        $url = $url ?: rtrim(url("/", [], false), '/');

        if ($this->auth->isLogin()) {
            $this->success(__("You've logged in, do not login again"), $url);
        }
        $admin_keep_time = Config::get('badouadmin.admin_keep_time');
        if ($this->isAjax()) {
            $username = $this->request->post('username');
            $password = $this->request->post('password', '', null);
            $captcha = $this->request->post('captcha');
            $keeplogin = $this->request->post('keeplogin', false);
            //验证token
            if (!$this->request->checkToken('__token__')) {
                $this->error(__('Token verification error'), $url, ['token' => $this->request->buildToken()]);
            }
            $rule = [
                'username|用户名'  => 'require',
                'password|密码'  => 'require',
                'captcha|验证码'   => 'require|captcha',
            ];
            $data = [
                'username' => $username,
                'password' => $password,
                'captcha'  => $captcha,
            ];
            $validate = validate($rule, [], false, false);
            if (!$validate->check($data)) {
                $this->error($validate->getError(), $url, ['token' => $this->request->buildToken()]);
            }

            Adminlog::instance()->setTitle(__('Login'));
            $result = $this->auth->login($username, $password, $keeplogin ? $admin_keep_time : 0);

            if ($result === true) {
                Event::trigger('admin_login_arter', $this->request);
                $this->success(__('Login successful'), $url, ['url' => $url, 'id' => $this->auth->id, 'username' => $username, 'avatar' => $this->auth->avatar]);
            } else {
                $msg = $this->auth->getError();
                $msg = $msg ? $msg : __('Username or password is incorrect');
                $this->error($msg, $url, ['token' => $this->request->buildToken()]);
            }
        }
        if (!$this->isAjax()) {
            $values = [
                'login_background' => '/assets/images/background.svg',
                'login_head_image' => '/assets/images/login-head.svg',
                'login_title' => 'BadouCMS 2.4',
                'login_description' => '化繁为简，返璞归真，扩展灵活',
            ];
            $savedValues = get_sys_config('', 'basics');
            foreach (array_keys($values) as $name) {
                if (is_array($savedValues) && array_key_exists($name, $savedValues)) {
                    $values[$name] = $savedValues[$name];
                }
            }
            $this->view->assign([
                'loginBackground' => cdnurl($values['login_background']),
                'loginHeadImage' => cdnurl($values['login_head_image']),
                'loginTitle' => $values['login_title'],
                'loginDescription' => $values['login_description'],
            ]);
        }
        $this->view->assign('keephour', seconds_to_human($admin_keep_time, '小时'));
        return $this->view->fetch();
    }

    public function logout()
    {
        if ($this->isAjax()) {
            $this->auth->logout();
            Event::trigger('admin_logout_after', $this->request);
            $this->success(__('Logout successful'), 'index/login');
        }
    }
}
