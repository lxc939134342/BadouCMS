<?php

namespace modules\cms\agent\service;

use app\admin\model\cms\{Area, Company, Content, ContentExt, ContentSort, Models, Site};
use app\common\agent\AgentContext;
use think\facade\Db;

/** 跨语言复制保留原文和语言统一编码，重建栏目关联，不覆盖目标语言已有内容。 */
class LanguageAgentService extends CmsAgentService
{
    public function languages(): array
    {
        return ['current' => get_backend_lang(), 'languages' => Area::field('acode,name,status,is_default')->order('id')->select()->toArray()];
    }

    /** 后台任务固定源记录范围，后续新增记录不会自动加入已批准的任务。 */
    public function taskSelection(AgentContext $context, string $source, string $target, string $scode, bool $content): array
    {
        $state = $this->snapshot($context, $source, $target, false, $scode, $content);
        $categories = $state['categories'];
        if ($scode !== '') {
            $selected = [$scode => true];
            do {
                $count = count($selected);
                foreach ($categories as $row) if (isset($selected[$row['pcode']])) $selected[$row['scode']] = true;
            } while ($count !== count($selected));
            $categories = array_values(array_filter($categories, static fn ($row) => isset($selected[$row['scode']])));
        }
        return ['category_ids' => array_map('intval', array_column($categories, 'id')),
            'content_ids' => array_map('intval', array_column($state['contents'], 'id')),
            'category_names' => array_column($state['categories'], 'name'), 'snapshot' => $this->fingerprint($state),
            'source_name' => (string)Area::where('acode', $source)->value('name'), 'target_name' => (string)Area::where('acode', $target)->value('name')];
    }

    public function preview(AgentContext $context, string $source, string $target, bool $settings = true, string $scode = '', bool $content = true): array
    {
        $state = $this->snapshot($context, $source, $target, $settings, $scode, $content);
        $plan = $this->plan($state);
        return $plan['summary'] + ['snapshot' => $this->fingerprint($state),
            'source' => $source, 'target' => $target, 'include_settings' => $settings, 'source_scode' => $scode, 'include_content' => $content,
            'source_name' => (string)Area::where('acode', $source)->value('name'),
            'target_name' => (string)Area::where('acode', $target)->value('name'),
            'category_names' => array_column($state['categories'], 'name'),
            'existing_categories_to_skip' => count($state['categories']) - $plan['summary']['categories_to_copy'],
            'numbering' => ['acode' => '目标语言编码', 'scode' => '新增目标栏目生成全表唯一的新编号；复用已有栏目时使用其编号',
                'aucode' => '源和目标对应记录共享语言统一编码', 'pcode' => '映射到目标父栏目编号', 'subscode' => '映射到目标副栏目编号，缺少对应栏目时停止复制'],
            'warnings' => $plan['summary']['source_codes_to_fill'] + $plan['summary']['category_codes_to_fill'] > 0
                ? ['部分源栏目或内容缺少 aucode，执行时会补齐。未建立统一编码且名称或文字已变化的历史副本无法自动识别，请核对目标数据。'] : [],
            'message' => '复制原文，不翻译；内容保存为草稿，保留图片、图片说明和附件地址。scode 是全表唯一的栏目编号，新栏目生成新 scode；aucode 才是跨语言共享的统一编码。已有对应内容及配置不覆盖；遇到关联冲突或无法映射的副栏目会停止。表单定义跨语言共用，无需复制。源栏目或内容缺少统一编码时会补齐。'];
    }

