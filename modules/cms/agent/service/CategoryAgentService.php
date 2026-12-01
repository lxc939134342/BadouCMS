<?php

namespace modules\cms\agent\service;

use app\admin\model\cms\{Content, ContentSort, Models};
use app\admin\validate\cms\ContentSort as CategoryValidate;
use app\common\agent\AgentContext;
use app\admin\model\UserLevel;
use think\facade\Db;

class CategoryAgentService extends CmsAgentService
{
    /** 与栏目编辑表单一致；系统编号、语言和审计字段由服务端管理。 */
    public const EDITABLE_FIELDS = [
        'name' => ['栏目名称', 100], 'aucode' => ['通用编码', 100], 'filename' => ['URL 名称', 30],
        'pcode' => ['父栏目编号', 20], 'mcode' => ['内容模型编号', 20],
        'listtpl' => ['列表页模板', 50], 'contenttpl' => ['详情页模板', 50],
        'subname' => ['栏目副名称', 200], 'outlink' => ['跳转链接', 100],
        'ico' => ['缩略图地址', 100], 'pic' => ['大图地址', 100],
        'title' => ['SEO 标题', 100], 'keywords' => ['SEO 关键词', 200], 'description' => ['SEO 描述', 500],
        'def1' => ['栏目描述1', 1000], 'def2' => ['栏目描述2', 1000], 'def3' => ['栏目描述3', 1000],
        'status' => ['状态（1 显示、0 隐藏）', 1], 'sorting' => ['排序', 10],
        'gid' => ['会员等级编码', 20], 'gtype' => ['权限类型（1 小于、2 小于等于、3 等于、4 大于等于、5 大于）', 1],
        'gnote' => ['权限不足提示', 100],
    ];

    public function read(AgentContext $context, string $scode): array
    {
        $this->permit($context, 'cms.content_sort/index');
        $language = $this->language();
        $row = ContentSort::where('acode', $language)->where('scode', $scode)->find();
        if (!$row) throw new \DomainException('栏目不存在或不在当前后台语言下');
        $levels = (new UserLevel())->getLevelList();
        return ['language' => $language, 'scode' => (string)$row->scode, 'id' => (int)$row->id,
            'values' => array_intersect_key($row->getData(), self::EDITABLE_FIELDS),
            'editable_fields' => self::EDITABLE_FIELDS, 'snapshot' => $this->snapshot($row->getData()),
            'member_levels' => array_map(static fn ($level) => $level->getData(), $levels->all())];
    }

