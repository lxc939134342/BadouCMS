#!/usr/bin/env node
/**
 * 八斗助手 MCP 同步脚本。
 *
 * 作用：把 BadouCMS 的 MCP 端点写入八斗助手（DeepSeek Harness）的用户补丁层，
 * 让 AI 工作台自动出现 badoucms 的 CMS 工具，无需在界面里逐项配置。
 *
 * 安全约定：
 * 1. 只写入 / 移除带固定标记的片段，其余内容原样保留；
 * 2. 非回环地址必须是 https，避免令牌明文在公网传输；
 * 3. 目标文件权限收紧到 0600，令牌只落在本机；
 * 4. 不打印令牌，除非显式使用 --print-token。
 *
 * 用法：
 *   node helper-mcp-sync.mjs --url https://example.com/mcp --token bd_mcp_xxx
 *   node helper-mcp-sync.mjs --url https://example.com/mcp --token bd_mcp_xxx --name badoucms2
 *   node helper-mcp-sync.mjs --remove --name badoucms
 *   node helper-mcp-sync.mjs --dry-run --url ... --token ...
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const DEFAULT_NAME = 'badoucms';
const PROFILE_RELATIVE = ['app', 'dsh-web-home', 'profiles', 'web', 'cordis.patch.yml'];

function parseArgs(argv) {
  const args = { name: DEFAULT_NAME, remove: false, dryRun: false, printToken: false, profile: '' };
  for (let i = 0; i < argv.length; i += 1) {
    const key = argv[i];
    const value = argv[i + 1];
    switch (key) {
      case '--url': args.url = value; i += 1; break;
      case '--token': args.token = value; i += 1; break;
      case '--name': args.name = value; i += 1; break;
      case '--profile': args.profile = value; i += 1; break;
      case '--remove': args.remove = true; break;
      case '--dry-run': args.dryRun = true; break;
      case '--print-token': args.printToken = true; break;
      case '--help':
      case '-h': args.help = true; break;
      default:
        if (key.startsWith('--')) throw new Error(`未知参数：${key}`);
    }
  }
  return args;
}

function fail(message) {
  console.error(`[mcp-sync] ${message}`);
  process.exit(1);
}

function validateName(name) {
  if (!/^[A-Za-z0-9_-]{1,32}$/.test(name)) fail('--name 只能是 1～32 位字母、数字、下划线或短横线');
  return name;
}

function validateUrl(value) {
  let url;
  try {
    url = new URL(String(value || ''));
  } catch {
    fail('--url 不是合法地址');
  }
  const loopback = ['127.0.0.1', 'localhost', '::1', '[::1]'].includes(url.hostname);
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && loopback)) {
    fail('非本机地址必须使用 https');
  }
  return url.toString();
}

function validateToken(value) {
  if (!/^bd_mcp_[A-Za-z0-9]{20,80}$/.test(String(value || ''))) fail('--token 格式不正确');
  return String(value);
}

/** 依次尝试常见数据目录，返回第一个存在的补丁文件；都不存在时返回默认位置。 */
function resolveProfile(explicit) {
  if (explicit) return path.resolve(explicit);

  const root = process.env.BADOUCMS_DATA_ROOT || path.join(os.homedir(), 'BadouCMSData');
  const candidates = [path.join(root, ...PROFILE_RELATIVE)];

  if (process.platform === 'darwin') {
    candidates.push(path.join(os.homedir(), 'Library', 'Application Support', 'BadouCMS 网站助手', 'dsh-web-home', 'profiles', 'web', 'cordis.patch.yml'));
    candidates.push(path.join(os.homedir(), 'Library', 'Application Support', 'badoucms-helper', 'dsh-web-home', 'profiles', 'web', 'cordis.patch.yml'));
  } else if (process.platform === 'win32') {
    const appData = process.env.APPDATA || path.join(os.homedir(), 'AppData', 'Roaming');
    candidates.push(path.join(appData, 'BadouCMS 网站助手', 'dsh-web-home', 'profiles', 'web', 'cordis.patch.yml'));
  }

  for (const candidate of candidates) {
    if (fs.existsSync(candidate)) return candidate;
  }
  return candidates[0];
}

