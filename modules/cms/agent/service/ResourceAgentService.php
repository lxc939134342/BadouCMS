<?php

namespace modules\cms\agent\service;

use app\admin\model\cms\{Area, Content, ContentExt, ContentSort, Models, Extfield, Slide, Link, Tags, Label, Message, MemberComment};
use app\common\agent\AgentContext;

/** 后台独立资源的白名单操作，共用语言隔离、版本检查和模型事件。 */
class ResourceAgentService extends CmsAgentService
{
    public const RESOURCES = [
        'slide' => [Slide::class, '轮播图', 'cms.slide', true, ['gid' => 0, 'pic' => 100, 'link' => 100, 'title' => 50, 'subtitle' => 100, 'sorting' => 0]],
        'link' => [Link::class, '友情链接', 'cms.link', true, ['gid' => 0, 'name' => 50, 'link' => 100, 'logo' => 100, 'sorting' => 0]],
        'tag' => [Tags::class, '标签', 'cms.tags', true, ['name' => 50, 'link' => 200]],
        'label' => [Label::class, '自定义标签', 'cms.label', true, ['name' => 100, 'value' => 100000, 'type' => 3, 'description' => 30, 'sorting' => 0]],
        'area' => [Area::class, '语言区域', 'cms.area', false, ['acode' => 20, 'pcode' => 20, 'name' => 50, 'domain' => 100, 'is_default' => 0, 'status' => 0]],
        'model' => [Models::class, '内容模型', 'cms.models', false, ['name' => 50, 'type' => 0, 'urlname' => 100, 'listtpl' => 50, 'contenttpl' => 50, 'status' => 0]],
        'extfield' => [Extfield::class, '模型扩展字段', 'cms.extfield', false, ['mcode' => 20, 'name' => 30, 'type' => 5, 'value' => 500, 'description' => 30, 'sorting' => 0]],
        'message' => [Message::class, '留言', 'cms.message', true, ['contacts' => 10, 'mobile' => 12, 'content' => 500, 'recontent' => 500, 'status' => 0]],
        'comment' => [MemberComment::class, '会员评论', 'cms.member_comment', false, ['status' => 0]],
        'article' => [Content::class, '文章', 'cms.content', true, ['title' => 100, 'subtitle' => 100, 'titlecolor' => 7, 'filename' => 50, 'author' => 30, 'source' => 30, 'outlink' => 100, 'date' => 30, 'ico' => 100, 'pics' => 1000, 'tags' => 500, 'enclosure' => 100, 'keywords' => 200, 'description' => 500, 'content' => 100000, 'sorting' => 0, 'status' => 0, 'istop' => 0, 'isrecommend' => 0, 'isheadline' => 0, 'gtype' => 0, 'gid' => 20, 'gnote' => 100, 'custom_tpl' => 255]],
        'single' => [Content::class, '单页', 'cms.single', true, ['title' => 100, 'subtitle' => 100, 'author' => 30, 'source' => 30, 'ico' => 100, 'pics' => 1000, 'keywords' => 200, 'description' => 500, 'content' => 100000, 'status' => 0, 'custom_tpl' => 255]],
        'category' => [ContentSort::class, '栏目', 'cms.content_sort', true, []],
    ];

