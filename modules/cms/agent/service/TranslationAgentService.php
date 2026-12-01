<?php

namespace modules\cms\agent\service;

use app\admin\model\cms\{Area, Content, ContentSort, Models};
use app\common\agent\{AgentContext, ApprovalExpiredException};
use modules\cms\agent\model\TranslationReview;

/** 模型生成译文，工具负责跨语言关联、字段限制、审批校验和保存。 */
class TranslationAgentService extends CmsAgentService
{
    private const LABELS = ['name' => '栏目名称', 'title' => '标题', 'subtitle' => '副标题', 'keywords' => '关键词', 'description' => '描述', 'content' => '正文'];
    private const LENGTHS = ['name' => 100, 'title' => 100, 'subtitle' => 100, 'keywords' => 200, 'description' => 500, 'content' => 100000];
    private const SKIP_LABELS = ['not_linked' => '尚未复制或未建立语言关联', 'published' => '目标内容已发布，未修改',
        'existing_target_content' => '目标已有不同内容，保留原值（未判定为英文）', 'empty_text' => '没有可翻译文字',
        'checked_unchanged' => '已由模型检查并保持原样', 'checked_translation' => '当前版本已处理',
        'unchanged' => '模型保持原样，未生成新译文', 'changed_or_deleted' => '记录已删除或移出批准范围'];

    public static function skippedItem(array $source, ?array $target, string $kind, string $reason): array
    {
        return ['source_id' => (int)$source['id'], 'target_id' => $target ? (int)$target['id'] : null,
            'kind' => $kind, 'name' => (string)($source['name'] ?? $source['title']),
            'reason' => $reason, 'reason_label' => self::SKIP_LABELS[$reason]];
    }

    public function preview(AgentContext $context, array $input, ?array $sourceIds = null): array
    {
        $state = $this->state($context, $input, $sourceIds);
        return ['snapshot' => $this->fingerprint($state), 'source' => $state['source'], 'target' => $state['target'],
            'source_name' => $state['source_name'], 'target_name' => $state['target_name'], 'kind' => $state['kind'],
            'repair_mixed' => $state['repair_mixed'],
            'source_scode' => $state['source_scode'], 'after_id' => $state['after_id'], 'limit' => $state['limit'],
            'items' => array_map(static fn ($pair) => ['id' => (int)$pair['target']['id'],
                'name' => $pair['source']['name'] ?? $pair['source']['title'], 'fields' => $pair['fields']], $state['pairs']),
            'has_more' => $state['has_more'], 'next_after_id' => $state['next_after_id'], 'skipped' => $state['skipped'],
            'skipped_reasons' => $state['skipped_reasons'],
            'skipped_items' => $state['skipped_items'], 'skipped_items_truncated' => $state['skipped'] > count($state['skipped_items']),
            'message' => '将 items 中的 fields 翻译为目标语言，再以相同 id 和字段提交 cms_language_translate。是否已有不同内容与语言判定是两回事；纯字母不一定是英文，由模型判断是否需要翻译。已有不同内容默认保护；repair_mixed=true 时补译英文目标中仍含中文的字段，保留已有英文部分。无需翻译的值原样返回，保存工具会记录已检查并跳过重复处理。保留品牌名、数字、HTML 标签及属性、图片和链接。下一批使用 next_after_id，不能沿用旧 snapshot。'];
    }

