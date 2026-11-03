'use strict';

const { validateBadouTemplateContent } = require('./badoucmsTagValidator');
const {
  buildHomeDefaultProfile,
  normalizeTemplateProfile,
  profileToTemplatePlan,
} = require('./badoucmsTemplateProfile');

function normalizeText(value = '') {
  return String(value || '').replace(/\s+/g, '').toLowerCase();
}

function findSortByNames(context = {}, names = [], fallback = '') {
  const sorts = Array.isArray(context.sorts) ? context.sorts : [];
  const normalizedNames = names.map(normalizeText).filter(Boolean);
  const exact = sorts.find((sort) => normalizedNames.some((name) =>
    normalizeText(sort.name) === name ||
    normalizeText(sort.subname) === name ||
    normalizeText(sort.filename) === name ||
    normalizeText(sort.urlname) === name
  ));
  if (exact?.scode) return String(exact.scode);

  const partial = sorts.find((sort) => normalizedNames.some((name) => {
    const haystack = normalizeText(`${sort.name || ''}${sort.subname || ''}${sort.filename || ''}${sort.urlname || ''}`);
    return name && (haystack.includes(name) || name.includes(normalizeText(sort.name)));
  }));
  return String(partial?.scode || fallback || '');
}

function templatePlanSections(result = {}) {
  const plan = result.templatePlan || result.plan || result.template_plan || result.templateProfile || result.profile || result;
  return Array.isArray(plan?.sections) ? plan.sections : [];
}

function normalizeLayout(value = '') {
  const layout = normalizeText(value).replace(/-/g, '_');
  if (/include|partial|import|引入/.test(layout)) return 'include_partials';
  if (/raw|body|主体|none|无外壳/.test(layout)) return 'raw_body';
  if (/extend|base|继承/.test(layout)) return 'extends_base';
  return '';
}

