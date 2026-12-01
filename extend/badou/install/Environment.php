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

namespace badou\install;

/**
 * 安装前的最小环境检测
 *
 * 只检查两件事：PHP 版本、基础使用必须的扩展。
 * 目录权限、伪静态、ini 参数等交给安装过程报错或部署文档，不在这里拦人。
 */
class Environment
{
    public const MIN_PHP_VERSION = '8.1.0';

    /**
     * 必须的扩展：扩展名 => 用途
     * 缺了这些，安装或后台登录、上传这类基础功能会直接用不了。
     */
    public const REQUIRED_EXTENSIONS = [
        'pdo_mysql' => '连接数据库',
        'mbstring'  => '中文等多字节字符串处理',
        'gd'        => '验证码、缩略图与水印',
        'fileinfo'  => '识别上传文件的真实类型',
    ];

    /**
     * 执行检测
     *
     * @return array{ok:bool,errors:array<string>,phpVersion:string,missingExtensions:array<string>}
     */
    public function run(): array
    {
        $errors = [];

        if (!version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '>=')) {
            $errors[] = __('PHP version too low: %s, %s or higher is required', [PHP_VERSION, self::MIN_PHP_VERSION]);
        }

        $missing = [];
        foreach (self::REQUIRED_EXTENSIONS as $extension => $usage) {
            if (!$this->extLoaded($extension)) {
                $missing[] = $extension;
                $errors[]  = __('Missing %s extension (%s)', [$extension, $usage]);
            } elseif ($extension === 'gd' && !function_exists('imagettftext')) {
                $missing[] = $extension;
                $errors[]  = __('Missing %s extension (%s)', [$extension, __('FreeType support, used for captcha and watermark')]);
            }
        }

        return [
            'ok'                => $errors === [],
            'errors'            => $errors,
            'phpVersion'        => PHP_VERSION,
            'missingExtensions' => $missing,
        ];
    }

    /**
     * 检测扩展是否已加载（独立方法便于隔离测试）
     */
    protected function extLoaded(string $name): bool
    {
        return extension_loaded($name);
    }
}