    public function approvalDisplay(AgentContext $context, array $input): array
    {
        $state = $this->state($context, $input);
        $changes = $this->changes($state, $input);
        $this->permit($context, $state['kind'] === 'categories' ? 'cms.content_sort/edit' : 'cms.content/edit');
        foreach ($changes as $change) if ($state['kind'] === 'contents' && $change['single']) $this->permit($context, 'cms.single/edit');
        return ['type' => 'language_translation', 'title' => $state['kind'] === 'categories' ? '翻译栏目' : '翻译文章及单页',
            'source' => $state['source_name'], 'target' => $state['target_name'],
            'items' => array_map(static function ($change) {
                $fields = [];
                foreach ($change['display_data'] as $key => $value) $fields[] = ['label' => self::LABELS[$key], 'before' => $change['display_before'][$key], 'after' => $value];
                return ['name' => $change['name'], 'fields' => $fields];
            }, $changes),
            'notes' => array_merge(['本批保存 ' . count(array_filter($changes, static fn ($change) => $change['data'] !== [])) . ' 条有变化的译文，'
                . count(array_filter($changes, static fn ($change) => $change['data'] === [])) . ' 条保持原样并记为已检查。',
                '只修改以下文字，栏目层级、编号、模板、图片和链接保持原样。', '按批准范围处理文字；无变化的值记为已检查，文章和单页保留草稿状态。'],
                $state['has_more'] ? ['还有后续批次，本批保存后 Agent 会继续读取并生成译文。'] : [])];
    }

    public function translate(AgentContext $context, array $input, ?array $sourceIds = null): array
    {
        return $this->write($context, function () use ($context, $input, $sourceIds): array {
            $state = $this->state($context, $input, $sourceIds);
            $this->permit($context, $state['kind'] === 'categories' ? 'cms.content_sort/edit' : 'cms.content/edit');
            $changes = $this->changes($state, $input);
            foreach ($changes as $change) if ($state['kind'] === 'contents' && $change['single']) $this->permit($context, 'cms.single/edit');
            $class = $state['kind'] === 'categories' ? ContentSort::class : Content::class;
            $written = [];
            $reviews = [];
            $unchanged = [];
            try {
                foreach ($changes as $change) {
                    $context->control?->check(true);
                    $reviews[$change['pair_key']] = $change['reviews'];
                    if ($change['data'] === []) {
                        $unchanged[] = $change['skip_item'];
                        continue;
                    }
                    // 只更新允许的文字字段，不触发栏目事件创建空白单页，也不运行图片说明转换器。
                    $written[] = $change;
                    $result = $class::where('id', $change['id'])->where('acode', $state['target'])->update($change['data'] + [
                        'update_user' => (string)$context->auth->username, 'update_time' => date('Y-m-d H:i:s')]);
                    if ($result === false) throw new \DomainException('译文保存失败');
                }
                $context->control?->check(true);
                TranslationReview::remember($reviews);
            } catch (\Throwable $e) {
                // 旧表可能使用 MyISAM，故障或停止时恢复本批字段，避免仅保存部分译文。
                foreach (array_reverse($written) as $change) $class::where('id', $change['id'])->where('acode', $state['target'])->update($change['before']);
                throw $e;
            }
            return ['translated' => true, 'kind' => $state['kind'], 'saved' => count($written),
                'skipped' => count($unchanged), 'skipped_items' => $unchanged,
                'source' => $state['source'], 'target' => $state['target'], 'has_more' => $state['has_more'],
                'next_after_id' => $state['next_after_id'], 'message' => '已保存有变化的译文；无变化的记录已检查并跳过，不会反复显示待翻译。'];
        });
    }

