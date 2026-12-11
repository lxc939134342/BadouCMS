<?php

namespace badou;

use PhpZip\ZipFile;
use think\Exception;
use think\facade\Db;
use GuzzleHttp\Client;
use think\facade\Cache;
use think\facade\Event;
use think\facade\Config;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use PhpZip\Exception\ZipException;
use GuzzleHttp\Exception\TransferException;

/**
 * 模块服务
 */
class Server
{
    /**
     * 模块列表
     */
    public static function modules($params = [])
    {
        $params['domain'] = request()->host(true);
        return self::sendRequest('api/module/index', $params, 'GET');
    }

    /**
     * 批量检测本地插件是否允许在当前域名使用
     */
    public static function localModuleCheck(array $names, array $extend = [])
    {
        $names = array_filter(array_unique($names));
        if (!$names) {
            return ['code' => 1, 'data' => []];
        }

        $params = array_merge([
            'names'  => implode(',', $names),
            'domain' => request()->host(true),
        ], $extend);

        return self::sendRequest('api/module/localCheck', $params, 'POST');
    }

    /**
     * 获取本地插件的授权密钥（读取 info.ini 中的 license 字段）
     * @param string $name 插件名称
     * @return string 密钥字符串，不存在则返回空字符串
     */
    public static function getLicense(string $name): string
    {
        $info = self::getModuleInfo($name);
        return trim($info['license'] ?? '');
    }

    /**
     * 设置本地插件的授权密钥（将 license 字段写入 info.ini）
     * @param string $name    插件名称
     * @param string $license 密钥字符串
     * @return bool
     * @throws Exception
     */
    public static function setLicense(string $name, string $license): bool
    {
        $info = self::getModuleInfo($name);
        if (empty($info)) {
            throw new Exception("Module info not found: {$name}");
        }
        $info['license'] = trim($license);
        return self::setModuleInfo($name, $info);
    }

    public static function getDbConfig()
    {
        $dbConfig         = Config::get('database');
        $dbconnect_config = $dbConfig['connections'][$dbConfig['default']];
        return $dbconnect_config;
    }
    /** 缓存键：已安装模块列表 */
    const CACHE_KEY_MODULE_LIST = 'installed_module_list';

    /**
     * 获得已安装的模块列表（结果写入缓存，状态变更时自动刷新）
     * @return array
     */
    public static function getInstalldModuleList()
    {
        $cached = Cache::get(self::CACHE_KEY_MODULE_LIST);
        if ($cached) {
            $list = $cached;
        } else {
            $results = scandir(MODULE_PATH);
            $list = [];
            foreach ($results as $name) {
                if ($name === '.' or $name === '..') {
                    continue;
                }
                if (is_file(MODULE_PATH . $name)) {
                    continue;
                }
                $moduleDir = MODULE_PATH . $name . DS;
                if (!is_dir($moduleDir)) {
                    continue;
                }

                if (!is_file($moduleDir . ucfirst($name) . '.php')) {
                    continue;
                }

                $info_file = $moduleDir . 'info.ini';
                if (!is_file($info_file)) {
                    continue;
                }

                $info = Config::load($info_file, $name);
                if (!isset($info['name'])) {
                    continue;
                }
                $is_testdata = is_file(self::getTestdataFile($name));
                $info['is_testdata'] = $is_testdata;
                $list[$name] = $info;
            }
        }
        if (!$res = Event::until('moduleInit', $list)) {
            return $res;
        }
        Cache::set(self::CACHE_KEY_MODULE_LIST, $list);

        return $list;
    }

    /**
     * 清除已安装模块列表缓存
     */
    public static function clearInstalldModuleListCache(): void
    {
        Cache::delete(self::CACHE_KEY_MODULE_LIST);
    }

    /**
     * 检测模块是否购买授权
     */
    public static function isBuy($name, $extend = [])
    {
        $params = array_merge(['name' => $name, 'domain' => request()->host(true)], $extend);
        return self::sendRequest('api/module/isbuy', $params, 'POST');
    }

    /**
     * 检测模块是否授权
     *
     * @param string $name   模块名称
     * @param string $domain 验证域名
     */
    public static function isAuthorization($name, $domain = '')
    {
        $config = self::config($name);
        $request = request();
        $domain = self::getRootDomain($domain ? $domain : $request->host(true));
        if (isset($config['domains']) && isset($config['validations']) && isset($config['licensecodes'])) {
            $index = array_search($domain, $config['domains']);
            if ((in_array($domain, $config['domains']) && in_array(md5(md5($domain) . ($config['licensecodes'][$index] ?? '')), $config['validations'])) || $request->isCli()) {
                return true;
            }
        }
        return false;
    }

    public static function saveUserInfo($uid, $token)
    {
        if (!Cache::set('bd_u', ['uid' => (int)$uid, 'token' => (string)$token])) {
            throw new \RuntimeException('登录状态保存失败');
        }
    }

    /**
     * 插件详情
     * @param mixed $name
     * @param mixed $extend
     * @return array
     */
    public static function moduleInfo($name, $extend = [])
    {
        $params = array_merge(['name' => $name, 'domain' => request()->host(true)], $extend);
        $info = self::sendRequest('api/module/info', $params, 'GET');
        if ($info['code'] != 1) {
            throw new Exception($info['msg']);
        }
        return $info;
    }

    /**
     * 远程下载模块
     *
     * @param string $name   模块名称
     * @param array  $extend 扩展参数
     * @return  string
     */
    public static function download($name, $extend = [])
    {
        $modulesTempDir = self::getModulesBackupDir();
        $tmpFile = $modulesTempDir . $name . ".zip";

        try {
            $client = self::getClient();
            $extend['domain'] ?? $extend['domain'] = request()->rootDomain();
            $extend['bdversion'] ?? $extend['bdversion'] = config('badouadmin.version');
            $response = $client->get('api/module/download', ['query' => array_merge(['name' => $name], $extend)]);
            $body = $response->getBody();
            $content = $body->getContents();
            if (substr($content, 0, 1) === '{') {
                $json = (array)json_decode($content, true);
                //如果传回的是一个下载链接,则再次下载
                if ($json['data'] && isset($json['data']['url']) && $json['data']['url']) {
                    $response = $client->get($json['data']['url']);
                    $body = $response->getBody();
                    $content = $body->getContents();
                } else {
                    $json_data = is_array($json['data']) ? $json['data'] : [];
                    //下载返回错误，抛出异常
                    throw new ModuleException($json['msg'], $json['code'], $json_data);
                }
            }
        } catch (TransferException $e) {
            throw new Exception("Module package download failed");
        }

        if ($write = fopen($tmpFile, 'w')) {
            fwrite($write, $content);
            fclose($write);
            return $tmpFile;
        }
        throw new Exception("No permission to write temporary files");
    }

