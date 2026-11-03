# 模板套标签与校验

本目录是套标规则、转换代码和校验脚本的维护来源。助手从当前项目读取本技能，避免在助手或 Harness 中维护另一份标签规则。

1. 读取用户指定的 HTML 或编辑器选区，保留原 DOM、class、id 和脚本钩子。按页面类型和数据语义识别导航、栏目、内容、轮播等区块。
2. 按需阅读 references 中对应标签资料，以及 patterns、examples 中的页面示例。属性以 `scripts/tag-contracts.json` 与当前项目 `modules/cms/taglib/Bd.php` 为准。
3. 从当前项目确认 scode、gid、内容 id 与表单 fcode。缺少数据时询问用户，不猜编号。仅在明确要求整页拆分公共模板时创建 comm/head、comm/nav、comm/foot。
4. 修改后执行本技能的校验脚本。将生成结果保存到临时文件校验，校验通过后才交付；选区任务校验替换片段，不能用磁盘旧文件代替编辑器的新结果。临时文件放系统临时目录，并在完成后删除。
5. 校验失败时按错误修复后重跑；最多修复三轮，仍有错误时报告具体问题，不声称校验通过。校验通过只代表结构与规则检查通过，还需要检查页面效果及栏目数据是否正确。

## 条件判断与变量

按人工套标签的习惯编写简洁模板，默认直接使用 CMS 提供的字段；仅在业务逻辑或实际展示需要时增加条件。

- 标题、日期、简介等普通字段直接输出，不为每个变量例行添加 `isset`、`empty`、`default`、三元表达式或多层 `if`。确有明确的默认展示文案或兼容需求时再补充。
- 空列表优先使用 CMS 标签已有的处理机制，不重复判断列表或循环项是否存在。不要仅为了防御空值而默认给每个区块加一层条件。
- 仅在需要避免实际展示问题时判断可选字段，例如无图片时不生成空图片元素、无链接时隐藏按钮；只有用户要求或空区块会留下不合理的标题、背景、空白时，才判断是否隐藏整个区块。
- 保留导航高亮、权限、功能开关、页面类型等必要业务判断，以及原模板中仍有实际作用的条件。
- 能直接使用标签变量时，不额外创建临时变量、重复赋值或构造复杂表达式。需要条件时使用能清楚表达需求的简单写法，避免重复判断和不必要的嵌套。
- 按字段含义判断空值。数值 `0` 或字符串 `"0"` 可能是有效数据，不得一律通过 `empty` 或真假判断将其隐藏。
- 交付前检查新增条件是否有明确用途，删除多余的防御性判断；不为减少 `if` 数量而移除必要业务逻辑，也不为符合本规则重写用户指定范围外的模板。

## 执行脚本

脚本路径相对于本 Skill 目录。使用项目命令工具执行，沿用该工具的审批机制。

- 校验已有模板：`node scripts/validate-template.js <模板文件...>`。输出错误、警告和行号；退出码 0 表示无结构错误，1 表示错误，2 表示调用失败。
- 校验内存中的编辑器结果：`node scripts/template-task.js <临时JSON文件>`，或通过 stdin 输入 JSON。输出结构化 JSON，退出码语义同上。

单个片段的输入示例：

```json
{"action":"validate","content":"{bd:slide gid=\"实际分组编号\"}{$slide.pic}{/bd:slide}","context":{},"options":{"requireTags":true}}
```

校验助手返回的全部修改：`{"action":"validateResult","result":{"modifiedContent":"...","operations":[]},"context":{}}`。返回 valid、issues、checked；checked 为 0 时没有模板内容可校验，不能据此声称已校验修改。

如需程序转换 HTML，`template-task.js` 也支持 `profile` 与 `transform`。转换能力由 scripts 中的 `badoucmsTemplateProfile.js`、`badoucmsTagExecutor.js` 提供，作为可选工具；AI 可直接编写模板。`transform` 接收 content、plan、context、message、options，返回 success、content、partials 等数据。不要向通用网站生搬首页转换逻辑；优先按用户指定范围处理。

源码版本变更后，可以在项目根目录运行 `node .agents/skills/badoucms/scripts/check-skill-sync.js` 检查标签契约和文档是否跟当前实现一致。