    /** 审批前只读校验，执行时在写入锁内重新检查版本和关联，避免覆盖他人修改。 */
    public function prepareUpdate(AgentContext $context, array $input): array
    {
        $this->permit($context, 'cms.content_sort/index', 'cms.content_sort/edit');
        $this->fields($input, array_merge(['language', 'scode', 'snapshot'], array_keys(self::EDITABLE_FIELDS)));
        $language = $this->language((string)($input['language'] ?? ''));
        $scode = $this->text($input['scode'] ?? '', '栏目编号', 20, true);
        $row = ContentSort::where('acode', $language)->where('scode', $scode)->find();
        if (!$row) throw new \DomainException('栏目不存在或不在当前后台语言下');
        $before = $row->getData();
        $snapshot = $input['snapshot'] ?? '';
        if (!is_string($snapshot) || !hash_equals($this->snapshot($before), $snapshot)) {
            throw new \DomainException('栏目已变化，请重新读取栏目详情后提交修改');
        }
        // 工具 SDK 会把省略的可选参数补成 null；null 表示不修改，空字符串才表示清空。
        $changes = array_filter(array_intersect_key($input, self::EDITABLE_FIELDS), static fn ($value) => $value !== null);
        if ($changes === []) throw new \DomainException('请至少提供一个需要修改的栏目字段');
        $data = [];
        foreach ($changes as $field => $value) {
            [$label, $length] = self::EDITABLE_FIELDS[$field];
            if (in_array($field, ['status', 'sorting', 'gid', 'gtype'], true) && is_int($value)) $value = (string)$value;
            if (in_array($field, ['outlink', 'ico', 'pic'], true)
                && is_string($value) && preg_match('/^\s*([a-z][a-z0-9+.-]*):/i', $value, $scheme)
                && !in_array(strtolower($scheme[1]), $field === 'outlink' ? ['http', 'https', 'mailto', 'tel'] : ['http', 'https'], true)) {
                throw new \DomainException($label . '不支持该地址协议');
            }
            $data[$field] = $this->text($value, $label, $length, $field === 'name', in_array($field, ['def1', 'def2', 'def3'], true));
        }
        foreach (['aucode' => '/^[a-z0-9_]+$/D', 'filename' => '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/D'] as $field => $pattern) {
            if (isset($data[$field]) && $data[$field] !== '' && !preg_match($pattern, $data[$field])) {
                throw new \DomainException(self::EDITABLE_FIELDS[$field][0] . '需使用小写英文、数字及允许的连接符');
            }
            if (isset($data[$field]) && $data[$field] !== '' && ContentSort::where('acode', $language)
                ->where($field, $data[$field])->where('id', '<>', $row->id)->find()) {
                throw new \DomainException(self::EDITABLE_FIELDS[$field][0] . '已被当前语言的其他栏目使用');
            }
        }
        foreach (['listtpl', 'contenttpl'] as $field) {
            if (isset($data[$field]) && $data[$field] !== ''
                && (!preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_\/-]*\.html$/D', $data[$field]) || str_contains($data[$field], '..'))) {
                throw new \DomainException('模板名称需为相对路径的 HTML 文件');
            }
        }
        if (isset($data['status']) && !in_array($data['status'], ['0', '1'], true)) throw new \DomainException('栏目状态只能为 0 或 1');
        if (isset($data['sorting']) && (!ctype_digit($data['sorting']) || (float)$data['sorting'] > 4294967295)) throw new \DomainException('排序需为非负整数');
        if (isset($data['gtype']) && !in_array($data['gtype'], ['', '1', '2', '3', '4', '5'], true)) throw new \DomainException('权限类型只能为 1 至 5，或留空');
        if (isset($data['gid']) && $data['gid'] !== '' && $data['gid'] !== '0'
            && !UserLevel::where('gcode', $data['gid'])->where('status', 1)->find()) throw new \DomainException('会员等级不存在或未启用，请使用详情中返回的等级编码');
        if (isset($data['pcode'])) {
            $parentCode = $data['pcode'];
            $visited = [$scode];
            while ($parentCode !== '0') {
                if (in_array($parentCode, $visited, true)) throw new \DomainException('父栏目不能是自身或子栏目，栏目层级不能形成循环');
                $visited[] = $parentCode;
                $parent = ContentSort::where('acode', $language)->where('scode', $parentCode)->find();
                if (!$parent) throw new \DomainException('父栏目不存在或不在当前语言下');
                $parentCode = (string)$parent->pcode;
            }
        }
        $model = Models::where('mcode', $data['mcode'] ?? $row->mcode)->find();
        if (isset($data['mcode']) && (!$model || (int)$model->status !== 1)) throw new \DomainException('请选择已启用的内容模型');
        if ($model && (int)$model->type === 1) {
            $contents = Content::where('scode', $scode)->count();
            if ((string)$model->mcode !== (string)$row->mcode && $contents > 1) throw new \DomainException('栏目有多条内容，不能直接切换为单页模型');
            // 原单页缺少正文时，任意字段修改也可能触发模型补建单页，必须检查额外权限。
            if ($contents === 0) $this->permit($context, 'cms.single/add');
        }
        (new CategoryValidate())->check(array_replace($before, $data));
        return ['row' => $row, 'before' => $before, 'data' => $data];
    }

    public function approvalDisplay(AgentContext $context, array $input): array
    {
        $prepared = $this->prepareUpdate($context, $input);
        $changes = [];
        foreach ($prepared['data'] as $field => $value) {
            $changes[] = ['label' => self::EDITABLE_FIELDS[$field][0], 'before' => $prepared['before'][$field], 'after' => $value];
        }
        return ['title' => '修改栏目：' . $prepared['before']['name'], 'changes' => $changes];
    }

    public function update(AgentContext $context, array $input): array
    {
        $this->prepareUpdate($context, $input);
        return $this->write($context, function () use ($context, $input): array {
            $prepared = $this->prepareUpdate($context, $input);
            $row = $prepared['row'];
            $data = $prepared['data'];
            $oldContentIds = Content::where('scode', $row->scode)->column('id');
            try {
                if ($row->save($data + ['update_user' => (string)$context->auth->username]) === false) {
                    throw new \DomainException('栏目修改未保存，请重新读取后再试');
                }
            } catch (\Throwable $e) {
                // MyISAM 无事务回滚；恢复原栏目，并清理模型事件新建的占位单页。
                ContentSort::where('id', $row->id)->update($prepared['before']);
                $newContents = Content::where('scode', $prepared['before']['scode']);
                if ($oldContentIds !== []) $newContents->whereNotIn('id', $oldContentIds);
                $newContents->delete();
                throw $e;
            }
            return ['id' => (int)$row->id, 'scode' => (string)$row->scode, 'language' => (string)$row->acode,
                'updated' => true, 'changed_fields' => array_keys($data),
                'values' => array_intersect_key($row->getData(), self::EDITABLE_FIELDS)];
        });
    }

