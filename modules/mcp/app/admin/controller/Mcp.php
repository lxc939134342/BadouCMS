<?php

namespace app\admin\controller;


use app\admin\model\Admin;
use app\admin\model\Config as ConfigModel;
use app\common\agent\AgentContext;
use app\common\controller\Backend;
use modules\mcp\exception\McpException;
use modules\mcp\model\McpLog;
use modules\mcp\model\McpToken;
use modules\mcp\model\McpTool;
use modules\mcp\service\PolicyService;
use modules\mcp\service\HelperService;
use modules\mcp\service\SiteService;
use modules\mcp\service\TokenService;

/**
 * MCP 接入后台管理：令牌、工具目录、调用日志、连接指引与安全设置。
 * 端点本身在 app/mcp，这里只负责管理，不参与协议解析。
 */
class Mcp extends Backend
{
    protected $model = null;

    protected $searchFields = 'name';

    protected $multiFields = 'status';

    public function initialize()
    {
        parent::initialize();
        $this->model = new McpToken();
    }

    public function index()
    {
        if ($this->request->isAjax()) {
            [$where, $sort, $order, $offset, $limit] = $this->buildparams();
            $list = $this->model->where($where)->order($sort, $order)->paginate($limit);

            $usernames = [];
            $adminIds = array_filter(array_map(static fn ($row) => (int)$row->admin_id, $list->items()));
            if ($adminIds !== []) {
                $usernames = Admin::where('id', 'in', array_values(array_unique($adminIds)))->column('username', 'id');
            }

            $items = [];
            foreach ($list->items() as $row) {
                $items[] = $this->tokenRow($row, $usernames);
            }

            $this->result('', $items, $list->total());
        }

        return $this->view->fetch();
    }

    public function add()
    {
        if ($this->request->isPost()) {
            $data = $this->request->post('row/a');
            if (!is_array($data) || $data === []) {
                $this->error('参数不能为空');
            }

            try {
                [$token, $plain] = (new TokenService())->create($data, (int)$this->auth->id);
            } catch (McpException $e) {
                $this->error($e->getMessage());
            } catch (\Throwable $e) {
                $this->error('创建失败：' . $e->getMessage());
            }

            // success 的第二个参数是跳转地址，数据必须放在第三个参数
            $this->success('令牌已创建，请立即复制并妥善保存', null, [
                'id'    => (int)$token->id,
                'token' => $plain,
            ]);
        }

        $this->assign('languages', (new SiteService())->languages());
        $this->assign('row', [
            'scopes'     => ['cms'],
            'allow_write' => 0,
            'local_only'  => 0,
            'rate_limit'  => 120,
            'expire_days' => 0,
        ]);

        return $this->view->fetch();
    }

