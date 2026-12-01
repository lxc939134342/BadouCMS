<?php

namespace modules\cms\agent\service;

use app\admin\model\Config;
use app\admin\model\cms\{Content, ContentExt, ContentSort, Models, Extfield, Form, FormData, Site, Company};
use app\common\agent\AgentContext;
use modules\cms\library\RouteRegistry;

class ManagementAgentService extends CmsAgentService
{
    public function contentFields(AgentContext $context, array $input, bool $save = false): array
    {
        $this->fields($input, ['id', 'language', 'snapshot', 'fields']);
        $language = $this->language(isset($input['language']) ? (string)$input['language'] : null);
        $row = Content::where('acode', $language)->where('id', (int)($input['id'] ?? 0))->find();
        $category = $row ? ContentSort::where('scode', $row->scode)->find() : null;
        if (!$category) throw new \DomainException('内容不存在或不属于当前语言');
        $node = (int)Models::where('mcode', $category->mcode)->value('type') === 1 ? 'cms.single' : 'cms.content';
        $this->permit($context, $node . '/index');
        $definitions = Extfield::where('mcode', $category->mcode)->order('sorting,id')->select()->toArray();
        $extra = ContentExt::where('contentid', $row->id)->find();
        $values = $extra ? $extra->getData() : [];
        $snapshot = hash('sha256', json_encode([$row->getData(), $values, $definitions], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (!$save) {
            unset($values['extid'], $values['contentid'], $values['create_time'], $values['update_time']);
            return ['id' => (int)$row->id, 'language' => $language, 'definitions' => $definitions, 'values' => $values, 'snapshot' => $snapshot];
        }
        $this->permit($context, $node . '/edit');
        if (!isset($input['language']) || !hash_equals($snapshot, (string)($input['snapshot'] ?? ''))) throw new \DomainException('语言或扩展数据已变化，请重新读取');
        $data = $input['fields'] ?? [];
        if (!is_array($data) || $data === [] || array_is_list($data)) throw new \DomainException('请提供扩展字段对象');
        $definitions = array_column($definitions, null, 'name');
        $this->fields($data, array_keys($definitions));
        $types = (new Extfield())->typeList();
        foreach ($data as $name => &$value) {
            $type = $types[$definitions[$name]['type']] ?? null;
            if (!$type) throw new \DomainException('不支持的字段类型');
            $value = $this->text($value, $definitions[$name]['description'], $type['limit'] ?: 100000, html: $type['inputType'] === 'editor');
            if ($type['inputType'] === 'datetime' && $value !== '' && strtotime($value) === false) throw new \DomainException('扩展日期格式错误');
        }
        unset($value);
        return $this->write($context, function () use ($context, $input, $snapshot, $extra, $data, $row): array {
            $current = $this->contentFields($context, ['id' => (int)$row->id, 'language' => $input['language']]);
            if (!hash_equals($snapshot, $current['snapshot'])) throw new \DomainException('扩展数据已变化，请重新读取');
            $extra ??= new ContentExt();
            $extra->save($data + ['contentid' => (int)$row->id]);
            return ['id' => (int)$row->id, 'saved' => true];
        });
    }

    public function configRead(AgentContext $context): array
    {
        $this->permit($context, 'config/index');
        $names = array_column(require dirname(__DIR__, 2) . '/config.php', 'name');
        $rows = Config::whereIn('name', $names)->select();
        $data = [];
        foreach ($rows as $row) $data[] = ['name' => $row->name, 'title' => $row->title, 'type' => $row->type, 'value' => $row->name === 'api_secret' ? '[已隐藏]' : $row->value, 'options' => $row->content];
        return ['settings' => $data];
    }

    public function configUpdate(AgentContext $context, array $input): array
    {
        $this->permit($context, 'config/edit');
        $this->fields($input, ['name', 'value']);
        $definitions = array_column(require dirname(__DIR__, 2) . '/config.php', null, 'name');
        $name = (string)($input['name'] ?? '');
        if (!isset($definitions[$name])) throw new \DomainException('不属于 CMS 配置');
        $value = $this->text($input['value'] ?? '', '配置值', 10000);
        $definition = $definitions[$name];
        if ($definition['type'] === 'switch' || $definition['type'] === 'radio') {
            if (!in_array($value, ['0', '1'], true)) throw new \DomainException('开关配置只能填写 0 或 1');
            $value = (int)$value;
        }
        if ($name === 'tpl_html_dir' && !preg_match('/^[a-zA-Z0-9_-]+$/D', (string)$value)) throw new \DomainException('模板子目录格式错误');
        return $this->write($context, function () use ($name, $value): array {
            $row = Config::where('name', $name)->find();
            if (!$row) throw new \DomainException('配置未安装');
            $row->save(['value' => $value]);
            Config::clearCache();
            return ['name' => $name, 'updated' => true];
        });
    }

    public function routes(AgentContext $context, ?array $input = null): array
    {
        $this->permit($context, 'cms.route/index');
        $routes = RouteRegistry::all();
        $snapshot = hash('sha256', json_encode($routes, JSON_THROW_ON_ERROR));
        if ($input === null) return ['routes' => $routes, 'snapshot' => $snapshot];
        $this->fields($input, ['rule', 'target', 'snapshot', 'delete']);
        return $this->write($context, function () use ($input, $routes, $snapshot): array {
            if (!hash_equals($snapshot, (string)($input['snapshot'] ?? '')) || $routes !== RouteRegistry::all()) throw new \DomainException('路由已变化，请重新读取');
            $rule = $this->text($input['rule'] ?? '', '路由规则', 200, true);
            if ($input['delete'] ?? false) unset($routes[$rule]);
            else {
                $target = $this->text($input['target'] ?? '', '控制器路由', 200, true);
                if (!preg_match('/^[a-zA-Z0-9_\/:<>.-]+$/D', $rule) || !preg_match('/^[a-zA-Z0-9_\/.-]+$/D', $target) || str_contains($target, '..')) throw new \DomainException('路由规则或目标格式错误');
                $routes[$rule] = $target;
            }
            RouteRegistry::save($routes);
            return ['saved' => true, 'routes' => $routes];
        });
    }

    public function deleteSettings(AgentContext $context, string $type, string $language): array
    {
        $this->permit($context, 'cms.' . $type . '/del');
        $this->language($language);
        return $this->write($context, function () use ($type, $language): array {
            $class = $type === 'site' ? Site::class : Company::class;
            $row = $class::where('acode', $language)->find();
            if (!$row) throw new \DomainException('配置不存在');
            $row->delete();
            return ['language' => $language, 'deleted' => true];
        });
    }

    public function deleteSubmission(AgentContext $context, string $fcode, int $id, string $language): array
    {
        $this->permit($context, 'cms.form_data/del');
        $this->language($language);
        $form = Form::where('fcode', $fcode)->find();
        if (!$form || (!in_array($form->table_name, ['cms_message', 'cms_form_data'], true) && !preg_match('/^cms_diy_[a-zA-Z0-9_]+$/D', $form->table_name))) throw new \DomainException('表单不存在或数据表不受支持');
        if ($form->table_name === 'cms_message') $this->permit($context, 'cms.message/del');
        return $this->write($context, function () use ($form, $id, $language): array {
            $row = (new FormData())->name($form->table_name)->where('acode', $language)->where('id', $id)->find();
            if (!$row) throw new \DomainException('提交记录不存在或不在当前语言');
            $row->delete();
            return ['id' => $id, 'deleted' => true];
        });
    }

    public function transfer(AgentContext $context, array $input, bool $copy): array
    {
        $this->permit($context, 'cms.content/' . ($copy ? 'copy' : 'move'));
        if ($copy) $this->permit($context, 'cms.content/add');
        $this->fields($input, ['id', 'scode', 'language']);
        $language = $this->language((string)($input['language'] ?? ''));
        return $this->write($context, function () use ($context, $input, $copy, $language): array {
            $row = Content::where('acode', $language)->where('id', (int)($input['id'] ?? 0))->find();
            $target = ContentSort::where('acode', $language)->where('scode', (string)($input['scode'] ?? ''))->where('status', 1)->find();
            $source = $row ? ContentSort::where('scode', $row->scode)->find() : null;
            if (!$row || !$source || !$target || $source->mcode !== $target->mcode || (int)Models::where('mcode', $target->mcode)->value('type') !== 2) throw new \DomainException('请选择当前语言下相同列表模型的源文章与目标栏目');
            if (!$copy) {
                $row->save(['scode' => $target->scode, 'update_user' => (string)$context->auth->username]);
                return ['id' => (int)$row->id, 'moved' => true];
            }
            $data = $row->getData();
            unset($data['id'], $data['create_time'], $data['update_time']);
            $data['scode'] = $target->scode;
            $data['subscode'] = '';
            $data['filename'] = '';
            $data['status'] = 0;
            $data['aucode'] = (new Content())->getUniqueAucode();
            $data['create_user'] = $data['update_user'] = (string)$context->auth->username;
            $new = new Content();
            try {
                $new->save($data);
                $ext = ContentExt::where('contentid', $row->id)->find();
                $extra = $ext ? $ext->getData() : [];
                unset($extra['extid'], $extra['create_time'], $extra['update_time']);
                $extra['contentid'] = $new->id;
                (new ContentExt())->save($extra);
            } catch (\Throwable $e) {
                if ($new->id) { ContentExt::where('contentid', $new->id)->delete(); $new->delete(); }
                throw $e;
            }
            return ['id' => (int)$new->id, 'copied' => true, 'status' => 0];
        });
    }
}