    public function copy(AgentContext $context, string $source, string $target, string $snapshot, bool $settings = true, string $scode = '', bool $content = true): array
    {
        $this->permit($context, 'cms.content/copy', 'cms.content_sort/add');
        if ($content) $this->permit($context, 'cms.content/add');
        return $this->write($context, function () use ($context, $source, $target, $snapshot, $settings, $scode, $content): array {
            $state = $this->snapshot($context, $source, $target, $settings, $scode, $content);
            if (!hash_equals($this->fingerprint($state), $snapshot)) throw new \DomainException('源内容或目标语言数据已变化，请重新预览后再复制');
            // 预览和执行使用同一套关联校验，所有冲突在修改源编码或新增记录前发现。
            $plan = $this->plan($state);
            $summary = $plan['summary'];
            if ($summary['source_codes_to_fill'] > 0) $this->permit($context, 'cms.content/edit');
            if ($summary['category_codes_to_fill'] > 0) $this->permit($context, 'cms.content_sort/edit');
            foreach ($state['categories'] as $category) {
                if ($content && ($state['model_types'][$category['mcode']] ?? 0) === 1) $this->permit($context, 'cms.single/add');
            }
            foreach ($state['settings'] as $type => $pair) {
                if ($pair['source'] && !$pair['target']) $this->permit($context, 'cms.' . $type . '/add');
            }
            $created = ['categories' => [], 'contents' => [], 'site' => [], 'company' => []];
            $sourceCodes = [];
            $sourceCategoryCodes = [];
            $mapped = $plan['subcategories'];
            try {
                $pending = $state['categories'];
                while ($pending !== []) {
                    $progressed = false;
                    foreach ($pending as $index => $data) {
                        $context->control?->check(true);
                        $parent = (string)$data['pcode'];
                        if ($parent !== '0' && !isset($mapped[$parent])) continue;
                        $key = $this->categoryCode($data);
                        if (!$data['aucode']) {
                            $sourceCategoryCodes[(int)$data['id']] = $data['aucode'];
                            ContentSort::where('id', $data['id'])->update(['aucode' => $key]);
                        }
                        $existing = $plan['categories'][$data['scode']];
                        if ($existing) $mapped[$data['scode']] = (string)$existing['scode'];
                        else {
                            $sourceCode = (string)$data['scode'];
                            unset($data['id'], $data['create_time'], $data['update_time']);
                            $data['acode'] = $target;
                            $data['aucode'] = $key;
                            $data['pcode'] = $parent === '0' ? '0' : $mapped[$parent];
                            $data['scode'] = get_auto_code((new ContentSort())->getLastCode());
                            $data['create_user'] = $data['update_user'] = (string)$context->auth->username;
                            // 整套复制中的单页由内容循环写入，避免栏目事件提前创建空白单页。
                            $category = (new ContentSort())->withEvent(false);
                            try {
                                if (!$category->save($data)) throw new \DomainException('目标栏目保存失败');
                            }
                            finally { if ($category->id) $created['categories'][] = (int)$category->id; }
                            $mapped[$sourceCode] = $data['scode'];
                        }
                        unset($pending[$index]);
                        $progressed = true;
                    }
                    if (!$progressed) throw new \DomainException('源栏目存在循环或缺失的父栏目，无法复制');
                }

                foreach ($state['contents'] as $data) {
                    $context->control?->check(true);
                    $sourceId = (int)$data['id'];
                    if (isset($plan['contents'][$sourceId])) continue;
                    $code = (string)($data['aucode'] ?? '');
                    if ($code === '' || $code === '0') {
                        $sourceCodes[$sourceId] = $data['aucode'];
                        $code = (string)(new Content())->getUniqueAucode();
                        Content::where('id', $sourceId)->update(['aucode' => $code]);
                    }
                    unset($data['id'], $data['create_time'], $data['update_time']);
                    $data['acode'] = $target;
                    $data['aucode'] = $code;
                    $data['scode'] = $mapped[$data['scode']];
                    $data['subscode'] = implode(',', array_map(static fn ($code) => $mapped[$code], $this->subcodes((string)$data['subscode'])));
                    $data['status'] = 0;
                    $data['visits'] = $data['likes'] = $data['oppose'] = 0;
                    $data['create_user'] = $data['update_user'] = (string)$context->auth->username;
                    // 表单写入器会清空逗号文本并过滤空标题；复制后通过 Model 查询原样恢复，保留图片与说明的位置。
                    $pictureTitles = (string)$data['picstitle'];
                    $data['picstitle'] = '';
                    $article = new Content();
                    try {
                        if (!$article->save($data)) throw new \DomainException('目标内容保存失败');
                    }
                    finally { if ($article->id) $created['contents'][] = (int)$article->id; }
                    if ($pictureTitles !== '' && !Content::where('id', $article->id)->update(['picstitle' => $pictureTitles])) {
                        throw new \DomainException('目标图片说明保存失败');
                    }
                    $ext = $state['extensions'][$sourceId] ?? [];
                    unset($ext['extid'], $ext['create_time'], $ext['update_time']);
                    $ext['contentid'] = $article->id;
                    if (!(new ContentExt())->save($ext)) throw new \DomainException('目标扩展内容保存失败');
                }

                foreach ($state['settings'] as $type => $pair) {
                    $context->control?->check(true);
                    if (!$pair['source'] || $pair['target']) continue;
                    $data = $pair['source'];
                    unset($data['id']);
                    $data['acode'] = $target;
                    $row = $type === 'site' ? new Site() : new Company();
                    try {
                        if (!$row->save($data)) throw new \DomainException('目标站点配置保存失败');
                    }
                    finally { if ($row->id) $created[$type][] = (int)$row->id; }
                }
            } catch (\Throwable $e) {
                // CMS 旧站可能使用 MyISAM；清理本次新增行并还原补齐的源编码，保证可再次预览重试。
                if ($created['contents'] !== []) {
                    Db::name('cms_content_ext')->whereIn('contentid', $created['contents'])->delete();
                    Db::name('cms_content')->whereIn('id', $created['contents'])->delete();
                }
                foreach (['categories' => 'cms_content_sort', 'site' => 'cms_site', 'company' => 'cms_company'] as $type => $table) {
                    if ($created[$type] !== []) Db::name($table)->whereIn('id', $created[$type])->delete();
                }
                foreach ($sourceCodes as $id => $code) Content::where('id', $id)->update(['aucode' => $code]);
                foreach ($sourceCategoryCodes as $id => $code) ContentSort::where('id', $id)->update(['aucode' => $code]);
                throw $e;
            }
            return ['source' => $source, 'target' => $target, 'source_scode' => $scode, 'include_content' => $content, 'copied' => true, 'translated' => false,
                'created_categories' => count($created['categories']), 'created_contents' => count($created['contents']),
                'created_settings' => count($created['site']) + count($created['company']),
                'filled_source_codes' => count($sourceCodes), 'filled_category_codes' => count($sourceCategoryCodes),
                'skipped_contents' => count($state['contents']) - count($created['contents']),
                'message' => '语言复制完成，新增栏目已生成新 scode，父栏目及内容的主副栏目编号已映射，对应记录共享 aucode。新增内容为草稿，已有内容未覆盖'];
        });
    }

