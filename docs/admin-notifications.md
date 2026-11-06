# 后台消息与待办扩展点

后台主框架在顶栏提供统一的消息入口。消息卡片由核心页面渲染，数据由已启用插件通过 `admin_notifications` 事件提供；公共汇总服务为 `app/common/service/AdminNotification.php`，核心不定义具体业务的已读/完成状态。当前使用各插件已有业务表作为待办来源，无需新增通知表。

## 插件接入

在插件 `AppInit()` 中监听事件，并返回当前管理员可见的待办：

```php
Event::listen('admin_notifications', [$this, 'adminNotifications']);

public function adminNotifications(array $context = []): array
{
    $adminId = (int)($context['admin_id'] ?? 0);
    if ($adminId <= 0) return [];

    return [
        'source' => '示例插件',
        'count' => 1,                        // 可选；复杂任务列表可单独返回完整待办数
        'items' => [[
            'id' => 'example-task-123',       // 插件内稳定、唯一的 ID
            'source' => '示例插件',
            'title' => '有一项待处理任务',
            'content' => '简短说明，可留空',
            'url' => (string)url('example.task/index', ['id' => 123]),
            'menu' => 'example.task',         // 可选：详情地址与菜单不同时指定对应菜单路由
            'time' => time(),                 // Unix 时间戳，可留空
            'count' => 1,                     // 徽标中计入的数量，默认为 1
        ]],
    ];
}
```

返回值也可以是多项 `items`。列表会按时间倒序展示。顶栏数量优先取每个插件返回的顶层 `count`；未提供时按 `items` 的各项数量求和。点击一项后，框架按菜单路由找到当前账号可见的菜单，复用该菜单的 ID 和标题打开标签页。详情页链接可通过 `menu` 指定所属菜单；未匹配到菜单时会提示，避免创建消息专属标签。具体读取、已读和完成状态由对应插件负责。通知接口只允许当前登录管理员访问，插件应按 `admin_id` 和自身权限过滤，避免返回其他坐席的数据。


## 显示与刷新

顶栏铃铛始终显示，没有待办时可打开查看空状态；存在待办时显示数量，新待办出现时短暂闪动。框架每 30 秒同步一次，点击入口时也会同步。插件处理待办后可调用 `top.BadouNotifications.refresh()` 立即刷新（需先判断对象存在）。

目前展示的是实时待办，不保存独立的消息历史。如果以后需要统一的逐条已读记录、通知历史和定时保留，再增加通知与收件人状态表，避免为当前待办复制一套业务状态。


## 已打开页面的内容定位

框架会向已打开的目标页面派发可取消的 `badou:notification-open` 事件，`event.detail.url` 为该待办的完整地址。插件可监听事件并调用 `event.preventDefault()`，在当前页面定位内容；未处理时框架在原菜单标签页加载该地址。AI 客服工作台已接入此事件，直接切换到对应会话或队列，不新增工作台标签页。