    public function run(AgentContext $context, string $resource, string $action, array $input): array
    {
        [$class, $label, $node, $localized, $fields] = self::RESOURCES[$resource];
        $permission = ['search' => 'index', 'read' => 'index', 'create' => 'add', 'update' => 'edit', 'delete' => 'del'][$action];
        if ($resource === 'comment' && $action === 'update') $permission = 'review';
        $this->permit($context, $node . '/' . $permission);
        $this->fields($input, ['id', 'language', 'snapshot', 'fields', 'keyword', 'page', 'limit']);
        $language = $localized ? $this->language(isset($input['language']) ? (string)$input['language'] : null) : null;
        $query = $this->query($resource, $language);
        if ($action === 'search') {
            $keyword = $this->text($input['keyword'] ?? '', '关键词', 100);
            $searchField = ['article' => 'title', 'single' => 'title', 'slide' => 'title', 'message' => 'content', 'comment' => 'comment', 'extfield' => 'description'][$resource] ?? 'name';
            if ($keyword !== '') $query->whereLike($searchField, '%' . addcslashes($keyword, '%_\\') . '%');
            $total = (clone $query)->count();
            $limit = max(1, min(50, (int)($input['limit'] ?? 20)));
            $rows = $query->order('id', 'desc')->page(max(1, (int)($input['page'] ?? 1)), $limit)->select();
            return ['language' => $language, 'total' => $total, 'rows' => array_map(fn ($row) => $this->publicRow($row), $rows->all()), 'editable_fields' => $fields];
        }
        if ($action === 'read') {
            $row = $query->where('id', (int)($input['id'] ?? 0))->find();
            if (!$row) throw new \DomainException($label . '不存在或不属于当前语言');
            return ['language' => $language, 'row' => $this->publicRow($row), 'snapshot' => $this->snapshot($row), 'editable_fields' => $fields];
        }
        if ($localized && !isset($input['language'])) throw new \DomainException('请传入读取结果的 language');
        return $this->write($context, function () use ($context, $resource, $action, $input, $class, $label, $language, $fields): array {
            $row = $action === 'create' ? new $class() : $this->query($resource, $language)->where('id', (int)($input['id'] ?? 0))->find();
            if (!$row) throw new \DomainException($label . '不存在或不属于当前语言');
            if ($action !== 'create' && !hash_equals($this->snapshot($row), (string)($input['snapshot'] ?? ''))) throw new \DomainException('记录已变化，请重新读取并确认');
            if ($action === 'delete') {
                $this->guardDelete($resource, $row);
                if (in_array($resource, ['article', 'single'], true)) ContentExt::where('contentid', $row->id)->delete();
                if ($resource === 'category') {
                    foreach (Content::where('scode', $row->scode)->select() as $content) ContentExt::where('contentid', $content->id)->delete();
                }
                $id = (int)$row->id;
                $row->delete();
                if ($resource === 'extfield') \think\facade\Db::connect()->getSchemaInfo(\badou\TableManager::tableName('cms_content_ext'), true);
                return ['id' => $id, 'deleted' => true];
            }
            $data = $input['fields'] ?? [];
            if (!is_array($data) || array_is_list($data) || $data === []) throw new \DomainException('fields 必须是非空字段对象');
            $this->fields($data, array_keys($fields));
            foreach ($data as $field => &$value) {
                if ($fields[$field] === 0) {
                    if (!is_int($value) && !is_bool($value)) throw new \DomainException($field . '必须为整数');
                    $value = (int)$value;
                    $max = in_array($field, ['status', 'is_default', 'istop', 'isrecommend', 'isheadline'], true) ? 1 : 65535;
                    if ($value < 0 || $value > $max) throw new \DomainException($field . '超出范围');
                } else $value = $this->text($value, $field, $fields[$field], in_array($field, ['name', 'title', 'acode', 'mcode'], true), html: in_array($field, ['content', 'value'], true));
            }
            unset($value);
            $this->validateData($resource, $row, $data, $action === 'create');
            if ($action === 'create') {
                foreach ($fields as $field => $length) $data += [$field => $length === 0 ? 0 : ''];
                if ($resource !== 'extfield') $data['create_user'] = (string)$context->auth->username;
                if ($language !== null) $data['acode'] = $language;
                if ($resource === 'model') $data += ['mcode' => get_auto_code((new Models())->getLastCode()), 'issystem' => 0];
                if ($resource === 'message') $data += ['uid' => 0, 'user_ip' => '', 'user_os' => '', 'user_bs' => ''];
            }
            if ($resource !== 'extfield') $data['update_user'] = (string)$context->auth->username;
            $row->save($data);
            if ($resource === 'extfield') \think\facade\Db::connect()->getSchemaInfo(\badou\TableManager::tableName('cms_content_ext'), true);
            return ['id' => (int)$row->id, 'language' => $language, 'saved' => true, 'snapshot' => $this->snapshot($row)];
        });
    }

    private function query(string $resource, ?string $language)
    {
        $class = self::RESOURCES[$resource][0];
        $query = $class::where([]);
        if ($language !== null) $query->where('acode', $language);
        if (in_array($resource, ['article', 'single'], true)) {
            $mcodes = Models::where('type', $resource === 'single' ? 1 : 2)->column('mcode');
            $query->whereIn('scode', ContentSort::whereIn('mcode', $mcodes)->column('scode'));
        }
        if ($resource === 'comment') $query->whereIn('contentid', Content::where('acode', $this->language())->column('id'));
        return $query;
    }

