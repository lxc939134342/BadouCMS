<?php

namespace modules\cms\agent\service;

use app\admin\model\cms\{Form, FormData, FormField};
use app\common\agent\AgentContext;
use badou\TableManager;
use think\facade\Db;

/** 表单定义跨语言共用，提交数据按当前后台语言读取。建表和字段变更复用原有模型事件。 */
class FormAgentService extends CmsAgentService
{
    public function search(string $keyword = '', int $limit = 20): array
    {
        $query = Form::field('id,fcode,form_name,table_name');
        if ($keyword !== '') $query->whereLike('form_name', '%' . addcslashes($keyword, '%_\\') . '%');
        $total = (clone $query)->count();
        return ['total' => $total, 'forms' => $query->order('id')->limit(max(1, min(50, $limit)))->select()->toArray(), 'shared_across_languages' => true];
    }

    public function read(AgentContext $context, string $fcode): array
    {
        $form = $this->findForm($fcode);
        $this->permit($context, 'cms.form_field/index');
        return ['form' => $form->getData(), 'fields' => FormField::where('fcode', $fcode)
            ->field('id,name,description,length,required,sorting')->order('sorting,id')->select()->toArray(),
            'shared_across_languages' => true];
    }

    public function create(AgentContext $context, string $name, string $table): array
    {
        $this->permit($context, 'cms.form/add');
        $name = $this->text($name, '表单名称', 30, true);
        $table = str_starts_with($table, 'cms_diy_') ? substr($table, 8) : $table;
        if (!preg_match('/^[a-z][a-z0-9_]{0,21}$/D', $table)) throw new \DomainException('表名称需为 1～22 位小写字母、数字或下划线，以字母开头');
        return $this->write($context, function () use ($context, $name, $table): array {
            $logicalTable = 'cms_diy_' . $table;
            $physicalTable = TableManager::tableName($logicalTable);
            if (Form::where('table_name', $logicalTable)->find() || TableManager::phinxAdapter(false)->hasTable($physicalTable)) {
                throw new \DomainException('该表名称已存在，请换一个名称');
            }
            $form = new Form();
            try {
                $form->save(['form_name' => $name, 'table_name' => $logicalTable,
                    'create_user' => (string)$context->auth->nickname, 'update_user' => (string)$context->auth->nickname]);
            } catch (\Throwable $e) {
                // 建表失败时不要留下没有数据表的表单定义；不操作执行前已存在的表。
                if ($form->id) Db::name('cms_form')->where('id', $form->id)->delete();
                throw $e;
            }
            return ['id' => (int)$form->id, 'fcode' => (string)$form->fcode, 'form_name' => $name, 'table_name' => $logicalTable, 'created' => true];
        });
    }

    public function rename(AgentContext $context, string $fcode, string $name): array
    {
        $this->permit($context, 'cms.form/edit');
        $name = $this->text($name, '表单名称', 30, true);
        return $this->write($context, function () use ($context, $fcode, $name): array {
            $form = $this->findForm($fcode);
            $form->save(['form_name' => $name, 'update_user' => (string)$context->auth->nickname]);
            return ['fcode' => $fcode, 'form_name' => $name, 'updated' => true];
        });
    }

    public function delete(AgentContext $context, string $fcode): array
    {
        $this->permit($context, 'cms.form/del');
        return $this->write($context, function () use ($fcode): array {
            $form = $this->findForm($fcode);
            if ((string)$form->fcode === '1') throw new \DomainException('系统在线留言表单不能删除');
            $table = (string)$form->table_name;
            $form->delete();
            // 删除定义保留历史提交数据和物理表，防止不可恢复的数据丢失。
            Db::name('cms_form_field')->where('fcode', $fcode)->delete();
            return ['fcode' => $fcode, 'deleted' => true, 'data_table_retained' => $table];
        });
    }

