# MCP 接入插件

把 BadouCMS 的后台与插件能力，按 **MCP（Model Context Protocol）** 标准开放给外部 AI 工具：

- WorkBuddy、DeepSeek Harness、Claude Code、Cursor 等支持 HTTP 的客户端；
- 只支持 stdio 的桌面客户端（随插件提供 PHP 桥接脚本，不需要 Node）；
- 任何自建的 Agent，只要会发 JSON-RPC 2.0 就能接入。

工具清单直接复用「AI 后台助手」插件的注册中心，因此 **同一个站点只有一套工具定义**：
后台对话和外部 Agent 共享名称、参数、权限节点和业务实现，不会出现两套逐渐走偏的接口。

---

## 1. 依赖与安装

| 依赖 | 说明 |
| --- | --- |
| PHP 8.1+ | 与主程序一致 |
| AI 后台助手插件（`aiagent`） | 提供工具注册中心、工具执行器与 Neuron 依赖；未启用时端点返回明确错误 |
| MySQL 5.7+ / MariaDB | 新建 3 张表：令牌、审计、工具开关；运行期设置写在框架配置组 `mcp`（`bd_config`） |
| 伪静态 | 推荐；没有伪静态时可用 `/mcp.php` 入口 |

### 通过后台安装

后台 → 插件管理 → 安装 `mcp` 插件（`depend.php` 已声明依赖 `aiagent`），安装后自动建表并注册菜单：

```
系统 → MCP 接入
  ├─ 令牌管理      mcp/index
  ├─ 工具目录      mcp/tools
  ├─ 调用日志      mcp/log
  └─ 连接指引      mcp/guide
```

四个页面都是左侧菜单项，按后台标签页的正常方式打开和返回；列表页不再放跳转按钮，
避免每次点击都多开一个标签页。

「工具目录」默认按全部展示（可用 / 已停用 / 默认不开放三种状态），勾选后可以批量启用或批量停用；
默认不开放的能力即使混在批量请求里也会被后端跳过，提示里会说明跳过了几个。
没有 `mcp/tooltoggle` 权限的账号看不到勾选列，也就不会出现"能选不能改"的列表。

### 安装与卸载

插件按 BadouCMS 的模块约定打包：`modules/mcp/` 下的 `app/`、`public/` 就是需要覆盖到项目根目录的文件
（框架启用插件时会把这些目录复制到根目录，然后删掉插件里的副本）；
`modules/mcp/settings/` 不属于复制范围，配置与密钥始终留在插件目录里，
安装/启停全部交给后台「插件管理」，插件包内不再带独立安装脚本：

- 安装/启用：框架扫描 `app/`、`public/`，复制到项目根目录并写入 `.modulerc`，
  再调用 `modules\mcp\Mcp::install()` 建表、生成令牌密钥、注册后台菜单；
- 停用：移除 `app/` 下的复制文件与 `public/mcp.php`，注销菜单，配置与数据表保留；
- 升级：替换 `modules/mcp/` 后走插件升级，SQL 全部是 `CREATE TABLE IF NOT EXISTS`，令牌与审计记录不会被清。

配置跟着框架走：协议参数（暴露名单、限流、协议版本…）写在框架的 `config/mcp.php`，
安装时若文件不存在则按 `Mcp::DEFAULTS` 生成，之后以文件为准、重新启用也不会覆盖；
运行期开关（启用端点、域名、仅本机、审计天数）与令牌 pepper 走框架配置组 `mcp`，声明在 `modules/mcp/config.php`，安装时写入 `bd_config`。

---

## 2. 端点

| 地址 | 说明 |
| --- | --- |
| `https://站点域名/mcp` | 推荐，靠 `app_express` 直接进入 `app/mcp` |
| `https://站点域名/mcp.php` | 伪静态不可用时的兜底入口，直接调用协议实现 |
| `https://站点域名/mcp/server` | 排查用，显式控制器 |

只接受 `POST`，`Content-Type: application/json`，响应为 `application/json`。GET 返回 405，通知类请求返回 202。

---

## 3. 安全模型

### 3.1 四道闸门

| 闸门 | 位置 | 失败结果 |
| --- | --- | --- |
| ① 令牌 | `mcp_token`：摘要校验、过期、状态、IP/CIDR、仅本机 | 401 / 403 |
| ② 全局暴露策略 | `config/mcp.php` 的 `expose.allow` / `expose.deny` + 工具目录开关 | 工具不出现 |
| ③ 令牌范围 | 业务域（`cms` / `system`）、`allow_write`、工具白名单/黑名单 | `permission_denied` |
| ④ 账号权限 | 绑定管理员的 RBAC 节点 + 插件启用状态（`AgentToolExecutor`） | `permission_denied` |

权限永远按 **令牌绑定的管理员账号** 判定，不复制权限快照。账号停用、调岗或插件停用后，令牌立即失效。

