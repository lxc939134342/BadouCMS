<?php

namespace modules\cms\agent\service;

/** 模型输出与保存参数之间的格式边界；不修改数据库，不推断缺失译文。 */
class TranslationResponse
{
    public static function inputItems(array $preview): array
    {
        return array_map(static fn ($item) => ['id' => $item['id'], 'fields' => $item['fields']], $preview['items']);
    }

    public static function parse(string $answer, array $preview): array
    {
        $answer = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($answer));
        try { $items = json_decode($answer, true, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { throw new \DomainException('模型未返回完整有效的译文 JSON'); }

        // 只兼容明确的外层包装和单条对象，不猜测 id、不补造字段或缺失记录。
        if (is_array($items) && array_keys($items) === ['items']) $items = $items['items'];
        if (is_array($items) && !array_is_list($items) && count($preview['items']) === 1 && isset($items['id'], $items['fields'])) $items = [$items];
        if (!is_array($items) || !array_is_list($items)) throw new \DomainException('模型译文必须是记录数组');
        if (count($items) !== count($preview['items'])) throw new \DomainException('模型返回译文数量不完整：需要 ' . count($preview['items']) . ' 条，实际 ' . count($items) . ' 条');

        $expected = array_column(self::inputItems($preview), 'fields', 'id');
        $normalized = [];
        foreach ($items as $index => $item) {
            $label = '模型译文第 ' . ($index + 1) . ' 项';
            if (!is_array($item)) throw new \DomainException($label . '必须是包含 id 和 fields 的记录对象');
            // name 是预览中的展示名称，旧模型回复可带回它，但绝不作为写入字段。
            unset($item['name']);
            $extra = array_diff(array_keys($item), ['id', 'fields']);
            if ($extra) {
                $keys = array_map(static fn ($key) => preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', (string)$key) ? $key : '其他字段', $extra);
                throw new \DomainException($label . '包含不支持的字段：' . implode('、', array_slice($keys, 0, 5)) . '；仅接受 id 和 fields');
            }
            $id = $item['id'] ?? null;
            if (is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) && (string)(int)$id === $id) $id = (int)$id;
            if (!is_int($id) || !isset($expected[$id])) throw new \DomainException($label . '的 id 不在本批记录中或重复返回');
            $fields = $item['fields'] ?? null;
            if (!is_array($fields) || array_diff_key($fields, $expected[$id]) || array_diff_key($expected[$id], $fields)) throw new \DomainException($label . '的 fields 与本批待翻译字段不一致');
            foreach ($fields as $value) if (!is_string($value) || trim($value) === '') throw new \DomainException($label . '的译文字段必须是非空字符串');
            unset($expected[$id]);
            $normalized[] = ['id' => $id, 'fields' => $fields];
        }
        return $normalized;
    }
}
