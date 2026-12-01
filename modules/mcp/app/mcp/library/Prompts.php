<?php

namespace app\mcp\library;

/**
 * 预置工作流提示词。
 * 客户端可以把它们当成“模板”直接选，避免每个 AI 工具各写一套开场白。
 */
final class Prompts
{
    public static function definitions(): array
    {
        return [
            [
                'name'        => 'write-article',
                'title'       => '撰写并保存文章',
                'description' => '确定栏目后撰写文章，保存为草稿；保存前会请求确认。',
                'arguments'   => [
                    ['name' => 'topic', 'description' => '文章主题或内容要求', 'required' => true],
                    ['name' => 'scode', 'description' => '目标栏目 scode；不确定时留空，先查询栏目', 'required' => false],
                ],
            ],
            [
                'name'        => 'translate-content',
                'title'       => '翻译内容到其它语言',
                'description' => '把指定语言的文章或栏目复制/翻译到目标语言，先预览再确认。',
                'arguments'   => [
                    ['name' => 'source', 'description' => '源语言编码，例如 cn', 'required' => true],
                    ['name' => 'target', 'description' => '目标语言编码，例如 en', 'required' => true],
                ],
            ],
        ];
    }

    public static function get(string $name, array $arguments): ?array
    {
        $topic = trim((string)($arguments['topic'] ?? ''));
        $scode = trim((string)($arguments['scode'] ?? ''));
        $source = trim((string)($arguments['source'] ?? ''));
        $target = trim((string)($arguments['target'] ?? ''));

        if ($name === 'write-article') {
            $lines = [
                '请用 BadouCMS 的 CMS 工具写一篇文章并保存为草稿。',
                '主题：' . ($topic !== '' ? $topic : '（未提供，请先向我确认主题）'),
                $scode !== '' ? '目标栏目 scode：' . $scode : '先调用 cms_category_search 找到最合适的栏目，把候选栏目告诉我，再写正文。',
                '写作要求：标题不超过 100 字；正文使用安全 HTML；给出 300 字以内的描述和 5 个以内关键词。',
                '保存前把 preview 的内容给我确认，确认后再调用一次完成保存。',
            ];
            return self::message('write-article', implode("\n", $lines));
        }

        if ($name === 'translate-content') {
            $lines = [
                '请把站点内容从 ' . ($source !== '' ? $source : '源语言') . ' 翻译到 ' . ($target !== '' ? $target : '目标语言') . '。',
                '先用 cms_language_list 确认语言编码，再用预览类工具查看待处理范围。',
                '把范围、条数和预览摘要告诉我，确认后再执行保存或提交后台任务。',
                '批量任务请返回 task_id，并用对应的状态工具查询进度，不要反复提交同一批。',
            ];
            return self::message('translate-content', implode("\n", $lines));
        }

        return null;
    }

    private static function message(string $name, string $text): array
    {
        return [
            'description' => $name === 'write-article' ? '撰写并保存文章' : '翻译内容到其它语言',
            'messages'    => [[
                'role'    => 'user',
                'content' => ['type' => 'text', 'text' => $text],
            ]],
        ];
    }
}