### 3.2 本机 Agent（重点）

在服务器上运行本地 Agent 时，建议这样配置：

1. 令牌勾选 **“仅本机调用”**：只接受 `127.0.0.1` / `::1`，令牌泄露也无法从公网使用；
2. 不勾选“允许写操作”，除非确实需要 AI 修改内容；
3. 本机可用 `http://127.0.0.1`，公网必须是 HTTPS（否则 403 `https_required`）；
4. 全局可以再开一层 **“仅本机访问”**（配置键 `mcp_loopback_only`），把整个端点限制在回环地址；
5. 令牌只通过环境变量或 `0600` 权限文件传给桥接脚本，不出现在命令行参数里。

### 3.3 传输与来源校验

- `Host` 白名单：站点域名（后台“连接指引”首次打开时自动登记）+ 额外域名；防止 DNS rebinding；
- `Origin`：浏览器发起的跨站请求一律拒绝，不返回 CORS 头；
- 请求体上限 256 KB，单条字符串 100000 字，批量请求最多 10 条；
- 令牌级 + IP 级限流，超限返回 429 与 `Retry-After`；
- 令牌摘要 = `sha256(令牌 + pepper)`，`pepper` 是配置组 `mcp` 的 `mcp_pepper`（安装时随机生成）；密钥缺失时端点直接 503，不会用可预测值兜底；
- 审计记录令牌 ID、管理员、工具、参数摘要、状态、耗时、IP、UA，正文只保留摘要，默认 90 天。

### 3.4 默认不开放的能力

`expose.deny` 默认包含：`source_*`（读写源码）、`module_install/uninstall/upgrade/config/toggle/import/store/list/info/tables`、
`admin_*`、`user_*`、`menu_rule_*`、`crud_*`、`log_tail`、`admin_log_search`、`attachment_delete`。
确需开放时改 `config/mcp.php` 的 `expose.deny` 并单独签发运维令牌。

---

## 4. 工具体验

### 4.1 只读与写入

- 只读工具直接执行，`annotations.readOnlyHint = true`；
- 写工具（名称含 create/update/delete/publish/copy/translate/start… 或自带 `approval`）先返回预览：

```json
{
  "ok": true,
  "status": "approval_required",
  "data": {
    "tool": "cms_article_publish",
    "preview": {
      "label": "发布文章",
      "reason": "该操作会修改站点数据",
      "detail": { "id": 12, "status": "draft" },
      "arguments": { "id": 12 }
    },
    "confirm": { "token": "c_xxx.yyy", "expires_in": 600, "argument": "_confirm" },
    "message": "该操作会修改站点数据。请把 preview 告诉用户……"
  },
  "meta": { "tool": "cms_article_publish", "trace_id": "…", "duration_ms": 3 }
}
```

模型把预览转述给用户，用户同意后用 **完全相同的参数** 加 `_confirm` 再调用一次才执行。
确认令牌绑定账号、工具名和参数摘要，一次性使用；改参数、过期或重复使用都会被拒绝。

### 4.2 幂等

写工具支持 `_idempotency_key`（≤64 字符），10 分钟内重复提交返回同一结果，避免 Agent 网络重试造成重复文章。

### 4.3 语言与栏目

- 工具声明了 `language` 但模型未传时，用令牌绑定语言或站点默认语言兜底；
- 提供 `badou://cms/categories` 资源，模型写文章前可直接读取 scode 与内容模型，减少猜参数；
- 提供 `badou://conventions` 资源与 `initialize.instructions`，把工具命名、确认流程写进上下文，不同客户端行为保持一致。

### 4.4 统一返回结构

```json
{ "ok": true, "data": {}, "meta": { "tool": "", "version": "1.0.0", "language": "cn", "trace_id": "", "duration_ms": 0 } }
```

错误码：`invalid_argument`、`permission_denied`、`not_found`、`conflict`、`approval_required`、
`approval_invalid`、`approval_expired`、`approval_mismatch`、`approval_used`、`rate_limited`、`internal`。

---

## 5. 客户端配置

### HTTP（推荐）

```json
{
  "mcpServers": {
    "badoucms": {
      "type": "http",
      "url": "https://example.com/mcp",
      "headers": { "Authorization": "Bearer bd_mcp_xxxxxxxx" }
    }
  }
}
```

### stdio 桥接（只支持 stdio 的客户端）

```bash
BADOU_MCP_URL=https://example.com/mcp \
BADOU_MCP_TOKEN=bd_mcp_xxxxxxxx \
php /path/to/badoucms/modules/mcp/tools/mcp-bridge.php
```

也支持 `BADOU_MCP_TOKEN_FILE=/path/token`（权限必须为 600）。桥接脚本只在回环地址允许 http，不跟随重定向，默认校验 TLS。

### 自检

