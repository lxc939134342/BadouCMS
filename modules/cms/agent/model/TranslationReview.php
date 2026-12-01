<?php

namespace modules\cms\agent\model;

use think\facade\Db;
use think\Model;

/** 仅保存 Agent 翻译检查指纹，不在 CMS 业务表增加状态字段。 */
class TranslationReview extends Model
{
    protected $name = 'cms_agent_translation_review';
    protected $autoWriteTimestamp = false;

    public static function pairKey(array $scope, int $sourceId, int $targetId): string
    {
        return hash('sha256', json_encode([$scope['tenant_id'], $scope['source'], $scope['target'],
            $scope['kind'], $sourceId, $targetId], JSON_THROW_ON_ERROR));
    }

    public static function valueHash(string $source, string $target): string
    {
        return hash('sha256', json_encode([$source, $target], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function forPairs(array $keys): array
    {
        if ($keys === []) return [];
        $result = [];
        foreach (static::whereIn('pair_key', $keys)->select() as $row) {
            $result[(string)$row->pair_key] = json_decode((string)$row->fields, true, 512, JSON_THROW_ON_ERROR);
        }
        return $result;
    }

    /** 全批检查记录一起提交；故障时不留下会导致后续误跳过的部分指纹。 */
    public static function remember(array $reviews): void
    {
        Db::transaction(static function () use ($reviews): void {
            foreach ($reviews as $key => $fields) {
                $old = static::where('pair_key', $key)->value('fields');
                $merged = array_replace($old ? json_decode($old, true, 512, JSON_THROW_ON_ERROR) : [], $fields);
                $data = ['fields' => json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => time()];
                $result = $old === null ? static::insert($data + ['pair_key' => $key]) : static::where('pair_key', $key)->update($data);
                if ($result === false) throw new \DomainException('翻译检查记录保存失败');
            }
        });
    }
}
