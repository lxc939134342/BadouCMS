'use strict';

function defaultTemplateStyleGuideLines() {
  return [
    'BadouCMS default template family guide:',
    '- For explicit whole-page/home template generation, prefer template includes over inheritance: current page includes `comm/head`, `comm/nav`, and `comm/foot`.',
    '- Home-page auto-tagging may use `{include file="comm/head" /}`, `{include file="comm/nav" /}`, main slider/product/about/case/team/news content, then `{include file="comm/foot" /}`.',
    '- Local or selected-block requests such as nav/menu/banner/list conversion must not create `comm/*` files or rewrite the whole page; return only selection/range replacement code.',
    '- List pages usually keep a banner, archive title, optional subcategory nav, and one repeated list item wrapped by `bd:list`.',
    '- Detail pages usually keep title, position, sort breadcrumb link, article metadata, article body, prev/next, and comments.',
    '- Single/about pages may use `bd:content` for the main text block and `bd:slide` for a companion image.',
    '- Message pages use a form plus `bd:message` for the message feed.',
    '- `{$list.*}` must stay inside `bd:list`; `{$slide.*}` inside `bd:slide`; `{$nav.*}` inside `bd:nav`; `{$message.*}` inside `bd:message`.',
    '- `{$sort.*}` and `{$content.*}` can appear in page headers, banners, metadata, breadcrumbs, and article chrome; do not force them into `bd:sort` or `bd:content` unless the block itself is a scoped content area.',
    '- Before wrapping a repeated block, classify the repeated item: navigation menu => `bd:nav`; category/column cards or side category lists => `bd:sort`; content/article/product/case/news items => `bd:list`; one static page content block => `bd:content`.',
    '- Use `bd:sort` for category lists when item text matches column names, links point to column/archive pages, or items are category labels such as “All / Company News / Industry News / Product Category”. Use `{$sort.name}`, `{$sort.link}`, `{$sort.ico}`, `{$sort.pic}`, `{$sort.description}`. Resolve scode from the active project; example IDs must not be copied as real site IDs.',
    '- Use `bd:list` for content lists when items have article/product titles, dates, summaries, thumbnails, visits, detail links, or match content sample titles. Use `{$list.title}`, `{$list.link}`, `{$list.ico}`, `{$list.description}`, `{$list.date}`, `{$list.visits}`.',
    '- Hidden `_config` or `propJson` in mirrored SaaS builder pages is optional evidence, not a requirement: `cname="分类-分类列表"`, `apiId="category"`, `productCategory/getList`, `category/list`, or `categoryName` strongly indicates a category loop and should use `bd:sort`; `cname="产品-产品列表"`, `apiId="product"`, `product/es/findPage`, `product/list`, or `productName` strongly indicates a product/content loop and should use `bd:list`. When this metadata is absent, classify by DOM structure, text length, thumbnails, summaries, dates, buttons, and link targets.',
    '- If a repeated block could be either `bd:sort` or `bd:list`, prefer evidence from `context.sorts`, `context.contents`, headings, link text, and URL shape. If confidence is still low, keep the source code and ask the user to confirm instead of guessing.',
    '',
    'BadouCMS tag reference distilled from v2 docs:',
    '- Navigation uses `{bd:nav}` around one complete repeated menu item, not `bd:sort`. Use `{$nav.link}`, `{$nav.name}`, `{$nav.scode}`, `{$nav.soncount}`. Navigation supports unlimited nesting: level 2 uses `{bd:nav parent="$nav[\'scode\']" alias="nav2"}` with `{$nav2.link}` / `{$nav2.name}`; level 3 uses `{bd:nav parent="$nav2[\'scode\']" alias="nav3"}` with `{$nav3.link}` / `{$nav3.name}`; continue the same alias pattern for deeper levels. Do not invent scode/id-specific style conditions such as `{if $nav[\'scode\']==11}` unless the source selection already had that condition or the user explicitly requested it.',
    '- Specific column loops use `{bd:sort scode="<当前栏目scode>"}` or `{bd:sort aucode="<当前栏目别名>"}` around one repeated column item. Use `{$sort.link}`, `{$sort.name}`, `{$sort.subname}`, `{$sort.ico}`, `{$sort.pic}`, `{$sort.description}`.',
    '- Content lists use `{bd:list scode="<当前栏目scode>" num="8" page="false" order="sorting desc,id desc"}` around one complete repeated content item. Use `{$list.link}`, `{$list.title}`, `{$list.subtitle}`, `{$list.ico}`, `{$list.description}`, `{$list.date}`, `{$list.visits}`, `{$list.ext_*}`. On list pages `{bd:list}` without scode follows current column and defaults to pagination.',
    '- Single content blocks use `{bd:content scode="1"}` or `{bd:content id="..."}`. Use `{$content.title}`, `{$content.link}`, `{$content.ico}`, `{$content.description}`, `{$content.content}`, `{$content.ext_*}`. Do not use `bd:content` for a repeated list.',
    '- Slides use `{bd:slide gid="<当前轮播分组gid>" num="5"}` around one complete slide item. Use `{$slide.pic}`, `{$slide.title}`, `{$slide.subtitle}`, `{$slide.link}`.',
    '- Friend links use `{bd:link gid="1"}` around one link item. Use `{$link.name}`, `{$link.link}`, `{$link.logo}`.',
    '- Tags use `{bd:tags scode="5"}` or `{bd:tags id="$content.id" target="tag"}` around one tag item. Use `{$tags.link}`, `{$tags.text}`.',
    '- Multi-image loops use `{bd:pics id="$content.id" field="pics"}` around one image item. Use `{$pics.src}`, `{$pics.title}`.',
    '- Search forms submit to `{$bd.scaction}` with `keyword` and optional hidden `field="title|content"`. Search results use `{bd:search}` around one result item and `{$search.link}`, `{$search.title}`, `{$search.ico}`, `{$search.description}`, `{$search.date}`.',
    '- Message forms submit to `{$bd.msgaction}` and captcha uses `{$bd.checkcode}`. Message lists use `{bd:message}` around one message item and `{$message.contacts}`, `{$message.mobile}`, `{$message.content}`, `{$message.recontent}`, `{$message.askdate}`.',
    '- Custom forms submit to `{bd:form fcode="2"}`. Form records use `{bd:formlist fcode="2"}` and variables `{$form.date}` plus custom fields like `{$form.mobile}`.',
    '- Comments use `{bd:comment contentid="$content[\'id\']"}` around one comment and nested `{bd:commentsub}` for replies. Use `{$comment.comment}`, `{$comment.date}`, `{$comment.replyaction}` and `{$commentsub.comment}`.',
    '- Filters use self-closing `{bd:selectall field="ext_type" /}` for the “all” option and `{bd:select field="ext_type"}` around one filter option. Use `{$select.link}`, `{$select.value}`, `{$select.current}`.',
    '- Numeric loops use `{bd:loop start="1" end="5"}` and variables `{$loop.i}` / `{$loop.index}`.',
    '- Site globals use `{$bd.*}` anywhere, no wrapper tag required. Site info: `{$bd.siteindex}`, `{$bd.sitepath}`, `{$bd.sitelanguage}`, `{$bd.sitetitle}`, `{$bd.sitesubtitle}`, `{$bd.sitedomain}`, `{$bd.sitelogo}`, `{$bd.sitekeywords}`, `{$bd.sitedescription}`, `{$bd.siteicp}`, `{$bd.sitetplpath}`, `{$bd.sitestatistical}`, `{$bd.sitecopyright}`.',
    '- Company globals also use `{$bd.*}` anywhere. Company info: `{$bd.companyname}`, `{$bd.companyaddress}`, `{$bd.companypostcode}`, `{$bd.companycontact}`, `{$bd.companymobile}`, `{$bd.companyphone}`, `{$bd.companyfax}`, `{$bd.companyemail}`, `{$bd.companyqq}`, `{$bd.companyweixin}`, `{$bd.companyblicense}`, `{$bd.companyother}`.',
    '- Other global helpers: home URL `{$bd.homeurl}` or `{:url(\'/\')}`, sitemap `{$bd.sitemap}`, search action `{$bd.scaction}`, message action `{$bd.msgaction}`, captcha `{$bd.checkcode}`, current URL `{$bd.httpurl}`, current page `{$bd.pageurl}`, language switch base `{$bd.lgpath}`, API auth `{$bd.appid}` / `{$bd.timestamp}` / `{$bd.signature}`, custom labels `{$bd.xxx}`.',
    '- Common global conversions: site template assets should use `{$bd.sitetplpath}/...`; secondary logo or array-like site fields can use `{$bd.logo2|array_to_value}`; rich HTML can use `html_entity_decode`; plain excerpts can use `drophtml` or `bd_substr=0,10`.',
    '- Resource path tagging: when converting static template assets, prefix local template asset paths in `src`, `href`, `poster`, `data-*` asset fields, inline styles, and CSS `url(...)` with `{$bd.sitetplpath}/`, for example `assets/css/style.css` becomes `{$bd.sitetplpath}/assets/css/style.css` and `/assets/css/style.css` becomes `{$bd.sitetplpath}/assets/css/style.css`. If the source path already starts with `/template/cms/{theme}/` or `template/cms/{theme}/`, remove that template-root prefix first: `/template/cms/sdjxz/css/site.css` must become `{$bd.sitetplpath}/css/site.css`, not `{$bd.sitetplpath}/template/cms/sdjxz/css/site.css`. Do not prefix external URLs, anchors, `mailto:`, `tel:`, JavaScript pseudo-links, existing template variables, or already-prefixed `{$bd.sitetplpath}` paths.',
    '- Breadcrumb and QR helpers: breadcrumb is `{bd:position /}` or `{bd:position separator=">>" indextext="首页" /}`; QR code is `{bd:qrcode string="..."}`.',
    '- Current page variables: list/detail pages expose `{$sort.*}` for current column; detail/single pages expose `{$content.*}` for current content. Multi-pics can be rendered with `{foreach :explode(\',\',$content.pics) as $pic}` or `{bd:pics id="$content.id"}`.',
    '',
    'BadouCMS / ThinkPHP template functions and filters:',
    '- Template includes use `{include file="comm/head" /}`, `{include file="comm/nav" /}`, and `{include file="comm/foot" /}`. Generate include calls and write `comm/head.html`, `comm/nav.html`, `comm/foot.html` only for explicit whole-page/home template generation, confirmed template plans, or user keywords such as 抽离/抽取/提取/拆分/共用/公用/公共/复用/通用/common/shared/partial/include; not for local block requests. Template inheritance uses `{extend name="base" /}` plus `{block name="main"}...{/block}` only when the user explicitly asks for base inheritance.',
    '- URL helpers: home can be `/`, `{:url(\'/\')}`, or `{$bd.homeurl}`; comment submit action can use `{:url(\'/comment/add\')}`; internal generated links should prefer provided variables like `{$nav.link}`, `{$list.link}`, `{$content.link}`.',
    '- Language strings use `{:__(\'Home\')}` or `{:__(\'Please enter keywords\')}`. Language switch links use `{$bd.lgpath}?lg=cn` / `{$bd.lgpath}?lg=en`; active language can use `{if $bd.sitelanguage == \'cn\'} class="active" {/if}`.',
    '- Conditions follow ThinkPHP template syntax: `{if condition}...{else /}...{/if}`. Common examples: `{if $sort[\'tcode\']==$nav[\'scode\']} active {/if}`, `{if $message.recontent!=\'\'}...{/if}`, `{if get_sys_config(\'commentstatus\')}...{/if}`.',
    '- Loops over PHP arrays use `{foreach :explode(\',\',$content.pics) as $pic}...{/foreach}` for comma-separated images and `{foreach :json_decode($content[\'ext_arr\'],true) as $arr}{$arr.key}{$arr.value}{/foreach}` for JSON custom fields.',
    '- Output raw HTML only when appropriate: `{$page.bar |raw}` is required for pagination HTML; `{$content.content|html_entity_decode}` can restore HTML entities; template variables are escaped by default and `htmlspecialchars` can be used explicitly.',
    '- Text filters: remove HTML with `{$content.content|drophtml}`; truncate text with `{$content.content|bd_substr=0,10}`; format dates with `{$list.date|date=\'Y-m-d\'}` or `{$item.crate_time|date=\'Y-m-d H:i:s\'}`.',
    '- Array helpers: `array_to_value($array,$index)` gets an item from array-like fields. In templates use `{$bd.logo2|array_to_value}` or pass an index when needed by the local template convention.',
    '- List/search filters can use pipe syntax inside attributes, for example `{bd:list filter="title|PHP"}` or `{bd:list filter="isrecommend|1"}`; v2.1.4 supports variables like `filter="title|$sort.name"`.',
    '- Search forms use `<form method="get" action="{$bd.scaction}">`, input name `keyword`, and optional `<input type="hidden" name="field" value="title|content" />`.',
  ];
}

function defaultTemplateStyleGuideText() {
  return defaultTemplateStyleGuideLines().join('\n');
}

module.exports = {
  defaultTemplateStyleGuideLines,
  defaultTemplateStyleGuideText,
};
