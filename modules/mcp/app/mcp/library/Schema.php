<?php

namespace app\mcp\library;


/**
 * 把插件里已有的工具参数声明转换成 MCP 需要的 JSON Schema，并做一次服务端校验。
 * 工具定义只有 name/type/description/required/enum/nullable，转换规则集中在这里，
 * 新增工具不需要为 MCP 单独写一份 schema。
 */
final class Schema
{
    private const TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    public static function build(array $tool): array
    {
        $properties = [];
        $required = [];

        foreach ($tool['properties'] ?? [] as $property) {
            if (!is_array($property) || !isset($property['name'], $property['type'])) {
                continue;
            }

            $name = (string)$property['name'];
            $type = self::type((string)$property['type']);
            $schema = ['type' => $type];

            if (($property['description'] ?? '') !== '') {
                $schema['description'] = (string)$property['description'];
            }
            if (!empty($property['enum']) && is_array($property['enum'])) {
                $schema['enum'] = array_values($property['enum']);
            }
            if (($property['nullable'] ?? false) === true) {
                $schema['type'] = [$type, 'null'];
            }
            if ($type === 'array') {
                // 现有工具没有声明元素类型，统一按字符串数组描述
                $schema['items'] = ['type' => 'string'];
            }
            if ($type === 'object') {
                $schema['additionalProperties'] = true;
            }

            $properties[$name] = $schema;
            if (($property['required'] ?? false) === true) {
                $required[] = $name;
            }
        }

        return [
            'type'                 => 'object',
            'properties'           => $properties === [] ? new \stdClass() : $properties,
            'required'             => $required,
            'additionalProperties' => false,
        ];
    }

    /** 返回 null 表示通过，否则返回给模型看的错误说明。 */
    public static function validate(array $tool, array $args): ?string
    {
        $definitions = [];
        foreach ($tool['properties'] ?? [] as $property) {
            if (is_array($property) && isset($property['name'])) {
                $definitions[(string)$property['name']] = $property;
            }
        }

        foreach ($definitions as $name => $property) {
            $required = ($property['required'] ?? false) === true;
            if (!array_key_exists($name, $args)) {
                if ($required) {
                    return '缺少必填参数：' . $name;
                }
                continue;
            }

            $value = $args[$name];
            if ($value === null) {
                if (($property['nullable'] ?? false) === true) {
                    continue;
                }
                return ($required ? '参数不能为空：' : '参数不能为 null：') . $name;
            }

            $error = self::check($name, (string)($property['type'] ?? 'string'), $value, $property['enum'] ?? []);
            if ($error !== null) {
                return $error;
            }
        }

        foreach ($args as $name => $value) {
            if (!isset($definitions[$name])) {
                return '不支持参数：' . $name;
            }
        }

        return null;
    }

    private static function check(string $name, string $type, $value, array $enum): ?string
    {
        $type = self::type($type);

        if ($enum !== [] && !in_array($value, $enum, true)) {
            return '参数 ' . $name . ' 只能是：' . implode('、', array_map('strval', $enum));
        }

        switch ($type) {
            case 'string':
                if (!is_string($value)) {
                    return '参数 ' . $name . ' 必须是字符串';
                }
                $limit = max(1000, (int)(config('mcp.limits.text') ?? 100000));
                if (mb_strlen($value) > $limit) {
                    return '参数 ' . $name . ' 超过 ' . $limit . ' 字上限';
                }
                return null;

            case 'integer':
                if (!is_int($value) && !(is_float($value) && floor($value) === $value)) {
                    return '参数 ' . $name . ' 必须是整数';
                }
                return null;

            case 'number':
                return is_int($value) || is_float($value) ? null : '参数 ' . $name . ' 必须是数字';

            case 'boolean':
                return is_bool($value) ? null : '参数 ' . $name . ' 必须是 true 或 false';

            case 'array':
                if (!is_array($value)) {
                    return '参数 ' . $name . ' 必须是数组';
                }
                return count($value) > 200 ? '参数 ' . $name . ' 最多 200 项' : null;

            case 'object':
                return is_array($value) ? null : '参数 ' . $name . ' 必须是对象';

            default:
                return null;
        }
    }

    private static function type(string $type): string
    {
        $type = strtolower($type);
        return in_array($type, self::TYPES, true) ? $type : 'string';
    }
}
