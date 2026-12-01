<?php

namespace app\mcp\library;

/**
 * 统一约定文本。
 * initialize 的 instructions 与 badou://conventions 资源共用同一份内容，
 * 让 WorkBuddy、DeepSeek Harness 等不同客户端在同一个站点上表现一致。
 */
final class Conventions
{
    public static function text(): string
    {
        return <<<'TEXT'
# BadouCMS MCP 使用约定

1. 工具名统一为“业务域_对象_动作”，例如 cms_article_create。只读工具可以连续调用；写工具（新增、修改、删除、发布、翻译、复制）会先返回 approval_required。
2. 写操作的流程是固定的三步：
   a. 正常调用工具，拿到 preview 与 confirm.token；
   b. 把 preview 里的标题、目标、范围告诉用户，等用户明确同意；
   c. 用同一组参数加 `_confirm` 再次调用。参数有任何变化都必须重新预览，不能复用旧令牌。
   在用户同意并执行成功之前，不能声称操作已经完成。
3. 涉及 CMS 内容时先查栏目：调用 cms_category_search 或在 badou://cms/categories 读取 scode。scode 不是栏目 ID，写文章必须使用查询结果里的 scode。
4. 语言参数 language 使用站点语言编码（例如 cn、en）。未传时服务端会用令牌绑定的语言兜底，跨语言写入会被拒绝。
5. 查询类工具默认分页，最多返回 50 条；需要更多时用 next 游标或关键词缩小范围，不要靠增大 limit 绕过限制。
6. 写工具支持 `_idempotency_key`（≤64 字符）。网络重试时复用同一个 key，服务端会返回上次结果而不是重复写入。
7. 只调用 tools/list 中实际存在的工具。工具被停用、权限不足或不在令牌范围内时，服务端会明确返回 permission_denied，不要猜测其它工具名。
8. 站点源码、插件安装、账号与权限、建表类能力不在 MCP 中开放。需要这些操作请让管理员在后台处理。
9. 所有调用都会写入审计日志，包含工具名、参数摘要、状态和来源 IP；正文只保留摘要。
10. 结果统一为 {ok, data, meta}。meta 里的 trace_id 可用于在后台“调用日志”中定位那次调用。
TEXT;
    }
}
