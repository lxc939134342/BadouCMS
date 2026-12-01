<?php

// 每个业务组返回同样的配置结构，新增功能只需在这里加入一组。
return [
    'scenes' => ['admin', 'cms.content'],
    // 后台总助手与 CMS 助手共用的常驻工具，仍受插件启用状态和账号权限过滤。
    'resident_tools' => [
        'cms_category_search', 'cms_category_read', 'cms_category_create', 'cms_category_update', 'cms_article_create',
        'cms_article_search', 'cms_article_read', 'cms_article_read_detail',
        'cms_language_list', 'cms_language_copy_preview', 'cms_language_copy',
        'cms_language_translation_preview', 'cms_language_translate',
        'cms_language_task_preview', 'cms_language_task_start', 'cms_language_task_status',
    ],
    'groups' => [
        'article' => require __DIR__ . '/article.php',
        'category' => require __DIR__ . '/category.php',
        'settings' => require __DIR__ . '/settings.php',
        'form' => require __DIR__ . '/form.php',
        'language' => require __DIR__ . '/language.php',
        'translation' => require __DIR__ . '/translation.php',
        'task' => require __DIR__ . '/task.php',
        'resources' => require __DIR__ . '/resources.php',
        'management' => require __DIR__ . '/management.php',
    ],
];
