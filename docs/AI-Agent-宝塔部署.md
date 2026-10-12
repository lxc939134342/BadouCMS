# AI Agent 部署（宝塔）

`aiagent`（AI 后台助手）插件在宝塔上的安装与队列配置。示例站点目录 `/www/wwwroot/badoucms`，PHP 8.4，实际按需替换。

## 1. 选运行方式

| | FPM 模式（默认） | CLI 模式 |
| --- | --- | --- |
| 适合 | 日常对话、少量任务 | 批量/长任务，离开网页也能继续 |
| 额外进程 | 不需要 | 需要常驻 worker |

队列数据存在 MySQL，**不需要 Redis**。先用默认 FPM，需要稳定跑长任务再切 CLI。

### 需要改哪些配置

- **FPM 模式**：开箱即用。**不用改代码、不用改 `config/agent.php`、不用加任何进程。** 只有当回答出现“转圈后一次性显示”或长任务 504 时，才按第 4 节调 Nginx／PHP-FPM 的超时与缓冲（属于优化，非必须）。
- **CLI 模式**：需要改两处——
  1. **代码配置**：把 `config/agent.php` 的 `queue.mode` 改成 `cli`；
  2. **服务器配置**：装 Supervisor 并添加常驻 worker（`php think agent:task --watch`）。

  聊天回答仍由 PHP-FPM 处理，但流式输出程序已自行处理，无需额外改 Nginx／PHP-FPM。

## 2. 宝塔准备网站

1. 「软件商店」装 Nginx、PHP 8.4、MySQL；Agent 支持 PHP 8.1–8.4。
2. 上传完整项目到 `/www/wwwroot/badoucms`，含根 `vendor` 和插件自带 `vendor`。
3. 建 PHP 站点：网站目录=项目根，运行目录=`/public`，PHP=8.4，伪静态选 ThinkPHP。
4. 确认 `www` 可写 `runtime` 和上传目录；安装/更新插件还需可写 `app`、`config`、`modules`、`public`。用文件所有者权限，**不要整站 777**。
5. 新站访问 `/install.php` 安装；已运行的站点直接进后台，不要重装。

PHP 扩展（缺哪个装哪个）：

```text
pdo_mysql、curl、mbstring、zip、xmlreader、xmlwriter、dom、simplexml、xml、gd（含 FreeType）、bcmath、iconv、fileinfo
```

部署包已含依赖，不用跑 Composer；只有用源码且缺依赖时才在项目根执行 `composer install --no-dev --prefer-dist`。

## 3. 启用 AI Agent

1. 后台「插件管理」安装并启用「AI 后台助手」。
2. 在插件入口登录 BadouCMS 官网账号，确认 AI 积分可用（与后台管理员登录是两回事）。
3. 打开浮窗，先测只读任务，再测写操作（写操作走页面审批）。
4. 用到 CMS、翻译等功能时，先启用对应插件。

## 4. FPM 模式（默认）

保留 `config/agent.php`：

```php
'queue' => [
    'mode' => 'fpm',
    'fpm_max_seconds' => 60,
    'fpm_max_batches' => 10,
],
```

任务先返回对话结果，再在同一进程处理；到批次边界会让出，页面轮询唤醒剩余任务。**批量任务时保持 Agent 页面打开。**

**流式输出和超时都不用改服务器配置。** 程序在流式回答时已经：

- 发送 `X-Accel-Buffering: no`，Nginx 收到后会关闭该响应的缓冲，实现逐字输出；
- `set_time_limit(180)` 放宽 PHP 执行时间，并关闭 `zlib.output_compression`。

所以宝塔、FlyEnv、Docker 的默认环境都能正常逐字输出，无需调 Nginx／PHP-FPM。

只有少见的例外才需要额外处理，下面写清怎么改。

### 真出现了怎么调（宝塔）

**现象一：回答不是逐字出现，而是转完圈一次性显示。**
多半是中间有一层在缓冲，按顺序排查：

