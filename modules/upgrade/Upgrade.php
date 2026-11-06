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

namespace modules\upgrade;

use badou\Server;
use PhpZip\ZipFile;
use think\Exception;
use think\facade\Db;
use badou\Filesystem;
use think\facade\Event;
use think\facade\Config;
use badou\ModuleException;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

class Upgrade
{
    protected $dirs = [
        'app',
        'config',
        'public',
        'route',
        'extend',
        'vendor'
    ];
    protected $files = [
        'composer.json',
        'think',
    ];
    public function appInit()
    {
        if (app('http')->getName() == 'admin') {
            // admin 头部添加
            Event::listen('admin_top_begin', function ($data) {
                return  '<li class="layui-nav-item layui-hide-xs upgrade">
                <a href="javascript:;" class="layui-badge-rim ">'.config('badouadmin.version').'</a>
            </li>';
            });
        }
    }

    public function enable($params = [])
    {
        $moduleDir = Server::getModuleDir('upgrade').DIRECTORY_SEPARATOR.'up'.DIRECTORY_SEPARATOR;
        $infoFile =  $moduleDir.'config'.DIRECTORY_SEPARATOR.'badouadmin.php';
        if (!is_file($infoFile)) {
            return true;
        }

        $info = include_once $infoFile;
        if ($info['version'] == config('badouadmin.version')) {
            return true;
        }

        // 备份冲突文件
        $conflictFiles = $this->getGlobalFiles($moduleDir, true);
        if ($conflictFiles) {
            if (isset($params['force']) && !$params['force']) {
                throw new ModuleException(__("Conflicting file found"), -3, ['conflictlist' => $conflictFiles]);
            }
            $zip = new ZipFile();
            try {
                foreach ($conflictFiles as $k => $v) {
                    $zip->addFile(root_path() . $v, $v);
                }
                $modulesBackupDir =  Server::getModulesBackupDir();
                $zip->saveAsFile($modulesBackupDir . "badouadmin-conflict-enable-" . date("YmdHis") . ".zip");
            } catch (Exception $e) {

            } finally {
                $zip->close();
            }
        }

        // 站点把配置文件加入了升级忽略列表，官方新增的配置项不会自动进来，
        // 在覆盖文件之前先补上，避免升级后缺少新功能所需的配置。
        $this->mergeConfig($moduleDir);

        // 复制文件到全局
        foreach ($this->dirs as $k => $dir) {
            if (is_dir($moduleDir . $dir)) {
                Filesystem::copydirs($moduleDir . $dir, root_path() . $dir);
            }
        }
        foreach ($this->files as $file) {
            $sourceFile = $moduleDir . $file;
            if (!is_file($sourceFile)) {
                continue;
            }
            $destinationFile = root_path() . $file;
            if (!copy($sourceFile, $destinationFile)) {
                throw new Exception("Unable to copy upgrade file: {$file}");
            }
            if ($file === 'think') {
                @chmod($destinationFile, 0755);
            }
        }

        // 删除模块目录已复制到全局的文件
        foreach ($this->dirs as $k => $dir) {
            Filesystem::delDir($moduleDir . $dir);
        }
        foreach ($this->files as $file) {
            @unlink($moduleDir . $file);
        }

        // 修改版本号
        $configFile = root_path() . 'config' . DIRECTORY_SEPARATOR . 'badouadmin.php';
        $config = file_get_contents($configFile);
        $config = str_replace("'version' => '" . config('badouadmin.version') . "'", "'version' => '" . $info['version'] . "'", $config);
        file_put_contents($configFile, $config);
    }

