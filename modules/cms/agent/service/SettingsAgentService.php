<?php

namespace modules\cms\agent\service;

use app\admin\model\cms\{Company, Site};
use app\common\agent\AgentContext;

class SettingsAgentService extends CmsAgentService
{
    public const FIELDS = [
        'site' => [
            'title' => ['站点标题', 100], 'subtitle' => ['站点副标题', 200], 'domain' => ['站点地址', 50],
            'logo' => ['网站 LOGO 地址', 100], 'keywords' => ['SEO 关键词', 200], 'description' => ['SEO 描述', 500],
            'icp' => ['备案号', 30], 'theme' => ['已安装主题的目录名', 30], 'copyright' => ['版权信息', 200],
        ],
        'company' => [
            'name' => ['公司名称', 100], 'address' => ['公司地址', 200], 'postcode' => ['邮政编码', 6],
            'contact' => ['联系人', 10], 'mobile' => ['手机号码', 50], 'phone' => ['电话号码', 50],
            'fax' => ['传真', 50], 'email' => ['电子邮箱', 30], 'qq' => ['QQ', 50],
            'weixin' => ['微信图片地址', 100], 'blicense' => ['营业执照代码', 20], 'other' => ['其他信息', 200],
        ],
    ];

    public function read(string $type): array
    {
        $class = $this->modelClass($type);
        $language = $this->language();
        $row = $class::where('acode', $language)->find();
        return ['language' => $language, 'exists' => $row !== null,
            'values' => $row ? array_intersect_key($row->getData(), self::FIELDS[$type]) : [],
            'editable_fields' => self::FIELDS[$type]];
    }

    /** 创建和修改使用不同权限，修改只更新用户明确提供的字段。 */
    public function save(AgentContext $context, string $type, array $input, bool $create): array
    {
        $class = $this->modelClass($type);
        $this->permit($context, 'cms.' . $type . '/' . ($create ? 'add' : 'edit'));
        $this->fields($input, array_merge(['language'], array_keys(self::FIELDS[$type])));
        $language = $this->language((string)($input['language'] ?? ''));
        unset($input['language']);
        if ($input === []) throw new \DomainException('请至少提供一个需要保存的字段');
        $data = [];
        foreach ($input as $field => $value) {
            [$label, $length] = self::FIELDS[$type][$field];
            $data[$field] = $this->text($value, $label, $length, html: in_array($field, ['copyright', 'other'], true));
        }
        foreach (['domain', 'logo', 'weixin'] as $field) {
            if (isset($data[$field]) && preg_match('/^\s*(?:javascript|data|vbscript):/i', $data[$field])) throw new \DomainException('图片或站点地址格式不正确');
        }
        if (isset($data['email']) && $data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('电子邮箱格式不正确');
        }
        if (isset($data['theme']) && $data['theme'] !== '') {
            $theme = $data['theme'];
            if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $theme)
                || (!is_dir(root_path() . 'template/cms/' . $theme) && !is_dir(public_path() . 'template/cms/' . $theme))) {
                throw new \DomainException('主题目录不存在，请选择已安装的 CMS 主题');
            }
        }
        return $this->write($context, function () use ($class, $type, $data, $language, $create): array {
            $row = $class::where('acode', $language)->find();
            if ($create && $row) throw new \DomainException('当前语言已有该配置，请使用修改工具');
            if (!$create && !$row) throw new \DomainException('当前语言还没有该配置，请先使用添加工具');
            if ($create) {
                $data += array_fill_keys(array_keys(self::FIELDS[$type]), '');
                if ($type === 'site') $data += ['statistical' => ''];
                $row = new $class();
                $data['acode'] = $language;
            }
            $row->save($data);
            return ['id' => (int)$row->id, 'language' => $language, 'created' => $create,
                'updated' => !$create, 'values' => array_intersect_key($row->getData(), self::FIELDS[$type])];
        });
    }

    private function modelClass(string $type): string
    {
        return match ($type) { 'site' => Site::class, 'company' => Company::class,
            default => throw new \DomainException('不支持的 CMS 配置类型') };
    }
}
