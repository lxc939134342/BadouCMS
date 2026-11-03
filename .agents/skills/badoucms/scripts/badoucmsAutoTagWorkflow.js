'use strict';

const { validateBadouTemplateContent } = require('./badoucmsTagValidator');
const { defaultTemplateStyleGuideText } = require('./badoucmsTemplateGuide');
const { inferTemplateLayout } = require('./badoucmsTagExecutor');

const MAX_REVIEW_PASSES = 3;
const MAX_HTML_PROMPT_CHARS = 52000;

function nonEmptyString(value) {
  return typeof value === 'string' && value.trim() !== '';
}

function truncateText(value = '', limit = MAX_HTML_PROMPT_CHARS) {
  const text = String(value || '');
  if (text.length <= limit) return text;
  return `${text.slice(0, limit)}\n\n<!-- 内容过长，后续 ${text.length - limit} 字符已省略 -->`;
}

function normalizeOperation(operation = {}) {
  const type = String(operation.type || operation.name || '').trim();
  const content = operation.content ?? operation.text ?? operation.newText ?? operation.modifiedSelection ?? '';
  return {
    ...operation,
    type,
    content,
  };
}

function editableContents(result = {}) {
  const items = [];
  if (nonEmptyString(result.modifiedContent)) {
    items.push({ label: 'modifiedContent', content: result.modifiedContent });
  }
  if (nonEmptyString(result.modifiedSelection)) {
    items.push({ label: 'modifiedSelection', content: result.modifiedSelection });
  }
  if (Array.isArray(result.modifiedSelections)) {
    result.modifiedSelections.forEach((item, index) => {
      const content = typeof item === 'string'
        ? item
        : item?.content ?? item?.text ?? item?.newText ?? '';
      if (nonEmptyString(content)) {
        items.push({ label: `modifiedSelections[${item?.index ?? index}]`, content });
      }
    });
  }
  if (Array.isArray(result.operations)) {
    result.operations.map(normalizeOperation).forEach((operation, index) => {
      if (['replaceFile', 'replaceSelection', 'replaceRange'].includes(operation.type) && nonEmptyString(operation.content)) {
        items.push({ label: `operations[${index}].content`, content: operation.content });
      }
    });
  }
  return items;
}

function hasExecutableEdit(result = {}) {
  return editableContents(result).length > 0;
}

function primaryContent(result = {}, fallback = '') {
  return editableContents(result)[0]?.content || fallback;
}

