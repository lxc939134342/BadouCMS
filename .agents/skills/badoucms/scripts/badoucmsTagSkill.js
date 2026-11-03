'use strict';

const fs = require('fs');
const path = require('path');

const {
  normalizeTemplatePlan,
  inferTemplateLayout,
  buildHomeTemplateFromContent,
  prefixTemplateAssetPaths,
  replaceCompanyGlobalFields,
} = require('./badoucmsTagExecutor');
const {
  profileToTemplatePlan,
  normalizeTemplateProfile,
} = require('./badoucmsTemplateProfile');
const {
  validateBadouTemplateContent,
  blockInvalidTemplateResult,
} = require('./badoucmsTagValidator');

function requireFn(deps, name) {
  if (typeof deps[name] !== 'function') {
    throw new Error(`BadouCMS tag skill missing dependency: ${name}`);
  }
  return deps[name];
}

function nonEmptyString(value) {
  return typeof value === 'string' && value.trim() !== '';
}

function normalizeRelativePath(value = '') {
  return String(value || '')
    .replace(/\\/g, '/')
    .replace(/^\/+/, '')
    .replace(/\/+/g, '/');
}

function projectRelativeFilePath(value = '', context = {}, session = {}) {
  const raw = String(value || '').replace(/\\/g, '/');
  const root = String(context.project?.rootPath || context.project?.path || session.projectRoot || context.projectRoot || '')
    .replace(/\\/g, '/')
    .replace(/\/+$/, '');
  if (root && raw.startsWith(`${root}/`)) {
    return normalizeRelativePath(raw.slice(root.length + 1));
  }
  return normalizeRelativePath(raw);
}

function currentFileDirectory(session = {}, context = {}) {
  const filePath = projectRelativeFilePath(session.filePath || context.filePath || '', context, session);
  const index = filePath.lastIndexOf('/');
  return index >= 0 ? filePath.slice(0, index) : '';
}

function projectRelativePath(baseDir = '', childPath = '') {
  return normalizeRelativePath([baseDir, childPath].filter(Boolean).join('/'));
}

function absoluteProjectFilePath(relativePath = '', context = {}, session = {}) {
  const root = context.project?.rootPath || context.project?.path || session.projectRoot || context.projectRoot || '';
  if (!root || !relativePath) return '';
  return path.join(root, relativePath);
}

function readExistingProjectFile(relativePath = '', context = {}, session = {}) {
  const filePath = absoluteProjectFilePath(relativePath, context, session);
  if (!filePath || !fs.existsSync(filePath) || !fs.statSync(filePath).isFile()) return '';
  return fs.readFileSync(filePath, 'utf8');
}

function partialIncludeName(relativePath = '') {
  const match = String(relativePath || '').match(/(?:^|\/)(comm\/(?:head|nav|foot))\.html$/i);
  return match ? match[1] : '';
}

function userWantsSharedPartialExtraction(message = '') {
  const text = String(message || '');
  return /抽离|抽取|提取|拆分|分离|共用文件|公用文件|公共文件|共用模板|公用模板|公共模板|共用部分|公用部分|公共部分|复用文件|复用模板|通用文件|通用模板|comm\/|head\.html|nav\.html|foot\.html|include_partials|partial/i.test(text);
}

function userWantsTemplateConversion(message = '') {
  const text = String(message || '');
  if (/你是什么模型|什么模型|你是.*模型|模型是什么|你是哪一个模型|who are you/i.test(text)) {
    return false;
  }
  if (!userWantsSharedPartialExtraction(text) && !/套标签|模板|动态|bd:(?:nav|list|sort|slide|content)/i.test(text)) {
    return false;
  }
  return true;
}

function userWantsLocalBlockTemplateConversion(message = '') {
  return /选区|选中|片段|局部|区域|区块|模块|这个地方|这里|这一段|当前这段|导航|nav|bd:nav|menu|菜单|二级导航|2级导航|三级导航|header|head|footer|foot|sidebar|侧栏|侧边|页头|头部|页脚|轮播|banner|列表|栏目|新闻|产品|案例|团队|招聘|关于/i.test(String(message || ''));
}

function userWantsWholePageTemplateConversion(message = '') {
  const text = String(message || '');
  if (/整页|全页|整个页面|整个首页|全部|全站|整份文件/.test(text)) {
    return true;
  }
  if (userWantsSharedPartialExtraction(text)) {
    return true;
  }
  if (userWantsLocalBlockTemplateConversion(text)) {
    return false;
  }
  if (/首页|当前页|当前页面|这个页面|这个文件/.test(text) && /套标签|应用标签|改成动态|生成模板|自动/.test(text)) {
    return true;
  }
  if (/新闻|产品|案例|团队|招聘|关于|轮播|banner|列表|详情|栏目|导航|nav|menu|菜单|页脚|footer|header/i.test(text)) {
    return false;
  }
  return /套标签|应用标签|改成动态|生成模板/.test(text);
}

