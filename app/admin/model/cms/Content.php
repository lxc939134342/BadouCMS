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

namespace app\admin\model\cms;

use think\Model;
use think\facade\Db;
use think\facade\Cache;

/**
 * Content
 */
class Content extends Model
{
    // 表名
    protected $name = 'cms_content';

    // 自动写入时间戳字段
    protected $autoWriteTimestamp = true;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected function init(): void
    {
        parent::init();
        \think\facade\Event::listen('app\admin\model\cms\Content.BeforeWrite', [self::class, '_onBeforeWrite']);
        \think\facade\Event::listen('app\admin\model\cms\Content.AfterWrite', [self::class, '_onAfterWrite']);
        \think\facade\Event::listen('app\admin\model\cms\Content.AfterDelete', [self::class, '_onAfterDelete']);
    }
    // 模型事件
    public static function _onBeforeWrite($model)
    {
        if (empty($model->description) && !empty($model->content)) {
            $model->description = self::extractDescription($model->content);
        }

        if (empty($model->ico) && !empty($model->content)) {
            $model->ico = self::extractThumbnail($model->content);
        }
    }

    public static function _onAfterWrite($model)
    {
        // 清除缓存
        Cache::tag('cms_cache')->clear();
    }

    public static function _onAfterDelete($model)
    {
        $data = $model->getData();
        Db::name('cms_content_ext')->where('contentid', $data['id'])->delete();
        // 清除缓存
        Cache::tag('cms_cache')->clear();
    }


    public function contentsort()
    {
        return $this->belongsTo(ContentSort::class, 'scode', 'scode');
    }

    public function getPicstitleAttr($value, $data)
    {
        if (!$value) {
            return '';
        }
        $value = explode(',', $value);
        if (!$value) {
            return '';
        }

        return json_encode($value);
    }

    public function setPicstitleAttr($value, $data)
    {
        if (!$value) {
            return '';
        }
        // 如果是JSON字符串，先解析为数组
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $value = $decoded;
            } else {
                return '';
            }
        }
        if (!is_array($value)) {
            return '';
        }
        // 过滤掉空值
        $value = array_filter($value, function ($item) {
            return $item !== '' && $item !== null;
        });
        return implode(',', $value);
    }

    // 检查自定义URL名称
    public function checkFilename($filename, $where = [])
    {
        $base = $filename;

        $exists = $this->field('id')
            ->where('filename', $filename)
            ->where($where)
            ->count();

        if (!$exists) {
            return $filename;
        }

        do {
            $filename = $base . '-' . mt_rand(1, 100);
            $exists = $this->field('id')
                ->where('filename', $filename)
                ->where($where)
                ->count();
        } while ($exists);

        return $filename;
    }

    /**
     * 生成一个唯一的aucode
     * @return string
     */
    public function getUniqueAucode(): string
    {
        // 跳过 0 和 NULL，找真正有效的最大 aucode
        $aucode = $this->where('aucode', '>', 0)->order('aucode', 'desc')->value('aucode');
        if (!$aucode) {
            $aucode = 0;
        }
        do {
            $aucode = (int)$aucode + 1;
            $exists = $this->where('aucode', $aucode)->count();
        } while ($exists);

        return $aucode;
    }

    /**
     * 复制内容
     * @param mixed $ids
     * @param mixed $scode
     * @return int|string
     */
    public function copyContent($ids, $scode): int|string
    {
        $mcode = ContentSort::where('scode', $scode)->value('mcode');
        // 查找出要复制的主内容
        $data = $this->where('id', 'in', $ids)->select();
        $result = 0;
        foreach ($data as $key => $value) {
            if ($mcode != ContentSort::where('scode', $value['scode'])->value('mcode')) {
                continue;
            }
            // toArray() 会把日期转成字符串便于插入，但也会触发 picstitle 的获取器（输出 JSON 串）；
            // 下面用 insertGetId 插入走的是查询构造器，不会触发修改器还原，JSON 会原样写进库，
            // 导致复制出的记录图题变成转义字符。这里单独取回原始值。
            $picstitle = $value->getData('picstitle');
            $value = $value->toArray();
            $value['picstitle'] = $picstitle;
            // 查找扩展内容
            $extdata = Db::name('cms_content_ext')
                ->where('contentid', $value['id'])
                ->find();

            // 去除主键并修改栏目
            unset($value['id']);
            $value['scode'] = $scode;
            $value['aucode'] = $this->getUniqueAucode();
            $value['date'] = date('Y-m-d H:i:s');
            $value['create_time'] = date('Y-m-d H:i:s');
            $value['update_time'] = date('Y-m-d H:i:s');
            //插入主内容
            $id = $this->insertGetId($value);

            // 插入扩展内容
            if ($id && $extdata) {
                unset($extdata['extid']);
                $extdata['contentid'] = $id;
                $result = Db::name('cms_content_ext')->insert($extdata);
            } else {
                $result = $id;
            }
        }

        Cache::tag('cms_cache')->clear();
        return $result;
    }

    // 修改文章
    public function moveContent($id, $scode)
    {
        $result = 0;
        $mcode = ContentSort::where('scode', $scode)->value('mcode');
        $res = $this->where('id', 'in', $id)->select();
        foreach ($res as $item) {
            if ($mcode != ContentSort::where('scode', $item['scode'])->value('mcode')) {
                continue;
            }
            $item->scode = $scode;
            $item->save();
            $result++;
        }
        return $result;
    }

    /**
     * 自动提取描述
     * @param string $content 内容
     * @return string
     */
    public static function extractDescription($content)
    {
        if (!$content) {
            return '';
        }
        return escape_string(clear_html_blank(substr_both(strip_tags($content), 0, 150)));
    }

    /**
     * 自动提取缩略图
     * @param string $content 内容
     * @return string
     */
    public static function extractThumbnail($content)
    {
        if (!$content) {
            return '';
        }

        if (preg_match('/<img\s+.*?src=\s?[\'|\"](.*?(\.gif|\.jpg|\.png|\.jpeg))[\'|\"].*?[\/]?>/i', decode_string($content), $srcs) && isset($srcs[1])) {
            return $srcs[1];
        }

        return '';
    }
}