function blockOf(name, url, token) {
  return [
    `# >>> BadouCMS MCP (${name})`,
    '- insert:',
    `    - id: mcp-${name}`,
    '      name: "@deepseek-ai/dsh-mcp-client"',
    '      config:',
    `        serverName: ${name}`,
    '        transport: streamable-http',
    `        url: "${url}"`,
    '        headers:',
    `          Authorization: "Bearer ${token}"`,
    '        failOnStartupError: false',
    '        reconnect:',
    '          enabled: true',
    '          initialDelayMs: 1000',
    '          maxDelayMs: 30000',
    '          maxAttempts: 10',
    `# <<< BadouCMS MCP (${name})`,
  ].join('\n');
}

/** 删除指定名字的托管片段，返回 { text, removed }。 */
function stripBlock(text, name) {
  const start = `# >>> BadouCMS MCP (${name})`;
  const end = `# <<< BadouCMS MCP (${name})`;
  const lines = text.split('\n');
  const output = [];
  let inside = false;
  let removed = false;

  for (const line of lines) {
    if (line.trim() === start) { inside = true; removed = true; continue; }
    if (inside) {
      if (line.trim() === end) inside = false;
      continue;
    }
    output.push(line);
  }

  // 清理尾部多余空行，保持文件整洁
  while (output.length > 1 && output[output.length - 1].trim() === '' && output[output.length - 2].trim() === '') {
    output.pop();
  }

  return { text: output.join('\n'), removed, unterminated: inside };
}

function writeAtomic(file, text) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const tmp = `${file}.writing-${process.pid}`;
  fs.writeFileSync(tmp, text, { mode: 0o600 });
  fs.renameSync(tmp, file);
  try { fs.chmodSync(file, 0o600); } catch { /* Windows 无权限位 */ }
}

function main() {
  const args = parseArgs(process.argv.slice(2));
  if (args.help) {
    console.log('用法：node helper-mcp-sync.mjs --url <MCP 地址> --token <令牌> [--name badoucms] [--remove] [--dry-run]');
    return;
  }

  const name = validateName(args.name || DEFAULT_NAME);
  const file = resolveProfile(args.profile);
  const exists = fs.existsSync(file);
  const original = exists ? fs.readFileSync(file, 'utf8') : '[]\n';

  if (args.remove) {
    const { text, removed, unterminated } = stripBlock(original, name);
    if (unterminated) fail('补丁文件里的托管片段不完整，请手动检查');
    if (!removed) {
      console.log(`[mcp-sync] 未找到 ${name} 的托管片段，无需删除`);
      return;
    }
    if (args.dryRun) {
      console.log(text);
      return;
    }
    writeAtomic(file, text.endsWith('\n') ? text : `${text}\n`);
    console.log(`[mcp-sync] 已移除 ${name} 的 MCP 配置：${file}`);
    return;
  }

  const url = validateUrl(args.url);
  const token = validateToken(args.token);
  const { text: cleaned, unterminated } = stripBlock(original, name);
  if (unterminated) fail('补丁文件里的托管片段不完整，请先手动修复');

  const base = cleaned.endsWith('\n') ? cleaned : `${cleaned}\n`;
  const next = `${base}\n${blockOf(name, url, token)}\n`;

  if (args.dryRun) {
    console.log(next);
    return;
  }

  writeAtomic(file, next);
  console.log(`[mcp-sync] 已写入 ${name} 的 MCP 配置：${file}`);
  console.log('[mcp-sync] AI 工作台运行中会自动热加载；若未出现工具，重启一次 AI 工作台即可。');
  if (args.printToken) console.log(`[mcp-sync] 令牌：${token}`);
}

main();
