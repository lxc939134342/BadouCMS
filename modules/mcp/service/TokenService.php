<?php

namespace modules\mcp\service;

use app\admin\model\Admin;
use app\common\agent\AgentContext;
use modules\mcp\exception\McpException;
use modules\mcp\model\McpToken;
use think\facade\Cache;
use think\Request;

/**
 * 令牌签发与校验。
 *
 * 安全约定：
 * 1. 明文令牌只出现一次，数据库只存 sha256(令牌 + pepper)；
 * 2. 身份永远来自令牌绑定的管理员，请求参数无法覆盖账号或租户；
 * 3. 限流、最近使用时间都用独立缓存键，避免每次请求写库。
 */
class TokenService
{
    public const TOKEN_PREFIX = 'bd_mcp_';

    // 令牌可授权的业务域；工具名不是 cms_ 开头的一律归入 system。
    private const DOMAINS = ['cms', 'system'];

    private const IP_LEVEL_LIMIT = 300;

    /**
     * 创建令牌。
     *
     * @return array{0: McpToken, 1: string} 模型与只出现一次的明文令牌
     */
    public function create(array $data, int $adminId): array
    {
        if ($adminId <= 0) {
            throw new McpException('invalid_argument', '创建令牌需要已登录的管理员', 400, -32602);
        }

        $plain = self::TOKEN_PREFIX . bin2hex(random_bytes(24));
        $localOnly = !empty($data['local_only']);
        $scopes = $this->normalizeScopes($data['scopes'] ?? []);
        $ipAllow = $this->normalizeIpList((string)($data['ip_allow'] ?? ''));
        if ($localOnly) {
            $ipAllow = ['127.0.0.1', '::1'];
        }

        $row = McpToken::create([
            'admin_id'     => $adminId,
            'name'         => $this->normalizeName((string)($data['name'] ?? '')),
            'token_hash'   => $this->hash($plain),
            'token_prefix' => substr($plain, 0, 12),
            'scopes'       => implode(',', $scopes),
            'tool_allow'   => $this->normalizeToolListInput($data['tool_allow'] ?? ''),
            'tool_deny'    => $this->normalizeToolListInput($data['tool_deny'] ?? ''),
            'acode'        => $this->normalizeAcode((string)($data['acode'] ?? '')),
            'allow_write'  => !empty($data['allow_write']) ? 1 : 0,
            'local_only'   => $localOnly ? 1 : 0,
            'ip_allow'     => implode(',', $ipAllow),
            'rate_limit'   => $this->normalizeRate($data['rate_limit'] ?? 0),
            'expire_time'  => $this->expireTime($data['expire_days'] ?? 0),
            'status'       => 'normal',
        ]);

        return [$row, $plain];
    }

    /** 重置令牌：旧令牌立即失效，返回只出现一次的新明文。 */
    public function rotate(McpToken $token): string
    {
        $plain = self::TOKEN_PREFIX . bin2hex(random_bytes(24));
        $token->save([
            'token_hash'   => $this->hash($plain),
            'token_prefix' => substr($plain, 0, 12),
            'status'       => 'normal',
        ]);
        return $plain;
    }

    /**
     * 校验请求并返回令牌、管理员与来源 IP。
     *
     * @return array{0: McpToken, 1: Admin, 2: string}
     */
    public function authenticate(Request $request): array
    {
        // 站点主动关闭权限校验时，令牌会失去 RBAC 约束，此时宁可停用端点。
        $authConfig = (array)(config('auth') ?? []);
        if (array_key_exists('auth_on', $authConfig) && (int)$authConfig['auth_on'] === 0) {
            throw new McpException('server_misconfigured', '站点已关闭权限校验，MCP 在此状态下拒绝提供服务', 503, -32603);
        }

        $plain = $this->extractToken($request);
        $hash = $this->hash($plain);

        $token = McpToken::findByHash($hash);
        if (!$token || !hash_equals((string)$token->getAttr('token_hash'), $hash)) {
            throw new McpException('unauthorized', '访问令牌无效或已被停用', 401, -32001);
        }
        if ($token->isExpired()) {
            throw new McpException('unauthorized', '访问令牌已过期，请在后台重新签发', 401, -32001);
        }

        $ip = $this->clientIp($request);
        if ($token->isLocalOnly() && !$this->isLocalRequest($request)) {
            throw new McpException('forbidden', '该令牌仅允许本机回环地址调用，当前来源 ' . $ip, 403, -32002);
        }
        if (!$this->ipAllowed($token, $ip)) {
            throw new McpException('forbidden', '当前 IP 不在令牌白名单内', 403, -32002);
        }

        $admin = Admin::where('id', (int)$token->admin_id)->find();
        if (!$admin || (string)$admin->status !== 'normal') {
            throw new McpException('forbidden', '令牌绑定的管理员不存在或已停用', 403, -32002);
        }

        return [$token, $admin, $ip];
    }