    /** 审批摘要由当前数据重新生成，不能采用模型自行提供的数量。 */
    public function approvalDisplay(AgentContext $context, array $input): array
    {
        $preview = $this->preview($context, $input['source'], $input['target'], $input['include_settings'] ?? true, $input['source_scode'] ?? '', $input['include_content'] ?? true);
        if (!hash_equals($preview['snapshot'], $input['snapshot'])) throw new \DomainException('数据已变化，请取消本次操作后重新预览');
        return ['type' => 'language_copy', 'title' => $preview['include_content'] ? '复制栏目及内容' : '复制栏目',
            'source' => $preview['source_name'], 'target' => $preview['target_name'],
            'scope' => $preview['source_scode'] === '' ? '全部栏目' : '指定栏目及子栏目（包含建立层级所需的父栏目）',
            'category_names' => $preview['category_names'],
            'categories' => $preview['categories_to_copy'], 'skipped_categories' => $preview['existing_categories_to_skip'],
            'contents' => $preview['contents_to_copy'], 'skipped_contents' => $preview['existing_contents_to_skip'],
            'settings' => $preview['settings_to_copy'], 'include_content' => $preview['include_content'],
            'include_settings' => $preview['include_settings'],
            'notes' => array_merge(['保留栏目层级、图片和链接；已有对应数据不覆盖。',
                $preview['include_content'] ? '同时复制文章和单页，新增内容保存为草稿。' : '只复制栏目，不复制文章或单页正文。',
                '本次先复制原文；如已要求翻译，复制成功后 Agent 会生成译文供你确认。'],
                $preview['category_codes_to_fill'] + $preview['source_codes_to_fill'] > 0 ? ['会为缺少语言关联的源记录补齐关联，便于后续翻译和切换语言。'] : [])];
    }