    public function edit()
    {
        $id = (int)$this->request->param('ids');
        $row = $id > 0 ? McpToken::find($id) : null;
        if (!$row) {
            $this->error('令牌不存在');
        }

        if ($this->request->isPost()) {
            $data = $this->request->post('row/a');
            if (!is_array($data) || $data === []) {
                $this->error('参数不能为空');
            }

            $scopes = $data['scopes'] ?? [];
            $scopes = is_array($scopes) ? $scopes : explode(',', (string)$scopes);
            $scopes = array_values(array_intersect(['cms', 'system'], array_map('strval', $scopes)));
            if ($scopes === []) {
                $this->error('请至少选择一个业务域');
            }

            $localOnly = !empty($data['local_only']);
            $name = trim(strip_tags((string)($data['name'] ?? '')));
            if ($name === '') {
                $this->error('请填写令牌备注');
            }

            $expireRaw = $data['expire_days'] ?? null;
            $expireDays = ($expireRaw === null || $expireRaw === '') ? -1 : max(0, (int)$expireRaw);

            try {
                $row->save([
                    'name'        => mb_substr($name, 0, 50),
                    'scopes'      => implode(',', $scopes),
                    'allow_write' => !empty($data['allow_write']) ? 1 : 0,
                    'local_only'  => $localOnly ? 1 : 0,
                    'ip_allow'    => $this->cleanIpList((string)($data['ip_allow'] ?? ''), $localOnly),
                    'acode'       => preg_match('/^[a-z0-9_-]{1,20}$/D', strtolower(trim((string)($data['acode'] ?? ''))))
                        ? strtolower(trim((string)$data['acode'])) : '',
                    'rate_limit'  => max(10, min(3000, (int)($data['rate_limit'] ?? 120))),
                    'status'      => ($data['status'] ?? 'normal') === 'hidden' ? 'hidden' : 'normal',
                    'tool_allow'  => (new TokenService())->normalizeToolListInput($data['tool_allow'] ?? ''),
                    'tool_deny'   => (new TokenService())->normalizeToolListInput($data['tool_deny'] ?? ''),
                ]);
                if ($expireDays >= 0) {
                    $row->save(['expire_time' => $expireDays === 0 ? 0 : time() + min(3650, $expireDays) * 86400]);
                }
            } catch (\Throwable $e) {
                $this->error('保存失败：' . $e->getMessage());
            }

            $this->success('保存成功');
        }

        $this->assign('row', $row);
        $this->assign('languages', (new SiteService())->languages());

        return $this->view->fetch();
    }

    /** 重置令牌：旧令牌立即失效。 */
    public function rotate()
    {
        if (!$this->request->isPost()) {
            $this->error('Invalid parameters');
        }

        $row = McpToken::find((int)$this->request->post('ids'));
        if (!$row) {
            $this->error('令牌不存在');
        }

        try {
            $plain = (new TokenService())->rotate($row);
        } catch (\Throwable $e) {
            $this->error('重置失败：' . $e->getMessage());
        }

        $this->success('已重置，旧令牌立即失效', null, ['token' => $plain]);
    }

    public function log()
    {
        if ($this->request->isAjax()) {
            [$where, $sort, $order, $offset, $limit] = $this->buildparams('tool');
            $list = McpLog::where($where)->order($sort, $order)->paginate($limit);

            $this->result('', $list->items(), $list->total());
        }

        $this->assign('tokens', McpToken::field('id,name')->order('id', 'desc')->select()->toArray());

        return $this->view->fetch();
    }

    public function tools()
    {
        if ($this->request->isAjax()) {
            $rows = $this->toolRows();

            // bdTable 的内置搜索提交 {op, filter} 两个 JSON 字符串
            // 与 buildparams 一致：不走全局 htmlspecialchars 过滤，避免 JSON 被转义
            $filter = json_decode((string)$this->request->get('filter', '', 'trim,strip_tags'), true);
            $keyword = '';
            $state = '';
            $usable = '';
            if (is_array($filter)) {
                if (isset($filter['name']) && trim((string)$filter['name']) !== '') {
                    $keyword = mb_strtolower(trim((string)$filter['name']));
                }
                if (isset($filter['state']) && trim((string)$filter['state']) !== '') {
                    $state = (string)$filter['state'];
                }
                if (isset($filter['usable']) && trim((string)$filter['usable']) !== '') {
                    $usable = (string)$filter['usable'];
                }
            }
            // 兼容脚本直接传 keyword/state 的调用方式
            if ($keyword === '') {
                $keyword = mb_strtolower(trim((string)$this->request->get('keyword', '')));
            }
            if ($state === '') {
                $state = (string)$this->request->get('state', '');
            }

            $rows = array_values(array_filter($rows, static function (array $row) use ($keyword, $state, $usable): bool {
                if ($state !== '' && $state !== 'all' && $row['state'] !== $state) {
                    return false;
                }
                // 顶部快捷筛选：1 只保留可用，0 只保留不可用（已停用 + 默认不开放）
                if ($usable !== '' && (int)$usable !== (int)$row['usable']) {
                    return false;
                }
                return $keyword === '' || str_contains((string)$row['search'], $keyword);
            }));

            $sort = (string)$this->request->get('sort', '');
            $order = strtolower((string)$this->request->get('order', 'asc')) === 'desc' ? 'desc' : 'asc';
            if (in_array($sort, ['name', 'permission', 'call_count'], true)) {
                usort($rows, static fn (array $a, array $b): int => $order === 'asc'
                    ? ($a[$sort] <=> $b[$sort])
                    : ($b[$sort] <=> $a[$sort]));
            }

            $page = max(1, (int)$this->request->get('page', 1));
            $limit = min(100, max(1, (int)$this->request->get('limit', 20)));

            $this->result('', array_slice($rows, ($page - 1) * $limit, $limit), count($rows));
        }

        $rows = $this->toolRows();
        $summary = ['total' => count($rows), 'available' => 0, 'read' => 0, 'write' => 0, 'disabled' => 0, 'blocked' => 0];
        foreach ($rows as $row) {
            $state = (string)($row['state'] ?? 'blocked');
            $summary[$state] = ($summary[$state] ?? 0) + 1;
            if ($state === 'available') {
                $summary[!empty($row['write']) ? 'write' : 'read']++;
            }
        }

        $summary['unavailable'] = $summary['total'] - $summary['available'];

        $this->assign('rows', $rows);
        $this->assign('summary', $summary);
        $this->assign('loadError', (string)($rows[0]['load_error'] ?? ''));

        return $this->view->fetch();
    }