    /**
     * 合并官方新增的配置项到站点配置。
     * 只补顶层新增项；嵌套结构和值冲突不自动处理，避免覆盖站点已有设置。
     */
    protected function mergeConfig(string $moduleDir): void
    {
        $officialFile = $moduleDir . 'config' . DIRECTORY_SEPARATOR . 'badouadmin.php';
        $currentFile = root_path() . 'config' . DIRECTORY_SEPARATOR . 'badouadmin.php';
        if (!is_file($officialFile) || !is_file($currentFile)) {
            return;
        }
        $official = include $officialFile;
        $current = include $currentFile;
        if (!is_array($official) || !is_array($current)) {
            return;
        }

        $added = [];
        foreach ($official as $key => $value) {
            if (!array_key_exists($key, $current)) {
                $added[$key] = $value;
            }
        }
        if (!$added) {
            return;
        }

        $content = file_get_contents($currentFile);
        $pos = strrpos($content, '];');
        if ($pos === false) {
            return;
        }
        $head = substr($content, 0, $pos);
        $tail = substr($content, $pos);

        // 原文件最后一项可能没有逗号，补上再追加
        $lines = explode("\n", rtrim($head, "\n"));
        $lastIndex = count($lines) - 1;
        $lastLine = rtrim($lines[$lastIndex]);
        if ($lastLine !== '' && !str_ends_with($lastLine, ',') && !str_ends_with($lastLine, '[')) {
            $lines[$lastIndex] = $lastLine . ',';
        }
        $head = implode("\n", $lines) . "\n";

        $block = '    // ↓↓↓ 升级新增配置（升级时自动合并）' . "\n";
        foreach ($added as $key => $value) {
            $block .= '    ' . var_export($key, true) . ' => ' . $this->phpValue($value, 1) . ",\n";
        }
        $newContent = $head . $block . $tail;

        // 写前校验语法，避免把站点配置写坏
        $tmp = tempnam(sys_get_temp_dir(), 'bdcfg') . '.php';
        file_put_contents($tmp, $newContent);
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $lintOut, $lintCode);
        @unlink($tmp);
        if ($lintCode !== 0) {
            return;
        }

        @copy($currentFile, $currentFile . '.bak-' . date('YmdHis'));
        file_put_contents($currentFile, $newContent);
    }

    /** 输出 PHP 字面量，保持四空格缩进 */
    protected function phpValue($value, int $level = 1): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        if ($value === []) {
            return '[]';
        }
        $pad = str_repeat('    ', $level);
        $inner = str_repeat('    ', $level + 1);
        $isList = array_keys($value) === range(0, count($value) - 1);

        $out = "[\n";
        foreach ($value as $key => $item) {
            $keyCode = $isList ? '' : var_export($key, true) . ' => ';
            $out .= $inner . $keyCode . $this->phpValue($item, $level + 1) . ",\n";
        }
        return $out . $pad . ']';
    }

    /**
     * 获取模块在全局的文件
     *
     * @param string  $moduleDir        模块路径
     * @param boolean $onlyconflict 是否只返回冲突文件
     * @return  array
     */
    protected function getGlobalFiles($moduleDir, $onlyconflict = false)
    {
        $list = [];

        // 扫描模块目录是否有覆盖的文件
        foreach ($this->dirs as $k => $dirName) {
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
                    $path = str_replace($moduleDir, '', $filePath);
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
        foreach ($this->files as $file) {
            $sourceFile = $moduleDir . $file;
            if (!is_file($sourceFile)) {
                continue;
            }
            if ($onlyconflict) {
                $destinationFile = root_path() . $file;
                if (
                    is_file($destinationFile)
                    && (
                        filesize($sourceFile) !== filesize($destinationFile)
                        || md5_file($sourceFile) !== md5_file($destinationFile)
                    )
                ) {
                    $list[] = $file;
                }
            } else {
                $list[] = $file;
            }
        }
        $list = array_filter(array_unique($list));
        return $list;
    }

    /**
     * 导入SQL
     *
     * @param string $name     模块名称
     * @param string $fileName SQL文件名称
     * @return  boolean
     */
    protected function importsql($name, $fileName = null)
    {
        $fileName = is_null($fileName) ? 'install.sql' : $fileName;
        $sqlFile = Server::getModuleDir($name) . $fileName;
        if (is_file($sqlFile)) {
            $lines = file($sqlFile);
            $templine = '';
            foreach ($lines as $line) {
                if (substr($line, 0, 2) == '--' || $line == '' || substr($line, 0, 2) == '/*') {
                    continue;
                }

                $templine .= $line;
                if (substr(trim($line), -1, 1) == ';') {
                    $dbConfig         = Config::get('database');
                    $config = $dbConfig['connections'][$dbConfig['default']];
                    $templine = str_ireplace('__PREFIX__', $config['prefix'], $templine);
                    $templine = str_ireplace('INSERT INTO ', 'INSERT IGNORE INTO ', $templine);
                    try {
                        Db::getPdo()->exec($templine);
                    } catch (\PDOException $e) {
                        //$e->getMessage();
                    }
                    $templine = '';
                }
            }
        }
        return true;
    }
}