    private function snapshot(AgentContext $context, string $source, string $target, bool $settings, string $scode, bool $content): array
    {
        $this->permit($context, 'cms.area/index', 'cms.content_sort/index', 'cms.content/index');
        if ($source === $target) throw new \DomainException('源语言和目标语言不能相同');
        foreach ([$source, $target] as $language) {
            if (!Area::where('acode', $language)->where('status', 1)->find()) throw new \DomainException('语言不存在或未启用：' . $language);
        }
        $sourceCategories = $this->rows(ContentSort::where('acode', $source)->order('id')->select());
        $categories = $sourceCategories;
        $contentScope = array_column($categories, 'scode');
        if ($scode !== '') {
            $selected = [$scode => true];
            if (!array_filter($categories, static fn ($row) => (string)$row['scode'] === $scode)) throw new \DomainException('源栏目不存在');
            do {
                $count = count($selected);
                foreach ($categories as $row) {
                    if (isset($selected[$row['pcode']])) $selected[$row['scode']] = true;
                }
            } while (count($selected) !== $count);
            // 父栏目只用于重建层级，不扩大用户指定的内容复制范围。
            $contentScope = array_keys($selected);
            do {
                $count = count($selected);
                foreach ($categories as $row) {
                    if (isset($selected[$row['scode']]) && (string)$row['pcode'] !== '0') $selected[$row['pcode']] = true;
                }
            } while (count($selected) !== $count);
            $categories = array_values(array_filter($categories, static fn ($row) => isset($selected[$row['scode']])));
        }
        $types = array_map('intval', Models::column('type', 'mcode'));
        foreach ($categories as $row) {
            if (!isset($types[$row['mcode']])) throw new \DomainException('源栏目使用了不存在的内容模型');
            if ($content && $types[$row['mcode']] === 1) $this->permit($context, 'cms.single/index');
        }
        $contents = $content ? $this->rows(Content::where('acode', $source)->whereIn('scode', $contentScope)->order('id')->limit(2001)->select()) : [];
        if (count($contents) > 2000) throw new \DomainException('单次最多复制 2000 条内容，请指定 source_scode 按栏目分批复制');
        $extensions = [];
        foreach (ContentExt::whereIn('contentid', array_column($contents, 'id'))->select() as $row) $extensions[(int)$row->contentid] = $row->getData();
        $configuration = [];
        if ($settings) {
            $this->permit($context, 'cms.site/index', 'cms.company/index');
            foreach (['site' => Site::class, 'company' => Company::class] as $type => $class) {
                $configuration[$type] = ['source' => $class::where('acode', $source)->find()?->getData(),
                    'target' => $class::where('acode', $target)->find()?->getData()];
            }
        }
        return ['source' => $source, 'target' => $target, 'scope' => $scode, 'include_content' => $content, 'categories' => $categories, 'source_categories' => $sourceCategories, 'contents' => $contents,
            'extensions' => $extensions, 'model_types' => $types, 'settings' => $configuration,
            'target_categories' => $this->rows(ContentSort::where('acode', $target)->order('id')->select()),
            'target_contents' => $this->rows(Content::where('acode', $target)->order('id')->select())];
    }