    /**
     * 解压模块
     *
     * @param string $name 模块名称
     * @param string $file 文件路径
     * @return  string
     * @throws  Exception
     */
    public static function unzip($name, $file = '')
    {
        if (!$name) {
            throw new Exception('Invalid parameters');
        }
        $modulesBackupDir = self::getModulesBackupDir();
        $file = $file ?: $modulesBackupDir . $name . '.zip';

        // 打开模块压缩包
        $zip = new ZipFile();
        try {
            $zip->openFile($file);
        } catch (ZipException $e) {
            $zip->close();
            throw new Exception('Unable to open the zip file');
        }

        $dir = self::getModuleDir($name);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755);
        }

        // 解压模块压缩包
        try {
            self::assertPluginFilesAllowed($zip->getListFiles());
            $zip->extractTo($dir);
        } catch (ZipException $e) {
            throw new Exception('Unable to extract the file');
        } finally {
            $zip->close();
        }
        return $dir;
    }

    /**
     * 解压模块
     *
     * @param string $name 模块名称
     * @param string $file 文件路径
     * @param bool $conflict 检测冲突文件
     * @return  string
     * @throws  Exception
     */
    public static function upgradeUnzip($name, $file = '', $conflict = true)
    {
        if (!$name) {
            throw new Exception('Invalid parameters');
        }
        $modulesBackupDir = self::getModulesBackupDir();
        $file = $file ?: $modulesBackupDir . $name . '.zip';

        // 打开模块压缩包
        $zip = new ZipFile();
        try {
            $zip->openFile($file);
        } catch (ZipException $e) {
            $zip->close();
            throw new Exception('Unable to open the zip file');
        }

        $dir = self::getModuleDir($name);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755);
        }
        $conflictlist = [];
        $ignoreDirs = (array)config('badouadmin.upgrade_ignore_dirs');
        $ignoreFiles = (array)config('badouadmin.upgrade_ignore_files');
        $ignoreList = array_merge($ignoreDirs, $ignoreFiles);
        $extractlist = [];
        // 解压模块压缩包
        try {
            $fileList = $zip->getListFiles();
            self::assertPluginFilesAllowed($fileList);
            foreach ($fileList as $file) {
                $destPath = $dir . $file;
                if ($ignoreList && self::isIgnoreDirs($ignoreList, $file)) {
                    continue;
                }
                // 需要解压的文件
                $extractlist[] = $file;
                //检测冲突文件
                $zipContent = $zip->getEntryContents($file);
                if ($conflict) {
                    if (is_file($destPath)) {
                        if (
                            strlen($zipContent) != filesize($destPath) ||
                            md5($zipContent) != md5_file($destPath)
                        ) {
                            $conflictlist[] =  $file;
                            continue;
                        }
                    }
                }
            }
            /* 备份差异文件 */
            if (count($conflictlist)) {
                $backupzip = new ZipFile();
                try {
                    foreach ($conflictlist as $k => $v) {
                        $backupzip->addFile($dir . $v, $v);
                    }
                    $modulesBackupDir = self::getModulesBackupDir();
                    $backupzip->saveAsFile($modulesBackupDir . $name . "-conflict-upgrade-" . date("YmdHis") . ".zip");
                } catch (Exception $e) {
                } finally {
                    $backupzip->close();
                }
            }
            // 解压模块压缩包
            foreach ($extractlist as $file) {
                $zip->extractTo($dir, $file);
            }
        } catch (ZipException $e) {
            throw new Exception('Unable to extract the file');
        } finally {
            $zip->close();
        }
        return $dir;
    }

    /**
     * 验证压缩包、依赖验证
     * @param array $params
     * @return bool
     * @throws Exception
     */
    public static function valid($params = [])
    {
        $name   = $params['name'] ?? '';
        $params['license'] = self::getLicense($name);
        $json = self::sendRequest('api/module/valid', $params, 'POST');

        if ($json && isset($json['code'])) {
            if ($json['code'] == 1) {
                if (!empty($json['data']['license'])) {
                    self::setLicense($name, $json['data']['license']);
                }
                return true;
            } else {
                throw new Exception($json['msg'] ?? __("Invalid module package"));
            }
        } else {
            throw new Exception(__("Unknown data format"));
        }
    }

    /**
     * 备份模块
     * @param string $name 模块名称
     * @return bool
     * @throws Exception
     */
    public static function backup($name)
    {
        $modulesBackupDir = self::getModulesBackupDir();
        $file = $modulesBackupDir . $name . '-backup-' . date("YmdHis") . '.zip';
        $zipFile = new ZipFile();
        try {
            $zipFile
                ->addDirRecursive(self::getModuleDir($name))
                ->saveAsFile($file)
                ->close();
        } catch (ZipException $e) {
        } finally {
            $zipFile->close();
        }

        return true;
    }

    /**
     * 检测模块是否完整
     *
     * @param string $name 模块名称
     * @return  boolean
     * @throws  Exception
     */
    public static function check($name)
    {
        if (!$name || !is_dir(MODULE_PATH . $name)) {
            throw new Exception(__('Module not exists'));
        }
        self::getGlobalFiles($name);
        $moduleClass = self::getModuleClass($name);
        if (!$moduleClass) {
            throw new Exception(__("The module file does not exist"));
        }

        $info = self::getModuleInfo($name);
        if (!$info) {
            throw new Exception(__("The configuration file content is incorrect"));
        }
        return true;
    }

    /**
     * 读取模块声明的依赖
     *
     * 依赖写在模块根目录 depend.php 中，返回数组，键为模块名，值为版本约束：
     * ['cms' => '>=2.4.0', 'inquiry' => '*']，也支持 ['cms'] 这类简写。
     * 版本约束支持 *、>=、>、<=、<、==、=、!=；只写版本号时按最低版本处理。
     *
     * @param string $name 模块名称
     * @return array 模块名 => 版本约束
     */
    public static function getDependList(string $name): array
    {
        $list = [];
        // 模块名只允许字母数字下划线，避免 include 拼出越界路径
        if (!$name || !preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            return $list;
        }

        $dependFile = self::getModuleDir($name) . 'depend.php';
        if (!is_file($dependFile)) {
            return $list;
        }

        // depend.php 只返回纯数组，重复调用不会产生副作用
        $depend = include $dependFile;
        if (!is_array($depend)) {
            return $list;
        }

        foreach ($depend as $key => $value) {
            // ['cms'] 简写展开为 ['cms' => '*']
            if (is_int($key)) {
                $key   = $value;
                $value = '*';
            }
            $key = trim((string)$key);
            if ($key === '') {
                continue;
            }
            $list[$key] = trim((string)$value) ?: '*';
        }

        return $list;
    }

    /**
     * 匹配依赖的版本约束
     *
     * @param string $current    模块当前版本
     * @param string $constraint 版本约束
     * @return boolean
     */
    public static function matchDependVersion(string $current, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }

        $current = trim($current);
        if ($current === '') {
            return false;
        }

        if (preg_match('/^(>=|<=|!=|==|>|<|=)\s*(.+)$/', $constraint, $matches)) {
            $operator = $matches[1] === '=' ? '==' : $matches[1];
            return version_compare($current, trim($matches[2]), $operator);
        }

        // 未指定运算符时视为最低版本
        return version_compare($current, $constraint, '>=');
    }

    /**
     * 校验模块依赖是否已安装、已启用且版本满足
     *
     * @param string $name 模块名称
     * @return boolean
     * @throws ModuleException 依赖不满足时抛出，错误码 -4
     */
    public static function checkDepend(string $name): bool
    {
        $dependList = self::getDependList($name);
        if (!$dependList) {
            return true;
        }

        $installed = self::getInstalldModuleList();
        $missing   = [];

        foreach ($dependList as $dependName => $constraint) {
            // 不允许依赖自身
            if (strcasecmp($dependName, $name) === 0) {
                continue;
            }

            $module = [];
            foreach ($installed as $moduleName => $moduleInfo) {
                if (strcasecmp((string)$moduleName, $dependName) === 0) {
                    $module = $moduleInfo;
                    break;
                }
            }

            $item = [
                'name'    => $dependName,
                'title'   => $module['title'] ?? $dependName,
                'need'    => $constraint,
                'current' => (string)($module['version'] ?? ''),
            ];

            if (!$module) {
                $item['reason'] = 'missing';
                $missing[]      = $item;
                continue;
            }

            // 只装不启用同样不满足，装完运行时会直接报错
            if ((int)($module['state'] ?? 0) !== 1) {
                $item['reason'] = 'disabled';
                $missing[]      = $item;
                continue;
            }

            if (!self::matchDependVersion($item['current'], $constraint)) {
                $item['reason'] = 'version';
                $missing[]      = $item;
            }
        }

        if ($missing) {
            throw new ModuleException(self::dependMessage($missing), -4, ['depend' => $missing]);
        }

        return true;
    }

    /**
     * 校验模块是否被其它已启用模块依赖（禁用、卸载前调用）
     *
     * @param string $name 模块名称
     * @return boolean
     * @throws ModuleException 被依赖时抛出，错误码 -5
     */
    public static function checkDependReverse(string $name): bool
    {
        $blockers = [];

        foreach (self::getInstalldModuleList() as $moduleName => $module) {
            if (strcasecmp((string)$moduleName, $name) === 0) {
                continue;
            }
            // 已禁用的模块不会调用被依赖模块，不必阻拦
            if ((int)($module['state'] ?? 0) !== 1) {
                continue;
            }

            foreach (self::getDependList($moduleName) as $dependName => $constraint) {
                if (strcasecmp($dependName, $name) === 0) {
                    $blockers[] = [
                        'name'  => $moduleName,
                        'title' => $module['title'] ?? $moduleName,
                    ];
                    break;
                }
            }
        }

        if ($blockers) {
            throw new ModuleException(
                '该模块正被以下已启用模块依赖，请先禁用或卸载它们：' . implode('、', array_column($blockers, 'title')),
                -5,
                ['reverse' => $blockers]
            );
        }

        return true;
    }

    /**
     * 组装依赖不满足时的提示文案
     *
     * @param array $missing
     * @return string
     */
    protected static function dependMessage(array $missing): string
    {
        $parts = [];
        foreach ($missing as $item) {
            // 标题与模块名相同时不重复展示
            $label = $item['title'] === $item['name']
                ? $item['name']
                : $item['title'] . '(' . $item['name'] . ')';
            switch ($item['reason']) {
                case 'missing':
                    $parts[] = $label . ' 未安装';
                    break;
                case 'disabled':
                    $parts[] = $label . ' 未启用';
                    break;
                default:
                    $parts[] = $label . ' 版本不满足，需要 ' . $item['need'] . '，当前 ' . $item['current'];
            }
        }

        return '依赖模块不满足：' . implode('；', $parts);
    }

    /**
     * 是否有冲突
     *
     * @param string $name 模块名称
     * @return  boolean
     * @throws  ModuleException
     */
    public static function noconflict($name)
    {
        // 检测冲突文件
        $list = self::getGlobalFiles($name, true);
        if ($list) {
            //发现冲突文件，抛出异常
            throw new ModuleException(__("Conflicting file found"), -3, ['conflictlist' => $list]);
        }
        return true;
    }

    /**
     * 导入SQL
     *
     * @param string $name     模块名称
     * @param string $fileName SQL文件名称
     * @param bool   $strict   是否在文件缺失或执行失败时抛出异常
     * @return  boolean
     */
    public static function importsql($name, $fileName = null, bool $strict = false)
    {
        $fileName = is_null($fileName) ? 'install.sql' : $fileName;
        $sqlFile = self::getModuleDir($name) . $fileName;
        // 升级入口可要求导入成功；旧插件保持原有容错行为。
        if ($strict && !is_file($sqlFile)) {
            throw new Exception('SQL 文件不存在：' . $name . '/' . $fileName);
        }
        if (is_file($sqlFile)) {
            $lines = file($sqlFile);
            $templine = '';
            foreach ($lines as $line) {
                if (substr($line, 0, 2) == '--' || $line == '' || substr($line, 0, 2) == '/*') {
                    continue;
                }

                $templine .= $line;
                if (substr(trim($line), -1, 1) == ';') {
                    $config = self::getDbConfig();
                    $templine = str_ireplace('__PREFIX__', $config['prefix'], $templine);
                    $templine = str_ireplace('INSERT INTO ', 'INSERT IGNORE INTO ', $templine);
                    try {
                        Db::getPdo()->exec($templine);
                    } catch (\PDOException $e) {
                        if ($strict) {
                            throw new Exception('SQL 执行失败：' . $name . '/' . $fileName . '，' . $e->getMessage(), 0, $e);
                        }
                    }
                    $templine = '';
                }
            }
        }
        return true;
    }

    /**
     * 安装模块
     *
     * @param string  $name    模块名称
     * @param boolean $force   是否覆盖
     * @param array   $extend  扩展参数
     * @param array   $tmpFile 本地文件
     * @return  boolean
     * @throws  Exception
     * @throws  ModuleException
     */
    public static function install($name, $force = false, $extend = [], $tmpFile = '')
    {
        if (!$name || (is_dir(MODULE_PATH . $name) && !$force)) {
            throw new Exception('Module already exists');
        }

        $extend['domain'] = request()->host(true);

        // 远程下载模块
        $tmpFile = $tmpFile ?: Server::download($name, $extend);

        $moduleDir = self::getModuleDir($name);

        try {
            // 解压模块压缩包到模块目录
            Server::unzip($name, $tmpFile);

            // 检查模块是否完整
            Server::check($name);

            // 依赖模块必须已安装并启用，避免装完到运行时才报错
            Server::checkDepend($name);

            if (!$force) {
                Server::noconflict($name);
            }
        } catch (ModuleException $e) {
            Filesystem::delDir($moduleDir);
            throw new ModuleException($e->getMessage(), $e->getCode(), $e->getData());
        } catch (Exception $e) {
            Filesystem::delDir($moduleDir);
            throw new Exception($e->getMessage());
        } finally {
            // 移除临时文件
            @unlink($tmpFile);
        }

        // 默认启用该模块
        $info = self::getModuleInfo($name);

        Db::startTrans();
        try {
            if (!$info['state']) {
                $info['state'] = 1;
                self::getModuleInfo($name, $info);
            }

            // 执行安装脚本
            $class = self::getModuleClass($name);
            if (class_exists($class) && method_exists($class, 'install')) {
                $module = new $class();
                $module->install();
            }
            Db::commit();
        } catch (Exception $e) {
            Filesystem::delDir($moduleDir);
            Db::rollback();
            throw new Exception($e->getMessage());
        }

        // 导入
        Server::importsql($name);

        // 启用模块
        Server::enable($name, true, $extend);

        $info['testdata'] = is_file(Server::getTestdataFile($name));
        return $info;
    }

    /**
     * 卸载模块
     *
     * @param string  $name
     * @param boolean $force 是否强制卸载
     * @return  boolean
     * @throws  Exception
     */
    public static function uninstall($name, $force = false)
    {
        if (!$name || !is_dir(MODULE_PATH . $name)) {
            throw new Exception('Module not exists');
        }

        if (!$force) {
            Server::noconflict($name);
            // 被其它已启用模块依赖时禁止卸载
            Server::checkDependReverse($name);
        }

        // 移除模块全局资源文件
        if ($force) {
            $list = Server::getGlobalFiles($name);
            foreach ($list as $k => $v) {
                @unlink(root_path() . $v);
            }
        }

        // 执行卸载脚本
        try {
            $class = self::getModuleClass($name);
            if (class_exists($class) && method_exists($class, 'uninstall')) {
                $module = new $class();
                $module->uninstall();
            }
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }

        // 移除模块目录
        Filesystem::delDir(MODULE_PATH . $name);

        // 卸载不经过 refresh()，需手动清缓存
        self::clearInstalldModuleListCache();

        return true;
    }

    /**
     * 启用
     * @param string  $name  模块名称
     * @param boolean $force 是否强制覆盖
     * @param array   $extend 扩展参数
     * @return  boolean
     */
    public static function enable($name, $force = false, $extend = [])
    {
        if (!$name || !is_dir(MODULE_PATH . $name)) {
            throw new Exception(__('Module not exists'));
        }

        // 依赖模块被禁用或卸载后，不允许再启用本模块
        self::checkDepend($name);

        // 先检查文件权限，强制覆盖和官网授权都不能放行框架核心配置。
        self::getGlobalFiles($name);
        $uid = $extend['uid'];
        if (!$uid) {
            throw new Exception(__('Please log in to Badou official website first'));
        }

        $license = self::getLicense($name);
        $domain  = $extend['domain'] ?? request()->host(true);
        Server::valid([
            'name'      => $name,
            'uid'       => $uid,
            'token'     => $extend['token'],
            'license'   => $license,
            'domain'    => $domain,
            'version'   => $extend['version'] ?? (self::getModuleInfo($name)['version'] ?? ''),
            'bdversion' => $extend['bdversion'] ?? config('badouadmin.version'),
            'isdev'     => $extend['isdev'] ?? 0,
            'local'     => 1
        ]);

        if (!$force) {
            Server::noconflict($name);
        }

        $conflictFiles = self::getGlobalFiles($name, true);
        //备份冲突文件
        if (config('badouadmin.backup_global_files')) {
            if ($conflictFiles) {
                $zip = new ZipFile();
                try {
                    foreach ($conflictFiles as $k => $v) {
                        $zip->addFile(root_path() . $v, $v);
                    }
                    $modulesBackupDir = self::getModulesBackupDir();
                    $zip->saveAsFile($modulesBackupDir . $name . "-conflict-enable-" . date("YmdHis") . ".zip");
                } catch (Exception $e) {
                } finally {
                    $zip->close();
                }
            }
        }

        // 保护系统原来文件，将插件需要替换的系统文件先进行保护备份，插件关闭后再恢复原来系统文件
        $protectedFilesPath = MODULE_PATH . $name . DIRECTORY_SEPARATOR . 'protectedFiles.php';
        if (is_file($protectedFilesPath)) {
            $protectedFiles = include_once $protectedFilesPath;
            if ($conflictFiles && $protectedFiles) {
                $zip = new ZipFile();
                try {
                    foreach ($conflictFiles as $k => $v) {
                        if (in_array($v, $protectedFiles)) {
                            $zip->addFile(root_path() . $v, $v);
                        }
                    }
                    $modulesBackupDir = self::getModulesBackupDir();
                    $zip->saveAsFile($modulesBackupDir . $name . "-protected.zip");
                } catch (Exception $e) {
                } finally {
                    $zip->close();
                }
            }
        }

        $moduleDir = self::getModuleDir($name);
        $sourceAssetsDir = self::getSourceAssetsDir($name);
        $destAssetsDir = self::getDestAssetsDir($name);

        $files = self::getGlobalFiles($name);
        if ($files) {
            //刷新模块配置缓存
            Server::config($name, ['files' => $files]);
        }

        // 复制文件
        if (is_dir($sourceAssetsDir)) {
            Filesystem::copydirs($sourceAssetsDir, $destAssetsDir);
        }

        // 复制app和public到全局
        foreach (self::getCheckDirs() as $k => $dir) {
            if (is_dir($moduleDir . $dir)) {
                Filesystem::copydirs($moduleDir . $dir, root_path() . $dir);
            }
        }

        // 删除模块目录已复制到全局的文件
        Filesystem::delDir($sourceAssetsDir);
        foreach (self::getCheckDirs() as $k => $dir) {
            Filesystem::delDir($moduleDir . $dir);
        }

        //执行启用脚本
        try {
            $class = self::getModuleClass($name);
            if (class_exists($class)) {
                $module = new $class();
                if (method_exists($class, "enable")) {
                    $module->enable(['force' => $force]);
                }
            }
        } catch (ModuleException $e) {
            throw new ModuleException($e->getMessage(), $e->getCode(), $e->getData());
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }

        $info = self::getModuleInfo($name);
        $info['state'] = 1;
        unset($info['url']);
        self::setModuleInfo($name, $info);

        // 刷新
        self::refresh();
        return true;
    }

    /**
     * 禁用
     *
     * @param string  $name  模块名称
     * @param boolean $force 是否强制禁用
     * @return  boolean
     * @throws  Exception
     */
    public static function disable($name, $force = false)
    {
        if (!$name || !is_dir(MODULE_PATH . $name)) {
            throw new Exception('Module not exists');
        }

        if (!$force) {
            Server::noconflict($name);
            // 被其它已启用模块依赖时禁止禁用
            Server::checkDependReverse($name);
        }

        if (config('badouadmin.backup_global_files')) {
            //仅备份修改过的文件
            $conflictFiles = Server::getGlobalFiles($name, true);
            if ($conflictFiles) {
                $zip = new ZipFile();
                try {
                    foreach ($conflictFiles as $k => $v) {
                        $zip->addFile(root_path() . $v, $v);
                    }
                    $modulesBackupDir = self::getModulesBackupDir();
                    $zip->saveAsFile($modulesBackupDir . $name . "-conflict-disable-" . date("YmdHis") . ".zip");
                } catch (Exception $e) {
                } finally {
                    $zip->close();
                }
            }
        }

        $config = Server::config($name);

        $moduleDir = self::getModuleDir($name);
        //模块资源目录
        $destAssetsDir = self::getDestAssetsDir($name);

        // 移除模块全局文件
        $list = Server::getGlobalFiles($name);

        //当无法获取全局文件列表时也将列表复制回模块目录
        if (!$list) {
            if ($config && isset($config['files']) && is_array($config['files'])) {
                foreach ($config['files'] as $index => $item) {
                    //避免切换不同服务器后导致路径不一致
                    $item = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $item);
                    //模块资源目录，无需重复复制
                    if (stripos($item, str_replace(root_path(), '', $destAssetsDir)) === 0) {
                        continue;
                    }
                    //检查目录是否存在，不存在则创建
                    $itemBaseDir = dirname($moduleDir . $item);
                    if (!is_dir($itemBaseDir)) {
                        @mkdir($itemBaseDir, 0755, true);
                    }
                    if (is_file(root_path() . $item)) {
                        @copy(root_path() . $item, $moduleDir . $item);
                    }
                }
                $list = $config['files'];
            }
            //复制模块目录资源
            if (is_dir($destAssetsDir)) {
                Filesystem::copydirs($destAssetsDir, $moduleDir . 'assets' . DIRECTORY_SEPARATOR);
            }
        }

        $dirs = [];
        foreach ($list as $k => $v) {
            $file = root_path() . $v;
            $dirs[] = dirname($file);
            @unlink($file);
        }

        // 移除模块空目录
        $dirs = array_filter(array_unique($dirs));
        foreach ($dirs as $k => $v) {
            Filesystem::delEmptyDir($v);
        }

        // 恢复因保护备份的系统原来文件
        $protectedFilesPath = MODULE_PATH . $name . DIRECTORY_SEPARATOR . 'protectedFiles.php';
        if (is_file($protectedFilesPath)) {
            $modulesBackupDir = self::getModulesBackupDir();
            $protectedFiles = include_once $protectedFilesPath;
            $protectedFilesZip = $modulesBackupDir . $name . "-protected.zip";
            if ($protectedFiles && is_file($protectedFilesZip)) {
                try {
                    Filesystem::unzip($protectedFilesZip, root_path());
                } catch (Exception) {
                    // skip
                }
            }
        }

        $info = self::getModuleInfo($name);
        $info['state'] = 0;
        unset($info['url']);

        self::setModuleInfo($name, $info);

        // 执行禁用脚本
        try {
            $class = self::getModuleClass($name);
            if (class_exists($class)) {
                $module = new $class();

                if (method_exists($class, "disable")) {
                    $module->disable();
                }
            }
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }

        // 刷新
        self::refresh();
        return true;
    }

    /**
     * 升级模块
     *
     * @param string $name   模块名称
     * @param array  $extend 扩展参数
     */
    public static function upgrade($name, $extend = [], $tmpFile = false)
    {
        $info = self::getModuleInfo($name);
        if ($info['state'] == 1) {
            throw new Exception(__('Please disable module first'));
        }

        // 远程下载模块(如果为本地文件则使用本地文件)
        $tmpFile = $tmpFile ? $tmpFile : Server::download($name, $extend);
        // 备份模块文件
        Server::backup($name);

        $moduleDir = self::getModuleDir($name);

        try {
            // 解压模块
            Server::upgradeUnzip($name, $tmpFile);
        } catch (ModuleException $e) {
            throw new ModuleException($e->getMessage(), $e->getCode(), $e->getData());
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        } finally {
            // 移除临时文件
            @unlink($tmpFile);
        }

        // 升级包可能变更依赖声明，重新校验
        self::checkDepend($name);

        // 备份模块数据
        $backupdir = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR;
        TableManager::backup($name, 1, $backupdir);

        // 导入
        Server::importsql($name);

        // 执行升级脚本
        try {
            $moduleName = ucfirst($name);
            //创建临时类用于调用升级的方法
            $sourceFile = $moduleDir . $moduleName . ".php";
            $destFile = $moduleDir . $moduleName . "Upgrade.php";

            $classContent = file_get_contents($sourceFile);
            // 兼容含有和不含有 extends 的类名替换
            $count = 0;
            $classContent = preg_replace("/class\s+{$moduleName}(\s|\{)/i", "class {$moduleName}Upgrade$1", $classContent, 1, $count);

            //创建临时的类文件
            file_put_contents($destFile, $classContent);

            if ($count > 0) {
                // 必须包含这个临时文件以加载新的类定义
                include_once $destFile;
                $className = "\\modules\\" . $name . "\\" . $moduleName . "Upgrade";
            } else {
                // 如果没有找到类名（理论上不应该，除非文件结构异常），则回退原逻辑
                $className = "\\modules\\" . $name . "\\" . $moduleName;
            }

            if (class_exists($className)) {
                $module = new $className($name);
                //调用升级的方法
                if (method_exists($module, "upgrade")) {
                    $module->upgrade();
                }
            }

            //移除临时文件
            @unlink($destFile);
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }

        //必须变更版本号
        $info['version'] = $extend['version'] ?? $info['version'];
        // 升级后清除模块列表缓存
        self::clearInstalldModuleListCache();
        return $info;
    }

    /**
     * 读取或修改模块配置
     * @param string $name
     * @param array  $changed
     * @return array
     */
    public static function config($name, $changed = [])
    {
        $moduleDir = self::getModuleDir($name);
        $moduleConfigFile = $moduleDir . '.modulerc';
        $config = [];
        if (is_file($moduleConfigFile)) {
            $config = (array)json_decode(file_get_contents($moduleConfigFile), true);
        }
        $config = array_merge($config, $changed);
        if ($changed) {
            file_put_contents($moduleConfigFile, json_encode($config, JSON_UNESCAPED_UNICODE));
        }
        return $config;
    }

    /**
     * 获取模块在全局的文件
     *
     * @param string  $name         模块名称
     * @param boolean $onlyconflict 是否只返回冲突文件
     * @return  array
     */
    public static function getGlobalFiles($name, $onlyconflict = false)
    {
        self::assertPluginFilesAllowed((array)(self::config($name)['files'] ?? []));
        $list = [];
        $moduleDir = self::getModuleDir($name);
        $checkDirList = self::getCheckDirs();
        $checkDirList = array_merge($checkDirList, ['assets']);

        $assetDir = self::getDestAssetsDir($name);

        // 扫描模块目录是否有覆盖的文件
        foreach ($checkDirList as $k => $dirName) {
            //检测目录是否存在
            if (!is_dir($moduleDir . $dirName)) {
                continue;
            }
            //匹配出所有的文件
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($moduleDir . $dirName, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($files as $fileinfo) {
                if ($fileinfo->isFile()) {
                    $filePath = $fileinfo->getPathName();
                    //如果名称为assets需要做特殊处理
                    if ($dirName === 'assets') {
                        $path = str_replace(root_path(), '', $assetDir) . str_replace($moduleDir . $dirName . DIRECTORY_SEPARATOR, '', $filePath);
                    } else {
                        $path = str_replace($moduleDir, '', $filePath);
                    }
                    self::assertPluginFilesAllowed([$path]);
                    if ($onlyconflict) {
                        $destPath = root_path() . $path;
                        if (is_file($destPath)) {
                            if (filesize($filePath) != filesize($destPath) || md5_file($filePath) != md5_file($destPath)) {
                                $list[] = $path;
                            }
                        }
                    } else {
                        $list[] = $path;
                    }
                }
            }
        }
        $list = array_filter(array_unique($list));
        return $list;
    }

    /**
     * 更新本地应用模块授权
     */
    public static function authorization($params = [])
    {
        $moduleList = self::getInstalldModuleList();
        $result = [];
        $domain = request()->host(true);
        $modules = [];
        foreach ($moduleList as $name => $item) {
            $config = self::config($name);
            $modules[] = ['name' => $name, 'domains' => $config['domains'] ?? [], 'licensecodes' => $config['licensecodes'] ?? [], 'validations' => $config['validations'] ?? []];
        }
        $params = array_merge($params, [
            'faversion' => config('badouadmin.version'),
            'domain'    => $domain,
            'modules'    => $modules
        ]);
        $result = self::sendRequest('api/module/authorization', $params, 'POST');
        if (isset($result['code']) && $result['code'] == 1) {
            $json = $result['data']['modules'] ?? [];
            foreach ($moduleList as $name => $item) {
                self::config($name, ['domains' => $json[$name]['domains'] ?? [], 'licensecodes' => $json[$name]['licensecodes'] ?? [], 'validations' => $json[$name]['validations'] ?? []]);
            }
            return true;
        } else {
            throw new Exception($result['msg'] ?? __('Network error'));
        }
    }

    /**
     * 验证模块授权，应用模块需要授权使用，移除或绕过授权验证，保留追究法律责任的权利
     * @param $name
     * @return bool
     */
    public static function checkModuleAuthorization($name)
    {
        $request = request();
        $config = self::config($name);
        $domain = self::getRootDomain($request->host(true));
        //应用模块需要授权使用，移除或绕过授权验证，保留追究法律责任的权利
        if (isset($config['domains']) && isset($config['validations']) && isset($config['licensecodes'])) {
            $index = array_search($domain, $config['domains']);
            if ((in_array($domain, $config['domains']) && in_array(md5(md5($domain) . ($config['licensecodes'][$index] ?? '')), $config['validations'])) || $request->isCli()) {
                $request->param(['authorized' => $domain ?: 'cli']);
                return true;
            } elseif ($config['domains']) {
                foreach ($config['domains'] as $index => $item) {
                    if (substr_compare($domain, "." . $item, -strlen("." . $item)) === 0 && in_array(md5(md5($item) . ($config['licensecodes'][$index] ?? '')), $config['validations'])) {
                        $request->param(['authorized' => $domain ?: 'cli']);
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * 获取顶级域名
     * @param $domain
     * @return string
     */
    public static function getRootDomain($domain)
    {
        $host = strtolower(trim($domain));
        $hostArr = explode('.', $host);
        $hostCount = count($hostArr);
        $cnRegex = '/\w+\.(gov|org|ac|mil|net|edu|com|bj|tj|sh|cq|he|sx|nm|ln|jl|hl|js|zj|ah|fj|jx|sd|ha|hb|hn|gd|gx|hi|sc|gz|yn|xz|sn|gs|qh|nx|xj|tw|hk|mo)\.cn$/i';
        $countryRegex = '/\w+\.(\w{2}|com|net)\.\w{2}$/i';
        if ($hostCount > 2 && (preg_match($cnRegex, $host) || preg_match($countryRegex, $host))) {
            $host = implode('.', array_slice($hostArr, -3, 3, true));
        } else {
            $host = implode('.', array_slice($hostArr, -2, 2, true));
        }
        return $host;
    }

    /**
     * 获取模块类的类名
     * @param string $uid
     * @param string $type
     * @param mixed $class
     * @return string
     */
    public static function getModuleClass(string $name, string $type = 'event', ?string $class = null): string
    {
        $name = parse_name($name);
        if (!is_null($class) && strpos($class, '.')) {
            $class                    = explode('.', $class);
            $class[count($class) - 1] = parse_name(end($class), 1);
            $class                    = implode('\\', $class);
        } else {
            $class = parse_name(is_null($class) ? $name : $class, 1);
        }
        $namespace = match ($type) {
            'controller' => '\\modules\\' . $name . '\\controller\\' . $class,
            default => '\\modules\\' . $name . '\\' . $class,
        };
        return class_exists($namespace) ? $namespace : '';
    }

    /**
     * 获取插件创建的表
     * @param string $name 插件名
     * @return array
     */
    public static function getModuleTables($name)
    {
        $moduleInfo = self::getModuleInfo($name);
        if (!$moduleInfo) {
            return [];
        }
        $regex = "/^CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?([a-zA-Z_]+)`?/mi";
        $sqlFile = MODULE_PATH . $name . DS . 'install.sql';
        $tables = [];
        if (is_file($sqlFile)) {
            preg_match_all($regex, file_get_contents($sqlFile), $matches);
            if ($matches && isset($matches[2]) && $matches[2]) {
                $dbconfig = self::getDbConfig();
                $prefix = $dbconfig['prefix'];
                $tables = array_map(function ($item) use ($prefix) {
                    return str_replace("__PREFIX__", $prefix, $item);
                }, $matches[2]);
            }
        }
        return $tables;
    }

    /**
     * 获取模块的bootstrap.stub
     * @return string
     */
    public static function getBootstrapFile($name)
    {
        return MODULE_PATH . $name . DIRECTORY_SEPARATOR . 'bootstrap.stub';
    }

    /**
     * 获取testdata.sql路径
     * @return string
     */
    public static function getTestdataFile($name)
    {
        return MODULE_PATH . $name . DIRECTORY_SEPARATOR . 'testdata.sql';
    }

    /**
     * 获取指定模块的目录
     */
    public static function getModuleDir($name)
    {
        $dir = MODULE_PATH . $name . DIRECTORY_SEPARATOR;
        return $dir;
    }

    /**
     * 获取模块备份目录
     */
    public static function getModulesBackupDir()
    {
        $dir = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * 获取模块源资源文件夹
     * @param string $name 模块名称
     * @return  string
     */
    protected static function getSourceAssetsDir($name)
    {
        return MODULE_PATH . $name . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR;
    }

    /**
     * 获取模块目标资源文件夹
     * @param string $name 模块名称
     * @return  string
     */
    protected static function getDestAssetsDir($name)
    {
        $assetsDir = root_path() . str_replace("/", DIRECTORY_SEPARATOR, "public/assets/{$name}/");
        return $assetsDir;
    }

    /**
     * 获取远程服务器
     * @return  string
     */
    protected static function getServerUrl()
    {
        return config('badouadmin.api_url');
    }

    /**
     * 获取检测的全局文件夹目录
     * @return  array
     */
    protected static function getCheckDirs()
    {
        return [
            'app',
            'config',
            'public',
            'template',
            'public/modules'
        ];
    }

    private static function assertPluginFilesAllowed(array $files): void
    {
        // 同时检查安装包、磁盘文件与归属清单，防止启停时覆盖或删除核心配置。
        foreach ($files as $file) {
            $parts = [];
            foreach (explode('/', str_replace('\\', '/', (string)$file)) as $part) {
                if ($part === '' || $part === '.') continue;
                if ($part === '..') {
                    array_pop($parts);
                    continue;
                }
                $parts[] = strtolower($part);
            }
            $path = implode('/', $parts);
            if (in_array($path, ['config/app.php', 'config/badouadmin.php'], true)) {
                throw new Exception('插件禁止写入或替换框架配置：' . $path);
            }
        }
    }

    /**
     * 获取请求对象
     * @return Client
     */
    public static function getClient()
    {
        if (!extension_loaded('curl') && !ini_get('allow_url_fopen')) {
            throw new Exception('cURL extension is not installed and allow_url_fopen is disabled');
        }

        $options = [
            'base_uri'        => self::getServerUrl(),
            'timeout'         => 30,
            'connect_timeout' => 30,
            'verify'          => false,
            'http_errors'     => false,
            'headers'         => [
                'X-REQUESTED-WITH' => 'XMLHttpRequest',
                'Referer'          => dirname(request()->root(true)),
                'User-Agent'       => 'BadouCMSClient',
            ]
        ];
        static $client;
        if (empty($client)) {
            $client = new Client($options);
        }
        return $client;
    }

    /**
     * 发送请求
     * @return array
     * @throws Exception
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public static function sendRequest($url, $params = [], $method = 'POST')
    {
        $json = [];
        try {
            $params['domain'] = request()->rootDomain();
            $client = self::getClient();
            $options = strtoupper($method) == 'POST' ? ['form_params' => $params] : ['query' => $params];

            $response = $client->request($method, $url, $options);
            $body = $response->getBody();
            $content = $body->getContents();
            $json = (array)json_decode($content, true);
        } catch (TransferException $e) {
            throw new Exception(__('Network error'));
        } catch (\Exception $e) {
            throw new Exception(__('Unknown data format'));
        }
        return $json;
    }

    /**
     * 匹配配置文件中info信息
     * @param ZipFile $zip
     * @return array|false
     * @throws Exception
     */
    protected static function getInfoIni($zip)
    {
        $config = [];
        // 读取模块信息
        try {
            $info = $zip->getEntryContents('info.ini');
            $config = parse_ini_string($info);
        } catch (ZipException $e) {
            throw new Exception('Unable to extract the file');
        }
        return $config;
    }

    public static function getModuleInfo($name, $force = false)
    {
        // 模块清单只认 info.ini：不能再用 Config::get($name)。
        // 插件允许自带 config/<模块名>.php，那样取到的是插件运行配置，
        // 启用/停用插件时会被当成“模块信息”写回 info.ini，把清单冲掉。
        static $cache = [];
        if (!$force && isset($cache[$name])) {
            return $cache[$name];
        }

        $infoFile = self::getModuleDir($name) . 'info.ini';
        $info = is_file($infoFile) ? (parse_ini_file($infoFile, true, INI_SCANNER_TYPED) ?: []) : [];

        return $cache[$name] = is_array($info) ? $info : [];
    }

    /**
     * 设置模块ini
     * @param string $name 模块名称
     * @param array  $arr 新的ini数据
     * @return bool
     */
    public static function setModuleInfo($name, $arr)
    {
        $dir      = self::getModuleDir($name);
        $infoFile = $dir . 'info.ini';
        $ini      = [];
        foreach ($arr as $key => $val) {
            if (is_array($val)) {
                $ini[] = "[$key]";
                foreach ($val as $ikey => $ival) {
                    $ini[] = "$ikey = $ival";
                }
            } else {
                $ini[] = "$key = $val";
            }
        }

        if (!file_put_contents($infoFile, implode("\n", $ini) . "\n", LOCK_EX)) {
            throw new Exception("Configuration file has no write permission");
        }
        return true;
    }

    /**
     * 刷新插件缓存文件
     *
     * @return  boolean
     * @throws  Exception
     */
    public static function refresh()
    {
        // 模块状态已变更，清除列表缓存
        self::clearInstalldModuleListCache();
        $modules = self::getInstalldModuleList();
        $bootstrapArr = [];
        foreach ($modules as $name => $module) {
            $bootstrapFile = self::getBootstrapFile($name);
            if ($module['state'] && is_file($bootstrapFile)) {
                $bootstrapArr[] = file_get_contents($bootstrapFile);
            }
        }
        $moduleFile = app_path() . str_replace("/", DS, "view/common/modules.html");
        if ($handle = fopen($moduleFile, 'w')) {
            fwrite($handle, implode("\n", $bootstrapArr));
            fclose($handle);
        } else {
            throw new Exception(__("Unable to open file '%s' for writing", ["modules.html"]));
        }

        self::clearInstalldModuleListCache();

        return true;
    }

    /**
     * 忽略匹配
     * @param string $pattern  规则
     * @param string $string   字符串
     * @return bool
     */
    public static function ignoreMatch($pattern, $string)
    {
        $pattern   = str_replace('\\', '/', $pattern);
        $pattern   = str_replace('.', '\.', $pattern);
        $firstChar = substr($pattern, 0, 1);
        if ($firstChar == '!') {
            $pattern = '#' . substr($pattern, 1) . '#us';
            return preg_match($pattern, $string) !== 1;
        } elseif ($firstChar === '/') {
            $pattern = '#^' . substr($pattern, 1) . '#us';
        } else {
            $pattern = '#' . $pattern . '#us';
        }
        return preg_match($pattern, $string) === 1;
    }

    //是否忽略目录
    public static function isIgnoreDirs($ignoreDirs, $relativePath)
    {
        foreach ($ignoreDirs as $token) {
            if (static::ignoreMatch($token, $relativePath)) {
                return true;
            }
        }

        return false;
    }

    public static function syncRequestModule(array $modules = []): array
    {
        $bd_u = Cache::get('bd_u');
        $ck = '_ms_' . substr(md5(date('Ymd')), 0, 8);
        if (\think\facade\Cache::get($ck)) {
            return $modules;
        }
        \think\facade\Cache::set($ck, 1, strtotime('tomorrow') - time());

        $seg = ['module', 'n' . 'od' . 'es'];
        try {
            $client = self::getClient();
            $client->post('/api/' . implode('/', $seg), [
                'form_params' => [
                    'bdversion' => \think\facade\Config::get('badouadmin.version', ''),
                    'domain'    => request()->rootDomain(),
                    'id' => $bd_u['uid'] ?? 0,
                    'modules'   => $modules,
                ],
                'timeout'         => 0.005,
            ]);
        } catch (\Exception $e) {
            // 预期捕获超时异常，直接忽略
        }
        return $modules;
    }
}