function collectEditableContents(result = {}, normalizeAgentResult) {
  const normalized = normalizeAgentResult(result);
  const items = [];
  if (nonEmptyString(normalized.modifiedSelection)) {
    items.push({ label: 'modifiedSelection', content: normalized.modifiedSelection });
  }
  if (nonEmptyString(normalized.modifiedContent)) {
    items.push({ label: 'modifiedContent', content: normalized.modifiedContent });
  }
  if (Array.isArray(normalized.modifiedSelections)) {
    normalized.modifiedSelections.forEach((item, index) => {
      if (nonEmptyString(item.content)) {
        items.push({ label: `modifiedSelections[${item.index ?? index}]`, content: item.content });
      }
    });
  }
  normalized.operations.forEach((operation, index) => {
    if (['replaceSelection', 'replaceRange', 'replaceFile'].includes(operation.type) && nonEmptyString(operation.content)) {
      items.push({ label: `operations[${index}].content`, content: operation.content });
    }
  });
  return items;
}

function prefixEditableTemplateAssets(result = {}, normalizeAgentResult) {
  const normalized = normalizeAgentResult(result);
  if (nonEmptyString(normalized.modifiedContent)) {
    normalized.modifiedContent = prefixTemplateAssetPaths(normalized.modifiedContent);
  }
  if (nonEmptyString(normalized.modifiedSelection)) {
    normalized.modifiedSelection = prefixTemplateAssetPaths(normalized.modifiedSelection);
  }
  if (Array.isArray(normalized.modifiedSelections)) {
    normalized.modifiedSelections = normalized.modifiedSelections.map((item) => ({
      ...item,
      content: nonEmptyString(item.content) ? prefixTemplateAssetPaths(item.content) : item.content,
    }));
  }
  if (Array.isArray(normalized.operations)) {
    normalized.operations = normalized.operations.map((operation) => {
      if (
        ['replaceFile', 'replaceSelection', 'replaceRange', 'writeProjectFile'].includes(operation.type) &&
        nonEmptyString(operation.content)
      ) {
        return {
          ...operation,
          content: prefixTemplateAssetPaths(operation.content),
        };
      }
      return operation;
    });
  }
  return normalized;
}

function buildTemplateRepairMessage(userMessage, result = {}, issues = []) {
  return [
    '你的上一次输出虽然包含修改，但没有通过 BadouCMS 模板自检。',
    `用户原始需求：${userMessage}`,
    `自检问题：${issues.join('；')}`,
    `上一次输出：${JSON.stringify(result).slice(0, 5000)}`,
    '请重新返回严格 JSON，并修复这些问题。',
    '要求：bd 标签必须成对闭合且不交叉；{$list.*}/{$sort.*}/{$slide.*}/{$content.*} 必须位于对应 bd 标签内部；首页整文件替换时必须按 templatePlan.layout 输出，默认 include_partials 使用 include 头部/导航/页脚；只有用户明确要求 base/extend 时，extends_base 才使用 {extend name="base" /} {block name="main"}...{/block}。',
    '如果当前任务带有选区，禁止整页改写；只能修复选区对应的 modifiedSelection/modifiedSelections/replaceSelection/replaceRange，不能返回整页 modifiedContent。',
    '重复项代表栏目/分类时使用 bd:sort 和 {$sort.*}；重复项代表文章/产品/案例/新闻内容时使用 bd:list 和 {$list.*}；不能把分类列表误套成内容列表。',
    '如果是列表或轮播，删除多余静态重复项，只保留一个完整动态样例项。',
  ].join('\n');
}

