# CMS 的 AI Agent 功能

后台总助手和 `ContentAgent` 都可以使用这里注册的 CMS 工具。工具按当前账号的 CMS 权限开放。批量复制翻译默认整项任务确认一次，后台自动分批保存；选择“自动批准”可直接提交这类任务。其他写操作继续按各自审批规则执行。AI 配置、业务逻辑和数据访问都放在本目录，通过原有 CMS Model 访问数据库，不给原有 Model 增加 Agent 方法。

## 文件放在哪里

```text
agent/
├── config.php                     # 注册各业务组，设置助手场景和常驻工具
├── article.php                    # 文章工具定义
├── category.php                   # 栏目工具定义
├── settings.php                   # 站点、公司信息工具定义
├── form.php                       # 表单、字段和提交记录工具定义
├── language.php                   # 语言查询、复制预览和执行
├── translation.php                # 手动核对原文/译文
├── task.php                       # 整项后台任务的预览、提交、进度
├── task/LanguageTranslateTask.php  # 通用队列的 CMS 翻译处理器
├── ContentAgent.php               # 可选的 CMS 专属助手
└── service/
    ├── CmsAgentService.php         # 共用的语言校验、权限检查和写入锁
    ├── ArticleAgentService.php
    ├── CategoryAgentService.php
    ├── SettingsAgentService.php
    ├── FormAgentService.php
    ├── LanguageAgentService.php
    └── TranslationAgentService.php
```

配置文件返回数组，声明 `name`、`label`、`description`、`permission`、`properties` 和 `handler`。写操作加 `approval => true`，危险操作可填写明确的审批原因。`article.php` 中有逐项注释，公共接入说明见 [插件接入 AI](../../../app/common/agent/README.md)。

扩展功能时，在对应业务配置的 `tools` 数组增加工具，在对应 Service 中写执行方法。如果是独立业务，则新建小写业务名的配置文件和 `业务名AgentService.php`，然后加入 `config.php` 的 `groups`。配置只声明接口，Service 负责数据范围、校验和执行。

常驻工具统一在本目录的 `config.php` 中通过 `resident_tools` 声明，分组默认继承，后台总助手与 CMS 专属助手都读取这份配置。文章写作、栏目创建、复制翻译的规则由各业务组的 `guidelines` 提供。新增 CMS 常驻能力无需修改 `app/common/agent/AdminAgent.php`。公共加载器仍按插件启用状态、场景与账号权限过滤，常驻加载不会改变原审批要求。

## 已接入的工具

当前共 95 个工具，查询和预览直接返回结果。批量后台任务默认一次审批，自动批准仅开放给任务提交；其他新增、修改、删除、发布、复制和保存译文需要审批。

| 业务 | 工具名 | 用途 |
| --- | --- | --- |
| 文章 | `cms_article_search` / `cms_article_read` | 按标题查文章、读取正文 |
| 文章 | `cms_article_create` | 在列表栏目添加文章草稿 |
| 文章 | `cms_article_summarize` / `cms_article_publish` | 生成摘要预览、单独审批发布 |
| 栏目 | `cms_category_search` / `cms_category_read` / `cms_category_create` / `cms_category_update` | 查栏目与模型、读取全部字段、添加栏目、修改已有栏目 |
| 站点 | `cms_site_read` / `cms_site_create` / `cms_site_update` | 查询、添加、局部修改站点信息 |
| 公司 | `cms_company_read` / `cms_company_create` / `cms_company_update` | 查询、添加、局部修改公司信息 |
| 表单 | `cms_form_search` / `cms_form_read` | 查询表单和字段 |
| 表单 | `cms_form_create` / `cms_form_update` / `cms_form_delete` | 创建表单、改名称、删除定义 |
| 表单字段 | `cms_form_field_create` / `cms_form_field_update` / `cms_form_field_delete` | 增加文本字段、修改属性、删除字段 |
| 表单数据 | `cms_form_submissions` | 分页查询当前后台语言的提交记录 |
| 语言 | `cms_language_list` | 查询实际语言编码和启用状态 |
| 语言 | `cms_language_copy_preview` / `cms_language_copy` | 跨语言复制预览和审批执行 |
| 翻译 | `cms_language_translation_preview` / `cms_language_translate` | 读取待翻译原文、模型生成译文、审批保存 |
| 后台任务 | `cms_language_task_preview` / `cms_language_task_start` / `cms_language_task_status` | 固定整个复制翻译范围、一次确认入队、查询真实进度 |