    /**
     * 工具总开关：只影响 MCP 端点，不改变内置助手的能力。
     * 参数沿用 bdTable 的开关协议：ids 为工具名（单个或逗号分隔批量），params 形如 enabled=1。
     * 默认不对 MCP 开放的能力直接跳过，避免在配置放开后被悄悄打开。
     */
    public function tooltoggle()
    {
        if (!$this->request->isPost()) {
            $this->error('Invalid parameters');
        }

        parse_str((string)$this->request->post('params'), $values);
        if (!array_key_exists('enabled', $values)) {
            $this->error('参数错误');
        }
        $enabled = (int)$values['enabled'] === 1;

        $limit = (int)(config('mcp.limits.tools') ?: 300);
        $names = [];
        foreach (explode(',', (string)$this->request->post('ids')) as $name) {
            $name = trim($name);
            if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $name)) {
                $names[$name] = $name;
            }
        }
        $names = array_values($names);
        if ($names === []) {
            $this->error('工具名无效');
        }
        if (count($names) > $limit) {
            $this->error('一次最多调整 ' . $limit . ' 个工具');
        }

        $policy = new PolicyService();
        $targets = [];
        $skipped = 0;
        foreach ($names as $name) {
            if ($policy->globallyAllowed($name)) {
                $targets[] = $name;
            } else {
                $skipped++;
            }
        }
        if ($targets === []) {
            $this->error('选中的工具默认不对 MCP 开放，改不了');
        }

        try {
            foreach ($targets as $name) {
                McpTool::setEnabled($name, $enabled);
            }
        } catch (\Throwable $e) {
            $this->error('保存失败：' . $e->getMessage());
        }

        $message = ($enabled ? '已启用 ' : '已停用 ') . count($targets) . ' 个工具';
        if ($skipped > 0) {
            $message .= '，跳过 ' . $skipped . ' 个默认不开放';
        }

        $this->success($message, null, [
            'enabled' => $enabled,
            'count'   => count($targets),
            'skipped' => $skipped,
        ]);
    }

    public function guide()
    {
        // 首次打开指引时登记当前域名，Host 校验从此有确定的取值。
        if ((string)get_sys_config('mcp_site_host', 'mcp') === '') {
            $this->saveSettings(['site_host' => (string)$this->request->host(true)]);
        }

        $root = (string)$this->request->root();
        $base = '';
        if (str_contains($root, 'admin.php')) {
            $base = rtrim((string)strstr($root, '/admin.php', true), '/');
        }
        $endpoint = $this->request->domain() . $base . '/mcp';
        $token = 'bd_mcp_请粘贴后台生成的令牌';

        $httpConfig = json_encode([
            'mcpServers' => [
                'badoucms' => [
                    'type'    => 'http',
                    'url'     => $endpoint,
                    'headers' => ['Authorization' => 'Bearer ' . $token],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // 桥接脚本：对外只给站点根目录相对路径，模板里不出现某台机器的绝对路径；
        // 本机绝对路径单独提供，供客户端与站点同机时直接复制。
        $bridgeRelative = 'modules/mcp/tools/mcp-bridge.php';
        $bridgeExample = '/path/to/badoucms/' . $bridgeRelative;
        $bridgePath = root_path() . str_replace('/', DIRECTORY_SEPARATOR, $bridgeRelative);
        $stdioConfig = json_encode([
            'mcpServers' => [
                'badoucms' => [
                    'command' => 'php',
                    'args'    => [$bridgeExample],
                    'env'     => [
                        'BADOU_MCP_URL'   => $endpoint,
                        'BADOU_MCP_TOKEN' => $token,
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $settings = $this->settingsMap();
        $warnings = [];
        // MCP 的工具清单与执行器都由 AI 后台助手提供，缺了它端点必然 503，先在这里说清楚。
        if (!class_exists(\modules\aiagent\library\Runtime::class)) {
            $warnings[] = '未安装「AI 后台助手」插件：MCP 的工具清单与执行器由它提供，请先在「插件管理」中安装并启用。';
        } elseif (!\modules\aiagent\library\Runtime::enabled()) {
            $warnings[] = '「AI 后台助手」插件已停用：MCP 端点会返回 503，请先在「插件管理」中启用它。';
        }
        if (!$this->request->isSsl() && ($settings['loopback_only'] ?? '0') !== '1') {
            $warnings[] = '当前后台是 HTTP 访问。公网 MCP 调用会被拒绝，请先为站点启用 HTTPS；本机 Agent 不受影响。';
        }
        if (trim((string)($settings['site_host'] ?? '')) === '') {
            $warnings[] = '尚未登记允许访问的域名，Host 校验暂不生效，请在下方保存一次安全设置。';
        }
        if (McpToken::where('status', 'normal')->count() === 0) {
            $warnings[] = '还没有可用的令牌，请先在“令牌管理”中新增一个。';
        }

        $this->assign('settings', $settings);
        $this->assign('warnings', $warnings);
        $this->assign('endpoint', $endpoint);
        $this->assign('endpointFallback', $this->request->domain() . $base . '/mcp.php');
        $this->assign('httpConfig', $httpConfig);
        $this->assign('stdioConfig', $stdioConfig);
        $this->assign('bridgeRelative', $bridgeRelative);
        $this->assign('bridgeExample', $bridgeExample);
        $this->assign('bridgePath', $bridgePath);
        $this->assign('tokenCount', McpToken::where('status', 'normal')->count());
        $this->assign('helperProfile', (new HelperService())->profilePath());

        return $this->view->fetch();
    }

    public function setting()
    {
        if (!$this->request->isPost()) {
            $this->error('Invalid parameters');
        }

        $data = $this->request->post('row/a');
        if (!is_array($data)) {
            $this->error('参数不能为空');
        }

        try {
            $this->saveSettings([
                'enabled'                  => !empty($data['enabled']) ? '1' : '0',
                'loopback_only'            => !empty($data['loopback_only']) ? '1' : '0',
                'allow_insecure_localhost' => !empty($data['allow_insecure_localhost']) ? '1' : '0',
                'site_host'                => $this->cleanHost((string)($data['site_host'] ?? '')),
                'allowed_hosts'            => $this->cleanHosts((string)($data['allowed_hosts'] ?? '')),
                'audit_days'               => (string)max(0, min(3650, (int)($data['audit_days'] ?? 90))),
            ]);
        } catch (\Throwable $e) {
            $this->error('保存失败：' . $e->getMessage());
        }

        $this->success('安全设置已保存');
    }

    /**
     * 生成八斗助手（本机 AI 工作台）的接入配置。
     * 每次都会新建一个只读令牌；令牌明文只在这里返回一次。
     */
    public function helper()
    {
        if (!$this->request->isPost()) {
            $this->error('Invalid parameters');
        }

        $endpoint = trim((string)$this->request->post('endpoint', ''));
        if ($endpoint === '') {
            $endpoint = $this->request->domain() . '/mcp';
        }

        try {
            $helper = new HelperService();
            [$token, $plain] = $helper->createToken((int)$this->auth->id, (string)$this->request->host(true));
            $patch = $helper->patch($endpoint, $plain, (string)$this->request->post('server_name', HelperService::SERVER_NAME));
            $command = $helper->syncCommand($endpoint, $plain);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }

        $this->success('已生成接入配置，请立即复制令牌与片段', null, [
            'token'    => $plain,
            'token_id' => (int)$token->id,
            'endpoint' => $endpoint,
            'patch'    => $patch,
            'command'  => $command,
            'profile'  => $helper->profilePath(),
        ]);
    }

    /** 下载本机同步脚本，供助手所在电脑执行一次即可。 */
    public function helpersync()
    {
        $file = root_path() . 'modules' . DIRECTORY_SEPARATOR . 'mcp' . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'helper-mcp-sync.mjs';
        if (!is_file($file)) {
            $this->error('同步脚本不存在，请重新安装插件');
        }

        return response((string)file_get_contents($file), 200, [
            'Content-Type'        => 'application/javascript; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="helper-mcp-sync.mjs"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /** 后台自检：把“连不上”的原因尽量在一次请求里说清楚。 */
    public function health()
    {
        $checks = [];
        // AgentToolRegistry 在核心 app/common/agent 里恒存在，不能用来判断 AI 助手是否可用。
        // 真正的前提是 aiagent 插件已安装且启用（它负责注册 NeuronAI 并驱动工具执行）。
        $agentInstalled = class_exists(\modules\aiagent\library\Runtime::class);
        $agentEnabled   = $agentInstalled && \modules\aiagent\library\Runtime::enabled();
        $agentVersion   = '';
        if ($agentInstalled) {
            $agentInfo    = @parse_ini_file(root_path() . 'modules/aiagent/info.ini');
            $agentVersion = is_array($agentInfo) ? (string)($agentInfo['version'] ?? '') : '';
        }
        $checks[] = [
            'name'   => 'AI 后台助手',
            'ok'     => $agentEnabled,
            'detail' => $agentEnabled
                ? '已启用' . ($agentVersion !== '' ? '（v' . $agentVersion . '）' : '') . '，MCP 工具由它提供'
                : ($agentInstalled ? '已安装但未启用，MCP 端点会返回 503' : '未安装，MCP 必须依赖它提供工具注册中心与执行器'),
        ];

        // 密钥放在插件目录，旧站点可能还留在根 config/
        $pepperOk = strlen((string)get_sys_config('mcp_pepper', 'mcp')) >= 32;
        $checks[] = [
            'name'   => '令牌密钥',
            'ok'     => $pepperOk,
            'detail' => $pepperOk ? '已生成（配置组 mcp）' : '缺少令牌密钥，所有令牌不可用，请重新启用插件',
        ];

        $toolCount = 0;
        $toolError = '';
        try {
            $context = AgentContext::fromAuth($this->auth);
            $policy = new PolicyService();
            $definitions = $policy->definitions($context);
            foreach (array_keys($definitions) as $name) {
                if ($policy->globallyAllowed((string)$name)) {
                    $toolCount++;
                }
            }
        } catch (\Throwable $e) {
            $toolError = $e->getMessage();
        }
        $checks[] = [
            'name'   => '工具清单',
            'ok'     => $toolCount > 0,
            'detail' => $toolError !== '' ? $toolError : ('当前账号可用 ' . $toolCount . ' 个工具'),
        ];

        $settings = $this->settingsMap();
        $checks[] = [
            'name'   => 'Host 校验',
            'ok'     => trim((string)($settings['site_host'] ?? '')) !== '',
            'detail' => trim((string)($settings['site_host'] ?? '')) !== ''
                ? '已登记域名：' . $settings['site_host']
                : '未登记域名，公网访问暂不校验 Host，请在本页保存一次',
        ];
        $checks[] = [
            'name'   => '传输安全',
            'ok'     => $this->request->isSsl() || ($settings['loopback_only'] ?? '0') === '1',
            'detail' => $this->request->isSsl()
                ? '当前为 HTTPS'
                : (($settings['loopback_only'] ?? '0') === '1' ? '已限制仅本机访问' : '当前为 HTTP，公网访问会被拒绝；本机 Agent 可正常使用'),
        ];

        $recent = McpLog::where('create_time', '>=', time() - 86400);
        $checks[] = [
            'name'   => '最近 24 小时',
            'ok'     => true,
            'detail' => '调用 ' . (clone $recent)->count() . ' 次，失败 ' . (clone $recent)->where('status', 'error')->count() . ' 次',
        ];

        $this->success('', null, $checks);
    }

    /** 运行期设置（框架配置组 mcp）转成页面用的键名。 */
    private function settingsMap(): array
    {
        $values = (array)get_sys_config('', 'mcp');

        return [
            'enabled'                  => (string)($values['mcp_enabled'] ?? '1'),
            'site_host'                => (string)($values['mcp_site_host'] ?? ''),
            'allowed_hosts'            => (string)($values['mcp_allowed_hosts'] ?? ''),
            'loopback_only'            => (string)($values['mcp_loopback_only'] ?? '0'),
            'allow_insecure_localhost' => (string)($values['mcp_allow_insecure_localhost'] ?? '1'),
            'audit_days'               => (string)($values['mcp_audit_days'] ?? '90'),
        ];
    }

    /** 写回运行期设置，沿用框架的配置表与缓存清理方式。 */
    private function saveSettings(array $values): void
    {
        $rows = [];
        foreach ($values as $name => $value) {
            $rows[] = [
                'name' => 'mcp_' . $name, 'title' => '', 'type' => 'string', 'group' => 'mcp',
                'content' => [], 'value' => (string)$value, 'rule' => '', 'tip' => '', 'extend' => '',
            ];
        }
        (new ConfigModel())->setSysConfig($rows, true);
        ConfigModel::clearCache();
    }

    private function tokenRow(McpToken $row, array $usernames): array
    {
        $scopes = array_map(static fn ($scope) => $scope === 'cms' ? '内容' : '系统', $row->scopeList());

        return [
            'id'             => (int)$row->id,
            'name'           => (string)$row->name,
            'admin_id'       => (int)$row->admin_id,
            'admin_text'     => (string)($usernames[(int)$row->admin_id] ?? ('#' . (int)$row->admin_id)),
            'token_prefix'   => (string)$row->token_prefix . '••••',
            'scopes'         => implode('、', $scopes),
            'allow_write'    => (int)$row->allow_write === 1 ? '允许' : '只读',
            'local_only'     => (int)$row->local_only === 1 ? '是' : '否',
            'rate_limit'     => (int)$row->rate_limit,
            'expire_time'    => (int)$row->expire_time,
            'last_used_time' => (int)$row->last_used_time,
            'last_used_ip'   => (string)$row->last_used_ip,
            'status'         => (string)$row->status,
            'create_time'    => (int)$row->create_time,
        ];
    }

    /** @return array<int, array> */
    private function toolRows(): array
    {
        $definitions = [];
        $error = '';
        try {
            $policy = new PolicyService();
            $definitions = $policy->definitions(AgentContext::fromAuth($this->auth));
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        $policy = new PolicyService();
        $enabledMap = McpTool::enabledMap();
        $stats = [];
        foreach (McpTool::field('name,enabled,call_count,error_count,last_call_time')->select() as $row) {
            $stats[(string)$row->name] = $row->toArray();
        }

        $rows = [];
        foreach ($definitions as $name => $tool) {
            $name = (string)$name;
            $write = $policy->isWrite($tool);
            $exposed = $policy->globallyAllowed($name);
            $enabled = $enabledMap[$name] ?? true;

            if (!$exposed) {
                // 这些能力默认就不进 MCP，属于产品安全边界，而不是用户关掉的
                [$state, $reason] = ['blocked', '源码、插件安装、账号权限与建表类能力不对 MCP 开放'];
            } elseif (!$enabled) {
                [$state, $reason] = ['disabled', '在工具目录停用，只影响 MCP，不影响后台 AI 助手'];
            } else {
                [$state, $reason] = ['available', ''];
            }

            $label = (string)($tool['label'] ?? $name);
            $description = (string)($tool['description'] ?? '');

            $rows[] = [
                'id'             => $name,
                'name'           => $name,
                'label'          => $label,
                'module'         => (string)($tool['module'] ?? 'core'),
                'permission'     => (string)($tool['permission'] ?? ''),
                'write'          => $write ? 1 : 0,
                'enabled'        => $enabled ? 1 : 0,
                'domain'         => str_starts_with($name, 'cms_') ? '内容' : '系统',
                'state'          => $state,
                'usable'         => $state === 'available' ? 1 : 0,
                'reason'         => $reason,
                'call_count'     => (int)($stats[$name]['call_count'] ?? 0),
                'error_count'    => (int)($stats[$name]['error_count'] ?? 0),
                'last_call_time' => (int)($stats[$name]['last_call_time'] ?? 0),
                'description'    => $description,
                'search'         => mb_strtolower($name . ' ' . $label . ' ' . $description),
            ];
        }

        // 可用在前，其次已停用，最后是默认不开放的；同组内按业务域和名称
        $order = ['available' => 0, 'disabled' => 1, 'blocked' => 2];
        usort($rows, static function (array $a, array $b) use ($order): int {
            return [
                $order[$a['state']] ?? 9,
                $a['domain'] === '内容' ? 0 : 1,
                $a['name'],
            ] <=> [
                $order[$b['state']] ?? 9,
                $b['domain'] === '内容' ? 0 : 1,
                $b['name'],
            ];
        });

        if ($error !== '') {
            $rows = [[
                'name' => '', 'label' => '读取失败', 'module' => '', 'permission' => '',
                'write' => 0, 'domain' => '-', 'state' => 'blocked', 'reason' => $error,
                'call_count' => 0, 'error_count' => 0, 'last_call_time' => 0,
                'description' => '', 'search' => '', 'load_error' => $error,
            ]];
        }

        return $rows;
    }

    private function cleanIpList(string $value, bool $localOnly): string
    {
        if ($localOnly) {
            return '127.0.0.1,::1';
        }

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

        return implode(',', array_values(array_unique($list)));
    }

    private function cleanHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string)preg_replace('#^[a-z]+://#', '', $host);
        $host = rtrim($host, '/');
        if (!str_starts_with($host, '[') && str_contains($host, ':')) {
            $host = (string)strstr($host, ':', true);
        }
        return preg_match('/^[a-z0-9.\-\[\]:]{1,253}$/', $host) ? $host : '';
    }

    private function cleanHosts(string $hosts): string
    {
        $list = [];
        foreach (preg_split('/[\s,]+/', $hosts) ?: [] as $item) {
            $item = $this->cleanHost($item);
            if ($item !== '') {
                $list[] = $item;
            }
        }
        return implode(',', array_values(array_unique($list)));
    }
}
