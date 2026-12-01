<?php

namespace app\mcp\library;

use app\common\agent\AgentContext;
use modules\mcp\exception\McpException;
use modules\mcp\service\SiteService;

/**
 * MCP 资源：把“该怎么做”和“站点长什么样”放进上下文，
 * 比让每个 Agent 反复调用工具去猜栏目和语言更省 token，也更不容易出错。
 */
final class Resources
{
    public const CONVENTIONS = 'badou://conventions';
    public const SITE = 'badou://site';
    public const CATEGORIES = 'badou://cms/categories';

    public static function list(): array
    {
        return [
            [
                'uri'         => self::CONVENTIONS,
                'name'        => '使用约定',
                'title'       => 'BadouCMS MCP 使用约定',
                'description' => '工具命名、写操作确认流程、语言与栏目参数规则',
                'mimeType'    => 'text/markdown',
            ],
            [
                'uri'         => self::SITE,
                'name'        => '站点信息',
                'title'       => '站点与语言',
                'description' => '站点名称、版本、可用语言与默认语言',
                'mimeType'    => 'application/json',
            ],
            [
                'uri'         => self::CATEGORIES,
                'name'        => '栏目树',
                'title'       => 'CMS 栏目与内容模型',
                'description' => '当前语言下的栏目 scode、层级与可用内容模型，写文章前先读这里',
                'mimeType'    => 'application/json',
            ],
        ];
    }

    /** @return array{mimeType: string, text: string} */
    public static function read(string $uri, AgentContext $context): array
    {
        switch ($uri) {
            case self::CONVENTIONS:
                return ['mimeType' => 'text/markdown', 'text' => Conventions::text()];

            case self::SITE:
                return ['mimeType' => 'application/json', 'text' => self::json((new SiteService())->info())];

            case self::CATEGORIES:
                if (!$context->auth->check('cms.content_sort/index', $context->adminId)) {
                    return ['mimeType' => 'application/json', 'text' => self::json([
                        'available' => false,
                        'message'   => '当前令牌绑定的账号没有栏目查看权限',
                    ])];
                }
                return ['mimeType' => 'application/json', 'text' => self::json((new SiteService())->categories($context))];

            default:
                throw new McpException('resource_not_found', '资源不存在：' . $uri, 200, -32002);
        }
    }

    private static function json(array $data): string
    {
        return (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