    private function plan(array $state): array
    {
        $newCategories = $missingCategoryCodes = 0;
        $categoryCodes = array_count_values(array_map(fn ($row) => $this->categoryCode($row), $state['source_categories']));
        $categories = [];
        $sourceCategories = array_column($state['source_categories'], null, 'scode');
        foreach ($state['categories'] as $row) {
            $code = $this->categoryCode($row);
            if (!$row['aucode']) $missingCategoryCodes++;
            if ($categoryCodes[$code] > 1) throw new \DomainException('源栏目存在重复的语言统一编码，请先修正');
            $existing = $this->matchingCategory($state['target_categories'], $code, (string)$row['mcode']);
            if (!$existing) {
                // 没有统一编码的旧副本不能仅凭名称自动关联，也不能直接再复制一份。
                foreach ($state['target_categories'] as $target) {
                    if (!$target['aucode'] && (string)$target['mcode'] === (string)$row['mcode']
                        && ((string)$target['name'] === (string)$row['name']
                            || ($row['filename'] !== '' && (string)$target['filename'] === (string)$row['filename']))) {
                        throw new \DomainException('目标栏目 ' . $target['scode'] . ' 可能是未关联的历史副本，请先核对并设置对应栏目的 aucode，再重新预览');
                    }
                }
                $newCategories++;
            }
            $categories[$row['scode']] = $existing;
        }
        foreach ($state['categories'] as $row) {
            $parent = (string)$row['pcode'];
            $visited = [(string)$row['scode'] => true];
            while ($parent !== '0') {
                if (isset($visited[$parent]) || !array_key_exists($parent, $categories)) {
                    throw new \DomainException('源栏目存在循环或缺失的父栏目，无法复制');
                }
                $visited[$parent] = true;
                $parent = (string)$sourceCategories[$parent]['pcode'];
            }
            $existing = $categories[$row['scode']];
            if (!$existing) continue;
            $parent = (string)$row['pcode'];
            $expectedParent = $parent === '0' ? '0' : (string)($categories[$parent]['scode'] ?? '');
            if ((string)$existing['pcode'] !== $expectedParent) {
                throw new \DomainException('目标栏目 ' . $existing['scode'] . ' 的父栏目关联与源栏目不一致，请先检查后重新预览');
            }
        }
        $newContents = $missingCodes = 0;
        $contentCodes = [];
        $contents = $subcategories = [];
        foreach ($state['contents'] as $row) {
            $code = (string)($row['aucode'] ?? '');
            $missing = $code === '' || $code === '0';
            if ($missing) $missingCodes++;
            else {
                if (isset($contentCodes[$code])) throw new \DomainException('源内容存在重复的语言统一编码，请先修正');
                $contentCodes[$code] = true;
            }
            $matches = $missing ? [] : array_values(array_filter($state['target_contents'], static fn ($target) => (string)($target['aucode'] ?? '') === $code));
            if (count($matches) > 1) throw new \DomainException('目标内容存在重复的语言统一编码，请先修正');
            $targetCategory = $categories[$row['scode']];
            if ($matches !== []) {
                if (!$targetCategory || (string)$matches[0]['scode'] !== (string)$targetCategory['scode']) {
                    throw new \DomainException('目标内容 ' . $matches[0]['id'] . ' 的栏目关联与统一编码不一致，请先检查后重新预览');
                }
                $contents[(int)$row['id']] = $matches[0];
                continue;
            }
            if ($targetCategory) {
                foreach ($state['target_contents'] as $target) {
                    if ((string)$target['scode'] !== (string)$targetCategory['scode']) continue;
                    if ($state['model_types'][$sourceCategories[$row['scode']]['mcode']] === 1) {
                        throw new \DomainException('目标单页栏目已有未关联的内容，请先核对 aucode，不能再新增第二条单页');
                    }
                    $targetCode = (string)($target['aucode'] ?? '');
                    if (($missing || $targetCode === '' || $targetCode === '0')
                        && (((string)$row['title'] === (string)$target['title'] && (string)$row['content'] === (string)$target['content'])
                            || ($row['filename'] !== '' && (string)$row['filename'] === (string)$target['filename']))) {
                        throw new \DomainException('目标内容 ' . $target['id'] . ' 可能是未关联的历史副本，请先核对并设置对应内容的 aucode，再重新预览');
                    }
                }
            }
            $newContents++;
            foreach ($this->subcodes((string)$row['subscode']) as $subcode) {
                if (array_key_exists($subcode, $categories) || isset($subcategories[$subcode])) continue;
                $sourceCategory = $sourceCategories[$subcode] ?? null;
                if (!$sourceCategory) throw new \DomainException('源内容 ' . $row['id'] . ' 的副栏目 ' . $subcode . ' 不属于源语言，请先检查');
                $categoryCode = $this->categoryCode($sourceCategory);
                if ($categoryCodes[$categoryCode] > 1) throw new \DomainException('源副栏目 ' . $subcode . ' 的语言统一编码重复，请先修正');
                $target = $this->matchingCategory($state['target_categories'], $categoryCode, (string)$sourceCategory['mcode']);
                if (!$sourceCategory['aucode'] || !$target) {
                    throw new \DomainException('副栏目 ' . $subcode . ' 在本次复制范围外且没有目标语言对应栏目，请先复制该栏目并建立 aucode 关联，或扩大复制范围');
                }
                $subcategories[$subcode] = (string)$target['scode'];
            }
        }
        $newSettings = count(array_filter($state['settings'], static fn ($pair) => $pair['source'] && !$pair['target']));
        return ['categories' => $categories, 'contents' => $contents, 'subcategories' => $subcategories, 'summary' => [
            'categories_to_copy' => $newCategories, 'contents_to_copy' => $newContents,
            'existing_contents_to_skip' => count($state['contents']) - $newContents,
            'source_codes_to_fill' => $missingCodes, 'category_codes_to_fill' => $missingCategoryCodes, 'settings_to_copy' => $newSettings]];
    }

    private function subcodes(string $codes): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $codes)), static fn ($code) => $code !== '')));
    }

    private function categoryCode(array $row): string
    {
        return (string)($row['aucode'] ?: 'copy_' . substr(hash('sha256', $row['acode'] . ':' . $row['scode']), 0, 20));
    }

    private function matchingCategory(array $rows, string $code, string $mcode): ?array
    {
        $matches = array_values(array_filter($rows, static fn ($row) => (string)$row['aucode'] === $code));
        if (count($matches) > 1 || ($matches !== [] && (string)$matches[0]['mcode'] !== $mcode)) {
            throw new \DomainException('目标语言的栏目统一编码冲突或内容模型不一致，请先检查');
        }
        return $matches[0] ?? null;
    }

    private function fingerprint(array $state): string
    {
        return hash('sha256', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function rows($collection): array
    {
        return array_map(static fn ($row) => $row->getData(), $collection->all());
    }
}