后台 → MCP 接入 → 连接指引 → “运行自检”，检查依赖、密钥、工具数量、Host 登记、传输安全与最近 24 小时调用。
命令行冒烟：

```bash
curl -sS https://example.com/mcp \
  -H 'Authorization: Bearer bd_mcp_xxx' \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
```

---

### 八斗助手（本机 AI 工作台）

助手内置的 DeepSeek Harness 会把 `<DSH_HOME>/profiles/web/cordis.patch.yml` 当作可热加载的用户补丁层，
因此接入 MCP 只需要往这个文件追加一个 `@deepseek-ai/dsh-mcp-client` 条目：

1. 后台「连接指引 → 八斗助手」标签页点「生成接入配置」：
   - 自动新建一个**只读**令牌（cms + system 业务域）；
   - 返回令牌明文（仅一次）、YAML 片段、同步命令；
2. 在助手所在电脑执行一次：

```bash
node helper-mcp-sync.mjs --url "https://站点/mcp" --token "bd_mcp_xxx"
```

脚本只替换带 `# >>> BadouCMS MCP (badoucms)` 标记的托管片段，保留模型/主题等其它配置，
原子写入并收紧到 `0600`，`--remove` 可精确还原。

助手默认数据目录：`~/BadouCMSData/app/dsh-web-home/profiles/web/cordis.patch.yml`。
写入后热加载；没有出现工具时重启一次 AI 工作台。完整原理、助手侧产品化改造与排错见
[八斗助手 × MCP 自动对接](../../docs/八斗助手-MCP对接.md)。

## 6. 配置项（`config/mcp.php`）

| 键 | 说明 |
| --- | --- |
| `protocol_versions` | 支持的协议版本，按新到旧排列，客户端请求更高版本时回落到首个 |
| `expose.allow` / `expose.deny` | 工具前缀白名单/黑名单，黑名单优先 |
| `write_verbs` | 判定写操作的动作词；工具自带 `approval` 同样算写操作 |
| `limits.body` | 请求体上限（字节） |
| `limits.result` | 单次返回上限（字节），超出只返回摘要 |
| `limits.page` | `tools/list` 每页条数，默认 200（一次返回全部工具） |
| `confirm_ttl` | 确认令牌有效期，默认 600 秒 |
| `allow_query_token` | 是否允许 `?token=`，默认关闭 |
| `trust_proxy` | 反向代理场景是否信任 `X-Forwarded-For`，默认关闭 |

运行时安全设置（启用端点、站点域名、额外域名、仅本机、本机允许 HTTP、审计天数）在后台“连接指引”页保存，落到框架配置组 `mcp`（`bd_config`），键名统一 `mcp_` 前缀，遵循插件配置进库的约定。

> **插件配置与插件清单的边界**
> `Server::getModuleInfo()` 旧实现会先 `Config::get($name)`，模块名恰好是 `mcp` 时会把 `config/mcp.php`
> 当成模块信息，启用/停用插件时写回 `modules/mcp/info.ini`，冲掉插件清单。
> 现在该方法只读 `info.ini`（`parse_ini_file` + 请求内静态缓存），两者彻底分开，`config/mcp.php` 可以放心使用。

---

## 7. 升级、卸载与数据

- 升级：后台「插件管理」升级或替换 `modules/mcp/` 后升级，SQL 使用 `CREATE TABLE IF NOT EXISTS`，保留令牌与审计；
- 卸载：后台卸载只删除 `app/` 下复制的文件与 `public/mcp.php`，并注销菜单；
- 3 张表（令牌、审计、工具）与配置组 `mcp` 一律保留；卸载只回收 `app/`、`config/` 复制件、`public/mcp.php`，并移除菜单与配置组。
  删掉配置组里的 `mcp_pepper` 会让所有权牌立即失效，这是应急止血手段。

---

## 8. 开发与自测

```bash
# 语法检查
find modules/mcp -name '*.php' -print0 | xargs -0 -n1 php -l

# 安全逻辑单测（不写库、不联网）
php modules/mcp/tests/security.php
```

单测覆盖：JSON-RPC 校验、JSON Schema 校验、Host 解析、IP/CIDR、确认令牌规范化与参数绑定、
暴露策略与令牌范围、结果信封与截断。

---

## 9. 设计说明

- **端点不引入模型循环**：MCP 只暴露“工具面”，模型由客户端提供，不消耗平台额度，也不保存对话；
- **无状态**：不返回 `Mcp-Session-Id`，每个请求独立鉴权，适合 php-fpm 与多台 Web 服务器；跨请求状态（确认令牌、限流）放共享缓存，多机部署请使用 Redis；
- **不复制业务逻辑**：工具的 `handler` 仍是插件自己的 Service，MCP 只做协议转换、策略过滤和审计；
- **失败要可解释**：依赖缺失、密钥缺失、Host 未登记都会给出中文原因，而不是静默返回空工具列表。
