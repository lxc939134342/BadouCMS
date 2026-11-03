#!/usr/bin/env node
'use strict';

const fs = require('node:fs');
const { validateBadouTemplateContent } = require('./badoucmsTagValidator');
const executor = require('./badoucmsTagExecutor');
const profile = require('./badoucmsTemplateProfile');

function validateResult(result = {}, context = {}) {
  const contents = [];
  for (const key of ['modifiedContent', 'modifiedSelection']) {
    if (typeof result[key] === 'string' && result[key].trim()) contents.push({ label: key, content: result[key] });
  }
  for (const [index, item] of (result.modifiedSelections || []).entries()) {
    contents.push({ label: `modifiedSelections[${index}]`, content: typeof item === 'string' ? item : item.content ?? item.text ?? item.newText ?? '' });
  }
  for (const [index, operation] of (result.operations || []).entries()) {
    if (['replaceFile', 'replaceSelection', 'replaceRange', 'writeFile', 'createFile'].includes(operation.type)) {
      contents.push({ label: `operations[${index}]`, content: operation.content ?? operation.text ?? operation.newText ?? '' });
    }
  }
  const issues = contents.flatMap((item) => validateBadouTemplateContent(item.content, context).map((issue) => `${item.label}: ${issue}`));
  return { valid: !issues.length, issues: [...new Set(issues)], checked: contents.length };
}

module.exports = { ...executor, ...profile, validateResult, validateBadouTemplateContent };

if (require.main === module) {
  try {
    const input = JSON.parse(fs.readFileSync(process.argv[2] || 0, 'utf8'));
    let result;
    switch (input.action) {
      case 'validate': {
        const issues = validateBadouTemplateContent(input.content, input.context, input.options);
        result = { valid: !issues.length, issues };
        break;
      }
      case 'validateResult': result = validateResult(input.result, input.context); break;
      case 'profile': result = profile.normalizeTemplateProfile(input.profile, input.context, input.content, input.message); break;
      case 'transform': result = executor.buildHomeTemplateFromContent(input.content, input.plan, input.context, input.message, input.options); break;
      default: throw new Error('action 仅支持 validate、validateResult、profile、transform');
    }
    console.log(JSON.stringify(result));
    if (result.valid === false || result.success === false) process.exitCode = 1;
  } catch (error) {
    console.error(error.message);
    process.exitCode = 2;
  }
}