1. 站点是否走了 **CDN、云 WAF，或宝塔的「网站加速／防火墙」**。需要放行的接口是 AI 对话的 `agent/send`（返回 `text/event-stream`），原则是让它**不缓存、不压缩**：
   - 云 CDN（阿里云／腾讯云等）：在「缓存规则」里把 `agent/send` 设为**不缓存**，并在「性能优化」里关闭**智能压缩、页面优化**。
   - Cloudflare：给该路径建 Cache Rule 设为 Bypass，并关闭 Brotli、Auto Minify；最稳的做法是给后台用一个**不经过代理（灰云 / DNS only）的子域名**。
   - 宝塔：若装了「网站加速」类插件，把该路径排除或直接关闭加速；宝塔「Nginx 防火墙」一般只做拦截、不缓冲响应，通常不用动。

   有些 CDN 必须关闭压缩才能实时推送，只关缓存不够；以各家文档为准。实在调不好，最简单是**让后台不经过 CDN**。
2. 站点 Nginx 配置（「网站」→ 站点 →「设置」→「配置文件」），在 PHP 的 `location` 内加一行：
   ```nginx
   fastcgi_buffering off;
   ```
   如果站点是「反向代理」类型，则改在代理的 `location` 内加 `proxy_buffering off;`。
3. PHP 配置（「软件商店」→ PHP 8.4 →「设置」→「配置修改」）：
   ```ini
   output_buffering = 0
   zlib.output_compression = Off
   ```

**现象二：长任务报 504（网关超时）。**

1. 站点 Nginx 配置里，PHP 的 `location` 内加：
   ```nginx
   fastcgi_read_timeout 300s;
   fastcgi_send_timeout 300s;
   ```
   反向代理站点则改在代理 `location` 内加 `proxy_read_timeout 300s; proxy_send_timeout 300s;`。
2. PHP-FPM 配置（「软件商店」→ PHP 8.4 →「设置」→「配置文件」，找 `[www]` 段）：
   ```ini
   request_terminate_timeout = 600s
   request_terminate_timeout_track_finished = yes
   ```
   宝塔不同版本入口略有差异，`request_terminate_timeout` 也可能在「性能调整」里。
3. `php.ini`（「配置修改」）里把 `max_execution_time` 调到 `300`。

改完在面板里**重载 Nginx、重启 PHP**，再测。

## 5. CLI 模式（常驻 worker）

1. 把 `config/agent.php` 的 `queue.mode` 改成 `cli`。
2. 先确认命令能用：
   ```bash
   cd /www/wwwroot/badoucms
   /www/server/php/84/bin/php think agent:task --help
   ```
3. 「软件商店」安装 Supervisor／进程管理器，添加守护进程：

   | 字段 | 值 |
   | --- | --- |
   | 名称 | badoucms-agent |
   | 启动用户 | www |
   | 运行目录 | /www/wwwroot/badoucms |
   | 启动命令 | /www/server/php/84/bin/php /www/wwwroot/badoucms/think agent:task --watch |
   | 进程数 | 1 |
   | 自动启动/重启 | 开 |

   > 必须写全 PHP 路径，不要只写 `php`（系统 PHP 可能是别的版本或缺扩展）。worker 与网页要读同一个项目目录、数据库和缓存。

4. 没有 Supervisor 时，用「计划任务」每分钟跑一次（有分钟级延迟，仅备用）：
   ```bash
   su -s /bin/sh www -c 'cd /www/wwwroot/badoucms && /www/server/php/84/bin/php think agent:task --once >> runtime/agent-worker.log 2>&1'
   ```

## 6. 排查

| 现象 | 先查 |
| --- | --- |
| CLI 一直排队 | Supervisor 是否运行、PHP 路径、队列日志 |
| 最后一次性出结果 | Nginx／反代／CDN 的缓冲设置 |
| 504 或中断 | Nginx/FPM 超时，长任务改 CLI |
| worker 报未登录、没权限 | 官网账号、`www` 权限、是否同一项目与缓存 |
| `agent:task` 不存在 | 插件是否启用、PHP 与项目路径是否正确 |

改队列配置、更新代码或依赖后，重启常驻 worker。上线前确认：能实时对话、能看历史、能跑通一条小任务、审批权限正常、有数据库和上传备份。
