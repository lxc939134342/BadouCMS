# CMS 自定义目录

需要在插件升级时保留的自定义文件放在此目录中，可以自行创建子目录。

框架通过 `config/badouadmin.php` 中的 `/custom/` 升级忽略规则保护各插件根目录下的 `custom/`。升级包中的该目录及其全部内容不会解压到本地，因此不会覆盖已有文件，也不会添加升级包中的新文件。

CMS 初始化时会自动加载本目录的 `bootstrap.php`，再由它加载自定义函数和事件配置：

```text
modules/cms/custom/
├── bootstrap.php   # 固定扩展入口
├── functions.php   # 自定义函数
├── events.php      # 自定义事件监听
└── README.md
```

自定义函数示例已经启用，可以在 PHP 中调用：

```php
cms_custom_plain_text(' <b>示例标题</b> '); // 返回：示例标题
```

也可以在模板中调用，并对输出进行转义：

```html
{$content.title|cms_custom_plain_text|htmlentities}
```

`events.php` 提供了一个使用 `cms_route_before` 事件添加首页别名路由的示例，默认注释，可按需启用。只添加函数定义不会自动改变现有业务；要参与已有流程，应使用插件提供的对应事件。

增加其他自定义文件时，在 `bootstrap.php` 中使用 `include_once __DIR__ . '/文件路径';` 显式引入。本目录不会自动扫描或执行全部 PHP 文件。

后续发布 CMS 插件时，必须保留 `Cms::AppInit()` 中加载 `custom/bootstrap.php` 的固定入口。仅本地添加入口，无法保证旧版本或未包含此机制的升级包仍能加载自定义代码。升级会跳过整个 `custom/`，旧站点首次使用时需要自行创建入口及其依赖文件。

目录保护规则同样适用于其他插件的 `modules/<插件名>/custom/`，但其他插件尚未增加自动加载入口。

CMS 自定义函数统一放在本目录的 `functions.php` 中，由 `bootstrap.php` 加载。
