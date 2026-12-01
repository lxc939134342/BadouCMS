<?php

if (!function_exists('cms_custom_plain_text')) {
    /**
     * 自定义函数示例：移除文本中的 HTML 标签和首尾空白。
     */
    function cms_custom_plain_text(string $text): string
    {
        return trim(strip_tags($text));
    }
}