    private function snapshot($row): string
    {
        $data = $row->getData();
        foreach ($data as &$value) {
            if ($value instanceof \DateTimeInterface) $value = $value->format('Y-m-d H:i:s.uP');
            elseif ($value instanceof \Stringable) $value = (string)$value;
        }
        unset($value);
        ksort($data);
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function publicRow($row): array
    {
        $data = $row->getData();
        if (isset($data['content']) && mb_strlen($data['content']) > 12000) {
            $data['content'] = mb_substr($data['content'], 0, 12000);
            $data['content_truncated'] = true;
        }
        return $data;
    }

    private function guardDelete(string $resource, $row): void
    {
        if ($resource === 'model' && ((int)$row->issystem === 1 || ContentSort::where('mcode', $row->mcode)->count() || Extfield::where('mcode', $row->mcode)->count())) throw new \DomainException('系统模型或仍有关联栏目、扩展字段的模型不能删除');
        if ($resource === 'category') {
            if (ContentSort::where('pcode', $row->scode)->count()) throw new \DomainException('请先删除子栏目');
            if (Content::where('scode', $row->scode)->count() && (int)Models::where('mcode', $row->mcode)->value('type') !== 1) throw new \DomainException('请先删除栏目内容');
            if (Content::where('subscode', $row->scode)->count()) throw new \DomainException('栏目仍被内容副栏目引用');
        }
        if ($resource === 'comment' && MemberComment::where('pid', $row->id)->count()) throw new \DomainException('请先删除评论回复');
    }

    private function validateData(string $resource, $row, array $data, bool $create): void
    {
        $merged = $data + $row->getData();
        foreach (($create ? ['slide' => ['pic'], 'link' => ['name', 'link'], 'tag' => ['name'], 'label' => ['name', 'type'], 'area' => ['acode', 'name'], 'model' => ['name', 'type'], 'extfield' => ['name', 'mcode', 'type', 'description'], 'message' => ['content']][$resource] ?? [] : []) as $field) {
            if (!isset($data[$field]) || $data[$field] === '') throw new \DomainException('请填写' . $field);
        }
        if ($resource === 'model' && isset($data['type'])) {
            if (!in_array($data['type'], [1, 2], true)) throw new \DomainException('模型类型只能为 1 单页或 2 列表');
            if (!$create && (int)$row->type !== $data['type'] && ContentSort::where('mcode', $row->mcode)->count()) throw new \DomainException('已有栏目使用该模型，不能改变类型');
        }
        if ($resource === 'area') {
            if (isset($data['acode']) && (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $data['acode']) || (!$create && $data['acode'] !== $row->acode))) throw new \DomainException('语言编码格式错误或试图修改已有编码');
            if (isset($data['acode']) && Area::where('acode', $data['acode'])->where('id', '<>', (int)$row->id)->count()) throw new \DomainException('语言编码已存在');
            if (!$create && (int)$row->is_default === 1 && (($data['status'] ?? 1) === 0 || ($data['is_default'] ?? 1) === 0)) throw new \DomainException('请先将其他启用语言设为默认语言');
            if (!empty($data['is_default']) && (int)($merged['status'] ?? 1) !== 1) throw new \DomainException('默认语言必须启用');
            if (!empty($data['pcode']) && $data['pcode'] !== '0') throw new \DomainException('语言区域使用顶级 pcode=0');
        }
        if ($resource === 'extfield') {
            if (!preg_match('/^ext_[a-z][a-z0-9_]*$/D', $merged['name'] ?? '') || !Models::where('mcode', $merged['mcode'] ?? '')->find()) throw new \DomainException('扩展字段名需以 ext_ 开头，且模型必须存在');
            if (!isset((new Extfield())->typeList()[$merged['type'] ?? ''])) throw new \DomainException('扩展字段类型无效');
            if (!$create && (isset($data['name']) && $data['name'] !== $row->name || isset($data['type']) && $data['type'] !== $row->type || isset($data['mcode']) && $data['mcode'] !== $row->mcode)) throw new \DomainException('已有扩展字段只修改描述、选项和排序，保留物理字段结构');
        }
        if ($resource === 'label' && (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $merged['name'] ?? '') || !isset((new Label())->typeList()[$merged['type'] ?? '']))) throw new \DomainException('自定义标签名称或类型无效');
        if (in_array($resource, ['label', 'tag', 'model'], true) && isset($data['name'])) {
            $query = $this->query($resource, self::RESOURCES[$resource][3] ? $this->language() : null)->where('name', $data['name'])->where('id', '<>', (int)$row->id);
            if ($query->count()) throw new \DomainException('名称已存在，请确认已有记录');
        }
        if (isset($data['gtype']) && !in_array($data['gtype'], [1, 2, 3, 4], true)) throw new \DomainException('会员权限类型必须为 1 至 4');
        if (!empty($data['gid']) && !\app\admin\model\UserLevel::where('gcode', $data['gid'])->where('status', 1)->find()) throw new \DomainException('会员等级不存在或未启用');
        if (!empty($data['titlecolor']) && !preg_match('/^#[0-9a-fA-F]{6}$/D', $data['titlecolor'])) throw new \DomainException('标题颜色需使用 #RRGGBB');
        foreach (['link', 'outlink', 'domain'] as $field) {
            if (!empty($data[$field]) && preg_match('/^(?:javascript|data|vbscript):/i', $data[$field])) throw new \DomainException('不支持该链接协议');
        }
        foreach (['listtpl', 'contenttpl', 'custom_tpl'] as $field) {
            if (!empty($data[$field]) && (!preg_match('/^[a-zA-Z0-9_\/.-]+\.html$/D', $data[$field]) || str_contains($data[$field], '..'))) throw new \DomainException('模板路径格式错误');
        }
        if (!empty($data['filename']) && (!preg_match('/^[a-zA-Z0-9_-]+$/D', $data['filename']) || Content::where('filename', $data['filename'])->where('acode', $row->acode)->where('id', '<>', $row->id)->count())) throw new \DomainException('URL 名称格式错误或重复');
        if (isset($data['date']) && strtotime($data['date']) === false) throw new \DomainException('日期格式错误');
    }
}
