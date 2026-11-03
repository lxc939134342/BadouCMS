'use strict';
const { validateTemplate } = require('./validate-template');

function validateBadouTemplateContent(content = '', context = {}, options = {}) {
  const issues = [];
  const source = String(content || '');
  issues.push(...validateTemplate(source).errors);
  const tokenRegex = /\{\/bd:([a-zA-Z_][\w-]*)\}|\{bd:([a-zA-Z_][\w-]*)([^{}]*)\}/g;

  const scopeRules = [
    { variable: 'list', tags: ['list'] },
    { variable: 'slide', tags: ['slide'] },
    { variable: 'nav(?:\\d+)?', tags: ['nav'], pattern: true },
    { variable: 'link', tags: ['link'] },
    { variable: 'tags', tags: ['tags'] },
    { variable: 'pics', tags: ['pics'] },
    { variable: 'search', tags: ['search'] },
    { variable: 'select', tags: ['select'] },
    { variable: 'message', tags: ['message'] },
    { variable: 'form', tags: ['formlist'] },
    { variable: 'comment', tags: ['comment'] },
    { variable: 'commentsub', tags: ['commentsub'] },
    { variable: 'loop', tags: ['loop'] },
  ];
  const events = [];
  source.replace(tokenRegex, (...args) => {
    events.push({ index: args[args.length - 2], match: args[0], closeName: args[1], openName: args[2], attrs: args[3] || '' });
    return args[0];
  });
  const defaultScopes = new Map(scopeRules.filter((rule) => !rule.pattern).map((rule) => [rule.tags[0], rule.variable]));
  defaultScopes.set('nav', 'nav');
  const variables = /\{\$([A-Za-z_][\w]*)\./g;
  let variable;
  const aliases = new Set([...defaultScopes.values()]);
  for (const event of events) {
    const alias = event.attrs.match(/\balias\s*=\s*["']([^"']+)["']/)?.[1];
    if (alias) aliases.add(alias);
  }
  while ((variable = variables.exec(source))) {
    if (!aliases.has(variable[1])) continue;
    const active = [];
    for (const event of events) {
      if (event.index >= variable.index) break;
      if (event.closeName) { active.pop(); continue; }
      if (/\/\s*$/.test(event.attrs)) continue;
      const alias = event.attrs.match(/\balias\s*=\s*["']([^"']+)["']/)?.[1];
      active.push(alias || defaultScopes.get(event.openName) || event.openName);
    }
    if (!active.includes(variable[1])) issues.push(`{$${variable[1]}.*} 出现在对应标签作用域之外`);
  }

  if (options.requireTags && !/\{bd:[a-zA-Z_][\w-]*/.test(source)) {
    issues.push('套标签结果中没有任何 {bd:*} 标签');
  }

  if (options.expectHomeBlock && /<!doctype|<html\b|<head\b|<body\b/i.test(source)) {
    issues.push('首页子模板仍包含完整 html/head/body 外壳，应按当前 layout 抽离公共 head/nav/foot 或只保留主体块');
  }

  return [...new Set(issues)].slice(0, 12);
}

function blockInvalidTemplateResult(result = {}, issues = [], normalizeAgentResult) {
  const normalized = normalizeAgentResult(result);
  return {
    ...normalized,
    reply: [
      normalized.reply || 'AI 生成了修改，但模板自检没有通过，所以我没有应用到编辑器。',
      `需要修正：${issues.slice(0, 6).join('；')}`,
    ].join('\n'),
    actions: [],
    operations: [],
    modifiedSelection: null,
    modifiedSelections: null,
    modifiedContent: null,
    needUserConfirm: true,
  };
}

module.exports = {
  validateBadouTemplateContent,
  blockInvalidTemplateResult,
};