function validationIssues(result = {}, context = {}, userMessage = '') {
  const contents = editableContents(result);
  if (!contents.length) return ['没有生成可应用的模板修改'];

  const issues = contents.flatMap((item) =>
    validateBadouTemplateContent(item.content, context, {
      requireTags: true,
      expectHomeBlock:
        /首页|home|index/i.test(`${context.filePath || ''} ${userMessage}`) &&
        inferTemplateLayout(result, item.content, userMessage) !== 'include_partials',
    }).map((issue) => `${item.label}: ${issue}`)
  );

  const hasAnyBadouTag = contents.some((item) => /\{bd:[a-zA-Z_][\w-]*/.test(item.content));
  if (!hasAnyBadouTag) issues.push('套标结果没有任何 BadouCMS 标签');

  return [...new Set(issues)].slice(0, 16);
}

function buildPlanMessage(userMessage = '') {
  return [
    '请为当前 HTML 执行 BadouCMS 自动套标的第一步：页面 profile 规划。',
    `用户需求：${userMessage}`,
    '你只需要返回严格 JSON，不要 markdown。',
    '要求：',
    '1. 判断 pageType、layout、site。',
    '2. 识别可套标区块时，先判断每一块的作用/语义，再按 profile.sections 输出：key、title、role、type、transform、tag、scode/gid、markerTexts、startPattern、confidence、reason。',
    '3. 轮播/首屏主视觉不要求必须出现 swiper；它可能是 banner、hero、carousel、slider、video banner、full-screen hero 或自定义结构，只要语义上是展示切换内容的一块，就标记为 type:"slide"/transform:"slide"。',
    '4. 识别公司信息时不要只靠格式猜公司名；请按语义判断 header/footer/logo/contact 区域中的字段，并在 profile.companyFields 输出明确证据项：field、text、variable、selectorHint/markerTexts、confidence、reason。电话/邮箱/WhatsApp/地址可按格式辅助判断；公司名称必须有品牌、logo、copyright 或 header 顶部公司名语义证据，低置信度不要输出。',
    '5. 低置信度也先给最可能值，但不要编造不存在的标签。',
    '6. profile 只负责描述页面骨架和区块，不要直接输出完整 HTML。',
    `\n${defaultTemplateStyleGuideText()}\n`,
    '7. 返回 profile，后续程序会按 profile 先粗套，再做校验和轻审核。',
    'JSON 字段：reply,pageType,confidence,profile,templateProfile,templatePlan,agentSteps,actions,operations,modifiedContent,modifiedSelection,modifiedSelections,needUserConfirm。',
  ].join('\n');
}

function buildReviewMessage({
  userMessage = '',
  originalContent = '',
  candidateContent = '',
  result = {},
  issues = [],
  pass = 1,
} = {}) {
  return [
    `这是 BadouCMS 自动套标工作流第 ${pass} 轮审核。`,
    `用户需求：${userMessage}`,
    '',
    '请审核工具粗套后的模板。如果已经可以交给用户预览，返回 {"ok":true,...}。',
    '如果仍有问题，必须返回可执行修复：operations 或 modifiedContent。',
    '重点检查：bd 标签闭合、变量作用域、重复静态项是否删除、图片/链接/标题/描述/日期是否动态化、原页面 class/js 钩子是否保留。',
    '严禁从头简化重写整页；修复必须基于“工具粗套/上一轮修复后的 HTML”做最小改动，不能删除未识别区块、class、id、脚本钩子或大段原始结构。',
    '返回严格 JSON，不要 markdown。',
    '',
    `程序校验问题：${issues.length ? issues.join('；') : '无'}`,
    '',
    '当前套标结果摘要：',
    JSON.stringify({
      pageType: result.pageType,
      confidence: result.confidence,
      profile: result.profile || result.templateProfile || null,
      templatePlan: result.templatePlan || null,
      actions: result.actions || [],
      agentSteps: result.agentSteps || [],
    }, null, 2).slice(0, 9000),
    '',
    '原始 HTML：',
    truncateText(originalContent),
    '',
    '工具粗套/上一轮修复后的 HTML：',
    truncateText(candidateContent),
    '',
    'JSON 字段：ok(boolean), reply(string), issues(array), agentSteps(array), actions(array), operations(array), modifiedContent(string|null), modifiedSelection(string|null), modifiedSelections(array|null), needUserConfirm(boolean)。',
  ].join('\n');
}

function isProjectOperation(operation = {}) {
  return operation.type === 'writeProjectFile' || operation.type === 'runProjectCommand';
}

function operationKey(operation = {}) {
  return [
    operation.type || '',
    operation.path || '',
    operation.command || '',
    operation.cwd || '',
  ].join(':');
}

function keepBaseProjectOperations(baseOperations = [], repairOperations = []) {
  const baseProjectOperations = (Array.isArray(baseOperations) ? baseOperations : []).filter(isProjectOperation);
  const baseKeys = new Set(baseProjectOperations.map(operationKey));
  const next = baseProjectOperations.slice();
  const keys = new Set(baseKeys);
  (Array.isArray(repairOperations) ? repairOperations : []).forEach((operation) => {
    const key = operationKey(operation);
    if (isProjectOperation(operation) && baseKeys.has(key)) return;
    if (keys.has(key)) return;
    keys.add(key);
    next.push(operation);
  });
  return next;
}

function contentLength(value = '') {
  return String(value || '').replace(/\s+/g, '').length;
}

function isSuspiciousContentLoss(baseContent = '', repairContent = '') {
  const baseLength = contentLength(baseContent);
  const repairLength = contentLength(repairContent);
  if (baseLength < 20000) return false;
  if (!repairLength) return false;
  return repairLength < baseLength * 0.65 && baseLength - repairLength > 12000;
}

function mergeRepairResult(base = {}, repair = {}, normalizeAgentResult) {
  const normalizedRepair = normalizeAgentResult(repair);
  const baseContent = primaryContent(base);
  const repairContent = primaryContent(normalizedRepair);
  const next = {
    ...base,
    ...normalizedRepair,
    templatePlan: normalizedRepair.templatePlan || base.templatePlan || null,
    pageType: normalizedRepair.pageType || base.pageType || 'unknown',
    confidence: Math.max(Number(base.confidence || 0), Number(normalizedRepair.confidence || 0)),
    agentSteps: [
      ...(Array.isArray(base.agentSteps) ? base.agentSteps : []),
      ...(Array.isArray(normalizedRepair.agentSteps) ? normalizedRepair.agentSteps : []),
    ],
  };
  next.operations = keepBaseProjectOperations(base.operations, normalizedRepair.operations);

  if (
    hasExecutableEdit(normalizedRepair) &&
    hasExecutableEdit(base) &&
    isSuspiciousContentLoss(baseContent, repairContent)
  ) {
    const baseIssues = Array.isArray(base.validationIssues) ? base.validationIssues : [];
    const warning = `AI 审核修复结果疑似删除了大量原始代码，已保留程序粗套结果：${contentLength(baseContent)} -> ${contentLength(repairContent)}`;
    next.operations = base.operations || [];
    next.modifiedContent = base.modifiedContent || null;
    next.modifiedSelection = base.modifiedSelection || null;
    next.modifiedSelections = base.modifiedSelections || null;
    next.validationIssues = [...baseIssues, warning];
    next.agentSteps = [
      ...(Array.isArray(next.agentSteps) ? next.agentSteps : []),
      {
        name: 'content_loss_guard',
        summary: warning,
      },
    ];
    next.reply = [
      base.reply || next.reply || '已生成可应用修改。',
      'AI 审核修复疑似删减过多，已自动保留上一版更完整的套标结果。',
    ].filter(Boolean).join('\n');
    return normalizeAgentResult(next);
  }

  if (!hasExecutableEdit(normalizedRepair) && hasExecutableEdit(base)) {
    next.operations = base.operations || [];
    next.modifiedContent = base.modifiedContent || null;
    next.modifiedSelection = base.modifiedSelection || null;
    next.modifiedSelections = base.modifiedSelections || null;
  }
  return normalizeAgentResult(next);
}

async function runBadoucmsAutoTagWorkflow({
  session,
  context,
  userMessage,
  askModel,
  onDelta,
  tagSkill,
  normalizeAgentResult,
  onStatus,
  maxPasses = MAX_REVIEW_PASSES,
} = {}) {
  if (!session || !context || typeof askModel !== 'function' || !tagSkill) {
    throw new Error('BadouCMS 自动套标工作流缺少必要上下文');
  }

  const originalContent = session.currentContent || '';
  const agentSteps = [];
  const pushStep = (name, summary) => {
    const step = { name, summary };
    agentSteps.push(step);
    if (typeof onStatus === 'function') onStatus(summary);
  };

  pushStep('plan', '分析页面结构、栏目候选和可用 bd 标签...');
  const planResult = normalizeAgentResult(await askModel(buildPlanMessage(userMessage), [], onDelta));

  pushStep('coarse_apply', '按分析结果自动粗套 BadouCMS 标签...');
  let result = tagSkill.processAiResult(planResult, session, context, userMessage, {
    analysisOnly: false,
  });
  result = normalizeAgentResult({
    ...result,
    agentSteps: [
      ...(Array.isArray(planResult.agentSteps) ? planResult.agentSteps : []),
      ...agentSteps,
      ...(Array.isArray(result.agentSteps) ? result.agentSteps : []),
    ],
  });

  for (let pass = 1; pass <= maxPasses; pass += 1) {
    const candidateContent = primaryContent(result, originalContent);
    const issues = validationIssues(result, context, userMessage);
    result = normalizeAgentResult({
      ...result,
      validationIssues: issues,
    });
    pushStep('validate', issues.length
      ? `第 ${pass} 轮模板校验发现 ${issues.length} 个问题，交给 AI 审核修复...`
      : `第 ${pass} 轮模板校验通过，交给 AI 做最终审核...`);

    const review = normalizeAgentResult(await askModel(buildReviewMessage({
      userMessage,
      originalContent,
      candidateContent,
      result,
      issues,
      pass,
    }), [], onDelta));
    const reviewOk = review.ok === true || review.needUserConfirm === false && !hasExecutableEdit(review) && issues.length === 0;

    if (reviewOk && issues.length === 0) {
      pushStep('review_done', 'AI 审核通过，准备应用并保存粗套结果。');
      return normalizeAgentResult({
        ...result,
        reply: review.reply || result.reply || 'BadouCMS 自动套标已完成，请预览后保存。',
        agentSteps: [
          ...(Array.isArray(result.agentSteps) ? result.agentSteps : []),
          ...agentSteps,
          ...(Array.isArray(review.agentSteps) ? review.agentSteps : []),
        ],
        needUserConfirm: false,
      });
    }

    if (!hasExecutableEdit(review)) {
      if (issues.length === 0) {
        pushStep('review_done', 'AI 未提出进一步修改，保留当前粗套结果。');
        break;
      }
      pushStep('review_skip', 'AI 没有返回可执行修复，继续保留当前粗套结果。');
      continue;
    }

    pushStep('ai_repair', `AI 已返回第 ${pass} 轮修复，准备再次校验模板。`);
    result = mergeRepairResult(result, review, normalizeAgentResult);
  }

  return normalizeAgentResult({
    ...result,
    reply: result.reply || 'BadouCMS 自动套标已完成，请预览后按需微调。',
    agentSteps: [
      ...(Array.isArray(result.agentSteps) ? result.agentSteps : []),
      ...agentSteps,
    ],
    needUserConfirm: false,
  });
}

module.exports = {
  runBadoucmsAutoTagWorkflow,
  validationIssues,
};
