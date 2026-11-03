'use strict';

function normalizeText(value = '') {
  return String(value || '').replace(/\s+/g, '').toLowerCase();
}

function inferPageType(filePath = '', text = '', message = '') {
  const source = `${filePath} ${text} ${message}`.toLowerCase();
  if (/home|index|首页|main/.test(source)) return 'home';
  if (/detail|show|详情|content/.test(source)) return 'detail';
  if (/list|news|product|案例|新闻|产品|栏目|分类|列表/.test(source)) return 'list';
  if (/message|留言|contact|about|single|简介|关于|联系/.test(source)) return 'single';
  return 'unknown';
}

function defaultProfileLayout(pageType = 'unknown', userMessage = '') {
  const message = String(userMessage || '');
  if (/模板继承|继承\s*base|extend/i.test(message)) return 'extends_base';
  if (/include|partial|引入|模板包含|不要\s*base|抽离|抽取|提取|拆分|分离|公共文件|公用文件|共用文件|通用文件|公共模板|公用模板|共用模板|通用模板|公共部分|公用部分|共用部分|复用文件|复用模板|公共头|公共尾|head|foot/i.test(message)) return 'include_partials';
  if (/raw|主体|只输出主体|不要外壳/i.test(message)) return 'raw_body';
  return 'include_partials';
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

function inferSiteKey(context = {}, content = '') {
  const explicit = context.project?.templateDir || context.project?.site || context.project?.name || context.site || '';
  if (explicit) return String(explicit);

  const filePath = String(context.filePath || '');
  const templateMatch = filePath.match(/(?:^|\/)template\/cms\/([^/]+)/i);
  if (templateMatch) return templateMatch[1];

  const title = String(content || '').match(/<title\b[^>]*>([\s\S]*?)<\/title>/i)?.[1]
    ?.replace(/<[^>]+>/g, '')
    .trim();
  return title || 'generic';
}

function buildHomeDefaultProfile(context = {}, content = '', userMessage = '') {
  const pageType = inferPageType(context.filePath, content, userMessage);
  const layout = defaultProfileLayout(pageType, userMessage);
  return {
    mode: 'siteProfile',
    site: inferSiteKey(context, content),
    pageType: pageType === 'unknown' ? 'home' : pageType,
    layout,
    confidence: 0.84,
    hardRules: [
      '保留原始 class、id、JS 钩子和页面层级。',
      '只把真正重复的数据块套进 bd:list 或 bd:slide。',
      '重复项代表内容/文章/产品详情时使用 transform=list + bd:list；重复项代表栏目/分类时使用 transform=sortList + bd:sort。',
      '建站器 _config 只是可选强证据；没有 _config 时仍要根据 DOM、文本、图片、摘要、按钮和链接判断分类列表或内容列表。',
      '{$list.*} 只允许出现在 bd:list 内，{$slide.*} 只允许出现在 bd:slide 内，{$message.*} 只允许出现在 bd:message 内。',
      '{$sort.*} 用于当前栏目标题/面包屑/分类列表；分类列表项应替换为 {$sort.name}、{$sort.link}、{$sort.ico}、{$sort.description}。',
      '导航使用 bd:nav，轮播、产品、关于、案例、团队、新闻按区块顺序套标，不交叉嵌套。',
    ],
    sections: [
      {
        key: 'navigation',
        title: '导航菜单',
        type: 'navigation',
        transform: 'navigation',
        tag: 'bd:nav',
        scode: '',
        markerTexts: ['p_level1Box', 'e_navigationA', 'HOME', 'ABOUT US', 'PRODUCT CENTER', 'CONTACT US'],
        startPattern: '<div[^>]*class=(["\'])[^"\']*\\be_navigationA-',
        confidence: 0.92,
        reason: '站点顶部菜单是栏目树导航。',
      },
      {
        key: 'slider',
        title: '首页轮播',
        type: 'slide',
        transform: 'slide',
        tag: 'bd:slide',
        gid: '',
        markerTexts: ['slider', 'slide', 'banner', 'hero', 'carousel', 'swiper', '首屏', '轮播'],
        startPattern: '<(?:div|section|header)[^>]*class=(["\'])[^"\']*(?:\\bslider\\b|\\bslide\\b|\\bbanner\\b|\\bhero\\b|\\bcarousel\\b|\\bswiper\\b|\\be_banner)',
        confidence: 0.82,
        reason: '首页顶部主视觉/轮播区块，具体边界优先由 AI profile 按页面语义确认。',
      },
      {
        key: 'product',
        title: '产品中心',
        type: 'list',
        transform: 'list',
        variant: 'product',
        tag: 'bd:list',
        scode: findSortByNames(context, ['产品中心', '产品']),
        markerTexts: ['PRODUCT CENTER', '产品中心', 'Products', 'Product', 'Apply For Discount'],
        startPattern: '<(?:div|section)[^>]*class=(["\'])[^"\']*(?:\\bproduct\\b|\\bproducts\\b|\\bPostBox\\b[^"\']*\\bback2\\b|\\be_loop-\\d+\\b[^"\']*\\bs_list\\b)',
        confidence: 0.78,
        reason: '产品区块通常是重复列表。',
      },
      {
        key: 'about',
        title: '关于我们',
        type: 'content',
        transform: 'about',
        tag: 'bd:content',
        scode: findSortByNames(context, ['关于我们', '公司简介', '关于']),
        slideGid: '',
        markerTexts: ['ABOUT US', '关于我们', '公司简介', 'About', 'company background'],
        startPattern: '<(?:div|section)[^>]*class=(["\'])[^"\']*(?:\\babout\\b|\\bcompany\\b|\\bPostBox\\b[^"\']*\\babout\\b)',
        confidence: 0.78,
        reason: '关于区块通常是单页内容加配图。',
      },
      {
        key: 'case',
        title: '案例展示',
        type: 'list',
        transform: 'list',
        variant: 'case',
        tag: 'bd:list',
        scode: findSortByNames(context, ['案例展示', '服务案例', '案例']),
        markerTexts: ['CASE', '案例展示', '服务案例', 'Cases', 'Projects'],
        startPattern: '<(?:div|section)[^>]*class=(["\'])[^"\']*(?:\\bcase\\b|\\bcases\\b|\\bproject\\b|\\bPostBox\\b[^"\']*\\bback1\\b)',
        confidence: 0.76,
        reason: '案例区块通常是重复卡片列表。',
      },
      {
        key: 'team',
        title: '服务团队',
        type: 'list',
        transform: 'list',
        variant: 'team',
        tag: 'bd:list',
        scode: findSortByNames(context, ['服务团队', '招贤纳士', '团队', '招聘']),
        markerTexts: ['TEAM', '服务团队', '团队', '招聘', 'Jobs', 'Careers'],
        startPattern: '<(?:div|section)[^>]*class=(["\'])[^"\']*(?:\\bteam\\b|\\bjob\\b|\\bjobs\\b|\\bcareer\\b|\\bPostBox\\b[^"\']*\\bback3\\b)',
        confidence: 0.72,
        reason: '团队/招聘区块通常是重复条目列表。',
      },
      {
        key: 'news',
        title: '新闻中心',
        type: 'list',
        transform: 'list',
        variant: 'news',
        tag: 'bd:list',
        scode: findSortByNames(context, ['新闻中心', '新闻']),
        markerTexts: ['NEWS CENTER', '新闻中心', 'PostBox back2', 'BLOG'],
        startPattern: '<(?:div|section)[^>]*class=(["\'])[^"\']*(?:\\bnews\\b|\\bblog\\b|\\barticle\\b|\\bPostBox\\b[^"\']*\\bback2\\b|\\be_loopFocus-\\d+\\b[^"\']*\\bs_list\\b|\\be_loop-\\d+\\b[^"\']*\\bs_list\\b)',
        confidence: 0.78,
        reason: '新闻区块通常包含日期、浏览量和摘要。',
      },
    ],
  };
}

function normalizeProfileSection(section = {}, fallback = {}) {
  const source = section && typeof section === 'object' ? section : {};
  return {
    ...fallback,
    ...source,
    key: source.key || source.id || fallback.key || fallback.type || 'section',
    title: source.title || fallback.title || source.name || '未命名区块',
    type: source.type || fallback.type || 'list',
    transform: source.transform || fallback.transform || source.type || 'list',
    tag: source.tag || fallback.tag || '',
    scode: String(source.scode || source.sortScode || source.contentScode || fallback.scode || ''),
    gid: String(source.gid || source.groupId || fallback.gid || ''),
    slideGid: String(source.slideGid || source.gid || fallback.slideGid || ''),
    variant: source.variant || fallback.variant || 'list',
    markerTexts: Array.isArray(source.markerTexts) ? source.markerTexts : (Array.isArray(fallback.markerTexts) ? fallback.markerTexts : []),
    startPattern: source.startPattern || fallback.startPattern || '',
    confidence: Number(source.confidence || fallback.confidence || 0.7),
    enabled: source.enabled !== false,
    reason: source.reason || fallback.reason || '',
  };
}

function normalizeTemplateProfile(profile = {}, context = {}, content = '', userMessage = '') {
  const fallback = buildHomeDefaultProfile(context, content, userMessage);
  const source = profile && typeof profile === 'object' ? profile : {};
  const sourceSections = Array.isArray(source.sections) ? source.sections : [];
  const fallbackByKey = new Map(fallback.sections.map((section) => [normalizeText(section.key), section]));
  const sections = (sourceSections.length ? sourceSections : fallback.sections)
    .map((section) => {
      const fallbackSection = fallbackByKey.get(normalizeText(section.key || section.id || section.name || section.type)) || {};
      return normalizeProfileSection(section, fallbackSection);
    });

  return {
    ...fallback,
    ...source,
    mode: source.mode || fallback.mode,
    site: source.site || fallback.site || inferSiteKey(context, content),
    pageType: source.pageType || fallback.pageType,
    layout: source.layout || fallback.layout,
    confidence: Number(source.confidence || fallback.confidence || 0.75),
    sections,
    hardRules: Array.isArray(source.hardRules) && source.hardRules.length ? source.hardRules : fallback.hardRules,
  };
}

function profileToTemplatePlan(profile = {}, context = {}, content = '', userMessage = '') {
  const normalized = normalizeTemplateProfile(profile, context, content, userMessage);
  return {
    ...normalized,
    templateProfile: normalized,
  };
}

module.exports = {
  buildHomeDefaultProfile,
  normalizeTemplateProfile,
  profileToTemplatePlan,
  inferPageType,
};