可以直接在聊天中提出这些要求：

- “在新闻栏目下面添加一个公司动态栏目，使用文章模型。”
- “在公司动态下添加一篇文章，标题是……，正文是……，先保存草稿。”
- “把中文站点标题改成……，其他信息保持原样。”
- “创建一个询价表单，增加联系人和手机字段，并查看已有提交。”
- “把中文内容复制到英文，先让我看看数量。”

目标名称重复或未给出必要内容时，助手应继续询问。审批卡片成功执行后才算完成，模型口头表示“已添加”不能替代工具执行结果。

## 文章与栏目

### 后台能力补齐

新增 `resources.php` 和 `management.php` 两组工具，后台总助手与 CMS 助手共用，按原后台权限节点过滤。

| 后台业务 | Agent 覆盖 |
| --- | --- |
| 文章 | 原新增/发布，加分页列表、完整字段详情、修改、删除、同语言栏目间复制/移动 |
| 单页 | 查询、详情、正文与 SEO 修改；随栏目创建，不单独新增 |
| 栏目 | 原查询/新增/编辑，加删除；子栏目、正文、副栏目引用校验 |
| 站点与公司 | 原读取/新增/编辑，加删除配置记录 |
| 轮播图、友情链接、标签、自定义标签 | 查询、详情、新增、修改、删除 |
| 语言区域 | 查询、详情、新增、修改、删除；默认语言、启用状态和关联数据限制沿用模型 |
| 内容模型 | 查询、详情、新增、修改、删除；系统模型和有关联数据的模型不能删除 |
| 扩展字段 | 查询、详情、新增、属性修改、删除；建列/删列沿用模型事件 |
| 留言 | 查询、详情、新增、回复/审核修改、删除 |
| 会员评论 | 查询、详情、审核/禁用、删除，不伪造会员评论 |
| 表单提交 | 原分页查询，加按记录 ID 删除 |
| CMS 全局配置 | 读取和修改 API、评论、留言、表单、模板、SEO 等模块配置；密钥不回显 |
| 前台扩展路由 | 读取，按单条规则新增/修改/删除，保留其他路由 |

资源工具命名为 `cms_{业务}_{search/read/create/update/delete}`，文章详情为 `cms_article_read_detail`、分页列表为 `cms_article_list`，避免与旧工具冲突。写入 `fields` 为字段对象，查询/详情返回允许字段，未提供的字段保留原值。修改和删除必须带详情返回的 `snapshot`，审批期间数据变化需重新读取。栏目删除使用 `cms_category_read` 返回的数据库 `id` 和 `snapshot`，不是 `scode`。

扩展字段已有物理列的名称、类型和模型归属保持不变；当前支持修改描述、选项与排序。内容扩展值使用 `cms_content_ext_read/update`，读取真实定义后修改。批量属性操作、站点统计脚本、表单物理表迁移和文件导入仍需后续专项接入，不能声称后台每个按钮均已覆盖。资源详情正文最多返回 12000 字并标记截断；截断正文不得原样覆盖原全文。

新增前调用 `cms_category_search`，使用结果中的 `language`、`scode` 和 `mcode`，不要把数据库 `id` 当成业务编码。

文章新增必填 `language`、`scode`、`title`、`content`；可选 `description`、`keywords`、`author`、`source`、`ico`。标题最多 100 字，正文最多 100000 字，HTML 经安全清理。只接受当前语言已启用的列表栏目；文章保存为草稿，并建立扩展数据行。发布使用独立的 `cms_article_publish` 审批。

栏目新增必填 `language`、`name`、`mcode`、`aucode`、`filename`。Agent 默认把中文栏目名翻译成简洁英文，生成通用编码和 URL 名称；如“服务解决方案”生成 `service_solutions` 与 `service-solutions`，同类栏目已有统一编码前缀时沿用（如 `geo_service_solutions`），不要求用户手填。通用编码最多 100 字，仅允许小写字母、数字、下划线；URL 名称最多 30 字，不含路径或扩展名，仅允许小写字母、数字、连字符、下划线。同语言重名停止写入，不覆盖已有栏目；空值、非法格式在审批前交回模型修正。创建结果和栏目查询均返回这两个字段。`pcode` 是父栏目的 `scode`，默认 `0` 表示顶级。可选 `listtpl`、`contenttpl`、`description`，省略模板时沿用模型默认模板。父栏目必须属于当前语言；单页模型沿用 CMS 事件自动建立单页。