    private function state(AgentContext $context, array $input, ?array $sourceIds = null): array
    {
        $this->fields($input, ['source', 'target', 'kind', 'source_scode', 'after_id', 'limit', 'snapshot', 'items', 'repair_mixed']);
        $source = $this->text($input['source'] ?? '', '源语言', 100, true);
        $target = $this->text($input['target'] ?? '', '目标语言', 100, true);
        $kind = $input['kind'] ?? 'categories';
        if (!in_array($kind, ['categories', 'contents'], true)) throw new \DomainException('请选择栏目或文章/单页翻译');
        if ($source === $target) throw new \DomainException('源语言和目标语言不能相同');
        $repairMixed = (bool)($input['repair_mixed'] ?? false);
        $englishTarget = (bool)preg_match('/^en(?:[-_]|$)/i', $target);
        $this->permit($context, 'cms.area/index', 'cms.content_sort/index');
        if ($kind === 'contents') $this->permit($context, 'cms.content/index');
        $names = [];
        foreach ([$source, $target] as $language) {
            $area = Area::where('acode', $language)->where('status', 1)->find();
            if (!$area) throw new \DomainException('语言不存在或未启用：' . $language);
            $names[$language] = (string)$area->name;
        }
        $scode = $this->text($input['source_scode'] ?? '', '源栏目', 100);
        $after = max(0, (int)($input['after_id'] ?? 0));
        $limit = max(1, min(10, (int)($input['limit'] ?? 10)));
        $categories = $this->rows(ContentSort::where('acode', $source)->order('id')->select());
        $targetCategories = $this->rows(ContentSort::where('acode', $target)->select());
        $selected = array_column($categories, 'scode');
        if ($scode !== '') {
            if (!in_array($scode, array_map('strval', $selected), true)) throw new \DomainException('源栏目不存在');
            $scope = [$scode => true];
            do {
                $count = count($scope);
                foreach ($categories as $row) if (isset($scope[$row['pcode']])) $scope[$row['scode']] = true;
            } while ($count !== count($scope));
            $selected = array_keys($scope);
        }
        $mapped = [];
        $codes = [];
        foreach ($categories as $row) {
            if (!$row['aucode']) continue;
            if (isset($codes[$row['aucode']])) throw new \DomainException('源栏目语言关联重复，请先修正');
            $codes[$row['aucode']] = true;
            $matches = array_values(array_filter($targetCategories, static fn ($candidate) => (string)$candidate['aucode'] === (string)$row['aucode']));
            if (count($matches) > 1 || ($matches && (string)$matches[0]['mcode'] !== (string)$row['mcode'])) throw new \DomainException('目标栏目语言关联冲突，请先修正');
            if ($matches) $mapped[$row['scode']] = $matches[0];
        }
        $rows = array_values(array_filter($categories, static fn ($row) => in_array($row['scode'], $selected) && (int)$row['id'] > $after));
        $targets = $targetCategories;
        $types = array_map('intval', Models::column('type', 'mcode'));
        $sourceModels = array_column($categories, 'mcode', 'scode');
        if ($kind === 'contents') {
            $rows = $this->rows(Content::where('acode', $source)->whereIn('scode', $selected)->where('id', '>', $after)->order('id')->select());
            $targets = $this->rows(Content::where('acode', $target)->select());
        }
        if ($sourceIds !== null) $rows = array_values(array_filter($rows, static fn ($row) => in_array((int)$row['id'], $sourceIds, true)));
        $scope = ['tenant_id' => $context->tenantId, 'source' => $source, 'target' => $target, 'kind' => $kind];
        $targetsByCode = [];
        foreach ($targets as $candidate) $targetsByCode[(string)($candidate['aucode'] ?? '')][] = $candidate;
        $reviewKeys = [];
        foreach ($rows as $row) {
            $code = (string)($row['aucode'] ?? '');
            if ($code === '' || $code === '0') continue;
            foreach ($targetsByCode[$code] ?? [] as $candidate) $reviewKeys[] = TranslationReview::pairKey($scope, (int)$row['id'], (int)$candidate['id']);
        }
        $reviews = TranslationReview::forPairs($reviewKeys);
        $pairs = [];
        $skipped = $characters = 0;
        $skippedReasons = array_fill_keys(array_keys(self::SKIP_LABELS), 0);
        $skippedItems = [];
        $next = $after;
        $hasMore = false;
        $seen = [];
        foreach ($rows as $row) {
            $code = (string)($row['aucode'] ?? '');
            if ($code !== '' && $code !== '0' && isset($seen[$code])) throw new \DomainException('源记录语言关联重复，请先修正');
            $seen[$code] = true;
            $matches = $code === '' || $code === '0' ? [] : ($targetsByCode[$code] ?? []);
            if (count($matches) > 1) throw new \DomainException('目标记录语言关联重复，请先修正');
            $targetRow = $matches[0] ?? null;
            if ($kind === 'contents' && ($types[$sourceModels[$row['scode']] ?? ''] ?? 0) === 1) $this->permit($context, 'cms.single/index');
            if ($targetRow && $kind === 'contents' && (!isset($mapped[$row['scode']]) || (string)$targetRow['scode'] !== (string)$mapped[$row['scode']]['scode'])) throw new \DomainException('目标内容的栏目关联不一致，请先修正');
            $fields = [];
            $pairKey = $targetRow ? TranslationReview::pairKey($scope, (int)$row['id'], (int)$targetRow['id']) : '';
            $reason = 'empty_text';
            if ($targetRow && ($kind === 'categories' || (int)$targetRow['status'] === 0)) {
                foreach ($kind === 'categories' ? ['name', 'title', 'keywords', 'description'] : ['title', 'subtitle', 'keywords', 'description', 'content'] as $field) {
                    $value = (string)($row[$field] ?? '');
                    $targetValue = (string)($targetRow[$field] ?? '');
                    if (self::visibleText($value) === '') continue;
                    $review = $reviews[$pairKey][$field] ?? null;
                    if ($review && hash_equals($review['hash'], TranslationReview::valueHash($value, $targetValue))) {
                        $reason = $review['result'] === 'unchanged' ? 'checked_unchanged' : 'checked_translation';
                        continue;
                    }
                    if ($value === $targetValue || trim($targetValue) === '') $fields[$field] = $value;
                    elseif ($repairMixed && $englishTarget && preg_match('/\p{Han}/u', self::visibleText($targetValue))) {
                        // 使用目标当前文本补译，避免把已经翻译好的英文重新替换回源文。
                        $fields[$field] = $targetValue;
                    } else $reason = 'existing_target_content';
                }
            }
            if ($fields === []) {
                $reason = !$targetRow ? 'not_linked' : ($kind === 'contents' && (int)$targetRow['status'] !== 0 ? 'published' : $reason);
                $skippedReasons[$reason]++;
                if (count($skippedItems) < 100) $skippedItems[] = self::skippedItem($row, $targetRow, $kind, $reason);
                $skipped++;
                $next = (int)$row['id'];
                continue;
            }
            $size = array_sum(array_map('mb_strlen', $fields));
            if ($size > 24000) throw new \DomainException('记录“' . ($row['name'] ?? $row['title']) . '”文字超过单批 24000 字，请先拆分正文后翻译');
            if (count($pairs) >= $limit || $characters + $size > 24000) { $hasMore = true; break; }
            $single = $kind === 'contents' && ($types[$mapped[$row['scode']]['mcode']] ?? 0) === 1;
            if ($single) $this->permit($context, 'cms.single/index');
            $pairs[] = ['source' => $row, 'target' => $targetRow, 'fields' => $fields, 'single' => $single];
            $characters += $size;
            $next = (int)$row['id'];
        }
        return ['admin_id' => $context->adminId, 'tenant_id' => $context->tenantId,
            'source' => $source, 'target' => $target, 'source_name' => $names[$source], 'target_name' => $names[$target],
            'kind' => $kind, 'source_scode' => $scode, 'after_id' => $after, 'limit' => $limit, 'approved_source_ids' => $sourceIds,
            'repair_mixed' => $repairMixed, 'pairs' => $pairs, 'skipped' => $skipped, 'skipped_reasons' => $skippedReasons,
            'skipped_items' => $skippedItems, 'has_more' => $hasMore, 'next_after_id' => $next];
    }