    /** 令牌身份转成工具执行上下文，chatId 固定为 0：MCP 不保存对话，也不支持跨请求审批。 */
    public function context(McpToken $token, Admin $admin): AgentContext
    {
        return AgentContext::fromAuth(\app\mcp\library\McpAuth::fromAdmin($admin));
    }

    public function rateLimit(McpToken $token, string $ip): void
    {
        $window = (int)floor(time() / 60);
        $limit = max(10, (int)$token->getAttr('rate_limit'));
        $this->assertCounter('mcp:rl:token:' . (int)$token->id . ':' . $window, $limit);
        $this->assertCounter('mcp:rl:ip:' . md5($ip) . ':' . $window, self::IP_LEVEL_LIMIT);
    }

    public function touch(McpToken $token, string $ip): void
    {
        $key = 'mcp:touch:' . (int)$token->id;
        if (Cache::get($key)) {
            return;
        }
        Cache::set($key, 1, 60);

        try {
            McpToken::where('id', (int)$token->id)->update([
                'last_used_time' => time(),
                'last_used_ip'   => mb_substr($ip, 0, 50),
            ]);
        } catch (\Throwable $e) {
            // 使用记录不影响本次调用
        }
    }

    public function hash(string $plain): string
    {
        return hash('sha256', $plain . $this->pepper());
    }

    public function pepper(): string
    {
        $file = root_path() . 'config' . DIRECTORY_SEPARATOR . 'mcp-secret.php';
        if (!is_file($file)) {
            $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'mcp-secret.php';
        }
        if (is_file($file)) {
            $secret = include $file;
            if (is_array($secret) && is_string($secret['pepper'] ?? null) && strlen($secret['pepper']) >= 32) {
                return $secret['pepper'];
            }
        }

        $fallback = (string)config('mcp.pepper');
        if (strlen($fallback) >= 32) {
            return $fallback;
        }

        // 缺少密钥时宁可不可用，也不能用可预测的值计算摘要。
        throw new McpException('server_misconfigured', '服务端缺少 MCP 令牌密钥，请重新安装插件或运行安装脚本', 503, -32603);
    }