修改已有栏目先调用 `cms_category_read(scode)` 读取当前语言下的详情、可编辑字段、会员等级选项和 `snapshot`，再调用 `cms_category_update`，必填 `language`、`scode`、读取返回的原始 `snapshot`，其余仅传用户要求修改的字段。支持栏目表单全部 22 个业务字段：名称、通用编码、URL 名称、父栏目、模型、列表/详情模板、副名称、跳转链接、缩略图/大图、SEO 标题/关键词/描述、栏目描述1/2/3、显示状态、排序、会员等级、权限类型和权限不足提示。省略保留原值，空字符串显式清空可选字段。系统 ID、`scode`、`acode`、创建/更新时间和操作人员不能通过工具直接改写。仅改名称不会自动改链接或跨语言通用编码，不自动修改其他语言的关联记录。

栏目修改工具与详情工具常驻声明在 CMS 插件 `config.php`，后台总助手和 CMS 助手共用，沿用栏目查询/编辑权限和审批流程。审批卡展示栏目名及各字段修改前后的值；提交不代表已保存，工具成功后才报告完成。服务端在审批前及实际保存时校验语言、版本、重名、模板路径、字段范围、父子层级循环和模型有效性，审批期间栏目变化需重新读取。切换为单页模型时，多条已有内容不能直接转换；创建占位单页仍需单页新增权限，并沿用原模型事件和 CMS 缓存清理。

## 站点与公司信息

先调用对应的 `read` 工具。`exists=false` 时使用 `create`，已有配置使用 `update`。写入必填读取结果的 `language`，其他参数只填写用户明确要求变动的字段，未提供的字段保持原值。填写空字符串表示清空该字段。

| 类型 | 可填写的字段 |
| --- | --- |
| 站点 | `title` 标题、`subtitle` 副标题、`domain` 站点地址、`logo` LOGO 地址、`keywords` 关键词、`description` 描述、`icp` 备案号、`theme` 已安装主题目录、`copyright` 版权信息 |
| 公司 | `name` 名称、`address` 地址、`postcode` 邮编、`contact` 联系人、`mobile` 手机、`phone` 电话、`fax` 传真、`email` 邮箱、`qq` QQ、`weixin` 微信图片地址、`blicense` 营业执照代码、`other` 其他信息 |

长度限制集中在 `SettingsAgentService::FIELDS`，工具参数说明和后端校验共用这份定义。邮箱会校验格式，主题必须已经安装；统计脚本没有开放给 AI 修改。

## 表单管理

表单定义和字段在各语言之间共用，提交记录按当前后台语言筛选。

- 创建：`form_name` 是显示名称，`table_name` 是表名后缀，例如 `inquiry`，工具自动加 `cms_diy_`，并通过原模型事件实际建表。
- 加字段：使用查询得到的 `fcode`，填写英文 `name`、中文 `description`，可选 `required` 和 `sorting`。目前字段为最长 255 字的文本；不能覆盖 `id`、`acode`、`create_time`。
- 改字段：使用字段 `id`，可改说明、必填要求和排序，保留字段名和已有值。
- 删字段：实际删除数据列，该字段的历史数据也会永久删除，审批卡片会明确说明。
- 改表单：只修改显示名称，不修改物理表名。
- 删表单：删除表单及字段定义，保留数据表和历史提交；删除后不能再通过该表单工具查询这些历史记录。系统在线留言表单不能删除。

## 中文复制到英文

1. 调用 `cms_language_list` 确认实际编码，通常中文为 `cn`、英文为 `en`，目标语言必须已经启用。
2. 调用 `cms_language_copy_preview`，参数是 `source`、`target`、可选 `include_settings`、`include_content`（均默认 `true`，兼容原整站复制）和 `source_scode`。只要求栏目时，两项必须设为 `false`。返回新增数量、跳过数量、源编码补齐数量，以及 `snapshot`。
3. 说明预览结果，使用同一组参数及返回的 `snapshot` 调用 `cms_language_copy`，等待审批。

复制范围和规则：

- 复制栏目、文章、单页和已有扩展字段数据，保留原文、图片及附件地址，不自动翻译。
- `source_scode` 为空复制全部；指定时复制该栏目及子栏目的内容，必要的父栏目只补结构。每次最多 2000 条内容，超过时按栏目分批。
- 重新生成目标 `scode` 和内容 ID，映射父栏目、主栏目、子栏目以及扩展数据的 `contentid`。
- 通过 `aucode` 关联同一内容的不同语言，已有对应内容跳过。源栏目或内容缺少 `aucode` 时会补齐，预览会说明数量，执行还会检查相应编辑权限。
- 新内容保存为草稿，目标语言已有内容及配置不覆盖。`include_settings=true` 时，只补目标缺失的站点和公司信息。
- 表单定义共用，不复制表单或历史提交记录。
- 审批前后数据发生变化，快照校验会要求重新预览。重复复制跳过已有对应记录。
- 复制失败或途中停止时，清理本次新增记录并恢复本次补齐的源编码；之前已完成的其他操作保持有效。