    public function addField(AgentContext $context, array $input): array
    {
        $this->permit($context, 'cms.form_field/add');
        $this->fields($input, ['fcode', 'name', 'description', 'required', 'sorting']);
        $fieldName = $this->fieldName($input['name'] ?? '');
        $description = $this->text($input['description'] ?? '', '字段描述', 30, true);
        return $this->write($context, function () use ($context, $input, $fieldName, $description): array {
            $form = $this->findForm((string)$input['fcode']);
            $manager = TableManager::phinxTable(TableManager::tableName($form->table_name), [], false);
            if (FormField::where('fcode', $form->fcode)->where('name', $fieldName)->find() || $manager->hasColumn($fieldName)) {
                throw new \DomainException('该字段已存在');
            }
            $field = new FormField();
            try {
                $field->save(['fcode' => $form->fcode, 'name' => $fieldName, 'description' => $description,
                    'length' => 255, 'required' => ($input['required'] ?? false) ? '1' : '0',
                    'sorting' => max(0, min(65535, (int)($input['sorting'] ?? 255))),
                    'create_user' => (string)$context->auth->nickname, 'update_user' => (string)$context->auth->nickname]);
            } catch (\Throwable $e) {
                if ($field->id) Db::name('cms_form_field')->where('id', $field->id)->delete();
                throw $e;
            }
            // 同一轮 Agent 可能立即查询提交数据，需要刷新 ORM 已缓存的表结构。
            Db::connect()->getSchemaInfo(TableManager::tableName($form->table_name), true);
            return ['id' => (int)$field->id, 'fcode' => (string)$form->fcode, 'name' => $fieldName, 'created' => true];
        });
    }

    public function updateField(AgentContext $context, array $input): array
    {
        $this->permit($context, 'cms.form_field/edit');
        $this->fields($input, ['id', 'description', 'required', 'sorting']);
        $id = (int)($input['id'] ?? 0);
        unset($input['id']);
        if ($input === []) throw new \DomainException('请提供要修改的字段属性');
        if (isset($input['description'])) $input['description'] = $this->text($input['description'], '字段描述', 30, true);
        if (isset($input['required'])) $input['required'] = $input['required'] ? '1' : '0';
        if (isset($input['sorting'])) $input['sorting'] = max(0, min(65535, (int)$input['sorting']));
        return $this->write($context, function () use ($context, $id, $input): array {
            $field = FormField::find($id);
            if (!$field) throw new \DomainException('表单字段不存在');
            $this->findForm((string)$field->fcode);
            $field->save($input + ['update_user' => (string)$context->auth->nickname]);
            return ['id' => $id, 'updated' => true];
        });
    }

    public function deleteField(AgentContext $context, int $id): array
    {
        $this->permit($context, 'cms.form_field/del');
        return $this->write($context, function () use ($id): array {
            $field = FormField::find($id);
            if (!$field) throw new \DomainException('表单字段不存在');
            $form = $this->findForm((string)$field->fcode);
            $data = $field->getData();
            try {
                $field->delete();
            } catch (\Throwable $e) {
                // 删除列失败时恢复定义，避免 MyISAM 表留下不完整的元数据。
                if (!FormField::find($id)) (new FormField())->withEvent(false)->save($data);
                throw $e;
            }
            Db::connect()->getSchemaInfo(TableManager::tableName($form->table_name), true);
            return ['id' => $id, 'name' => $data['name'], 'deleted' => true, 'column_data_deleted' => true];
        });
    }

    public function submissions(string $fcode, int $page = 1, int $limit = 20): array
    {
        $form = $this->findForm($fcode);
        $table = (string)$form->table_name;
        // 动态表名只取已注册的 CMS 表单，工具不接受任意表名。
        if (!in_array($table, ['cms_message', 'cms_form_data'], true) && !preg_match('/^cms_diy_[a-zA-Z0-9_]+$/D', $table)) throw new \DomainException('该表单的数据表不受支持');
        $query = (new FormData())->name($table)->where('acode', $this->language());
        $total = (clone $query)->count();
        $limit = max(1, min(50, $limit));
        return ['fcode' => $fcode, 'language' => get_backend_lang(), 'total' => $total,
            'rows' => $query->order('id', 'desc')->page(max(1, $page), $limit)->select()->toArray()];
    }

    private function findForm(string $fcode): Form
    {
        $form = Form::where('fcode', $fcode)->find();
        if (!$form) throw new \DomainException('表单不存在');
        return $form;
    }

    private function fieldName(string $name): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,29}$/D', $name) || in_array($name, ['id', 'acode', 'create_time'], true)) {
            throw new \DomainException('字段名需以小写字母开头，最多 30 位，不能使用系统保留字段');
        }
        return $name;
    }
}