    private function changes(array $state, array $input): array
    {
        if (!is_string($input['snapshot'] ?? null) || !hash_equals($this->fingerprint($state), $input['snapshot'])) {
            throw new ApprovalExpiredException('翻译预览已失效，数据或处理规则已变化，请重新读取并生成译文。',
                '请先调用 cms_language_translation_preview 重新读取本轮数据，保持原请求的源/目标语言、对象、栏目范围、游标和补译选项；'
                . '再按新预览生成完整译文并提交保存。不要沿用对话历史里的 snapshot 或译文，也不要扩大处理范围。');
        }
        $items = $input['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) !== count($state['pairs'])) throw new \DomainException('请完整提交本批译文');
        // 目标 id 与字段必须精确对应预览，不允许通过译文修改编号、图片、状态或其他记录。
        $pairs = [];
        foreach ($state['pairs'] as $pair) $pairs[(int)$pair['target']['id']] = $pair;
        $changes = [];
        foreach ($items as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['id', 'fields']) !== []) throw new \DomainException('译文项目格式不正确');
            $id = $item['id'] ?? null;
            if (!is_int($id) || !isset($pairs[$id])) throw new \DomainException('译文记录不属于当前预览或重复提交');
            $pair = $pairs[$id];
            unset($pairs[$id]);
            if (!is_array($item['fields'] ?? null) || array_diff_key($item['fields'], $pair['fields']) || array_diff_key($pair['fields'], $item['fields'])) throw new \DomainException('译文字段与预览不一致');
            $data = [];
            $displayData = [];
            $reviews = [];
            foreach ($item['fields'] as $field => $value) {
                $data[$field] = $this->text($value, self::LABELS[$field], self::LENGTHS[$field], true, $field === 'content');
                if ($field === 'content') {
                    preg_match_all('/<[^>]*>/', $pair['fields'][$field], $before);
                    preg_match_all('/<[^>]*>/', $data[$field], $after);
                    if ($before[0] !== $after[0]) throw new \DomainException('译文必须保留原正文的 HTML 标签、图片及链接地址');
                }
                $reviews[$field] = ['hash' => TranslationReview::valueHash((string)($pair['source'][$field] ?? ''), $data[$field]),
                    'result' => $data[$field] === (string)$pair['target'][$field] ? 'unchanged' : 'translated'];
                $displayData[$field] = $data[$field];
                if ($data[$field] === (string)$pair['target'][$field]) unset($data[$field]);
            }
            $original = array_intersect_key($pair['target'], $data + ['update_user' => '', 'update_time' => '']);
            $changes[] = ['id' => $id, 'name' => $pair['source']['name'] ?? $pair['source']['title'], 'single' => $pair['single'], 'data' => $data, 'before' => $original,
                'pair_key' => TranslationReview::pairKey($state, (int)$pair['source']['id'], $id), 'reviews' => $reviews,
                'display_data' => $displayData, 'display_before' => array_intersect_key($pair['target'], $displayData),
                'skip_item' => self::skippedItem($pair['source'], $pair['target'], $state['kind'], 'unchanged')];
        }
        return $changes;
    }

    private function fingerprint(array $state): string
    {
        // 只绑定批准范围和本批真实数据，跳过统计、中文提示等展示变化不应使有效译文失效。
        $data = array_intersect_key($state, array_flip(['admin_id', 'tenant_id', 'source', 'target', 'kind',
            'source_scode', 'after_id', 'limit', 'approved_source_ids', 'repair_mixed', 'pairs']));
        return hash('sha256', json_encode(['version' => 1, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function visibleText(string $value): string
    {
        // HTML 属性、链接、脚本和样式不是待翻译正文，不能参与中文残留判断。
        $value = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1\s*>/isu', '', $value);
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** 快照使用数据库原值，避免附加的前台链接或字段显示转换影响版本校验。 */
    private function rows($collection): array
    {
        return array_map(static fn ($row) => array_map(static fn ($value) => $value instanceof \Stringable ? (string)$value : $value, $row->getData()), $collection->all());
    }
}