工具权限沿用原 CMS 节点，复制要求 `cms.content/copy`、`cms.content/add`、`cms.content_sort/add`，以及相关查询权限。涉及单页、源编码补齐或缺失配置时，再检查对应的单页新增、内容/栏目编辑、站点/公司新增权限。

只复制栏目时不要求内容新增或单页新增权限，也不触发空白单页创建。复制审批卡展示真实语言名称、栏目范围和名称、新增与跳过数量、是否包含正文和配置；`snapshot` 仅用于内部版本校验，在完整参数详情中保留。

## 翻译栏目、文章和单页

用户要求“复制中文栏目到英文，然后翻译”或批量翻译时，默认调用 `cms_language_task_preview`，使用同一组参数和返回的 `snapshot` 调用 `cms_language_task_start`。`kind` 支持 `categories`、`contents`、`both`；只提到栏目时使用 `categories`，不带出正文。复制后翻译指定 `copy_first=true`，复制和后续翻译共用一次审批。站点配置只有用户明确要求时才设置 `include_settings=true`，其复制不会自动翻译配置字段。

审批卡展示源/目标语言、范围和数量。确认后任务入队，后台按记录及字数限制自动处理，任务卡展示检查进度、保存/跳过数量，支持停止和翻译失败后继续剩余部分。选择“自动批准”可直接提交该任务；其开关不绕过其他 CMS 写工具的审批。任务的 `submitted=true` 只表示已入队，只有 `status=completed` 才表示完成，不能再让用户逐批批准。

范围在提交时固定为源记录 ID，后来新增的记录不自动纳入。审批快照变化要求重新预览；同一会话和同一快照重复提交不生成重复任务。每批重新检查账号权限、模块状态和停止信号。失败保留已完成批次，复制阶段中断需要重新预览，翻译阶段可以重试剩余部分。

仅当用户明确要求逐批审阅译文时，使用以下手动流程：

1. 调用 `cms_language_translation_preview`，指定 `source`、`target`、`kind`（`categories` 栏目或 `contents` 文章及单页）、可选 `source_scode`、`after_id` 和 `limit`。
2. 将返回的 `items.fields` 翻译为目标语言，保留每条记录的目标 `id` 和字段名称，使用本批 `snapshot` 及相同读取参数调用 `cms_language_translate`。
3. 卡片展示原文和译文，批准后保存。`has_more=true` 时使用 `next_after_id` 读取下一批，再生成译文和审批；不能沿用旧快照。

栏目支持名称、SEO 标题、关键词和描述；文章/单页支持标题、副标题、关键词、描述和正文。默认翻译目标仍与源文相同或目标为空的文字字段，保护已有不同内容。这是内容保护规则，不代表判定其为英文。纯拉丁字母可能是英文、其他语言、品牌或无意义字符串，由模型按实际文字判断，需要翻译的生成译文，无需改变的原样返回。

用户要求补译英文中残留中文时，预览和执行传相同的 `repair_mixed=true`（默认 `false`）。此选项仅对 `en` / `en-*` / `en_*` 目标语言生效：对可见文字仍含汉字的目标字段，用目标当前文字补译，提示模型保留已有英文；HTML 属性、图片路径、脚本和样式不参与中文残留判断。含汉字仅是补译候选判断，不是完整语言识别。已发布内容、源语言、编号、栏目层级、模板及资源地址仍不能修改。按 `aucode` 匹配，未关联或未复制记录不会自动创建。

模型返回值与目标完全相同时，不修改 CMS 记录及更新时间，也不计为 `saved`；计为跳过，并记录“模型保持原样，未生成新译文”，不能据此声称文本已是英文。Agent 自有 `cms_agent_translation_review` 表仅存字段检查结果及源/目标值的哈希，安装和升级统一由框架导入 `modules/cms/install.sql` 创建，不使用独立升级 SQL；后续相同版本不重复检查，源文或目标值变化会使旧指纹失效，不改 CMS 业务表结构。只有全部字段保持原样才将整条记录计为跳过，部分字段变化仍计为保存一条。