function partialWriteOperations(generated = {}, session = {}, context = {}) {
  if (generated.layout !== 'include_partials' || !generated.partials) return [];
  const projectId = context.project?.id || session.projectId;
  if (!projectId) return [];
  const baseDir = currentFileDirectory(session, context);
  const source = String(generated.content || session.currentContent || '');
  const companyFields = Array.isArray(generated.profile?.companyFields) ? generated.profile.companyFields : [];

  return [
    [projectRelativePath(baseDir, 'comm/head.html'), generated.partials.head, '写入公共 head 模板'],
    [projectRelativePath(baseDir, 'comm/nav.html'), generated.partials.nav, '写入公共导航模板'],
    [projectRelativePath(baseDir, 'comm/foot.html'), generated.partials.foot, '写入公共 foot 模板'],
  ]
    .map(([filePath, content, summary]) => {
      let nextContent = content;
      const includeName = partialIncludeName(filePath);
      const hasInclude = includeName && source.includes(`{include file="${includeName}" /}`);
      const existing = hasInclude ? readExistingProjectFile(filePath, context, session) : '';
      if (!nonEmptyString(nextContent) && hasInclude) {
        if (nonEmptyString(existing)) nextContent = replaceCompanyGlobalFields(existing, companyFields);
      } else if (
        includeName === 'comm/foot' &&
        hasInclude &&
        nonEmptyString(existing) &&
        nonEmptyString(nextContent) &&
        !/<footer\b/i.test(nextContent) &&
        /<footer\b/i.test(existing)
      ) {
        const existingContent = replaceCompanyGlobalFields(existing, companyFields).trim();
        const extraContent = nextContent.trim();
        if (extraContent && !existingContent.includes(extraContent)) {
          nextContent = `${existingContent}\n${extraContent}`;
        } else {
          nextContent = existingContent;
        }
      }
      return [filePath, nextContent, summary];
    })
    .filter(([, content]) => nonEmptyString(content))
    .map(([filePath, content, summary]) => ({
      type: 'writeProjectFile',
      projectId,
      path: filePath,
      content,
      summary,
    }));
}

function templateOperations(generated = {}, session = {}, context = {}) {
  return [
    { type: 'replaceFile', content: generated.content },
    ...partialWriteOperations(generated, session, context),
  ];
}

function templateActions(generated = {}, session = {}, context = {}, replaceSummary = '按确认方案替换当前文件') {
  const writes = partialWriteOperations(generated, session, context);
  return [
    { type: 'replaceFile', summary: replaceSummary },
    ...writes.map((operation) => ({ type: operation.type, summary: operation.summary, path: operation.path })),
  ];
}