    private function snapshot(array $data): string
    {
        foreach ($data as &$value) {
            if ($value instanceof \DateTimeInterface) $value = $value->format('Y-m-d H:i:s.uP');
            elseif ($value instanceof \Stringable) $value = (string)$value;
        }
        unset($value);
        ksort($data);
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function search(string $keyword = '', int $limit = 20): array
    {
        $query = ContentSort::where('acode', $this->language());
        if ($keyword !== '') $query->whereLike('name', '%' . addcslashes($keyword, '%_\\') . '%');
        $total = (clone $query)->count();
        $rows = $query->field('id,scode,pcode,mcode,name,status,aucode,filename')->order('sorting,id')
            ->limit(max(1, min(50, $limit)))->select();
        $categories = array_map(static fn ($row) => $row->getData(), $rows->all());
        $models = Models::where('status', 1)->field('mcode,name,type')->select();
        return ['language' => get_backend_lang(), 'total' => $total, 'categories' => $categories,
            'models' => array_map(static fn ($row) => $row->getData(), $models->all()), 'has_more' => $total > count($categories)];
    }

    public function create(AgentContext $context, array $input): array
    {
        $this->permit($context, 'cms.content_sort/add');
        $this->fields($input, ['language', 'name', 'mcode', 'pcode', 'aucode', 'filename', 'listtpl', 'contenttpl', 'description']);
        $identifiers = $this->identifiers($input);
        $name = $this->text($input['name'] ?? '', '栏目名称', 100, true);
        $mcode = (string)($input['mcode'] ?? '');
        $pcode = (string)($input['pcode'] ?? '0');
        $language = $this->language((string)($input['language'] ?? ''));
        $model = Models::where('mcode', $mcode)->where('status', 1)->find();
        if (!$model) throw new \DomainException('请选择已启用的内容模型');
        if ((int)$model->type === 1) $this->permit($context, 'cms.single/add');
        if ($pcode !== '0' && !ContentSort::where('acode', $language)->where('scode', $pcode)->find()) {
            throw new \DomainException('父栏目不存在或不在当前语言下');
        }
        $data = array_fill_keys(['listtpl', 'contenttpl', 'subname', 'filename', 'outlink', 'ico', 'pic', 'title', 'keywords', 'description', 'def1', 'def2', 'def3', 'gnote', 'aucode'], '');
        $data = array_replace($data, $identifiers);
        foreach (['listtpl' => 50, 'contenttpl' => 50, 'description' => 500] as $field => $length) {
            $data[$field] = $this->text($input[$field] ?? ($field === 'description' ? '' : (string)$model->$field), $field, $length);
        }
        foreach (['listtpl', 'contenttpl'] as $field) {
            if ($data[$field] !== '' && (!preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_\/-]*\.html$/D', $data[$field]) || str_contains($data[$field], '..'))) {
                throw new \DomainException('模板名称需为相对路径的 HTML 文件');
            }
        }
        $data += ['acode' => $language, 'name' => $name, 'mcode' => $mcode, 'pcode' => $pcode,
            'status' => 1, 'sorting' => 255, 'gid' => '', 'gtype' => 4,
            'create_user' => (string)$context->auth->username, 'update_user' => (string)$context->auth->username];
        return $this->write($context, function () use ($data): array {
            $category = new ContentSort();
            $data['scode'] = get_auto_code($category->getLastCode());
            if (ContentSort::where('acode', $data['acode'])->where('filename', $data['filename'])->find()) {
                throw new \DomainException('URL 名称已存在，请使用其他英文名称或添加编号后重新提交');
            }
            (new CategoryValidate())->check($data);
            try {
                $category->save($data);
            } catch (\Throwable $e) {
                // 模型事件可能已经生成单页；失败时清理本次新栏目及其占位内容。
                if ($category->id) {
                    Content::where('scode', $data['scode'])->delete();
                    Db::name('cms_content_sort')->where('id', $category->id)->delete();
                }
                throw $e;
            }
            return ['id' => (int)$category->id, 'scode' => $data['scode'], 'name' => $data['name'],
                'aucode' => $data['aucode'], 'filename' => $data['filename'], 'language' => $data['acode'], 'created' => true];
        });
    }

    /** 英文名称由 Agent 在审批前生成，服务端不能静默落库为空或用拼音替代翻译。 */
    public function identifiers(array $input): array
    {
        $aucode = $this->text($input['aucode'] ?? '', '英文通用编码', 100, true);
        $filename = $this->text($input['filename'] ?? '', '英文 URL 名称', 30, true);
        if (!preg_match('/^[a-z0-9_]+$/D', $aucode)) {
            throw new \DomainException('通用编码只允许小写英文字母、数字和下划线，请根据栏目名生成英文编码');
        }
        if (!preg_match('/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/D', $filename)) {
            throw new \DomainException('URL 名称需为英文短名称，仅允许小写字母、数字、连字符和下划线');
        }
        return ['aucode' => $aucode, 'filename' => $filename];
    }
}
