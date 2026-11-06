<?php

namespace modules\aiagent\library;

use Composer\InstalledVersions;
use think\facade\Config;

class Runtime
{
    // 包含 AI 运行依赖和当前 Excel 解析组件声明的扩展，避免进入附件功能后才报错。
    private const REQUIRED_EXTENSIONS = [
        'curl' => '请求 AI 服务',
        'json' => '处理 AI 请求和响应数据',
        'pdo' => '访问会话和任务数据库',
        'mbstring' => '处理中文等多语言文字',
        'zip' => '读取 Word、Excel 文件中的压缩内容',
        'xmlreader' => '读取 Word、Excel 的文档内容',
        'ctype' => 'Excel 解析组件要求：判断字符类型',
        'dom' => 'Excel 解析组件要求：处理文档结构',
        'fileinfo' => 'Excel 解析组件要求：识别文件类型',
        'gd' => 'Excel 解析组件要求：处理图片和尺寸',
        'iconv' => 'Excel 解析组件要求：转换文字编码',
        'libxml' => 'Excel 解析组件要求：解析 XML 数据',
        'simplexml' => 'Excel 解析组件要求：读取 XML 结构',
        'xml' => 'Excel 解析组件要求：处理 XML 数据',
        'xmlwriter' => 'Excel 解析组件要求：写入 XML 数据',
        'zlib' => 'Excel 解析组件要求：处理压缩数据',
    ];

    public static function enabled(): bool
    {
        // 常驻 worker 每次重新读文件，避免禁用后继续消费后续任务。
        $info = @parse_ini_file(dirname(__DIR__) . '/info.ini');
        return is_array($info) && (int)($info['state'] ?? 0) === 1;
    }

    public static function boot(): void
    {
        $issues = self::environmentIssues();
        if ($issues !== []) {
            throw new \RuntimeException(implode("\n", $issues));
        }
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        require_once $autoload;
        // 优先使用站点配置；文件尚未迁移时读取安装包中的同一份配置。
        $configFile = root_path() . 'config/agent.php';
        if (!is_file($configFile)) $configFile = dirname(__DIR__) . '/config/agent.php';
        $defaults = require $configFile;
        $existing = (array)Config::get('agent', []);
        $merged = array_replace_recursive($defaults, $existing);
        // 列表型策略整体覆盖，避免较短的站点配置意外带上默认列表的剩余项。
        foreach (['allowed_ext', 'deny_prefix', 'deny_files'] as $key) {
            if (array_key_exists($key, $existing['patch'] ?? [])) {
                $merged['patch'][$key] = $existing['patch'][$key];
            }
        }
        Config::set($merged, 'agent');
    }

    public static function hasHeaderHook(): bool
    {
        return self::hasHook('admin_top_end');
    }

    public static function hasBodyHook(): bool
    {
        return self::hasHook('admin_body_end');
    }

    private static function hasHook(string $name): bool
    {
        $shell = root_path() . 'app/admin/view/index/index.html';
        return is_file($shell) && preg_match('/\bhook\s*\(\s*[\'"]' . preg_quote($name, '/') . '[\'"]/', file_get_contents($shell)) === 1;
    }

    public static function extensionChecks(): array
    {
        $checks = [];
        foreach (self::REQUIRED_EXTENSIONS as $extension => $purpose) {
            $checks[] = [
                'name' => $extension,
                'purpose' => $purpose,
                'available' => extension_loaded($extension),
            ];
        }
        return $checks;
    }

    /** 一次列出所有未满足的条件，不加载 AI SDK，也不修改插件启用状态。 */
    public static function environmentIssues(): array
    {
        $issues = [];
        if (PHP_VERSION_ID < 80100 || PHP_VERSION_ID >= 80500) {
            $issues[] = 'PHP 版本不符合要求：当前为 ' . PHP_VERSION . '，AI 助手支持 PHP 8.1—8.4。请在网站设置中切换到支持的版本，并重启对应的 PHP 服务。';
        }
        $missing = [];
        foreach (self::extensionChecks() as $check) {
            if (!$check['available']) {
                $missing[] = $check['name'];
            }
        }
        if ($missing !== []) {
            $issues[] = '缺少 PHP 扩展：' . implode('、', $missing) . '。请在网站当前使用的 PHP 中安装或启用这些扩展，并重启对应的 PHP 服务。';
        }
        foreach (['GuzzleHttp\\Client' => '网络请求组件', 'PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx' => 'Excel 读取组件'] as $class => $label) {
            if (!class_exists($class)) {
                $issues[] = '缺少框架组件：' . $label . '。请使用完整的 BadouCMS 程序包更新框架依赖。';
            }
        }
        if (InstalledVersions::isInstalled('neuron-core/neuron-ai')
            && ltrim((string)InstalledVersions::getPrettyVersion('neuron-core/neuron-ai'), 'v') !== '4.0.0') {
            $issues[] = '框架中的 Neuron AI 版本与插件不兼容，需要 4.0.0。请联系程序维护人员处理依赖版本。';
        }
        if (!is_file(dirname(__DIR__) . '/vendor/autoload.php')) {
            $issues[] = 'AI 助手插件依赖文件不完整。请重新下载并安装完整的 AI 后台助手插件包。';
        }
        if (!is_file(root_path() . 'config/agent.php') && !is_file(dirname(__DIR__) . '/config/agent.php')) {
            $issues[] = 'AI 助手配置文件缺失。请重新安装完整的 AI 后台助手插件包。';
        }
        return $issues;
    }
}