预览及新任务 `progress.skipped_items` 返回源/目标 ID、标题、原因编码和中文说明，最多保留前 100 条，`skipped_items_truncated` 表示明细未完全展示；总数包含全部跳过记录。任务卡可展开查看，模型可通过 `cms_language_task_status` 解释具体记录。旧任务未记录明细，不能从汇总数字推测其 ID。未关联、已发布、已有不同内容、空文字、已检查原样和已处理分别说明。

每批最多 10 条、24000 字，超长单条正文明确停止，不截断或部分保存。正文必须保留原 HTML 标签、属性、图片及链接；字段不完整、目标不属于预览或快照过期时拒绝保存。本批失败或停止时恢复已写字段，已成功的复制或前批译文保留。

保存译文在审批前进行只读校验：模型复用旧快照、字段或范围错误时，先返回工具错误，要求重新读取并生成译文，不生成无法批准的确认卡。已有过期审批可点击“重新读取并生成译文”；原保存不会执行，新译文通过预检后才出现可点击的确认保存按钮。数据在等待确认期间改变时仍拒绝旧保存。快照只绑定审批参数和本批真实记录，不绑定跳过数量或中文展示文案，避免无关统计变化导致按钮置灰。

后台生成请求只提供 `id` 和 `fields`，展示用的外层 `name` 不进入模型资料。回复通过 `TranslationResponse` 规范化，兼容单条对象、单独的 `items` 包装、精确的数字字符串 ID 和旧展示 `name`；未知属性、遗漏或重复记录、错误字段与非字符串译文仍拒绝。格式校验失败时在保存前自动重试一次，仍失败则显示具体格式原因并保留前批进度。日志只记录结构原因和记录 ID，不保存原始正文或完整模型回复。

读取沿用语言/栏目查询权限；保存工具要求栏目编辑权限，正文保存再检查内容编辑权限，单页还检查单页查询和编辑权限。站点/公司配置、扩展字段、图片说明和附件文件内文的翻译尚未接入。

Agent 写入共用数据库锁，编号和重复检查在锁内完成；任务另有独占执行锁，避免多个 worker 重复处理同一任务。普通后台的写入仍按原流程执行。这不是整个 CMS 的全局事务。旧站 MyISAM 表和表单 DDL 无法靠事务完整回滚，多步复制采用本次新增记录的失败清理。

## 后台执行器

队列表为 `{数据库前缀}agent_task`，CMS 使用通用队列处理器 `LanguageTranslateTask`。由 `aiagent` 插件的 `install.sql` 创建及补建；业务请求不需要建表权限。默认 FPM 模式免部署：响应结束后执行一段任务，按批保存进度，页面自动唤醒剩余部分，无需再次审批。

关闭页面后保留进度，重新打开会自动接续；纯 FPM 环境没有后续请求或定时任务时，不能保证剩余任务持续执行。需要持续消费时，可设置 `modules/aiagent/settings/agent.php` 的 `queue.mode='cli'`，通过 Supervisor 维护以下常驻命令（工作目录为项目根目录）：

```sh
php think agent:task --watch
```

也可用定时任务运行 `php think agent:task --once`；`--id=123` 指定任务。后台与 CLI 共用数据库、缓存和 AI 凭证。权限撤回后不得继续执行；十分钟无心跳的翻译阶段可自动恢复，复制阶段要求重新预览，持锁的任务不会被重复启动。配置及限制见 [通用队列说明](../../../docs/agent-task-queue.md)。

## 文件导入安排

Word、Excel、PDF 导入按本次约定留到下一阶段，尚未注册工具。后续流程为：读取文件并识别正文/表格（扫描 PDF 需要 OCR），预览识别结果，确定目标栏目和字段映射，再审批导入为草稿。原文件内容作为资料处理，不能作为 Agent 指令执行。

## 验证

```sh
php tests/ai/agent-extension.php
php tests/ai/cms-tools.php
php tests/ai/cms-worker-runtime.php
php tests/ai/cms-translation-response.php
php tests/ai/agent-queue.php
node tests/ai/agent-approval.cjs
```

`cms-tools.php` 使用本机 MySQL 创建独立临时数据库，加载 CMS 安装表结构，验证真实建表、字段变更、语言关联、去重、失败和停止清理，以及 33 条内容自动处理四批、失败后续跑、范围固定与权限隔离。结束后删除测试库。数据库账号需要建库和删库权限；不写入业务数据库，不调用真实模型。