    public function clientIp(Request $request): string
    {
        $ip = (string)$request->server('REMOTE_ADDR', '');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $ip = '';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP) !== false && (bool)(config('mcp.trust_proxy') ?? false)) {
            $forwarded = (string)$request->server('HTTP_X_FORWARDED_FOR', '');
            foreach (explode(',', $forwarded) as $item) {
                $item = trim($item);
                if (filter_var($item, FILTER_VALIDATE_IP) !== false) {
                    return $item;
                }
            }
        }

        return $ip !== '' ? $ip : '0.0.0.0';
    }

    public function isLoopback(string $ip): bool
    {
        return $ip === '::1' || $ip === '0:0:0:0:0:0:0:1' || str_starts_with($ip, '127.');
    }

    /**
     * 判断请求是否真的来自本机。
     *
     * 只信任 REMOTE_ADDR。如果站点前面还有一层代理，即使 REMOTE_ADDR 恰好是回环地址，
     * 只要 X-Forwarded-For 里出现非回环地址就不算本机，避免“代理把公网请求伪装成本机”。
     */
    public function isLocalRequest(Request $request): bool
    {
        $remote = (string)$request->server('REMOTE_ADDR', '');
        if (!$this->isLoopback($remote)) {
            return false;
        }
        if ((bool)(config('mcp.trust_proxy') ?? false)) {
            return true;
        }

        $forwarded = (string)$request->server('HTTP_X_FORWARDED_FOR', '');
        foreach (explode(',', $forwarded) as $item) {
            $item = trim($item);
            if ($item !== '' && !$this->isLoopback($item)) {
                return false;
            }
        }

        return true;
    }

    public function ipAllowed(McpToken $token, string $ip): bool
    {
        $list = $token->ipList();
        if ($list === []) {
            return true;
        }
        foreach ($list as $rule) {
            if ($this->ipMatch($ip, $rule)) {
                return true;
            }
        }
        return false;
    }

    public function ipMatch(string $ip, string $rule): bool    {
        if ($rule === $ip) {
            return true;
        }
        if (!str_contains($rule, '/')) {
            return false;
        }

        [$subnet, $bits] = explode('/', $rule, 2);
        $bits = (int)$bits;
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($subnet);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        if ($bits < 0 || $bits > strlen($ipBin) * 8) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $remain = $bits % 8;
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        if ($remain === 0) {
            return true;
        }
        $mask = 0xFF << (8 - $remain) & 0xFF;
        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }

    private function assertCounter(string $key, int $limit): void
    {
        $count = (int)Cache::get($key, 0);
        if ($count >= $limit) {
            throw new McpException('rate_limited', '调用过于频繁，请稍后重试', 429, -32003, [
                'retry_after' => 60 - (time() % 60),
            ]);
        }
        Cache::set($key, $count + 1, 70);
    }

    private function extractToken(Request $request): string
    {
        $header = trim((string)$request->header('authorization', ''));
        if (preg_match('/^Bearer\s+([A-Za-z0-9._\-]{20,200})$/i', $header, $match)) {
            return $match[1];
        }

        $custom = trim((string)$request->header('x-badou-mcp-token', ''));
        if (preg_match('/^[A-Za-z0-9._\-]{20,200}$/', $custom)) {
            return $custom;
        }

        if ((bool)(config('mcp.allow_query_token') ?? false)) {
            $query = trim((string)$request->get('token', ''));
            if (preg_match('/^[A-Za-z0-9._\-]{20,200}$/', $query)) {
                return $query;
            }
        }

        throw new McpException('unauthorized', '缺少访问令牌：请在请求头 Authorization 中使用 Bearer 令牌', 401, -32001);
    }

    private function normalizeScopes($scopes): array
    {
        $items = is_array($scopes) ? $scopes : explode(',', (string)$scopes);
        $items = array_values(array_intersect(self::DOMAINS, array_map('trim', $items)));
        return $items === [] ? ['cms'] : $items;
    }

    private function normalizeIpList(string $value): array
    {
        $list = [];
        foreach (preg_split('/[\s,]+/', $value) ?: [] as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (filter_var($item, FILTER_VALIDATE_IP) !== false) {
                $list[] = $item;
                continue;
            }
            if (preg_match('#^([0-9a-fA-F:.]+)/(\d{1,3})$#', $item, $match)
                && filter_var($match[1], FILTER_VALIDATE_IP) !== false) {
                $list[] = $match[1] . '/' . $match[2];
            }
        }
        return array_values(array_unique($list));
    }

    /** 工具白名单/黑名单输入规范化：支持逗号、空格、换行或 JSON 数组。 */
    public function normalizeToolListInput($value): string
    {
        if (is_array($value)) {
            $items = $value;
        } else {
            $items = preg_split('/[\s,]+/', (string)$value) ?: [];
        }

        $list = [];
        foreach ($items as $item) {
            $item = trim((string)$item);
            if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $item)) {
                $list[] = $item;
            }
        }

        return $list === [] ? '' : json_encode(array_values(array_unique($list)), JSON_UNESCAPED_UNICODE);
    }

    private function normalizeName(string $name): string
    {
        $name = trim(strip_tags($name));
        if ($name === '') {
            throw new McpException('invalid_argument', '请填写令牌备注，便于区分不同 AI 工具', 400, -32602);
        }
        return mb_substr($name, 0, 50);
    }

    private function normalizeAcode(string $acode): string
    {
        $acode = strtolower(trim($acode));
        return preg_match('/^[a-z0-9_-]{1,20}$/D', $acode) ? $acode : '';
    }

    private function normalizeRate($rate): int
    {
        $rate = (int)$rate;
        if ($rate <= 0) {
            $rate = (int)(config('mcp.limits.rate') ?: 120);
        }
        return max(10, min(3000, $rate));
    }

    private function expireTime($days): int
    {
        $days = (int)$days;
        if ($days <= 0) {
            return 0;
        }
        return time() + max(1, min(3650, $days)) * 86400;
    }
}