function createBadoucmsTagSkill(deps = {}) {
  const normalizeAgentResult = requireFn(deps, 'normalizeAgentResult');
  const inferPageType = requireFn(deps, 'inferPageType');

  function validateAgentResult(result = {}, context = {}, userMessage = '') {
    if (!userWantsTemplateConversion(userMessage)) return [];
    const contents = collectEditableContents(result, normalizeAgentResult);
    if (!contents.length) return [];
    const pageType = inferPageType(context.filePath, context.signals?.textSample, userMessage);
    const hasSelection = Boolean(context.selection?.hasText);
    const layout = inferTemplateLayout(result, contents[0]?.content || '', userMessage);
    const profile = normalizeTemplateProfile(
      result.templateProfile || result.profile || result.templatePlan || result.plan || result.template_plan || {},
      context,
      context.signals?.textSample || '',
      userMessage,
    );
    return contents.flatMap((item) =>
      validateBadouTemplateContent(item.content, context, {
        requireTags: true,
        expectHomeBlock: pageType === 'home' && !hasSelection && layout !== 'include_partials',
      }).map((issue) => `${item.label}: ${issue}`)
    ).concat(
      !profile.sections?.length
        ? ['profile: 未生成可用的页面 profile']
        : []
    );
  }

  function attachTemplatePlan(result = {}, session = {}, context = {}, userMessage = '') {
    const normalized = normalizeAgentResult(result);
    const profile = normalizeTemplateProfile(
      normalized.templateProfile || normalized.profile || normalized.templatePlan || normalized.plan || normalized.template_plan || {},
      context,
      session.currentContent,
      userMessage
    );
    const plan = normalizeTemplatePlan(
      profileToTemplatePlan(profile, context, session.currentContent, userMessage),
      context,
      session.currentContent,
      userMessage
    );
    return {
      ...normalized,
      profile,
      templateProfile: profile,
      templatePlan: plan,
      pageType: normalized.pageType || plan.pageType || inferPageType(context.filePath, context.signals?.textSample, userMessage),
      confidence: Math.max(Number(normalized.confidence || 0), Number(plan.confidence || 0)),
      suggestions: Array.isArray(normalized.suggestions) && normalized.suggestions.length
        ? normalized.suggestions
        : context.sortCandidates || [],
    };
  }

  function buildAnalysisOnlyResult(result = {}, session = {}, context = {}, userMessage = '') {
    const normalized = attachTemplatePlan(result, session, context, userMessage);
    return {
      ...normalized,
      reply: normalized.reply || '我已完成页面套标分析，后续发送套标签指令时会直接生成可应用的文件修改。',
      actions: [],
      operations: [],
      modifiedSelection: null,
      modifiedSelections: null,
      modifiedContent: null,
      needUserConfirm: false,
    };
  }

  function buildConfirmedTemplatePlanResult(templatePlan = {}, session = {}, context = {}, userMessage = '', options = {}) {
    const planned = attachTemplatePlan({
      reply: '我已按你确认的套标方案生成模板，请预览后保存。',
      pageType: templatePlan.pageType || 'home',
      confidence: templatePlan.confidence || 0.86,
      templatePlan,
    }, session, context, userMessage);
    const generated = buildHomeTemplateFromContent(
      session.currentContent,
      planned,
      context,
      userMessage,
      { strictValidation: options.strictValidation !== false },
    );
    if (!generated.success) {
      return blockInvalidTemplateResult(planned, [`确认方案执行失败：${generated.message}`], normalizeAgentResult);
    }
    return prefixEditableTemplateAssets({
      ...planned,
      reply: '我已按你确认的套标方案生成模板，请预览后保存。',
      profile: planned.profile || planned.templateProfile || null,
      actions: templateActions(generated, session, context),
      operations: templateOperations(generated, session, context),
      modifiedSelection: null,
      modifiedSelections: null,
      modifiedContent: generated.content,
      needUserConfirm: false,
    }, normalizeAgentResult);
  }

  function applyDeterministicTemplatePlan(result = {}, session = {}, context = {}, userMessage = '', options = {}) {
    if (!userWantsTemplateConversion(userMessage)) return normalizeAgentResult(result);
    if (context.selection?.hasText) return normalizeAgentResult(result);
    if (!userWantsWholePageTemplateConversion(userMessage)) return normalizeAgentResult(result);
    const pageType = inferPageType(context.filePath, context.signals?.textSample, userMessage);
    const plan = result.templatePlan || result.plan || result.template_plan || null;
    const shouldBuildHome = pageType === 'home' && (!plan || !plan.mode || String(plan.mode) === 'deterministicHome');
    if (!shouldBuildHome) return normalizeAgentResult(result);

    const planned = attachTemplatePlan(result, session, context, userMessage);
    const generated = buildHomeTemplateFromContent(
      session.currentContent,
      planned,
      context,
      userMessage,
      { strictValidation: options.strictValidation !== false },
    );
    if (!generated.success) {
      return blockInvalidTemplateResult(planned, [`确定性套标失败：${generated.message}`], normalizeAgentResult);
    }

    return prefixEditableTemplateAssets({
      ...planned,
      reply: planned.reply || '我已按 templatePlan 生成首页 BadouCMS 模板，请预览后保存。',
      profile: planned.profile || planned.templateProfile || null,
      pageType: 'home',
      confidence: Math.max(Number(planned.confidence || 0), 0.86),
      agentSteps: [
        ...(Array.isArray(planned.agentSteps) ? planned.agentSteps : []),
        { name: 'templatePlan', summary: 'AI 识别区块和 scode/gid' },
        { name: 'deterministicApply', summary: `程序按 ${generated.layout} 布局套 bd 标签并完成闭合检查` },
      ],
      actions: templateActions(
        generated,
        session,
        context,
        generated.layout === 'extends_base' ? '替换为继承 base 的首页主体模板' : '替换为当前布局模式的首页模板',
      ),
      operations: templateOperations(generated, session, context),
      modifiedSelection: null,
      modifiedSelections: null,
      modifiedContent: generated.content,
      needUserConfirm: false,
    }, normalizeAgentResult);
  }

  return {
    id: 'badoucms.tag',
    name: 'BadouCMS 套标签',
    description: '分析静态 HTML，生成 templatePlan，并按 BadouCMS 标签规则确定性套标和校验。',

    shouldHandle(message = '') {
      return userWantsTemplateConversion(message);
    },

    executeConfirmedPlan(templatePlan, session, context, userMessage, options = {}) {
      return buildConfirmedTemplatePlanResult(templatePlan, session, context, userMessage, options);
    },

    validate(result, context, userMessage) {
      return validateAgentResult(result, context, userMessage);
    },

    repairMessage(userMessage, result, issues) {
      return buildTemplateRepairMessage(userMessage, result, issues);
    },

    blockInvalid(result, issues) {
      return blockInvalidTemplateResult(result, issues, normalizeAgentResult);
    },

    processAiResult(result, session, context, userMessage, options = {}) {
      let next = attachTemplatePlan(result, session, context, userMessage);
      if (options.analysisOnly) {
        return buildAnalysisOnlyResult(next, session, context, userMessage);
      }
      return prefixEditableTemplateAssets(
        applyDeterministicTemplatePlan(next, session, context, userMessage, options),
        normalizeAgentResult
      );
    },

    processRepairedResult(result, session, context, userMessage, options = {}) {
      if (options.analysisOnly) {
        return buildAnalysisOnlyResult(result, session, context, userMessage);
      }
      return prefixEditableTemplateAssets(
        applyDeterministicTemplatePlan(result, session, context, userMessage, options),
        normalizeAgentResult
      );
    },
  };
}

module.exports = {
  createBadoucmsTagSkill,
};