function inferTemplateLayout(result = {}, content = '', userMessage = '') {
  const plan = result.templatePlan || result.plan || result.template_plan || result.templateProfile || result.profile || null;
  const planned = normalizeLayout(plan?.layout || result.layout || '');
  const message = String(userMessage || '');
  if (/模板继承|继承\s*base|extend/i.test(message)) {
    return 'extends_base';
  }
  if (planned === 'include_partials' || planned === 'raw_body') return planned;
  if (planned === 'extends_base') return 'include_partials';
  if (/不使用模板继承|不要模板继承|不用模板继承|不要继承|不用继承|不要\s*base|不用\s*base|模板引入|模板包含|include|partial|抽离|抽取|提取|拆分|分离|公共文件|公用文件|共用文件|通用文件|公共模板|公用模板|共用模板|通用模板|公共部分|公用部分|共用部分|复用文件|复用模板|公共头|公共尾|head|foot/i.test(message)) {
    return 'include_partials';
  }
  if (/只要主体|只输出主体|不要外壳|raw_body/i.test(message)) {
    return 'raw_body';
  }
  if (/\{include\s+file=/.test(content)) return 'include_partials';
  return 'include_partials';
}

function defaultHomeTemplatePlan(context = {}, content = '', userMessage = '') {
  return buildHomeDefaultProfile(context, content, userMessage);
}

function normalizeTemplatePlan(plan = {}, context = {}, content = '', userMessage = '') {
  const fallback = defaultHomeTemplatePlan(context, content, userMessage);
  const source = plan && typeof plan === 'object' ? plan : {};
  const sourceSections = Array.isArray(source.sections) ? source.sections : [];
  const fallbackByTitle = new Map(fallback.sections.map((section) => [normalizeText(section.title || section.key), section]));
  const sections = (sourceSections.length ? sourceSections : fallback.sections)
    .map((section) => {
      const fallbackSection = fallbackByTitle.get(normalizeText(section.title)) || {};
      return {
        ...fallbackSection,
        ...section,
        key: section.key || section.id || fallbackSection.key || fallbackSection.type || 'section',
        type: section.type || fallbackSection.type || 'sortList',
        title: section.title || fallbackSection.title || section.name || '未命名区块',
        tag: section.tag || fallbackSection.tag || '',
        scode: String(section.scode || section.sortScode || section.contentScode || fallbackSection.scode || ''),
        gid: String(section.gid || section.groupId || fallbackSection.gid || ''),
        confidence: Number(section.confidence || fallbackSection.confidence || source.confidence || 0.7),
        enabled: section.enabled !== false,
        reason: section.reason || section.summary || fallbackSection.reason || '',
      };
    });

  return {
    ...fallback,
    ...source,
    mode: source.mode || fallback.mode,
    pageType: source.pageType || fallback.pageType,
    layout: inferTemplateLayout({ templatePlan: source }, content, userMessage),
    confidence: Number(source.confidence || fallback.confidence || 0.75),
    sections,
    templateProfile: source.templateProfile || source.profile || fallback,
  };
}

function findPlanSection(result = {}, types = [], titleHints = []) {
  const normalizedTypes = types.map(normalizeText);
  const normalizedTitles = titleHints.map(normalizeText);
  const sections = templatePlanSections(result);
  const titleMatched = sections.find((section) => {
    const title = normalizeText(`${section.title || ''}${section.marker || ''}${section.name || ''}`);
    return normalizedTitles.some((hint) => hint && title.includes(hint));
  });
  if (titleMatched) return titleMatched;

  return sections.find((section) => {
    const type = normalizeText(section.type || section.kind || section.name);
    return normalizedTypes.includes(type);
  }) || null;
}

function sectionScode(result, context, types, titleHints, fallback = '') {
  const section = findPlanSection(result, types, titleHints);
  return String(section?.scode || section?.sortScode || section?.contentScode ||
    findSortByNames(context, titleHints, fallback));
}

function sectionGid(result, types, titleHints, fallback = '') {
  const section = findPlanSection(result, types, titleHints);
  return String(section?.gid || section?.groupId || fallback || '');
}

function planSectionEnabled(result = {}, types = [], titleHints = []) {
  const section = findPlanSection(result, types, titleHints);
  return !section || section.enabled !== false;
}

function findBalancedTag(source = '', tagName = '', startIndex = 0) {
  const tag = String(tagName || '').toLowerCase();
  const openRe = new RegExp(`<${tag}\\b[^>]*>`, 'ig');
  openRe.lastIndex = startIndex;
  const first = openRe.exec(source);
  if (!first) return null;

  const tokenRe = new RegExp(`<${tag}\\b[^>]*>|</${tag}>`, 'ig');
  tokenRe.lastIndex = first.index;
  let depth = 0;
  let token;
  while ((token = tokenRe.exec(source))) {
    if (token[0][1] === '/') {
      depth -= 1;
      if (depth === 0) {
        return {
          start: first.index,
          end: tokenRe.lastIndex,
          open: first[0],
          contentStart: first.index + first[0].length,
          contentEnd: token.index,
          content: source.slice(first.index + first[0].length, token.index),
          full: source.slice(first.index, tokenRe.lastIndex),
        };
      }
    } else {
      depth += 1;
    }
  }
  return null;
}

function findFirstBalancedTag(source = '', tagName = '', pattern = null) {
  const re = pattern || new RegExp(`<${tagName}\\b[^>]*>`, 'i');
  const match = re.exec(source);
  if (!match) return null;
  return findBalancedTag(source, tagName, match.index);
}

function replaceRange(source, start, end, replacement) {
  return `${source.slice(0, start)}${replacement}${source.slice(end)}`;
}

function replaceFirstBalancedTag(source = '', tagName = '', pattern, replacer) {
  const found = findFirstBalancedTag(source, tagName, pattern);
  if (!found) return source;
  return replaceRange(source, found.start, found.end, replacer(found));
}

function wrapBalancedChildInTag(container = {}, child = {}, openTag = '', closeTag = '', transform = (value) => value) {
  if (!child || !openTag || !closeTag) return container.full || '';
  const nextChild = transform(child.full);
  const wrapped = `\n${openTag}\n${nextChild}\n${closeTag}\n`;
  const contentOffset = (container.contentStart || 0) - (container.start || 0);
  const start = contentOffset + child.start;
  const end = contentOffset + child.end;
  return replaceRange(
    container.full,
    start,
    end,
    wrapped
  );
}

function replaceContainerContentWithTaggedItem(container = {}, child = {}, openTag = '', closeTag = '', transform = (value) => value) {
  if (!child || !openTag || !closeTag) return container.full || '';
  const nextChild = transform(child.full);
  const inner = `\n${openTag}\n${nextChild}\n${closeTag}\n`;
  return replaceRange(
    container.full,
    (container.contentStart || 0) - (container.start || 0),
    (container.contentEnd || 0) - (container.start || 0),
    inner
  );
}

function replaceChildRangeWithTaggedItem(container = {}, children = [], openTag = '', closeTag = '', transform = (value) => value) {
  const items = Array.isArray(children) ? children.filter(Boolean) : [];
  if (!items.length) return container.full || '';
  const first = items[0];
  const last = items[items.length - 1];
  const nextChild = transform(first.full);
  const replacement = `\n${openTag}\n${nextChild}\n${closeTag}\n`;
  const contentOffset = (container.contentStart || 0) - (container.start || 0);
  return replaceRange(
    container.full,
    contentOffset + first.start,
    contentOffset + last.end,
    replacement
  );
}

function findBalancedChildren(source = '', tagName = '', pattern = null) {
  const re = pattern || new RegExp(`<${tagName}\\b[^>]*>`, 'ig');
  const flags = re.flags.includes('g') ? re.flags : `${re.flags}g`;
  const globalRe = new RegExp(re.source, flags);
  const children = [];
  let match;
  while ((match = globalRe.exec(source))) {
    const found = findBalancedTag(source, tagName, match.index);
    if (!found) continue;
    children.push(found);
    globalRe.lastIndex = found.end;
  }
  return children;
}

function findBalancedTextBlock(source = '', openPattern = null, closeToken = '') {
  if (!openPattern || !closeToken) return null;
  const re = toGlobalRegex(openPattern);
  const match = re.exec(source);
  if (!match) return null;
  const closeIndex = source.indexOf(closeToken, match.index + match[0].length);
  if (closeIndex < 0) return null;
  return {
    start: match.index,
    end: closeIndex + closeToken.length,
    open: match[0],
    contentStart: match.index + match[0].length,
    contentEnd: closeIndex,
    content: source.slice(match.index + match[0].length, closeIndex),
    full: source.slice(match.index, closeIndex + closeToken.length),
  };
}

function removeChildrenOutsideTaggedRange(container = {}, childTagName = '', childPattern = null, openPattern = null, closeToken = '') {
  if (!container?.full || !childTagName || !openPattern || !closeToken) return container.full || '';
  const block = findBalancedTextBlock(container.content || '', openPattern, closeToken);
  if (!block) return container.full || '';

  const items = findBalancedChildren(container.content, childTagName, childPattern);
  const removals = items.filter((item) => item.start < block.start || item.end > block.end);
  if (!removals.length) return container.full || '';

  const contentOffset = (container.contentStart || 0) - (container.start || 0);
  return removals
    .sort((a, b) => b.start - a.start)
    .reduce((output, item) => replaceRange(
      output,
      contentOffset + item.start,
      contentOffset + item.end,
      ''
    ), container.full);
}

function collapseNestedBadouTags(source = '', tagName = '') {
  const tag = String(tagName || '').trim();
  if (!tag) return source;
  const re = new RegExp(`(\\{bd:${tag}\\b[^}]*\\})\\s*(\\{bd:${tag}\\b[^}]*\\})([\\s\\S]*?)(\\{/bd:${tag}\\})\\s*(\\{/bd:${tag}\\})`, 'ig');
  let next = String(source || '');
  let previous = '';
  while (next !== previous) {
    previous = next;
    next = next.replace(re, (full, outerOpen, innerOpen, innerContent, innerClose, outerClose) =>
      `${outerOpen}\n${innerContent}\n${outerClose}`
    );
  }
  return next;
}

function cleanupResidualTaggedLoops(source = '') {
  let next = ['list', 'sort', 'slide'].reduce(
    (output, tagName) => collapseNestedBadouTags(output, tagName),
    String(source || '')
  );
  const containers = [
    {
      tagName: 'div',
      pattern: /<div\b[^>]*class=(["'])[^"']*\bp_list\b[^"']*\1[^>]*>/ig,
      childTagName: 'div',
      childPattern: /<div\b[^>]*class=(["'])[^"']*\bp_loopitem\b[^"']*\1[^>]*>/ig,
      tagKind: 'list',
      openPattern: /\{bd:list\b[^}]*\}/i,
      closeToken: '{/bd:list}',
    },
    {
      tagName: 'div',
      pattern: /<div\b[^>]*class=(["'])[^"']*\bp_list\b[^"']*\1[^>]*>/ig,
      childTagName: 'div',
      childPattern: /<div\b[^>]*class=(["'])[^"']*\bp_loopitem\b[^"']*\1[^>]*>/ig,
      tagKind: 'sort',
      openPattern: /\{bd:sort\b[^}]*\}/i,
      closeToken: '{/bd:sort}',
    },
    {
      tagName: 'div',
      pattern: /<div\b[^>]*class=(["'])[^"']*\bswiper-wrapper\b[^"']*\1[^>]*>/ig,
      childTagName: 'div',
      childPattern: /<div\b[^>]*class=(["'])[^"']*\bswiper-slide\b[^"']*\1[^>]*>/ig,
      tagKind: 'slide',
      openPattern: /\{bd:slide\b[^}]*\}/i,
      closeToken: '{/bd:slide}',
    },
  ];

  containers.forEach((config) => {
    const matches = findBalancedChildren(next, config.tagName, config.pattern);
    matches.sort((a, b) => b.start - a.start).forEach((container) => {
      if (!new RegExp(`\\{bd:${config.tagKind}\\b`, 'i').test(container.full)) return;
      const cleaned = removeChildrenOutsideTaggedRange(
        container,
        config.childTagName,
        config.childPattern,
        config.openPattern,
        config.closeToken
      );
      if (cleaned !== container.full) {
        next = replaceRange(next, container.start, container.end, cleaned);
      }
    });
  });

  return next;
}

function replaceTagContent(source = '', tagName = '', replacement = '') {
  const found = findFirstBalancedTag(source, tagName);
  if (!found) return source;
  return replaceRange(source, found.contentStart, found.contentEnd, replacement);
}

function isExternalOrTemplateUrl(value = '') {
  return /^(?:\s*$|\{\$|\{:|https?:|\/\/|#|mailto:|tel:|javascript:|data:|blob:|about:)/i.test(String(value || '').trim());
}

function looksLikeTemplateAssetPath(value = '') {
  const path = String(value || '').trim().replace(/^\/+/, '');
  if (!path || isExternalOrTemplateUrl(path)) return false;
  if (/^(?:npublic|css|js|images?|img|static|assets?|public|upload|uploads|fonts?|video|media)\//i.test(path)) return true;
  return /\.(?:css|js|mjs|png|jpe?g|gif|webp|svg|ico|woff2?|ttf|eot|otf|mp4|webm|ogg|mp3|wav)(?:[?#].*)?$/i.test(path);
}

function stripTemplateRootPrefix(value = '') {
  return String(value || '')
    .trim()
    .replace(/^\/+/, '')
    .replace(/^template\/cms\/[^/]+\/+/i, '');
}

function prefixTemplateAssetPath(value = '') {
  const raw = String(value || '').trim();
  if (!looksLikeTemplateAssetPath(raw)) return value;
  return `{$bd.sitetplpath}/${stripTemplateRootPrefix(raw)}`;
}

function shouldPrefixAttributeValue(tagName = '', tag = '', attrName = '', value = '') {
  const tagLower = String(tagName || '').toLowerCase();
  const attrLower = String(attrName || '').toLowerCase();
  if (!looksLikeTemplateAssetPath(value)) return false;
  if (attrLower === 'src' || attrLower === 'poster') return true;
  if (attrLower === 'href') {
    if (tagLower === 'link') {
      const rel = /\brel=(["'])(.*?)\1/i.exec(tag)?.[2] || '';
      return /stylesheet|icon|preload|prefetch|modulepreload/i.test(rel) ||
        /\.(?:css|js|ico|png|jpe?g|gif|webp|svg|woff2?|ttf|eot|otf)(?:[?#].*)?$/i.test(value);
    }
    return false;
  }
  if (attrLower === 'data-requiremodule') return false;
  if (/^data-/i.test(attrLower)) return true;
  return false;
}

function prefixTemplateAssetAttributes(html = '') {
  return String(html || '').replace(/<([a-zA-Z][\w:-]*)\b[^>]*>/g, (tag, tagName) => {
    return tag.replace(/\b(src|href|poster|data-[\w:-]+)=(["'])(.*?)\2/gi, (full, attrName, quote, value) => {
      if (!shouldPrefixAttributeValue(tagName, tag, attrName, value)) return full;
      return `${attrName}=${quote}${prefixTemplateAssetPath(value)}${quote}`;
    });
  });
}

function prefixTemplateCssUrls(html = '') {
  return String(html || '').replace(/url\(\s*(["']?)([^"')]+)\1\s*\)/gi, (full, quote, value) => {
    const next = prefixTemplateAssetPath(value);
    if (next === value) return full;
    return `url(${quote}${next}${quote})`;
  });
}

function prefixTemplateAssetPaths(html = '') {
  return prefixTemplateCssUrls(prefixTemplateAssetAttributes(html))
    .replace(/\{\$bd\.sitetplpath\}\/+template\/cms\/[^/"')\s]+\/+/gi, '{$bd.sitetplpath}/');
}

function decodeHtmlAttribute(value = '') {
  return String(value || '')
    .replace(/&quot;/g, '"')
    .replace(/&#39;|&apos;/g, "'")
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&amp;/g, '&');
}

function loopConfigText(block = '') {
  const match = String(block || '').match(/<input\b(?=[^>]*\bname=(["'])_config\1)[^>]*\bvalue=(["'])([\s\S]*?)\2[^>]*>/i);
  return match ? decodeHtmlAttribute(match[3]) : '';
}

function loopConfigKind(block = '') {
  const config = loopConfigText(block);
  if (!config) return '';
  if (/分类-分类列表|productCategory\/getList|"apiId"\s*:\s*"category"|categoryName|category\/list/i.test(config)) {
    return 'category';
  }
  if (/产品-产品列表|product\/es\/findPage|"apiId"\s*:\s*"product"|productName|product\/list/i.test(config)) {
    return 'product';
  }
  return '';
}

function plainText(html = '') {
  return String(html || '')
    .replace(/<script[\s\S]*?<\/script>/gi, ' ')
    .replace(/<style[\s\S]*?<\/style>/gi, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function inferLoopKind(block = '') {
  const configKind = loopConfigKind(block);
  if (configKind) return configKind;

  const source = String(block || '');
  const text = plainText(source);
  const itemCount = (source.match(/\bp_loopitem\b/gi) || []).length;
  const hasImage = /<img\b/i.test(source);
  const hasRichText = /\be_richText-\d+\b|\brichText\b|summary|description/i.test(source);
  const hasContentAction = /View More|Read More|Learn More|详情|查看|Apply For Discount/i.test(text);
  const hasContentLikeLink = /(?:\.html|\/detail|\/product|show|content)/i.test(source);
  const textParts = text.split(/\s{2,}|[|]/).map((item) => item.trim()).filter(Boolean);
  const averageWords = textParts.length
    ? textParts.reduce((sum, item) => sum + item.split(/\s+/).length, 0) / textParts.length
    : 0;

  if (hasImage || hasRichText || hasContentAction || averageWords > 8) return 'product';
  if (itemCount >= 2 && !hasImage && !hasRichText && !hasContentAction) return 'category';
  if (hasContentLikeLink && averageWords > 4) return 'product';
  return '';
}

function replaceAnchorsWithListVariables(html = '') {
  return html
    .replace(/<a\b([^>]*?)\bhref=(["'])[^"']*\2([^>]*)>/gi, (full, before, quote, after) => {
      const attrs = `${before}href="{$list.link}"${after}`;
      const withTitle = /\btitle=/.test(attrs)
        ? attrs.replace(/\btitle=(["'])[^"']*\1/i, 'title="{$list.title}"')
        : `${attrs} title="{$list.title}"`;
      return `<a${withTitle}>`;
    });
}

function replaceTextOnlyListAnchors(html = '') {
  return html.replace(/(<a\b[^>]*\bhref=(["'])\{\$list\.link\}\2[^>]*>)([\s\S]*?)(<\/a\s*>)/gi, (full, open, quote, inner, close) => {
    if (!inner.trim()) return full;
    if (/<(?:img|div|h[1-6]|i|span|p|ul|ol|li)\b/i.test(inner)) return full;
    return `${open}{$list.title}${close}`;
  });
}

function replaceImagesWithListVariables(html = '') {
  return html.replace(/<img\b[^>]*>/gi, (img) => {
    let next = img
      .replace(/\bsrc=(["'])[^"']*\1/i, 'src="{$list.ico}"')
      .replace(/\bdata-src=(["'])[^"']*\1/i, 'data-src="{$list.ico}"')
      .replace(/\balt=(["'])[^"']*\1/i, 'alt="{$list.title}"');
    if (!/\bsrc=/.test(next)) next = next.replace(/<img\b/i, '<img src="{$list.ico}"');
    if (!/\balt=/.test(next)) next = next.replace(/<img\b/i, '<img alt="{$list.title}"');
    return next;
  });
}

function replaceAnchorsWithSortVariables(html = '') {
  return html
    .replace(/<a\b([^>]*?)\bhref=(["'])[^"']*\2([^>]*)>/gi, (full, before, quote, after) => {
      const attrs = `${before}href="{$sort.link}"${after}`;
      const withTitle = /\btitle=/.test(attrs)
        ? attrs.replace(/\btitle=(["'])[^"']*\1/i, 'title="{$sort.name}"')
        : `${attrs} title="{$sort.name}"`;
      return `<a${withTitle}>`;
    });
}

function replaceTextOnlySortAnchors(html = '') {
  return html.replace(/(<a\b[^>]*\bhref=(["'])\{\$sort\.link\}\2[^>]*>)([\s\S]*?)(<\/a\s*>)/gi, (full, open, quote, inner, close) => {
    if (!inner.trim()) return full;
    if (/<(?:img|div|h[1-6]|i|span|p|ul|ol|li)\b/i.test(inner)) return full;
    return `${open}{$sort.name}${close}`;
  });
}

function replaceImagesWithSortVariables(html = '') {
  return html.replace(/<img\b[^>]*>/gi, (img) => {
    let next = img
      .replace(/\bsrc=(["'])[^"']*\1/i, 'src="{$sort.ico}"')
      .replace(/\bdata-src=(["'])[^"']*\1/i, 'data-src="{$sort.ico}"')
      .replace(/\balt=(["'])[^"']*\1/i, 'alt="{$sort.name}"');
    if (!/\bsrc=/.test(next)) next = next.replace(/<img\b/i, '<img src="{$sort.ico}"');
    if (!/\balt=/.test(next)) next = next.replace(/<img\b/i, '<img alt="{$sort.name}"');
    return next;
  });
}

function replaceCompanyContactFields(html = '') {
  let next = String(html || '');
  next = next.replace(/>[^<]*(?:WhatsApp|WeChat|Weixin|微信|QQ)[：:\s]*([^<]{2,60})</gi, (full, value) =>
    full.replace(value, /QQ/i.test(full) ? '{$bd.companyqq}' : '{$bd.companymobile}')
  );
  next = next.replace(/\bhref=(["'])tel:[^"']*\1/gi, 'href="tel:{$bd.companyphone}"');
  next = next.replace(/\bhref=(["'])mailto:[^"']*\1/gi, 'href="mailto:{$bd.companyemail}"');
  next = next.replace(/([?&]phone=)(\d{6,})/gi, '$1{$bd.companymobile}');
  next = next.replace(/>(\s*)[+]?[\d][\d\s().-]{5,}\d(\s*)</g, '>$1{$bd.companyphone}$2<');
  next = next.replace(/>(\s*)[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}(\s*)</gi, '>$1{$bd.companyemail}$2<');
  next = next.replace(/>[^<]*(?:电话|TEL|Tel|Phone|Mobile|手机)[：:\s]*([+]?[\d][\d\s().-]{5,}\d)[^<]*</g, (full, phone) =>
    full.replace(phone, '{$bd.companyphone}')
  );
  next = next.replace(/>[^<]*(?:邮箱|Email|E-mail|Mail)[：:\s]*([A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,})[^<]*</gi, (full, email) =>
    full.replace(email, '{$bd.companyemail}')
  );
  next = next.replace(/>[^<]*(?:地址|Address)[：:\s]*([^<]{4,100})</gi, (full, address) => {
    if (!/[A-Za-z\u4e00-\u9fa5]/.test(address)) return full;
    return full.replace(address, '{$bd.companyaddress}');
  });
  return next;
}

function replaceCompanyNameFields(html = '', companyFields = []) {
  let next = String(html || '');
  const fields = Array.isArray(companyFields) ? companyFields : [];
  fields.forEach((field) => {
    if (!field || field.enabled === false) return;
    const variable = String(field.variable || field.target || '').replace(/^\{\$|\}$/g, '');
    if (variable !== 'bd.companyname') return;
    const text = String(field.text || field.value || '').trim();
    if (!text || text.length < 2) return;
    const escaped = text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    next = next.replace(new RegExp(escaped, 'g'), '{$bd.companyname}');
  });
  return next;
}

function replaceCompanyGlobalFields(html = '', companyFields = []) {
  return replaceCompanyNameFields(replaceCompanyContactFields(html), companyFields);
}

function replaceSortItemFields(item = '') {
  let next = item;
  next = replaceAnchorsWithSortVariables(next);
  next = replaceImagesWithSortVariables(next);
  next = replaceFirstBalancedTag(next, 'h4', /<h4\b[^>]*>/i, (found) => {
    if (/<a\b/i.test(found.content)) {
      return replaceRange(found.full, found.contentStart - found.start, found.contentEnd - found.start,
        found.content.replace(/(<a\b[^>]*>)[\s\S]*?(<\/a\s*>)/i, '$1{$sort.name}$2'));
    }
    return `${found.open}{$sort.name}</h4>`;
  });
  next = replaceFirstBalancedTag(next, 'h3', /<h3\b[^>]*>/i, (found) => {
    if (/<a\b/i.test(found.content)) {
      return replaceRange(found.full, found.contentStart - found.start, found.contentEnd - found.start,
        found.content.replace(/(<a\b[^>]*>)[\s\S]*?(<\/a\s*>)/i, '$1{$sort.name}$2'));
    }
    return `${found.open}{$sort.name}</h3>`;
  });
  next = replaceFirstBalancedTag(next, 'p', /<p\b[^>]*>/i, (found) => {
    if (/<a\b/i.test(found.content)) {
      const content = found.content.replace(/(<a\b[^>]*>)[\s\S]*?(<\/a\s*>)/i, '$1{$sort.name}$2');
      return `${found.open}${content}</p>`;
    }
    return `${found.open}{$sort.description}</p>`;
  });
  next = replaceFirstBalancedTag(next, 'span', /<span\b[^>]*>/i, (found) => `${found.open}{$sort.name}</span>`);
  next = replaceTextOnlySortAnchors(next);
  return next;
}

function replaceListItemFields(item = '', variant = 'list') {
  let next = item;
  next = replaceAnchorsWithListVariables(next);
  next = replaceImagesWithListVariables(next);
  next = replaceFirstBalancedTag(next, 'h4', /<h4\b[^>]*>/i, (found) => {
    if (/<a\b/i.test(found.content)) {
      return replaceRange(found.full, found.contentStart - found.start, found.contentEnd - found.start,
        found.content.replace(/(<a\b[^>]*>)[\s\S]*?(<\/a\s*>)/i, '$1{$list.title}$2'));
    }
    return `${found.open}{$list.title}</h4>`;
  });
  next = next.replace(/(<i\b[^>]*class=(["'])[^"']*\bh2\b[^"']*\2[^>]*>)[\s\S]*?(<\/i>)/i, '$1{$list.description}$3');
  next = next.replace(/(<span\b[^>]*class=(["'])[^"']*\btime\b[^"']*\2[^>]*>[\s\S]*?<i\b[^>]*fa-clock-o[^>]*><\/i>)[\s\S]*?(<\/span>)/i, '$1{$list.date}$2');
  next = next.replace(/(<span\b[^>]*>[\s\S]*?<i\b[^>]*fa-eye[^>]*><\/i>)[\s\S]*?(<\/span>)/i, '$1{$list.visits}$2');
  next = replaceFirstBalancedTag(next, 'div', /<div\b[^>]*class=(["'])[^"']*(?:\be_richText-\d+\b|\brichText\b)[^"']*\1[^>]*>/i, (found) =>
    `${found.open}${variant === 'news' ? '{$list.description|substr_both=0,55}' : '{$list.description}'}</div>`
  );
  next = replaceFirstBalancedTag(next, 'p', /<p\b[^>]*>/i, (found) => {
    if (/<a\b/i.test(found.content)) {
      const content = found.content.replace(/(<a\b[^>]*>)[\s\S]*?(<\/a\s*>)/i, '$1{$list.title}$2');
      return `${found.open}${content}</p>`;
    }
    const description = variant === 'news' ? '{$list.description|substr_both=0,55}' : '{$list.description}';
    return `${found.open}${description}</p>`;
  });
  next = replaceFirstBalancedTag(next, 'span', /<span\b[^>]*>/i, (found) => {
    if (/fa-clock-o|fa-eye/.test(found.full)) return found.full;
    return `${found.open}{$list.title}</span>`;
  });
  next = replaceTextOnlyListAnchors(next);
  return next;
}

function replaceSlideItemFields(item = '') {
  let next = item.replace(/<img\b[^>]*>/i, (img) => {
    let image = img
      .replace(/\bsrc=(["'])[^"']*\1/i, 'src="{$slide.pic}"')
      .replace(/\balt=(["'])[^"']*\1/i, 'alt="{$slide.title}"');
    if (!/\bsrc=/.test(image)) image = image.replace(/<img\b/i, '<img src="{$slide.pic}"');
    if (!/\balt=/.test(image)) image = image.replace(/<img\b/i, '<img alt="{$slide.title}"');
    return image;
  });
  next = next.replace(/<video\b[^>]*>/i, (video) => {
    let output = video.replace(/\bposter=(["'])[^"']*\1/i, 'poster="{$slide.pic}"');
    if (!/\bposter=/.test(output)) output = output.replace(/<video\b/i, '<video poster="{$slide.pic}"');
    return output;
  });
  next = replaceTagContent(next, 'h5', '{$slide.title}');
  next = replaceTagContent(next, 'h4', '{$slide.subtitle}');
  next = replaceTagContent(next, 'h2', '{$slide.title}');
  next = replaceTagContent(next, 'p', '{$slide.subtitle}');
  next = next.replace(/<a\b([^>]*?)\bhref=(["'])[^"']*\2([^>]*)>/i, '<a$1href="{$slide.link}"$3>');
  return next;
}

function replaceNavAnchorFields(html = '', alias = 'nav') {
  let next = html.replace(/<a\b([^>]*?)\bhref=(["'])[^"']*\2([^>]*)>/i, `<a$1href="{$${alias}.link}"$3>`);
  next = replaceFirstBalancedTag(next, 'span', /<span\b[^>]*>/i, (span) => `${span.open}{$${alias}.name}</span>`);
  next = next.replace(/(<span\b[^>]*class=(["'])[^"']*\bp_NAME\b[^"']*\2[^>]*>)[\s\S]*?(<\/span>)/i, `$1{$${alias}.name}$3`);
  if (!/\{\$[a-zA-Z_][\w-]*\.name\}/.test(next)) {
    next = next.replace(/(<a\b[^>]*>)([\s\S]*?)(<\/a\s*>)/i, `$1{$${alias}.name}$3`);
  }
  return next;
}

function stripNavigationStateClasses(html = '') {
  return String(html || '').replace(/\sclass=(["'])([^"']*)\1/ig, (match, quote, className) => {
    const next = String(className || '')
      .split(/\s+/)
      .map((item) => item.trim())
      .filter(Boolean)
      .filter((item) => !/^(?:active|current|on|cur|selected)$/i.test(item));
    if (!next.length) return '';
    return ` class=${quote}${next.join(' ')}${quote}`;
  });
}

function findNavigationCollectionItem(source = '', level = 1) {
  const tagNames = level <= 1 ? ['li', 'dd', 'a'] : ['dd', 'li', 'a'];
  let best = null;
  let bestWithChildren = null;
  tagNames.forEach((tagName) => {
    const re = new RegExp(`<${tagName}\\b[^>]*>`, 'ig');
    let match;
    while ((match = re.exec(source))) {
      const found = findBalancedTag(source, tagName, match.index);
      if (!found) continue;
      const candidate = { ...found, tagName };
      if (!best || found.start < best.start) best = candidate;
      if (/<(?:dl|ul)\b/i.test(found.full) && (!bestWithChildren || found.start < bestWithChildren.start)) {
        bestWithChildren = candidate;
      }
    }
  });
  return bestWithChildren || best;
}

function transformNavigationCollection(container, level = 1) {
  const item = findNavigationCollectionItem(container?.content || '', level);
  if (!item) return container?.full || '';

  const alias = navAliasForLevel(level);
  let nextItem = stripNavigationStateClasses(item.full);
  nextItem = replaceNavAnchorFields(nextItem, alias);
  nextItem = replaceFirstBalancedTag(nextItem, 'dl', /<dl\b[^>]*>/i, (childDl) =>
    transformNavigationCollection(childDl, level + 1)
  );
  nextItem = replaceFirstBalancedTag(nextItem, 'ul', /<ul\b[^>]*>/i, (childUl) =>
    transformNavigationCollection(childUl, level + 1)
  );

  return replaceContainerContentWithTaggedItem(
    container,
    item,
    `          ${navTagForLevel(level)}`,
    '          {/bd:nav}',
    () => nextItem
  );
}

function transformNavigationSection(section = '', companyFields = []) {
  let next = replaceFirstBalancedTag(section, 'ul', /<ul\b[^>]*class=(["'])[^"']*\bp_level1Box\b[^"']*\1[^>]*>/i, (ul) => {
    return transformNavigationList(ul, 1);
  });
  if (next === section) {
    next = replaceFirstBalancedTag(section, 'nav', /<nav\b[^>]*>/i, (nav) => {
      return transformNavigationCollection(nav, 1);
    });
  }
  if (next === section) {
    const full = String(section || '').trim();
    if (/^<(?:nav|ul|dl)\b/i.test(full)) {
      const tagName = full.match(/^<([a-zA-Z][\w:-]*)\b/i)?.[1];
      const container = tagName ? findBalancedTag(full, tagName, 0) : null;
      if (container) next = transformNavigationCollection(container, 1);
    }
  }
  return replaceCompanyGlobalFields(next, companyFields);
}

function splitNavigationAssets(section = '') {
  const source = String(section || '');
  const openTag = source.match(/^<header\b[^>]*>/i)?.[0] || source.match(/^<nav\b[^>]*>/i)?.[0] || '';
  if (!openTag) return { content: source, assets: '' };
  const contentStart = openTag.length;
  const remainder = source.slice(contentStart);
  const firstStructureIndex = remainder.search(/<(?!script\b|style\b)[a-zA-Z][\w:-]*\b/i);
  const assetRegion = firstStructureIndex >= 0 ? remainder.slice(0, firstStructureIndex) : remainder;
  const assets = (assetRegion.match(/<(?:script|style)\b[\s\S]*?<\/(?:script|style)>/gi) || [])
    .map((item) => item.trim())
    .filter(Boolean)
    .join('\n');
  if (!assets) return { content: source, assets: '' };
  const cleanedAssetRegion = assetRegion.replace(/<(?:script|style)\b[\s\S]*?<\/(?:script|style)>/gi, '');
  const cleaned = `${openTag}${cleanedAssetRegion}${remainder.slice(assetRegion.length)}`;
  return {
    content: cleaned.trim(),
    assets,
  };
}

function appendHeadAssets(head = '', assets = '') {
  const source = String(head || '').trim();
  const extra = String(assets || '').trim();
  if (!source || !extra) return source;
  return source.replace(/<\/head>/i, `${extra}\n</head>`);
}

function ensureTemplateRequireBaseUrl(head = '') {
  const patch = [
    '<script>',
    '(function(){',
    '  var config = { baseUrl: "{$bd.sitetplpath}/npublic/" };',
    '  if (window.requirejs && window.requirejs.config) window.requirejs.config(config);',
    '  if (window.require && window.require.config) window.require.config(config);',
    '  if (window._require && window._require.config) window._require.config(config);',
    '})();',
    '</script>',
  ].join('\n');
  const source = String(head || '');
  if (source.includes('{$bd.sitetplpath}/npublic/') && source.includes('baseUrl')) return source;
  const commonScriptRe = /<script\b[^>]*\bsrc=(["'])[^"']*\/npublic\/commonjs\/common\.min\.js\1[^>]*>\s*<\/script>/i;
  if (commonScriptRe.test(source)) {
    return source.replace(commonScriptRe, (script) => `${script}\n${patch}`);
  }
  return source.replace(/<\/head>/i, `${patch}\n</head>`);
}

function transformHeadPartial(head = '', companyFields = []) {
  let next = String(head || '').trim();
  if (!next) return '';
  next = replaceTagContent(next, 'title', '{$bd.sitetitle}');
  next = next.replace(/(<meta\b[^>]*\bname=(["'])keywords\2[^>]*\bcontent=)(["'])[^"']*\3/ig, '$1"{$bd.sitekeywords}"');
  next = next.replace(/(<meta\b[^>]*\bname=(["'])description\2[^>]*\bcontent=)(["'])[^"']*\3/ig, '$1"{$bd.sitedescription}"');
  next = next.replace(/<script\b(?=[^>]*\bdata-require(?:context|module)=)[\s\S]*?<\/script>/gi, '');
  next = replaceCompanyGlobalFields(next, companyFields);
  next = prefixTemplateAssetPaths(next);
  return ensureTemplateRequireBaseUrl(next);
}

function navAliasForLevel(level = 1) {
  return level <= 1 ? 'nav' : `nav${level}`;
}

function navTagForLevel(level = 1) {
  if (level <= 1) return '{bd:nav}';
  const parentAlias = navAliasForLevel(level - 1);
  const alias = navAliasForLevel(level);
  return `{bd:nav parent="$${parentAlias}['scode']" alias="${alias}"}`;
}

function transformNavigationList(ul, level = 1) {
  const itemClass = `p_level${level}Item`;
  const nextBoxClass = `p_level${level + 1}Box`;
  const itemRe = new RegExp(`<li\\b[^>]*class=(["'])[^"']*\\b${itemClass}\\b[^"']*\\1[^>]*>`, 'ig');
  let match;
  let firstItem = null;
  let itemWithChildren = null;
  while ((match = itemRe.exec(ul.content))) {
    const item = findBalancedTag(ul.content, 'li', match.index);
    if (!item) continue;
    if (!firstItem) firstItem = item;
    if (new RegExp(`\\b${nextBoxClass}\\b`).test(item.full)) {
      itemWithChildren = item;
      break;
    }
  }
  const item = itemWithChildren || firstItem || findFirstBalancedTag(ul.content, 'li');
  if (!item) return ul.full;

  const alias = navAliasForLevel(level);
  let nextItem = replaceNavAnchorFields(item.full, alias);
  nextItem = replaceFirstBalancedTag(
    nextItem,
    'ul',
    new RegExp(`<ul\\b[^>]*class=(["'])[^"']*\\b${nextBoxClass}\\b[^"']*\\1[^>]*>`, 'i'),
    (childUl) => transformNavigationList(childUl, level + 1)
  );

  return replaceContainerContentWithTaggedItem(
    ul,
    item,
    `          ${navTagForLevel(level)}`,
    '          {/bd:nav}',
    () => nextItem
  );
}

function transformFirstUlList(section = '', scode = '', variant = 'list') {
  if (!scode) return section;
  return replaceFirstBalancedTag(section, 'ul', /<ul\b[^>]*>/i, (ul) => {
    const items = findBalancedChildren(ul.content, 'li');
    if (!items.length) return ul.full;
    return replaceChildRangeWithTaggedItem(
      ul,
      items,
      `              {bd:list scode="${scode}"}`,
      '              {/bd:list}',
      (item) => replaceListItemFields(item, variant)
    );
  });
}

function transformFirstUlSortList(section = '', scode = '') {
  if (!scode) return section;
  return replaceFirstBalancedTag(section, 'ul', /<ul\b[^>]*>/i, (ul) => {
    const items = findBalancedChildren(ul.content, 'li');
    if (!items.length) return ul.full;
    return replaceChildRangeWithTaggedItem(
      ul,
      items,
      `              {bd:sort scode="${scode}"}`,
      '              {/bd:sort}',
      replaceSortItemFields
    );
  });
}

function slideCandidateScore(html = '') {
  const source = String(html || '');
  let score = 0;
  if (/<img\b/i.test(source)) score += 4;
  if (/<video\b/i.test(source)) score += 4;
  if (/\b(?:slide|slider|banner|carousel|hero|item|li|pic|image|img)\b/i.test(source)) score += 2;
  if (/\{bd:[a-zA-Z_][\w-]*/.test(source)) score -= 20;
  if (plainText(source).length > 220) score -= 3;
  return score;
}

function htmlClassSignature(openTag = '') {
  const match = String(openTag || '').match(/\bclass=(["'])([^"']*)\1/i);
  if (!match) return '';
  return match[2]
    .split(/\s+/)
    .map((item) => item.trim())
    .filter(Boolean)
    .filter((item) => !/^(?:active|current|on|prev|next|duplicate|swiper-slide-(?:active|prev|next|duplicate.*))$/i.test(item))
    .sort()
    .join(' ');
}

function findBestSlideChild(section = '') {
  const candidates = [];
  ['li', 'div', 'article', 'section', 'a'].forEach((tagName) => {
    const re = new RegExp(`<${tagName}\\b[^>]*>`, 'ig');
    let match;
    while ((match = re.exec(section))) {
      const found = findBalancedTag(section, tagName, match.index);
      if (!found) continue;
      const score = slideCandidateScore(found.full);
      if (score > 0) {
        candidates.push({
          ...found,
          score,
          tagName,
          classSignature: htmlClassSignature(found.open),
        });
      }
      re.lastIndex = found.end;
    }
  });
  candidates.sort((a, b) => b.score - a.score || a.full.length - b.full.length || a.start - b.start);
  return candidates[0] || null;
}

function sameSlideCandidate(a = {}, b = {}) {
  if (!a.tagName || a.tagName !== b.tagName) return false;
  if (a.classSignature && b.classSignature) return a.classSignature === b.classSignature;
  return false;
}

function transformGenericSlider(section = '', gid = '1') {
  if (/\{bd:slide\b/i.test(section)) return section;
  const item = findBestSlideChild(section);
  if (!item) return section;
  const nextItem = replaceSlideItemFields(item.full);
  const replacement = `\n          {bd:slide gid="${gid}"}\n${nextItem}\n          {/bd:slide}\n        `;
  const repeated = item.classSignature
    ? (() => {
      const group = [];
      const re = new RegExp(`<${item.tagName}\\b[^>]*>`, 'ig');
      let match;
      while ((match = re.exec(section))) {
        const found = findBalancedTag(section, item.tagName, match.index);
        if (!found) continue;
        const candidate = {
          ...found,
          tagName: item.tagName,
          classSignature: htmlClassSignature(found.open),
        };
        if (sameSlideCandidate(item, candidate) && slideCandidateScore(found.full) > 0) {
          group.push(candidate);
        }
        re.lastIndex = found.end;
      }
      return group.length > 1 ? group : null;
    })()
    : null;
  if (repeated) {
    const first = repeated[0];
    const last = repeated[repeated.length - 1];
    return replaceRange(section, first.start, last.end, replacement);
  }
  return replaceRange(section, item.start, item.end, replacement);
}

function transformSlider(section = '', gid = '1') {
  if (/\{bd:slide\b/i.test(section)) return section;
  let next = replaceFirstBalancedTag(section, 'ul', /<ul\b[^>]*\bid=(["'])slider\1[^>]*>/i, (ul) => {
    const firstSlide = findFirstBalancedTag(ul.content, 'li', /<li\b[^>]*class=(["'])[^"']*\bslide\b[^"']*\1[^>]*>/i);
    if (!firstSlide) return ul.full;
    const item = replaceSlideItemFields(firstSlide.full);
    const inner = `\n          {bd:slide gid="${gid}"}\n${item}\n          {/bd:slide}\n        `;
    return `${ul.open}${inner}</ul>`;
  });
  next = transformSwiperSlider(next, gid);
  if (next === section) {
    next = transformGenericSlider(next, gid);
  }
  return next;
}

function transformSwiperSlider(section = '', gid = '1') {
  if (/\{bd:slide\b/i.test(section)) return section;
  return replaceFirstBalancedTag(section, 'div', /<div\b[^>]*class=(["'])[^"']*\bswiper-wrapper\b[^"']*\1[^>]*>/i, (wrapper) => {
    const slideRe = /<div\b[^>]*class=(["'])[^"']*\bswiper-slide\b[^"']*\1[^>]*>/ig;
    let match;
    let firstSlide = null;
    let fallbackSlide = null;
    while ((match = slideRe.exec(wrapper.content))) {
      const slide = findBalancedTag(wrapper.content, 'div', match.index);
      if (!slide) continue;
      if (!fallbackSlide) fallbackSlide = slide;
      if (!/\bswiper-slide-duplicate\b/.test(slide.open) && /<img\b/i.test(slide.full)) {
        firstSlide = slide;
        break;
      }
      if (!firstSlide && /<img\b/i.test(slide.full)) firstSlide = slide;
    }
    const slide = firstSlide || fallbackSlide;
    if (!slide) return wrapper.full;
    return replaceContainerContentWithTaggedItem(
      wrapper,
      slide,
      `          {bd:slide gid="${gid}"}`,
      '          {/bd:slide}',
      replaceSlideItemFields
    );
  });
}

function ensureSliderTransformed(main = '', gid = '1') {
  if (/\{bd:slide\b/i.test(main)) return main;
  if (!/(?:\bswiper-wrapper\b|\bswiper-slide\b|\bsliderbox\b|\bslideBox\b|<ul\b[^>]*\bid=(["'])slider\1)/i.test(main)) {
    return main;
  }
  return transformSlider(main, gid);
}

function transformPostTitle(section = '', scode = '') {
  if (!scode) return section;
  return replaceFirstBalancedTag(section, 'div', /<div\b[^>]*class=(["'])[^"']*\bpostTitle\b[^"']*\1[^>]*>/i, (title) => {
    let next = replaceFirstBalancedTag(title.full, 'h3', /<h3\b[^>]*>/i, (h3) => {
      const icon = h3.content.match(/<i\b[\s\S]*?<\/i>/i)?.[0] || '';
      return `${h3.open}\n              ${icon}\n              {$sort.name}\n            </h3>`;
    });
    next = replaceFirstBalancedTag(next, 'span', /<span\b[^>]*class=(["'])[^"']*\btitle2\b[^"']*\1[^>]*>/i, (span) =>
      `${span.open}{$sort.subname}</span>`
    );
    return `{bd:sort scode="${scode}"}\n${next}\n          {/bd:sort}`;
  });
}

function transformSortLinks(section = '', scode = '') {
  if (!scode) return section;
  return section.replace(/<div\b([^>]*class=(["'])[^"']*\bmore\b[^"']*\2[^>]*)>[\s\S]*?<\/div>/i, (more) => {
    const next = more.replace(/<a\b([^>]*?)\bhref=(["'])[^"']*\2([^>]*)>/i, '<a$1href="{$sort.link}"$3>');
    return `{bd:sort scode="${scode}"}\n${next}\n          {/bd:sort}`;
  });
}

function transformListSection(section = '', scode = '', variant = 'list') {
  let next = transformPostTitle(section, scode);
  next = transformFirstUlList(next, scode, variant);
  next = transformFirstLoopList(next, scode, variant);
  next = transformSortLinks(next, scode);
  return next;
}

function transformFirstLoopList(section = '', scode = '', variant = 'list') {
  if (!scode) return section;
  return replaceFirstBalancedTag(section, 'div', /<div\b[^>]*class=(["'])[^"']*\bp_list\b[^"']*\1[^>]*>/i, (list) => {
    const items = findBalancedChildren(list.content, 'div', /<div\b[^>]*class=(["'])[^"']*\bp_loopitem\b[^"']*\1[^>]*>/ig);
    const loopItems = items.length ? items : findBalancedChildren(list.content, 'div', /<div\b[^>]*class=(["'])[^"']*\bp_loopItem\b[^"']*\1[^>]*>/ig);
    if (!loopItems.length) return list.full;
    return replaceChildRangeWithTaggedItem(
      list,
      loopItems,
      `              {bd:list scode="${scode}"}`,
      '              {/bd:list}',
      (value) => replaceListItemFields(value, variant)
    );
  });
}

function transformFirstLoopSortList(section = '', scode = '') {
  if (!scode) return section;
  return replaceFirstBalancedTag(section, 'div', /<div\b[^>]*class=(["'])[^"']*\bp_list\b[^"']*\1[^>]*>/i, (list) => {
    const items = findBalancedChildren(list.content, 'div', /<div\b[^>]*class=(["'])[^"']*\bp_loopitem\b[^"']*\1[^>]*>/ig);
    const loopItems = items.length ? items : findBalancedChildren(list.content, 'div', /<div\b[^>]*class=(["'])[^"']*\bp_loopItem\b[^"']*\1[^>]*>/ig);
    if (!loopItems.length) return list.full;
    return replaceChildRangeWithTaggedItem(
      list,
      loopItems,
      `              {bd:sort scode="${scode}"}`,
      '              {/bd:sort}',
      replaceSortItemFields
    );
  });
}

function transformSortListSection(section = '', scode = '') {
  let next = transformPostTitle(section, scode);
  next = transformFirstUlSortList(next, scode);
  next = transformFirstLoopSortList(next, scode);
  next = transformSortLinks(next, scode);
  return next;
}

function firstMarkerIndex(source = '', markers = []) {
  const indexes = markers
    .filter(Boolean)
    .map((marker) => String(source || '').indexOf(marker))
    .filter((index) => index >= 0);
  return indexes.length ? Math.min(...indexes) : -1;
}

function transformSiblingCategoryAndListLoops(source = '', options = {}) {
  const scode = String(options.scode || '');
  if (!scode) return { content: source, changed: false };
  const markerTexts = Array.isArray(options.markerTexts) && options.markerTexts.length
    ? options.markerTexts
    : ['产品中心', 'PRODUCT CENTER'];
  const next = String(source || '');
  const markerIndex = firstMarkerIndex(next, markerTexts);
  if (markerIndex < 0) return { content: next, changed: false };

  const loopRe = /<div\b[^>]*class=(["'])[^"']*\be_loop-\d+\b[^"']*\bs_list\b[^"']*\1[^>]*>/ig;
  loopRe.lastIndex = markerIndex;
  const candidates = [];
  let match;

  while ((match = loopRe.exec(next))) {
    if (match.index - markerIndex > 90000) break;
    const found = findBalancedTag(next, 'div', match.index);
    if (!found) continue;
    if (/\{bd:[a-zA-Z_][\w-]*/.test(found.full)) {
      loopRe.lastIndex = found.end;
      continue;
    }

    const kind = inferLoopKind(found.full);
    if (kind) candidates.push({ found, kind });
    loopRe.lastIndex = found.end;
    if (
      candidates.some((item) => item.kind === 'category') &&
      candidates.some((item) => item.kind === 'product')
    ) break;
  }

  const category = candidates.find((item) => item.kind === 'category');
  const product = candidates.find((item) => item.kind === 'product');
  if (!category || !product) return { content: next, changed: false };

  let output = next;
  [category, product]
    .sort((a, b) => b.found.start - a.found.start)
    .forEach(({ found, kind }) => {
      const replacement = kind === 'category'
        ? transformSortListSection(found.full, scode)
        : transformListSection(found.full, scode, 'product');
      if (replacement !== found.full) {
        output = replaceRange(output, found.start, found.end, replacement);
      }
    });

  const changed = output !== next;
  return { content: output, changed };
}

function transformAboutSection(section = '', scode = '', gid = '') {
  let next = transformPostTitle(section, scode);
  next = next.replace(/<div\b([^>]*class=(["'])[^"']*\bPostText\b[^"']*\2[^>]*)>[\s\S]*?<\/div>\s*<div\b([^>]*class=(["'])[^"']*\bmore\b[^"']*\4[^>]*)>[\s\S]*?<\/div>/i, (full) => {
    const content = full
      .replace(/(<div\b[^>]*class=(["'])[^"']*\bPostText\b[^"']*\2[^>]*>)[\s\S]*?(<\/div>)/i, '$1{$content.description}$3')
      .replace(/<a\b([^>]*?)\bhref=(["'])[^"']*\2([^>]*)>/i, '<a$1href="{$content.link}"$3>');
    return `{bd:content scode="${scode}" }\n${content}\n            {/bd:content}`;
  });
  if (gid) {
    next = replaceFirstBalancedTag(next, 'div', /<div\b[^>]*class=(["'])[^"']*\baboutImg\b[^"']*\1[^>]*>/i, (image) => {
      const imageDiv = image.full.replace(/background-image:\s*url\([^)]*\)/i, 'background-image: url({$slide.pic})');
      return `{bd:slide gid="${gid}"}\n${imageDiv}\n          {/bd:slide}`;
    });
  }
  return next;
}

function replaceSectionByComment(html = '', label = '', replacer) {
  const escaped = String(label).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const re = new RegExp(`<!--\\s*${escaped}\\s*s\\s*-->[\\s\\S]*?<!--\\s*${escaped}\\s*e\\s*-->`, 'i');
  return html.replace(re, (section) => replacer(section));
}

function toGlobalRegex(pattern) {
  if (pattern instanceof RegExp) {
    const flags = pattern.flags.includes('g') ? pattern.flags : `${pattern.flags}g`;
    return new RegExp(pattern.source, flags);
  }
  return new RegExp(String(pattern || ''), 'ig');
}

function wrapFirstMatchingBlock(source = '', options = {}) {
  const {
    startPattern,
    markerTexts = [],
    tagName = 'div',
    openTag = '',
    closeTag = '',
  } = options;
  if (!startPattern || !openTag || !closeTag) return source;
  const re = toGlobalRegex(startPattern);
  let match;
  while ((match = re.exec(source))) {
    const found = findBalancedTag(source, tagName, match.index);
    if (!found) continue;
    if (/\{bd:[a-zA-Z_][\w-]*/.test(found.full)) return source;
    if (!markerTexts.some((marker) => marker && found.full.includes(marker))) continue;
    return replaceRange(source, found.start, found.end, `${openTag}\n${found.full}\n${closeTag}`);
  }
  return source;
}

function transformFirstMatchingBlock(source = '', options = {}) {
  const {
    startPattern,
    markerTexts = [],
    tagName = 'div',
    transform,
  } = options;
  if (!startPattern || typeof transform !== 'function') return source;
  const re = toGlobalRegex(startPattern);
  let match;
  while ((match = re.exec(source))) {
    const found = findBalancedTag(source, tagName, match.index);
    if (!found) continue;
    if (/\{bd:[a-zA-Z_][\w-]*/.test(found.full)) continue;
    if (!markerTexts.some((marker) => marker && found.full.includes(marker))) continue;
    const next = transform(found.full);
    if (next === found.full) continue;
    return replaceRange(source, found.start, found.end, next);
  }
  return source;
}

function transformFirstBlockAfterMarker(source = '', options = {}) {
  const {
    markerTexts = [],
    startPattern,
    tagName = 'div',
    maxDistance = 90000,
    transform,
  } = options;
  if (!startPattern || typeof transform !== 'function') return source;
  const markers = markerTexts.filter(Boolean);
  const markerIndex = markers
    .map((marker) => source.indexOf(marker))
    .find((index) => index >= 0);
  if (markerIndex === undefined) return source;

  const re = toGlobalRegex(startPattern);
  re.lastIndex = markerIndex;
  let match;
  while ((match = re.exec(source))) {
    if (match.index - markerIndex > maxDistance) break;
    const matchedTagName = match[0].match(/^<([a-zA-Z][\w:-]*)\b/)?.[1] || tagName;
    const found = findBalancedTag(source, matchedTagName, match.index);
    if (!found) continue;
    if (/\{bd:[a-zA-Z_][\w-]*/.test(found.full)) continue;
    const next = transform(found.full);
    if (next === found.full) continue;
    return replaceRange(source, found.start, found.end, next);
  }

  re.lastIndex = 0;
  while ((match = re.exec(source))) {
    const matchedTagName = match[0].match(/^<([a-zA-Z][\w:-]*)\b/)?.[1] || tagName;
    const found = findBalancedTag(source, matchedTagName, match.index);
    if (!found) continue;
    if (found.start > markerIndex || found.end < markerIndex) continue;
    if (/\{bd:[a-zA-Z_][\w-]*/.test(found.full)) continue;
    const next = transform(found.full);
    if (next === found.full) continue;
    return replaceRange(source, found.start, found.end, next);
  }
  return source;
}

function findNavigationBlock(source = '') {
  const header = findFirstBalancedTag(source, 'header');
  if (header && /p_level1Box|e_navigationA-|\boneNav\b|<nav\b/i.test(header.full)) return header;

  const nav = findFirstBalancedTag(source, 'nav');
  if (nav && /p_level1Box|e_navigationA-|\boneNav\b|<li\b/i.test(nav.full)) return nav;

  const wrapperRe = /<div\b[^>]*\bid=(["'])c_navigation[^"']*\1[^>]*>/ig;
  let wrapperMatch;
  while ((wrapperMatch = wrapperRe.exec(source))) {
    const found = findBalancedTag(source, 'div', wrapperMatch.index);
    if (found && /p_level1Box|e_navigationA-|header_top|\bheader\b/i.test(found.full)) return found;
  }

  const navigationRe = /<div\b[^>]*class=(["'])[^"']*\be_navigationA-[^"']*\1[^>]*>/ig;
  let match;
  while ((match = navigationRe.exec(source))) {
    const found = findBalancedTag(source, 'div', match.index);
    if (found && /p_level1Box/i.test(found.full)) return found;
  }

  const levelOne = /<ul\b[^>]*class=(["'])[^"']*\bp_level1Box\b[^"']*\1[^>]*>/i.exec(source);
  return levelOne ? findBalancedTag(source, 'ul', levelOne.index) : null;
}

function findFooterBlock(source = '') {
  const readTagAttribute = (tag = '', attr = '') => {
    const re = new RegExp(`${attr}=(["'])([\\s\\S]*?)\\1`, 'i');
    return tag.match(re)?.[2] || '';
  };
  const hasFooterSemanticContent = (html = '') =>
    /CONTACT\s+US|联系我们|联系电话|全国联系电话|电话|邮箱|地址|tel:|mailto:|ICP备|CopyRight|版权所有|技术支持/i.test(html);
  const isFooterLikeDiv = (found) => {
    if (!found?.full) return false;
    const openTag = found.full.match(/^<div\b[^>]*>/i)?.[0] || '';
    const classValue = readTagAttribute(openTag, 'class');
    const idValue = readTagAttribute(openTag, 'id');
    const markerValue = `${classValue} ${idValue}`.toLowerCase();
    const tokens = [classValue, idValue]
      .filter(Boolean)
      .flatMap((value) => value.toLowerCase().split(/[\s:_-]+/).filter(Boolean));
    if (/\bs_tmpl_footer\b/.test(markerValue)) return true;
    if (tokens.some((token) => token === 'footer' || token === 'foot')) return true;
    if (!tokens.includes('bottom')) return false;
    if (tokens.includes('border') || tokens.includes('margin') || tokens.includes('padding')) return false;
    return hasFooterSemanticContent(found.full);
  };

  const footerRe = /<footer\b[^>]*>/ig;
  let match;
  let last = null;
  while ((match = footerRe.exec(source))) {
    const found = findBalancedTag(source, 'footer', match.index);
    if (found) last = found;
  }
  if (last) return last;

  const bottomNavRe = /<div\b[^>]*class=(["'])[^"']*\be_bottomNav-[^"']*\1[^>]*>/ig;
  while ((match = bottomNavRe.exec(source))) {
    const found = findBalancedTag(source, 'div', match.index);
    if (found) last = found;
  }

  const footerContainerRe = /<div\b(?=[^>]*(?:\bclass=(["'])[^"']*(?:\bs_tmpl_footer\b|\bfooter\b|\bfoot\b|\bbottom\b)[^"']*\1|\bid=(["'])[^"']*(?:footer|foot|bottom)[^"']*\2))[^>]*>/ig;
  while ((match = footerContainerRe.exec(source))) {
    const found = findBalancedTag(source, 'div', match.index);
    if (isFooterLikeDiv(found)) {
      last = found;
    }
  }
  return last;
}

function extractBodyScripts(source = '') {
  const body = findFirstBalancedTag(source, 'body');
  if (!body) return [];
  return body.content.match(/<script\b[\s\S]*?<\/script>/gi) || [];
}

function extractFooterTail(content = '', companyFields = []) {
  const source = String(content || '');
  const body = findFirstBalancedTag(source, 'body');
  const tailSource = body ? body.content : source;
  const footer = findFooterBlock(tailSource);
  if (footer) {
    return replaceCompanyGlobalFields(tailSource.slice(footer.start).trim(), companyFields);
  }
  const includeMatch = tailSource.match(/\{include\s+file="comm\/foot"\s*\/\}/i);
  if (!includeMatch) return '';
  const tail = tailSource.slice(includeMatch.index + includeMatch[0].length).trim();
  return replaceCompanyGlobalFields(tail, companyFields);
}

function extractTemplatePartials(content = '', companyFields = []) {
  const source = String(content || '');
  const head = findFirstBalancedTag(source, 'head');
  const navigation = findNavigationBlock(source);
  const foot = extractFooterTail(source, companyFields);
  const navigationSplit = splitNavigationAssets(navigation?.full || '');
  const headContent = head ? transformHeadPartial(head.full, companyFields) : '';

  return {
    head: appendHeadAssets(headContent, navigationSplit.assets),
    nav: navigation ? transformNavigationSection(navigationSplit.content, companyFields).trim() : '',
    foot,
  };
}

function removeKnownPartialsFromMain(main = '', companyFields = [], options = {}) {
  let next = String(main || '');
  next = next.replace(/\s*\{include\s+file="comm\/nav"\s*\/\}\s*/ig, '\n');
  const footIncludeMatch = /\{include\s+file="comm\/foot"\s*\/\}/i.exec(next);
  if (footIncludeMatch) next = next.slice(0, footIncludeMatch.index);
  const nav = findNavigationBlock(next);
  if (nav) next = replaceRange(next, nav.start, nav.end, '');
  const footer = findFooterBlock(next);
  if (footer) next = next.slice(0, footer.start);
  next = replaceCompanyGlobalFields(next, companyFields);
  if (options.removeScripts) {
    next = next.replace(/<script\b[\s\S]*?<\/script>/gi, '');
  }
  return next.trim();
}

function extractHomeMainContent(content = '') {
  const source = String(content || '');
  const wrappedMain = /\{extend\s+name="base"\s*\/\}\s*\{block\s+name="main"\}([\s\S]*?)\{\/block\}/i.exec(source);
  if (wrappedMain) {
    return wrappedMain[1].trim();
  }

  const body = findFirstBalancedTag(source, 'body');
  if (body) return body.content.trim();
  const bodyOpenMatch = /<body\b[^>]*>/i.exec(source);
  if (bodyOpenMatch) {
    return source.slice(bodyOpenMatch.index + bodyOpenMatch[0].length).trim();
  }

  const containerMatch = /<div\b[^>]*class=(["'])[^"']*\bcontainer\b[^"']*\bWauto\b[^"']*\1[^>]*>/i.exec(source);
  if (containerMatch) {
    const found = findBalancedTag(source, 'div', containerMatch.index);
    if (found) return found.full;
  }
  return source;
}

function wrapHomeTemplate(main = '', layout = 'extends_base', partials = {}) {
  const body = String(main || '').trim();
  if (layout === 'include_partials') {
    return [
      '<!DOCTYPE html>',
      '<html lang="zh-Hans">',
      partials.head ? '{include file="comm/head" /}' : '<head></head>',
      '<body>',
      partials.nav ? '{include file="comm/nav" /}' : '',
      body,
      partials.foot ? '{include file="comm/foot" /}' : '',
      '</body>',
      '</html>',
    ].filter(Boolean).join('\n');
  }
  if (layout === 'raw_body') {
    return body;
  }
  return `{extend name="base" /} {block name="main"}\n${body}\n{/block}`;
}

function buildHomeTemplateFromContent(content = '', planResult = {}, context = {}, userMessage = '', options = {}) {
  const layout = inferTemplateLayout(planResult, content, userMessage);
  const message = String(userMessage || '');
  const hasExplicitScope = /整页|全页|整个页面|整个首页|首页|全部|全站|整份文件|当前页面|这个页面|这个文件/.test(message);
  const explicitSharedExtraction = /抽离|抽取|提取|拆分|分离|头尾分离|comm\/|head\.html|nav\.html|foot\.html|include_partials/i.test(message);
  const ambiguousSharedRequest = /公共文件|公用文件|共用文件|通用文件|公共模板|公用模板|共用模板|通用模板|公共部分|公用部分|共用部分|复用文件|复用模板|公共头|公共尾|partial|include/i.test(message);
  if (ambiguousSharedRequest && !explicitSharedExtraction && !hasExplicitScope && !context.selection?.hasText) {
    return {
      success: false,
      message: '请明确是“整页/首页抽离共用文件”，还是“只整理局部片段”。当前只识别到泛化的共用文件关键词，为避免误删代码，已停止自动抽取。',
    };
  }
  const safeLayout = layout;
  const rawProfile = planResult.templateProfile || planResult.profile || planResult;
  const companyFields = Array.isArray(rawProfile.companyFields) ? rawProfile.companyFields : [];
  const partials = safeLayout === 'include_partials' ? extractTemplatePartials(content, companyFields) : null;
  let main = removeKnownPartialsFromMain(extractHomeMainContent(content), companyFields, {
    removeScripts: safeLayout === 'include_partials' && Boolean(partials?.foot),
  });
  if (!main.trim()) {
    return { success: false, message: '没有找到可套标的首页主体内容' };
  }
  const strictValidation = options.strictValidation !== false;

  const profile = normalizeTemplateProfile(rawProfile, context, content, userMessage);
  const profilePlan = profileToTemplatePlan(profile, context, content, userMessage);
  const sectionByKey = new Map(profile.sections.map((section) => [normalizeText(section.key || section.type || section.title), section]));
  const productSection = sectionByKey.get('product');
  const navigationScode = sectionScode(profilePlan, context, ['navigation', 'sort', 'menu'], ['首页', '导航', 'HOME']);
  const slideGid = sectionGid(profilePlan, ['slide'], ['轮播', 'banner']);
  const aboutSlideGid = sectionGid(profilePlan, ['slideBackground', 'aboutImage'], ['关于我们图片', '公司简介图片']);
  const productScode = sectionScode(profilePlan, context, ['list'], ['产品中心', '产品']);
  const aboutScode = sectionScode(profilePlan, context, ['content'], ['关于我们', '公司简介', '关于']);
  const caseScode = sectionScode(profilePlan, context, ['list'], ['案例展示', '服务案例', '案例']);
  const teamScode = sectionScode(profilePlan, context, ['list'], ['服务团队', '招贤纳士', '团队', '招聘']);
  const newsScode = sectionScode(profilePlan, context, ['list'], ['新闻中心', '新闻']);
  const contactScode = sectionScode(profilePlan, context, ['content'], ['联系我们', 'CONTACT US', 'contact']);
  const productLoopPair = transformSiblingCategoryAndListLoops(main, {
    scode: productSection?.scode || productScode,
    markerTexts: productSection?.markerTexts || ['产品中心', 'PRODUCT CENTER'],
  });
  main = productLoopPair.content;

  profile.sections.forEach((section) => {
    if (section.enabled === false) return;
    if (section.transform === 'navigation') {
      main = transformFirstMatchingBlock(main, {
        startPattern: new RegExp(section.startPattern, 'i'),
        markerTexts: section.markerTexts || [],
        transform: (block) => transformNavigationSection(block, companyFields),
      });
      return;
    }
    if (section.transform === 'slide') {
      main = transformFirstBlockAfterMarker(main, {
        startPattern: new RegExp(section.startPattern, 'i'),
        markerTexts: section.markerTexts || [],
        transform: (block) => transformSlider(block, section.gid || section.slideGid || slideGid),
      });
      return;
    }
    if (section.transform === 'about') {
      main = transformFirstBlockAfterMarker(main, {
        startPattern: new RegExp(section.startPattern, 'i'),
        markerTexts: section.markerTexts || [],
        transform: (block) => transformAboutSection(block, section.scode || aboutScode, section.slideGid || aboutSlideGid),
      });
      return;
    }
    if (section.transform === 'list') {
      if (section.key === 'product' && productLoopPair.changed) return;
      main = transformFirstBlockAfterMarker(main, {
        startPattern: new RegExp(section.startPattern, 'i'),
        markerTexts: section.markerTexts || [],
        transform: (block) => transformListSection(block, section.scode || findSortByNames(context, [], ''), section.variant || 'list'),
      });
      return;
    }
    if (section.transform === 'sortList' || section.transform === 'categoryList') {
      main = transformFirstBlockAfterMarker(main, {
        startPattern: new RegExp(section.startPattern, 'i'),
        markerTexts: section.markerTexts || [],
        transform: (block) => transformSortListSection(block, section.scode || findSortByNames(context, [], '')),
      });
    }
  });

  const aboutSection = sectionByKey.get('about');
  const caseSection = sectionByKey.get('case');
  const teamSection = sectionByKey.get('team');
  const newsSection = sectionByKey.get('news');
  const sliderSection = sectionByKey.get('slider');

  if (sliderSection && planSectionEnabled(profilePlan, ['slide'], ['轮播', 'banner'])) {
    main = transformSlider(main, sliderSection.gid || slideGid);
  }
  if (productSection && !productLoopPair.changed && planSectionEnabled(profilePlan, ['list'], ['产品中心', '产品'])) {
    main = replaceSectionByComment(main, '产品中心', (section) => {
      if (productSection.transform === 'sortList' || productSection.transform === 'categoryList') {
        return transformSortListSection(section, productSection.scode || productScode);
      }
      return transformListSection(section, productSection.scode || productScode, productSection.variant || 'product');
    });
  }
  if (aboutSection && planSectionEnabled(profilePlan, ['content'], ['关于我们', '公司简介', '关于'])) {
    main = replaceSectionByComment(main, '关于我们', (section) => transformAboutSection(section, aboutSection.scode || aboutScode, aboutSection.slideGid || aboutSlideGid));
  }
  if (caseSection && planSectionEnabled(profilePlan, ['list'], ['案例展示', '服务案例', '案例'])) {
    main = replaceSectionByComment(main, '案例展示', (section) => {
      if (caseSection.transform === 'sortList' || caseSection.transform === 'categoryList') {
        return transformSortListSection(section, caseSection.scode || caseScode);
      }
      return transformListSection(section, caseSection.scode || caseScode, caseSection.variant || 'case');
    });
  }
  if (teamSection && planSectionEnabled(profilePlan, ['list'], ['服务团队', '招贤纳士', '团队', '招聘'])) {
    main = replaceSectionByComment(main, '服务团队', (section) => {
      if (teamSection.transform === 'sortList' || teamSection.transform === 'categoryList') {
        return transformSortListSection(section, teamSection.scode || teamScode);
      }
      return transformListSection(section, teamSection.scode || teamScode, teamSection.variant || 'team');
    });
  }
  if (newsSection && planSectionEnabled(profilePlan, ['list'], ['新闻中心', '新闻'])) {
    main = replaceSectionByComment(main, '新闻中心', (section) => {
      if (newsSection.transform === 'sortList' || newsSection.transform === 'categoryList') {
        return transformSortListSection(section, newsSection.scode || newsScode);
      }
      return transformListSection(section, newsSection.scode || newsScode, newsSection.variant || 'news');
    });
  }
  main = ensureSliderTransformed(main, sliderSection?.gid || slideGid);
  main = cleanupResidualTaggedLoops(main);

  const modifiedContent = wrapHomeTemplate(main, safeLayout, partials || {});
  if (strictValidation) {
    const issues = validateBadouTemplateContent(modifiedContent, context, {
      requireTags: true,
      expectHomeBlock: safeLayout === 'extends_base' || safeLayout === 'raw_body',
    });
    if (issues.length) {
      return { success: false, message: issues.join('；'), content: modifiedContent };
    }
  }

  return { success: true, content: modifiedContent, layout: safeLayout, profile, partials };
}

module.exports = {
  normalizeTemplatePlan,
  inferTemplateLayout,
  buildHomeTemplateFromContent,
  prefixTemplateAssetPaths,
  replaceCompanyGlobalFields,
};
