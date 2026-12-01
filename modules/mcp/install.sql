-- MCP 接入插件数据表：访问令牌、调用审计、工具开关、运行时安全设置。
-- MySQL 5.7～8.4 均使用 InnoDB + utf8mb4；表中不保存任何明文令牌。
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- ----------------------------
-- 访问令牌
-- ----------------------------
CREATE TABLE IF NOT EXISTS `__PREFIX__mcp_token` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `admin_id` int(10) unsigned NOT NULL COMMENT '绑定的后台管理员，权限按该账号的权限节点判定',
  `name` varchar(50) NOT NULL COMMENT '用途备注，例如 WorkBuddy-运营',
  `token_hash` char(64) NOT NULL COMMENT 'sha256(令牌 + 服务端 pepper)',
  `token_prefix` varchar(12) NOT NULL COMMENT '令牌前 12 位，仅用于界面识别',
  `scopes` varchar(255) NOT NULL DEFAULT '' COMMENT 'cms:read,cms:write,system:read',
  `tool_allow` text COMMENT '工具白名单 JSON 数组，空表示按 scopes 放行',
  `tool_deny` text COMMENT '工具黑名单 JSON 数组，优先级最高',
  `acode` varchar(20) NOT NULL DEFAULT '' COMMENT '绑定的语言编码，空表示跟随站点默认',
  `allow_write` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '是否允许写操作',
  `local_only` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '仅允许本机回环地址调用',
  `ip_allow` varchar(500) NOT NULL DEFAULT '' COMMENT 'IP 或 CIDR 白名单，逗号分隔',
  `rate_limit` int(10) unsigned NOT NULL DEFAULT '120' COMMENT '每分钟请求上限',
  `expire_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '过期时间戳，0 表示永久',
  `last_used_time` int(10) unsigned NOT NULL DEFAULT '0',
  `last_used_ip` varchar(50) NOT NULL DEFAULT '',
  `status` varchar(10) NOT NULL DEFAULT 'normal' COMMENT 'normal 正常，hidden 停用',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `mcp_token_hash` (`token_hash`),
  KEY `mcp_token_admin` (`admin_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='MCP 访问令牌';

-- ----------------------------
-- 调用审计
-- ----------------------------
CREATE TABLE IF NOT EXISTS `__PREFIX__mcp_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `token_id` int(10) unsigned NOT NULL DEFAULT '0',
  `admin_id` int(10) unsigned NOT NULL DEFAULT '0',
  `trace_id` char(32) NOT NULL DEFAULT '',
  `method` varchar(50) NOT NULL DEFAULT '',
  `tool` varchar(64) NOT NULL DEFAULT '',
  `status` varchar(20) NOT NULL DEFAULT '' COMMENT 'ok、denied、approval_required、error',
  `error_code` varchar(30) NOT NULL DEFAULT '',
  `input` text COMMENT '脱敏后的参数摘要',
  `result_digest` char(64) NOT NULL DEFAULT '' COMMENT '结果摘要，用于识别重复写入',
  `duration_ms` int(10) unsigned NOT NULL DEFAULT '0',
  `ip` varchar(50) NOT NULL DEFAULT '',
  `ua` varchar(200) NOT NULL DEFAULT '',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `mcp_log_token` (`token_id`, `create_time`),
  KEY `mcp_log_tool` (`tool`, `create_time`),
  KEY `mcp_log_status` (`status`, `create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='MCP 调用审计';

-- ----------------------------
-- 工具全局开关与统计
-- ----------------------------
CREATE TABLE IF NOT EXISTS `__PREFIX__mcp_tool` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL,
  `module` varchar(50) NOT NULL DEFAULT 'core',
  `enabled` tinyint(1) unsigned NOT NULL DEFAULT '1' COMMENT '0 表示所有令牌都看不到该工具',
  `write` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '是否写操作',
  `call_count` int(10) unsigned NOT NULL DEFAULT '0',
  `error_count` int(10) unsigned NOT NULL DEFAULT '0',
  `last_call_time` int(10) unsigned NOT NULL DEFAULT '0',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `mcp_tool_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='MCP 工具开关';

-- ----------------------------
-- 运行时安全设置（避免让用户在服务器上改 PHP 配置文件）
-- ----------------------------
CREATE TABLE IF NOT EXISTS `__PREFIX__mcp_setting` (
  `name` varchar(50) NOT NULL COMMENT 'enabled、site_host、allowed_hosts、loopback_only 等',
  `value` text,
  `update_time` int(10) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='MCP 运行时设置';

INSERT INTO `__PREFIX__mcp_setting` (`name`, `value`, `update_time`) VALUES
('enabled', '1', UNIX_TIMESTAMP()),
('site_host', '', UNIX_TIMESTAMP()),
('allowed_hosts', '', UNIX_TIMESTAMP()),
('loopback_only', '0', UNIX_TIMESTAMP()),
('allow_insecure_localhost', '1', UNIX_TIMESTAMP()),
('audit_days', '90', UNIX_TIMESTAMP());
