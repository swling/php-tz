<?php
/* ================================================================= */
/*  ★★★ 安全配置 —— 部署前务必修改，切勿公网裸奔 ★★★                 */
/* ------------------------------------------------------------------- */
/*  把下面 PROBE_PASSWORD 的值 'admin888' 改成你自己的强密码。         */
/*  不改密码 = 任何能访问该 URL 的人都能登录并查看你的服务器环境。     */
/*                                                                   */
/*  再次强调：本探针【不适合直接暴露公网】。即使设置了密码，也请配合  */
/*  HTTPS、防火墙 / IP 白名单一起使用。密码为明文常量比对，长期公网   */
/*  暴露存在被撞库与中间人窃听风险；不需要时请删除本文件。             */
/* ================================================================= */
const PROBE_PASSWORD    = 'admin888';   // ←←← 改成你自己的强密码！
const PROBE_SESSION_TTL = 10800;        // 登录会话有效期（秒），默认 3 小时
const PROBE_TOKEN_TTL   = 600;          // phpinfo 等敏感页临时密钥有效期（秒）

/**
 * PHP 探针（现代化重写版 · PHP 8）
 * -------------------------------------------------------------------
 * 基于雅黑 PHP 探针 v0.4.7 重制：单文件、零外部依赖、响应式、实时刷新。
 *
 * 相比原版的关键修复：
 *  - 修复 PHP 8 致命错误：eregi()、$_SERVER[PHP_SELF] 裸常量、<? 短标签、mysql_*
 *  - 所有超全局访问改用 null 合并，杜绝 Undefined index/constant
 *  - 移除 jQuery 1.7 CDN（站点已失效）与 api.yahei.net 远程图表（已失效）
 *    → 全部改为原生 fetch 轮询 + CSS 原生绘制，静态资源彻底本地化
 *  - 移动端响应式布局（viewport / 自适应网格 / 横向滚动表格 / 深浅色模式）
 *  - 过时检查项更新为 PHP 8 相关项（safe_mode/magic_quotes/mcrypt 等已废弃）
 */

error_reporting(E_ALL);
// 先捕获服务器真实配置用于如实展示，再抑制本次探针自身输出中的告警（避免污染页面）。
$iniDisplayErrors = (string)ini_get('display_errors');
ini_set('display_errors', '0');
ini_set('log_errors', '0');
header('Content-Type: text/html; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow'); // 禁止搜索引擎收录探针

date_default_timezone_set('Asia/Shanghai');

const PROBE_TITLE   = 'PHP 环境探针';
const PROBE_VERSION = 'v1.0.0';

$self = (string)($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '/tz.php');
$act  = (string)($_GET['act'] ?? $_POST['act'] ?? '');

/* ================================================================= */
/* 工具函数                                                          */
/* ================================================================= */

/** HTML 转义（所有外部/用户可控输出一律过此函数） */
function e(mixed $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 读取 php.ini 配置项，空值显示占位符 */
function cfg(string $key): string
{
    $v = ini_get($key);
    if ($v === false || $v === '' || $v === null) {
        return '—';
    }
    return (string)$v;
}

/** 布尔型配置项渲染为徽章（开/关） */
function cfg_bool(string $key): string
{
    $v = strtolower(trim((string)ini_get($key)));
    $on = in_array($v, ['1', 'on', 'true', 'yes'], true);
    return badge($on, '开', '关');
}

/** 判断函数是否存在并返回徽章 HTML */
function fn_ok(string $fn, string $yes = '支持', string $no = '不支持'): string
{
    return badge(function_exists($fn), $yes, $no);
}

/** 判断扩展是否加载并返回徽章 HTML */
function ext_ok(string $ext, string $yes = '支持', string $no = '不支持'): string
{
    return badge(extension_loaded($ext), $yes, $no);
}

/** 安全截断（无 mbstring 时回退 substr，按字符近似处理 UTF-8） */
function short(mixed $s, int $len = 60, string $cut = '…'): string
{
    $s = (string)$s;
    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($s, 0, $len, $cut);
    }
    if (function_exists('mb_substr')) {
        return mb_strlen($s) > $len ? mb_substr($s, 0, $len) . $cut : $s;
    }
    return strlen($s) > $len ? substr($s, 0, $len) . $cut : $s;
}

/** 统一徽章输出 */
function badge(bool $ok, string $yes = '√', string $no = '×'): string
{
    $cls = $ok ? 'badge ok' : 'badge no';
    $txt = $ok ? $yes : $no;
    return '<span class="' . $cls . '">' . e($txt) . '</span>';
}

/** 单位换算（自动 KB/MB/GB） */
function fmt_bytes(int|float|null $bytes): string
{
    if ($bytes === null) {
        return '—';
    }
    $b = (float)$bytes;
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = 0;
    while ($b >= 1024 && $i < count($units) - 1) {
        $b /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)(int)$b : number_format($b, 2)) . ' ' . $units[$i];
}

/** 秒 → 天/时/分 */
function human_time(int $sec): string
{
    if ($sec <= 0) {
        return '—';
    }
    $d = intdiv($sec, 86400);
    $h = intdiv($sec % 86400, 3600);
    $m = intdiv($sec % 3600, 60);
    $p = [];
    if ($d) {
        $p[] = $d . ' 天';
        if ($h) $p[] = $h . ' 小时';
    } elseif ($h) {
        $p[] = $h . ' 小时';
        if ($m) $p[] = $m . ' 分钟';
    } else {
        $p[] = $m . ' 分钟';
    }
    return implode(' ', $p);
}

/* ================================================================= */
/* 系统信息采集（抽取为独立函数，供主页面与实时接口共用）              */
/* ================================================================= */

/** 系统平均负载（跨平台） */
function load_avg(): array
{
    if (function_exists('sys_getloadavg')) {
        $l = @sys_getloadavg();
        if (is_array($l)) {
            // 统一两位小数，避免 3.00 被 float 压成 "3"
            return [sprintf('%.2f', $l[0]), sprintf('%.2f', $l[1]), sprintf('%.2f', $l[2])];
        }
    }
    return [];
}

/** Linux 内存信息：/proc/meminfo */
function linux_mem(): array
{
    $raw = @file_get_contents('/proc/meminfo');
    if ($raw === false) {
        return [];
    }
    $grab = static function (string $k) use ($raw): ?int {
        return preg_match('/^' . $k . ':\s+(\d+)/m', $raw, $m) ? (int)$m[1] * 1024 : null;
    };
    $total     = $grab('MemTotal');
    $free      = $grab('MemFree');
    $avail     = $grab('MemAvailable');
    $buffers   = $grab('Buffers');
    $cached    = $grab('Cached');
    $swapTotal = $grab('SwapTotal');
    $swapFree  = $grab('SwapFree');
    if ($total === null) {
        return [];
    }
    // 现代内核以 MemAvailable 为准；缺失时回退到 Free
    $usable = $avail ?? $free ?? 0;
    $used   = max(0, $total - $usable);
    $realUsed = max(0, $total - ($free ?? 0) - ($cached ?? 0) - ($buffers ?? 0));
    $swapUsed = max(0, ($swapTotal ?? 0) - ($swapFree ?? 0));
    return [
        'total'  => $total, 'used' => $used, 'free' => $usable,
        'percent' => $total ? round($used / $total * 100, 1) : 0,
        'cached' => $cached ?? 0, 'buffers' => $buffers ?? 0,
        'realUsed' => $realUsed, 'realFree' => $total - $realUsed,
        'realPercent' => $total ? round($realUsed / $total * 100, 1) : 0,
        'swapTotal' => $swapTotal ?? 0, 'swapUsed' => $swapUsed, 'swapFree' => $swapFree ?? 0,
        'swapPercent' => ($swapTotal ?? 0) ? round($swapUsed / $swapTotal * 100, 1) : 0,
    ];
}

/** 单次 /proc/stat 采样 */
function cpu_sample(): array
{
    $raw = @file_get_contents('/proc/stat');
    if ($raw === false) {
        return [];
    }
    $cores = [];
    foreach (explode("\n", $raw) as $line) {
        if (preg_match('/^cpu(\d*)\s+(.+)$/m', $line, $m)) {
            $p = array_map('intval', preg_split('/\s+/', trim($m[2])));
            $user = $p[0] ?? 0; $nice = $p[1] ?? 0; $system = $p[2] ?? 0;
            $idle = $p[3] ?? 0; $iowait = $p[4] ?? 0;
            $total = $user + $nice + $system + $idle + $iowait + ($p[5] ?? 0) + ($p[6] ?? 0) + ($p[7] ?? 0);
            $cores[$m[1] === '' ? 'total' : (int)$m[1]] = [
                'user' => $user, 'nice' => $nice, 'system' => $system,
                'idle' => $idle, 'iowait' => $iowait, 'total' => $total,
            ];
        }
    }
    return $cores;
}

/** 单次磁盘 IO 累计采样（Linux /proc/diskstats，仅统计物理整盘） */
function disk_io_sample(): array
{
    $raw = @file_get_contents('/proc/diskstats');
    if ($raw === false) {
        return [];
    }
    $per = [];
    foreach (explode("\n", $raw) as $line) {
        $p = preg_split('/\s+/', trim($line));
        if (count($p) < 14) {
            continue;
        }
        $name = $p[2];
        // 仅物理整盘（排除分区、loop、dm 等，避免重复计数）
        if (!preg_match('/^(sd[a-z]+|vd[a-z]+|xvd[a-z]+|nvme\d+n\d+|hd[a-z]+)$/', $name)) {
            continue;
        }
        // 字段 5=扇区读、9=扇区写；扇区固定 512 字节
        $per[$name] = ['r' => (int)$p[5] * 512, 'w' => (int)$p[9] * 512];
    }
    return $per;
}

/** CPU% + 磁盘IO 合并采样。
 *  优先用跨请求快照缓存：两次 rt 请求（≈1s 轮询间隔）之间做差分，
 *  测量窗口 = 轮询间隔，远比 250ms 短窗平稳（避免空闲 CPU 的脉冲式读数）。
 *  缓存缺失/过期（>30s）时回退为单请求内 250ms 双采样，并写入快照供下次使用。 */
function usage_metrics(int $micro = 250000): array
{
    $empty = ['cpu' => [], 'io' => [
        'read' => 0, 'write' => 0, 'totalRead' => 0, 'totalWrite' => 0, 'devices' => [],
    ]];
    if (PHP_OS_FAMILY !== 'Linux') {
        return $empty;
    }
    $file = sys_get_temp_dir() . '/.tz_probe_sample.json';
    $cs2  = cpu_sample();
    $io2  = disk_io_sample();
    $t2   = microtime(true);

    // 尝试跨请求差分
    $raw = @file_get_contents($file);
    if ($raw !== false) {
        $prev = json_decode($raw, true);
        if (is_array($prev)
            && isset($prev['t'], $prev['cpu'], $prev['io'])
            && ($t2 - (float)$prev['t']) > 0.05
            && ($t2 - (float)$prev['t']) <= 30
        ) {
            @file_put_contents($file, json_encode(['t' => $t2, 'cpu' => $cs2, 'io' => $io2]), LOCK_EX);
            return metrics_from_diff($prev['cpu'], $prev['io'], (float)$prev['t'], $cs2, $io2, $t2);
        }
    }

    // 回退：单请求内短窗采样
    $cs1 = $cs2;
    $io1 = $io2;
    $t1  = $t2;
    usleep($micro);
    $cs2 = cpu_sample();
    $io2 = disk_io_sample();
    $t2  = microtime(true);
    @file_put_contents($file, json_encode(['t' => $t2, 'cpu' => $cs2, 'io' => $io2]), LOCK_EX);
    return metrics_from_diff($cs1, $io1, $t1, $cs2, $io2, $t2);
}

/** 由两组快照计算 CPU% 与磁盘 IO 速率 */
function metrics_from_diff(array $cs1, array $io1, float $t1, array $cs2, array $io2, float $t2): array
{
    $dt = max(0.01, $t2 - $t1);

    $cpu = [];
    foreach ($cs2 as $k => $s2) {
        $s1 = $cs1[$k] ?? null;
        if (!is_array($s1)) continue;
        $dTotal = max(1, $s2['total'] - $s1['total']);
        $busy = 100 - (($s2['idle'] - $s1['idle']) / $dTotal * 100);
        $cpu[$k] = round(max(0, min(100, $busy)), 1);
    }

    $per = [];
    $totR = 0.0;
    $totW = 0.0;
    $totRead = 0;
    $totWrite = 0;
    foreach ($io2 as $name => $s2) {
        // /proc/diskstats 的扇区读/写为开机以来累计值，直接作为总量输出
        $totRead  += $s2['r'];
        $totWrite += $s2['w'];
        $r = 0.0;
        $w = 0.0;
        $s1 = $io1[$name] ?? null;
        if (is_array($s1)) {
            $r = max(0, $s2['r'] - $s1['r']) / $dt;
            $w = max(0, $s2['w'] - $s1['w']) / $dt;
            $totR += $r;
            $totW += $w;
        }
        $per[$name] = [
            'read' => (int)round($r), 'write' => (int)round($w),
            'totalRead' => $s2['r'], 'totalWrite' => $s2['w'],
        ];
    }

    return [
        'cpu' => $cpu,
        'io'  => [
            'read' => (int)round($totR), 'write' => (int)round($totW),
            'totalRead' => $totRead, 'totalWrite' => $totWrite,
            'devices' => $per,
        ],
    ];
}

/** CPU 型号（Linux /proc/cpuinfo） */
function cpu_model(): string
{
    if (PHP_OS_FAMILY === 'Linux') {
        if (preg_match('/model name\s*:\s*(.+)/i', (string)@file_get_contents('/proc/cpuinfo'), $m)) {
            return trim($m[1]);
        }
    }
    return '—';
}

/** CPU 核心数 */
function cpu_count(): int
{
    if (PHP_OS_FAMILY === 'Linux') {
        $raw = (string)@file_get_contents('/proc/cpuinfo');
        $n = substr_count(strtolower($raw), 'processor');
        if ($n > 0) {
            return $n;
        }
    }
    return 1;
}

/** 系统运行时长（Linux /proc/uptime） */
function uptime_info(): string
{
    if (PHP_OS_FAMILY === 'Linux') {
        $raw = @file_get_contents('/proc/uptime');
        if ($raw !== false && preg_match('/^([\d.]+)/', $raw, $m)) {
            return human_time((int)$m[1]);
        }
    }
    return '—';
}

/** 网卡累计流量（Linux /proc/net/dev） */
function net_dev(): array
{
    if (PHP_OS_FAMILY !== 'Linux') {
        return [];
    }
    $raw = @file_get_contents('/proc/net/dev');
    if ($raw === false) {
        return [];
    }
    $list = [];
    foreach (explode("\n", $raw) as $line) {
        if (!str_contains($line, ':')) continue;
        [$name, $rest] = explode(':', $line, 2);
        $name = trim($name);
        if ($name === 'lo' || $name === '') continue;
        $c = preg_split('/\s+/', trim($rest));
        // 字段：0 receive bytes, 8 transmit bytes
        if (count($c) >= 9) {
            $list[] = ['name' => $name, 'rx' => (int)$c[0], 'tx' => (int)$c[8]];
        }
    }
    return $list;
}

/** 磁盘使用情况（跨平台） */
function disk_info(string $path = '.'): array
{
    $total = @disk_total_space($path);
    $free  = @disk_free_space($path);
    if ($total === false || $total <= 0) {
        return [];
    }
    $used = $total - (float)$free;
    return [
        'total' => $total, 'free' => $free, 'used' => $used,
        'percent' => round($used / $total * 100, 1),
    ];
}

/** 组装完整系统信息 */
function sys_info(): array
{
    $u = usage_metrics();
    return [
        'mem'    => linux_mem(),
        'disk'   => disk_info(),
        'load'   => load_avg(),
        'uptime' => uptime_info(),
        'cpu'    => $u['cpu'],
        'io'     => $u['io'],
        'net'    => net_dev(),
    ];
}

/* ================================================================= */
/* 登录页（未认证时唯一可见的内容）                                    */
/* ================================================================= */
function render_login(string $err): void
{
    $self  = (string)($_SERVER['SCRIPT_NAME'] ?? '/tz.php');
    $title = e(PROBE_TITLE);
    $ver   = e(PROBE_VERSION);
    $errH  = $err !== '' ? '<div class="err">' . e($err) . '</div>' : '';
    echo <<<HTML
<!DOCTYPE html>
<html lang="zh">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>{$title} · 登录</title>
<style>
:root{color-scheme:light dark;--bg:#f5f7fb;--card:#fff;--line:#e5e9f0;--fg:#1f2933;--muted:#6b7683;--brand:#2563eb;--err:#dc2626}
@media(prefers-color-scheme:dark){:root{--bg:#0f1419;--card:#171e26;--line:#253040;--fg:#e6edf3;--muted:#8b98a5;--brand:#3b82f6;--err:#f87171}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:var(--bg);color:var(--fg);font:15px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,"PingFang SC","Microsoft YaHei",sans-serif;padding:20px}
.box{width:100%;max-width:360px;background:var(--card);border:1px solid var(--line);border-radius:16px;padding:28px;box-shadow:0 8px 30px rgba(0,0,0,.08)}
h1{margin:0 0 4px;font-size:19px}
.sub{color:var(--muted);font-size:13px;margin-bottom:20px}
label{display:block;font-size:13px;color:var(--muted);margin-bottom:6px}
input[type=password]{width:100%;padding:11px 13px;font-size:15px;border:1px solid var(--line);border-radius:10px;background:var(--bg);color:var(--fg);outline:none}
input[type=password]:focus{border-color:var(--brand)}
button{width:100%;margin-top:14px;padding:11px;font-size:15px;font-weight:600;color:#fff;background:var(--brand);border:0;border-radius:10px;cursor:pointer}
button:active{transform:translateY(1px)}
.err{background:color-mix(in srgb,var(--err) 12%,transparent);color:var(--err);border:1px solid color-mix(in srgb,var(--err) 30%,transparent);padding:9px 12px;border-radius:10px;font-size:13px;margin-bottom:16px}
.tip{margin-top:16px;font-size:12px;color:var(--muted);line-height:1.5}
code{background:var(--bg);padding:1px 5px;border-radius:5px;font-size:12px}
</style>
</head>
<body>
<form class="box" method="post" action="{$self}">
  <h1>{$title}</h1>
  <div class="sub">{$ver} · 请输入访问密码</div>
  {$errH}
  <label for="pw">访问密码</label>
  <input id="pw" type="password" name="probe_password" autocomplete="current-password" autofocus required>
  <input type="hidden" name="act" value="login">
  <button type="submit">登 录</button>
  <div class="tip">默认密码写在文件顶部常量 <code>PROBE_PASSWORD</code>，请务必自行修改后再部署。本探针不建议直接暴露公网。</div>
</form>
</body>
</html>
HTML;
}

/* ================================================================= */
/* 访问控制：POST 密码登录 + 敏感页临时密钥                           */
/* ================================================================= */
// 会话 Cookie 加固（须在输出前启动）
$secureConn = !empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $secureConn,
    ]);
    session_start();
}

/** 已登录且会话未超时？ */
function probe_authed(): bool
{
    return !empty($_SESSION['probe_ok'])
        && (time() - (int)($_SESSION['probe_login_at'] ?? 0)) <= PROBE_SESSION_TTL;
}

/** 为敏感页（phpinfo）签发一次性临时密钥，写入会话 */
function issue_token(): string
{
    $tk = bin2hex(random_bytes(16));
    $_SESSION['probe_token']    = $tk;
    $_SESSION['probe_token_at'] = time();
    return $tk;
}

/** 校验临时密钥（须与当前会话一致且未过期）——只能由已加载的探针页面签发 */
function check_token(string $tk): bool
{
    $stored = (string)($_SESSION['probe_token'] ?? '');
    $at     = (int)($_SESSION['probe_token_at'] ?? 0);
    return $stored !== ''
        && $tk !== ''
        && hash_equals($stored, $tk)
        && (time() - $at) <= PROBE_TOKEN_TTL;
}

// 退出登录
if ($act === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: ' . $self);
    exit;
}

// 处理登录提交（含轻量防爆破）
$loginErr = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $act === 'login') {
    $wait = (int)($_SESSION['probe_lock_until'] ?? 0) - time();
    if ($wait > 0) {
        $loginErr = '尝试过于频繁，请 ' . $wait . ' 秒后再试';
    } else {
        $pw = (string)($_POST['probe_password'] ?? '');
        if ($pw !== '' && hash_equals(PROBE_PASSWORD, $pw)) {
            session_regenerate_id(true);
            $_SESSION['probe_ok']       = true;
            $_SESSION['probe_login_at'] = time();
            unset($_SESSION['probe_fail'], $_SESSION['probe_lock_until']);
            header('Location: ' . $self);
            exit;
        }
        $_SESSION['probe_fail'] = (int)($_SESSION['probe_fail'] ?? 0) + 1;
        if ($_SESSION['probe_fail'] >= 5) {
            $_SESSION['probe_lock_until'] = time() + 30;
            $_SESSION['probe_fail'] = 0;
        }
        $loginErr = '密码错误';
    }
}

// 未登录：仅渲染登录页，绝不输出任何服务器信息、也不处理任何 act
if (!probe_authed()) {
    render_login($loginErr);
    exit;
}

/* ================================================================= */
/* 动作分发：先处理退出型动作（phpinfo / 实时 JSON）                 */
/* ================================================================= */

// phpinfo —— 必须携带有效临时密钥，确保只能从探针页面点击打开
if ($act === 'phpinfo') {
    if (!check_token((string)($_GET['tk'] ?? ''))) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('无效的访问密钥：请返回探针首页，通过页内链接打开 phpinfo。');
    }
    phpinfo();
    exit;
}

// 实时数据（原生 fetch 轮询，返回纯 JSON）
if ($act === 'rt') {
    header('Content-Type: application/json; charset=UTF-8');
    $info = sys_info();
    echo json_encode([
        'ok'    => true,
        'time'  => date('Y-m-d H:i:s'),
        'mem'   => $info['mem'],
        'disk'  => $info['disk'],
        'load'  => $info['load'],
        'uptime' => $info['uptime'],
        'cpu'   => $info['cpu'],
        'io'    => $info['io'],
        'net'   => $info['net'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ================================================================= */
/* 页面渲染所需数据（非退出动作才走到这里）                           */
/* ================================================================= */

$timeStart = microtime(true);
$sys    = sys_info();
$mem    = $sys['mem'];
$disk   = $sys['disk'];
$net    = $sys['net'];
$cpu    = $sys['cpu'];
$io     = $sys['io'];
$load   = $sys['load'];
$uptime = $sys['uptime'];

// 为敏感页签发本次页面的临时密钥（phpinfo 需带此密钥才能打开）
$probeToken = issue_token();
$phpinfoUrl = $self . '?act=phpinfo&tk=' . $probeToken;

$phpVersion   = PHP_VERSION;
$serverSoft   = (string)($_SERVER['SERVER_SOFTWARE'] ?? '—');
$serverName   = (string)($_SERVER['SERVER_NAME'] ?? '—');
$serverAddr   = (string)($_SERVER['SERVER_ADDR'] ?? gethostbyname($serverName) ?: '—');
$remoteAddr   = (string)($_SERVER['REMOTE_ADDR'] ?? '—');
$serverPort   = (string)($_SERVER['SERVER_PORT'] ?? '—');
$serverAdmin  = (string)($_SERVER['SERVER_ADMIN'] ?? '—');
$sapi         = strtoupper(php_sapi_name());
$cpuCores     = cpu_count();
$cpuModel     = cpu_model();
$osFamily     = PHP_OS_FAMILY;

// PHP 已编译扩展列表
$extensions = get_loaded_extensions();
sort($extensions, SORT_NATURAL | SORT_FLAG_CASE);

$disabled = (string)(ini_get('disable_functions') ?: '');
$pdoDrivers = class_exists('PDO') ? (array)PDO::getAvailableDrivers() : [];

/* ================================================================= */
/* HTML 输出                                                          */
/* ================================================================= */
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="robots" content="noindex,nofollow">
<title><?= e(PROBE_TITLE) . ' ' . e(PROBE_VERSION) ?></title>
<style>
:root{
  --bg:#f4f6f9; --card:#fff; --text:#1f2933; --muted:#6b7683;
  --line:#e4e9ef; --brand:#2563eb; --ok:#16a34a; --warn:#d97706; --bad:#dc2626; --accent:#0ea5e9;
  --radius:14px; --shadow:0 1px 2px rgba(16,24,40,.05),0 1px 3px rgba(16,24,40,.09);
  --navbg:rgba(244,246,249,.86);
}
@media (prefers-color-scheme:dark){
  :root{
    --bg:#0f141b; --card:#171e28; --text:#e6ebf1; --muted:#8a97a8; --line:#26303c;
    --brand:#60a5fa; --ok:#34d399; --warn:#fbbf24; --bad:#f87171; --accent:#38bdf8;
    --shadow:0 1px 3px rgba(0,0,0,.5); --navbg:rgba(15,20,27,.82);
  }
}
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{
  margin:0;background:var(--bg);color:var(--text);
  font:14px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;
}
.wrap{max-width:1120px;margin:0 auto;padding:16px}
a{color:var(--brand);text-decoration:none}
a:hover{text-decoration:underline}

/* 顶部 */
.hero{background:linear-gradient(135deg,var(--brand),var(--accent));color:#fff;border-radius:var(--radius);padding:20px;box-shadow:var(--shadow)}
.hero h1{margin:0;font-size:20px;font-weight:700;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.hero .ver{font-size:12px;font-weight:600;opacity:.85;background:rgba(255,255,255,.18);padding:2px 10px;border-radius:999px}
.hero .sub{margin-top:8px;font-size:13px;opacity:.95;display:flex;flex-wrap:wrap;gap:6px 18px}
.hero .sub b{font-weight:600}

/* 导航 */
.nav{position:sticky;top:0;z-index:10;margin:14px -16px 0;padding:10px 16px;background:var(--navbg);backdrop-filter:saturate(180%) blur(8px);border-bottom:1px solid var(--line);display:flex;flex-wrap:wrap;gap:8px}
.nav a{font-size:13px;color:var(--text);background:var(--card);border:1px solid var(--line);padding:6px 12px;border-radius:999px}
.nav a:hover{border-color:var(--brand);color:var(--brand);text-decoration:none}

/* 统计卡 */
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-top:14px}
.stat{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);padding:14px;box-shadow:var(--shadow)}
.stat .k{color:var(--muted);font-size:12px}
.stat .v{font-size:22px;font-weight:700;margin-top:4px;line-height:1.2;font-variant-numeric:tabular-nums;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.stat .v.sm{font-size:18px}
.stat .m{font-size:12px;color:var(--muted);margin-top:2px}

/* 卡片 */
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow);padding:16px;margin-top:16px}
.card>h2{margin:0 0 12px;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px}
.card>h2::before{content:"";width:4px;height:16px;border-radius:2px;background:var(--brand)}
.sec{scroll-margin-top:70px}

/* 键值网格 */
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:0 28px;margin:0}
.kv{display:flex;justify-content:space-between;align-items:baseline;gap:16px;padding:8px 0;border-bottom:1px dashed var(--line)}
.kv:last-child{border-bottom:0}
.kv .dt{color:var(--muted);flex:0 0 auto;white-space:nowrap}
.kv .dd{margin:0;text-align:right;overflow-wrap:anywhere;font-variant-numeric:tabular-nums}
.kv .dd .num{display:inline-block;min-width:9ch;text-align:right;white-space:nowrap}
.kv.wide{grid-column:1/-1}

/* 实时数值：等宽数字 + 不折行，避免刷新时行高/列宽跳动 */
.num{font-variant-numeric:tabular-nums;white-space:nowrap}
.usage .num{display:inline-block}

/* 徽章 */
.badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;line-height:1.7}
.badge.ok{background:color-mix(in srgb,var(--ok) 14%,transparent);color:var(--ok)}
.badge.no{background:color-mix(in srgb,var(--bad) 14%,transparent);color:var(--bad)}

/* 进度条 */
.bar{height:8px;background:var(--line);border-radius:999px;overflow:hidden;margin-top:6px}
.bar>i{display:block;height:100%;width:0;border-radius:999px;transition:width .4s ease}
.bar>i.g{background:var(--ok)} .bar>i.y{background:var(--warn)} .bar>i.r{background:var(--bad)} .bar>i.b{background:var(--accent)}
.usage{font-size:13px}
.usage .big{font-weight:700}

/* 表格 */
.table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch;border-radius:10px;border:1px solid var(--line)}
table{width:100%;border-collapse:collapse;font-size:13px;min-width:520px}
table.fixed{table-layout:fixed}
th,td{padding:9px 12px;text-align:left;border-bottom:1px solid var(--line);white-space:nowrap}
th.num,td.num{text-align:right;font-variant-numeric:tabular-nums;overflow:hidden;text-overflow:ellipsis}
th{background:color-mix(in srgb,var(--brand) 7%,var(--card));color:var(--muted);font-weight:600;position:sticky;top:0}
tbody tr:last-child td{border-bottom:0}

/* 扩展 chips */
.chips{display:flex;flex-wrap:wrap;gap:7px}
.chip{font-size:12px;background:color-mix(in srgb,var(--brand) 9%,var(--card));border:1px solid var(--line);color:var(--text);padding:3px 9px;border-radius:8px}

/* 页脚 */
.foot{margin:18px 0 6px;text-align:center;color:var(--muted);font-size:12px}
.dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--ok);margin-right:6px;animation:pulse 1.6s infinite}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.3}}
.off .dot{background:var(--bad);animation:none}

@media (max-width:560px){
  .hero h1{font-size:18px}
  .stat .v{font-size:19px}
  .grid{grid-template-columns:1fr}
}
</style>
</head>
<body>
<div class="wrap">

  <!-- 顶部 -->
  <div class="hero">
    <h1><?= e(PROBE_TITLE) ?> <span class="ver"><?= e(PROBE_VERSION) ?></span></h1>
    <div class="sub">
      <span><b>PHP</b> <?= e($phpVersion) ?> · <?= e($sapi) ?></span>
      <span><b>系统</b> <?= e($osFamily) ?></span>
      <span><b>引擎</b> <?= e($serverSoft) ?></span>
      <span id="rt-time"><b>时间</b> <?= e(date('Y-m-d H:i:s')) ?></span>
    </div>
  </div>

  <!-- 导航 -->
  <nav class="nav">
    <a href="#sec-server">服务器</a>
    <a href="#sec-realtime">实时状态</a>
    <a href="#sec-php">PHP 参数</a>
    <a href="#sec-ext">已加载扩展</a>
    <a href="#sec-comp">组件支持</a>
    <a href="#sec-db">数据库</a>
    <a href="<?= e($phpinfoUrl) ?>" target="_blank" rel="noopener">phpinfo ↗</a>
    <a href="<?= e($self) ?>?act=logout">退出登录</a>
  </nav>

  <!-- 概览统计 -->
  <div class="stats">
    <div class="stat">
      <div class="k">CPU</div>
      <div class="v"><span id="stat-cpu">—</span></div>
      <div class="m"><?= $cpuCores ?> 核 · <?= e(short($cpuModel, 18)) ?></div>
    </div>
    <div class="stat">
      <div class="k">内存</div>
      <div class="v"><span id="stat-mem">—</span></div>
      <div class="m">共 <?= e(fmt_bytes($mem['total'] ?? null)) ?></div>
    </div>
    <div class="stat">
      <div class="k">硬盘</div>
      <div class="v"><span id="stat-disk">—</span></div>
      <div class="m">可用 <?= e(fmt_bytes($disk['free'] ?? null)) ?></div>
    </div>
    <div class="stat">
      <div class="k">负载</div>
      <div class="v sm"><span id="stat-load"><?= $load ? e(implode(' ', $load)) : '—' ?></span></div>
      <div class="m">1 / 5 / 15 分钟</div>
    </div>
    <div class="stat">
      <div class="k">运行时长</div>
      <div class="v"><span id="stat-uptime"><?= e($uptime) ?></span></div>
      <div class="m">系统已运行</div>
    </div>
  </div>

  <!-- 服务器参数 -->
  <section class="card sec" id="sec-server">
    <h2>服务器参数</h2>
    <dl class="grid">
      <div class="kv"><dt class="dt">服务器域名 / IP</dt><dd class="dd"><?= e($serverName) ?> (<?= e($serverAddr) ?>)</dd></div>
      <div class="kv"><dt class="dt">你的访问 IP</dt><dd class="dd"><?= e($remoteAddr) ?></dd></div>
      <div class="kv"><dt class="dt">操作系统</dt><dd class="dd"><?= e($osFamily) ?></dd></div>
      <div class="kv"><dt class="dt">解译引擎</dt><dd class="dd"><?= e($serverSoft) ?></dd></div>
      <div class="kv"><dt class="dt">服务器端口</dt><dd class="dd"><?= e($serverPort) ?></dd></div>
      <div class="kv"><dt class="dt">管理员邮箱</dt><dd class="dd"><?= e($serverAdmin ?: '—') ?></dd></div>
    </dl>
  </section>

  <!-- 实时状态 -->
  <section class="card sec" id="sec-realtime">
    <h2>服务器实时状态 <span class="dot" id="live-dot" title="实时刷新中"></span></h2>

    <!-- CPU -->
    <div style="margin-bottom:14px">
      <div class="usage"><span class="big">CPU 使用率</span> — <span id="cpu-total" class="num">—</span>%</div>
      <div class="bar"><i id="bar-cpu" class="g"></i></div>
      <?php if ($cpu && $osFamily === 'Linux'): ?>
      <dl class="grid" style="margin-top:10px">
        <?php foreach ($cpu as $k => $v): if ($k === 'total') continue; ?>
        <div class="kv"><dt class="dt">核心 <?= (int)$k ?></dt><dd class="dd"><?= e((string)$v) ?>%</dd></div>
        <?php endforeach; ?>
      </dl>
      <?php endif; ?>
    </div>

    <!-- 内存 -->
    <div style="margin-bottom:14px">
      <div class="usage"><span class="big">物理内存</span>
        已用 <span id="mem-used" class="big num"><?= e(fmt_bytes($mem['used'] ?? null)) ?></span>
        / 共 <?= e(fmt_bytes($mem['total'] ?? null)) ?>
        （<span id="mem-pct" class="num"><?= e((string)($mem['percent'] ?? 0)) ?></span>%）</div>
      <div class="bar"><i id="bar-mem" class="g" style="width:<?= e((string)($mem['percent'] ?? 0)) ?>%"></i></div>
      <dl class="grid" style="margin-top:8px">
        <div class="kv"><dt class="dt">空闲</dt><dd class="dd"><span id="mem-free" class="num"><?= e(fmt_bytes($mem['free'] ?? null)) ?></span></dd></div>
        <div class="kv"><dt class="dt">Cache</dt><dd class="dd"><span id="mem-cache" class="num"><?= e(fmt_bytes($mem['cached'] ?? null)) ?></span></dd></div>
        <div class="kv"><dt class="dt">Buffers</dt><dd class="dd"><span id="mem-buf" class="num"><?= e(fmt_bytes($mem['buffers'] ?? null)) ?></span></dd></div>
        <div class="kv"><dt class="dt">真实使用率</dt><dd class="dd"><span id="mem-real" class="num"><?= e((string)($mem['realPercent'] ?? 0)) ?></span>%</dd></div>
      </dl>
    </div>

    <!-- Swap -->
    <?php if (($mem['swapTotal'] ?? 0) > 0): ?>
    <div style="margin-bottom:14px">
      <div class="usage"><span class="big">SWAP</span>
        已用 <?= e(fmt_bytes($mem['swapUsed'] ?? null)) ?> / 共 <?= e(fmt_bytes($mem['swapTotal'] ?? null)) ?>
        （<span id="swap-pct" class="num"><?= e((string)($mem['swapPercent'] ?? 0)) ?></span>%）</div>
      <div class="bar"><i id="bar-swap" class="y" style="width:<?= e((string)($mem['swapPercent'] ?? 0)) ?>%"></i></div>
    </div>
    <?php endif; ?>

    <!-- 磁盘 -->
    <div style="margin-bottom:14px">
      <div class="usage"><span class="big">磁盘</span>
        已用 <span id="disk-used" class="big num"><?= e(fmt_bytes($disk['used'] ?? null)) ?></span>
        / 共 <?= e(fmt_bytes($disk['total'] ?? null)) ?>
        （<span id="disk-pct" class="num"><?= e((string)($disk['percent'] ?? 0)) ?></span>%）</div>
      <div class="bar"><i id="bar-disk" class="b" style="width:<?= e((string)($disk['percent'] ?? 0)) ?>%"></i></div>
      <div class="m" style="font-size:12px;color:var(--muted);margin-top:4px">可用 <span id="disk-free"><?= e(fmt_bytes($disk['free'] ?? null)) ?></span></div>
    </div>

    <!-- 磁盘 I/O 吞吐（Linux） -->
    <?php if ($osFamily === 'Linux'): ?>
    <div style="margin-bottom:14px">
      <div class="usage"><span class="big">磁盘 I/O</span></div>
      <dl class="grid" style="margin-top:8px">
        <div class="kv"><dt class="dt">累计读取</dt><dd class="dd"><span id="io-total-read" class="big num"><?= e(fmt_bytes($io['totalRead'] ?? 0)) ?></span></dd></div>
        <div class="kv"><dt class="dt">累计写入</dt><dd class="dd"><span id="io-total-write" class="big num"><?= e(fmt_bytes($io['totalWrite'] ?? 0)) ?></span></dd></div>
        <div class="kv"><dt class="dt">读取速率</dt><dd class="dd"><span id="io-read" class="num"><?= e(fmt_bytes($io['read'] ?? 0)) ?>/s</span></dd></div>
        <div class="kv"><dt class="dt">写入速率</dt><dd class="dd"><span id="io-write" class="num"><?= e(fmt_bytes($io['write'] ?? 0)) ?>/s</span></dd></div>
      </dl>
      <?php if (!empty($io['devices'])): ?>
      <div class="table-wrap" style="margin-top:8px">
        <table class="fixed">
          <colgroup><col style="width:18%"><col style="width:20.5%"><col style="width:20.5%"><col style="width:20.5%"><col style="width:20.5%"></colgroup>
          <thead><tr><th>设备</th><th class="num">累计读取</th><th class="num">累计写入</th><th class="num">读取速率</th><th class="num">写入速率</th></tr></thead>
          <tbody id="io-rows">
            <?php foreach ($io['devices'] as $dev => $v): ?>
            <tr>
              <td><?= e($dev) ?></td>
              <td class="num" data-io-total-read="<?= e($dev) ?>"><?= e(fmt_bytes($v['totalRead'] ?? 0)) ?></td>
              <td class="num" data-io-total-write="<?= e($dev) ?>"><?= e(fmt_bytes($v['totalWrite'] ?? 0)) ?></td>
              <td class="num" data-io-read="<?= e($dev) ?>"><?= e(fmt_bytes($v['read'])) ?>/s</td>
              <td class="num" data-io-write="<?= e($dev) ?>"><?= e(fmt_bytes($v['write'])) ?>/s</td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- 负载 / 运行时长 -->
    <dl class="grid">
      <div class="kv"><dt class="dt">系统平均负载</dt><dd class="dd"><span id="loadavg" class="num"><?= $load ? e(implode(' / ', $load)) : '—' ?></span></dd></div>
      <div class="kv"><dt class="dt">已运行时间</dt><dd class="dd"><span id="uptime" class="num"><?= e($uptime) ?></span></dd></div>
    </dl>

    <!-- 网卡流量 -->
    <?php if ($net): ?>
    <div style="margin-top:16px">
      <div class="usage"><span class="big">网络流量</span></div>
      <div class="table-wrap" style="margin-top:8px">
        <table class="fixed">
          <colgroup><col style="width:18%"><col style="width:20.5%"><col style="width:20.5%"><col style="width:20.5%"><col style="width:20.5%"></colgroup>
          <thead><tr><th>网卡</th><th class="num">累计下行</th><th class="num">实时下行</th><th class="num">累计上行</th><th class="num">实时上行</th></tr></thead>
          <tbody id="net-rows">
            <?php foreach ($net as $i => $n): ?>
            <tr>
              <td><?= e($n['name']) ?></td>
              <td class="num" data-net-total-rx="<?= $i ?>"><?= e(fmt_bytes($n['rx'])) ?></td>
              <td class="num" data-net-rx="<?= $i ?>">—</td>
              <td class="num" data-net-total-tx="<?= $i ?>"><?= e(fmt_bytes($n['tx'])) ?></td>
              <td class="num" data-net-tx="<?= $i ?>">—</td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>
  </section>

  <!-- PHP 参数 -->
  <section class="card sec" id="sec-php">
    <h2>PHP 相关参数</h2>
    <dl class="grid">
      <div class="kv"><dt class="dt">PHP 版本</dt><dd class="dd"><?= e($phpVersion) ?></dd></div>
      <div class="kv"><dt class="dt">运行方式</dt><dd class="dd"><?= e($sapi) ?></dd></div>
      <div class="kv"><dt class="dt">phpinfo</dt><dd class="dd"><a href="<?= e($phpinfoUrl) ?>" target="_blank" rel="noopener">查看 ↗</a></dd></div>
      <div class="kv"><dt class="dt">内存上限 memory_limit</dt><dd class="dd"><?= e(cfg('memory_limit')) ?></dd></div>
      <div class="kv"><dt class="dt">POST 最大 post_max_size</dt><dd class="dd"><?= e(cfg('post_max_size')) ?></dd></div>
      <div class="kv"><dt class="dt">上传上限 upload_max_filesize</dt><dd class="dd"><?= e(cfg('upload_max_filesize')) ?></dd></div>
      <div class="kv"><dt class="dt">脚本超时 max_execution_time</dt><dd class="dd"><?= e(cfg('max_execution_time')) ?> 秒</dd></div>
      <div class="kv"><dt class="dt">输入超时 max_input_time</dt><dd class="dd"><?= e(cfg('max_input_time')) ?> 秒</dd></div>
      <div class="kv"><dt class="dt">socket 超时</dt><dd class="dd"><?= e(cfg('default_socket_timeout')) ?> 秒</dd></div>
      <div class="kv"><dt class="dt">时区 date.timezone</dt><dd class="dd"><?= e(cfg('date.timezone') !== '—' ? cfg('date.timezone') : 'Asia/Shanghai (默认)') ?></dd></div>
      <div class="kv"><dt class="dt">显示错误 display_errors</dt><dd class="dd"><?= badge(in_array(strtolower(trim($iniDisplayErrors)), ['1','on','true','yes'], true), '开', '关') ?></dd></div>
      <div class="kv"><dt class="dt">短标签 short_open_tag</dt><dd class="dd"><?= cfg_bool('short_open_tag') ?></dd></div>
      <div class="kv"><dt class="dt">远程文件 allow_url_fopen</dt><dd class="dd"><?= cfg_bool('allow_url_fopen') ?></dd></div>
      <div class="kv"><dt class="dt">远程包含 allow_url_include</dt><dd class="dd"><?= cfg_bool('allow_url_include') ?></dd></div>
      <div class="kv"><dt class="dt">自动启动 session</dt><dd class="dd"><?= cfg_bool('session.auto_start') ?></dd></div>
      <div class="kv"><dt class="dt">临时目录 upload_tmp_dir</dt><dd class="dd"><?= e(cfg('upload_tmp_dir')) ?></dd></div>
      <div class="kv"><dt class="dt">包含路径 include_path</dt><dd class="dd"><?= e(cfg('include_path')) ?></dd></div>
      <div class="kv"><dt class="dt">Cookie 支持</dt><dd class="dd"><?= badge(count($_COOKIE) >= 0, '支持', '不支持') ?></dd></div>
      <div class="kv wide"><dt class="dt">被禁用的函数 disable_functions</dt>
        <dd class="dd" style="word-break:break-all"><?= $disabled !== '' ? e(str_replace(',', ', ', $disabled)) : badge(true, '无（全部可用）', '') ?></dd>
      </div>
    </dl>
  </section>

  <!-- 已加载扩展 -->
  <section class="card sec" id="sec-ext">
    <h2>PHP 已加载扩展（<?= count($extensions) ?>）</h2>
    <div class="chips">
      <?php foreach ($extensions as $ext): ?>
      <span class="chip"><?= e($ext) ?></span>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- 组件支持 -->
  <section class="card sec" id="sec-comp">
    <h2>组件 / 扩展支持</h2>
    <dl class="grid">
      <div class="kv"><dt class="dt">cURL</dt><dd class="dd"><?= ext_ok('curl') ?></dd></div>
      <div class="kv"><dt class="dt">GD 图像库</dt><dd class="dd"><?= ext_ok('gd') ?></dd></div>
      <div class="kv"><dt class="dt">mbstring</dt><dd class="dd"><?= ext_ok('mbstring') ?></dd></div>
      <div class="kv"><dt class="dt">OpenSSL</dt><dd class="dd"><?= ext_ok('openssl') ?></dd></div>
      <div class="kv"><dt class="dt">Zlib 压缩</dt><dd class="dd"><?= ext_ok('zlib') ?></dd></div>
      <div class="kv"><dt class="dt">BCMath 高精度</dt><dd class="dd"><?= ext_ok('bcmath') ?></dd></div>
      <div class="kv"><dt class="dt">Intl 国际化</dt><dd class="dd"><?= ext_ok('intl') ?></dd></div>
      <div class="kv"><dt class="dt">fileinfo</dt><dd class="dd"><?= ext_ok('fileinfo') ?></dd></div>
      <div class="kv"><dt class="dt">iconv 编码转换</dt><dd class="dd"><?= fn_ok('iconv') ?></dd></div>
      <div class="kv"><dt class="dt">XML</dt><dd class="dd"><?= ext_ok('libxml') ?></dd></div>
      <div class="kv"><dt class="dt">Zip 压缩包</dt><dd class="dd"><?= ext_ok('zip') ?></dd></div>
      <div class="kv"><dt class="dt">Session 会话</dt><dd class="dd"><?= fn_ok('session_start') ?></dd></div>
      <div class="kv"><dt class="dt">FTP</dt><dd class="dd"><?= fn_ok('ftp_login') ?></dd></div>
      <div class="kv"><dt class="dt">Sockets</dt><dd class="dd"><?= ext_ok('sockets') ?></dd></div>
      <div class="kv"><dt class="dt">POSIX</dt><dd class="dd"><?= ext_ok('posix') ?></dd></div>
      <div class="kv"><dt class="dt">Tokenizer</dt><dd class="dd"><?= ext_ok('tokenizer') ?></dd></div>
      <div class="kv"><dt class="dt">Calendar 历法</dt><dd class="dd"><?= fn_ok('cal_days_in_month') ?></dd></div>
      <div class="kv"><dt class="dt">imap 邮件协议</dt><dd class="dd"><?= ext_ok('imap') ?></dd></div>
      <div class="kv"><dt class="dt">LDAP 目录</dt><dd class="dd"><?= ext_ok('ldap') ?></dd></div>
      <div class="kv"><dt class="dt">GMP 数学</dt><dd class="dd"><?= ext_ok('gmp') ?></dd></div>
    </dl>
  </section>

  <!-- 数据库支持 -->
  <section class="card sec" id="sec-db">
    <h2>数据库 / 缓存支持</h2>
    <dl class="grid">
      <div class="kv"><dt class="dt">MySQL (mysqli)</dt><dd class="dd"><?= ext_ok('mysqli') ?></dd></div>
      <div class="kv"><dt class="dt">MySQL (PDO)</dt><dd class="dd"><?= badge(in_array('mysql', $pdoDrivers, true)) ?></dd></div>
      <div class="kv"><dt class="dt">PostgreSQL (pgsql)</dt><dd class="dd"><?= ext_ok('pgsql') ?></dd></div>
      <div class="kv"><dt class="dt">PostgreSQL (PDO)</dt><dd class="dd"><?= badge(in_array('pgsql', $pdoDrivers, true)) ?></dd></div>
      <div class="kv"><dt class="dt">SQLite3</dt><dd class="dd"><?= ext_ok('sqlite3') ?></dd></div>
      <div class="kv"><dt class="dt">PDO SQLite</dt><dd class="dd"><?= badge(in_array('sqlite', $pdoDrivers, true)) ?></dd></div>
      <div class="kv"><dt class="dt">Redis</dt><dd class="dd"><?= ext_ok('redis') ?></dd></div>
      <div class="kv"><dt class="dt">MongoDB</dt><dd class="dd"><?= ext_ok('mongodb') ?></dd></div>
      <div class="kv"><dt class="dt">Memcached</dt><dd class="dd"><?= ext_ok('memcached') ?></dd></div>
      <div class="kv"><dt class="dt">PDO 可用驱动</dt><dd class="dd"><?= e($pdoDrivers ? implode(', ', $pdoDrivers) : '—') ?></dd></div>
    </dl>
  </section>

  <!-- 页脚 -->
  <div class="foot">
    <?php
      $runTime = sprintf('%.4f', microtime(true) - $timeStart);
      $memUsage = function_exists('memory_get_usage') ? round(memory_get_usage() / 1048576, 2) . ' MB' : '—';
    ?>
    <div><?= e(PROBE_TITLE) ?> <?= e(PROBE_VERSION) ?> · 现代重制版（PHP 8）</div>
    <div style="margin-top:4px">Processed in <?= e($runTime) ?> s · <?= e($memUsage) ?> memory</div>
    <div style="margin-top:4px"><a href="<?= e($self) ?>">返回顶部</a></div>
  </div>

</div>

<script>
(function () {
  "use strict";
  var SELF = <?= json_encode($self, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
  var $ = function (id) { return document.getElementById(id); };

  function setText(id, v) { var el = $(id); if (el) el.textContent = v; }

  function barColor(p) { return p >= 85 ? 'r' : (p >= 60 ? 'y' : 'g'); }

  function setBar(id, pct) {
    var el = $(id);
    if (!el) return;
    pct = Math.max(0, Math.min(100, pct || 0));
    el.style.width = pct + '%';
    el.className = barColor(pct);
  }

  // 与 PHP fmt_bytes 对齐
  function fmtBytes(b) {
    if (b === null || b === undefined || isNaN(b)) return '—';
    var u = ['B','KB','MB','GB','TB','PB'], i = 0;
    b = Number(b);
    while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
    return (i === 0 ? Math.round(b) : b.toFixed(2)) + ' ' + u[i];
  }

  // 网卡实时速度：差分累计值 / 时间
  var netPrev = {}, netTimePrev = 0;
  function renderNet(list) {
    if (!Array.isArray(list) || list.length === 0) return;
    var now = Date.now();
    var dt = netTimePrev ? (now - netTimePrev) / 1000 : 1;
    list.forEach(function (n, i) {
      var prev = netPrev[n.name];
      if (prev) {
        var rxs = (n.rx - prev.rx) / dt;
        var txs = (n.tx - prev.tx) / dt;
        var rxCell = document.querySelector('[data-net-rx="' + i + '"]');
        var txCell = document.querySelector('[data-net-tx="' + i + '"]');
        if (rxCell) rxCell.textContent = (rxs > 0 ? fmtBytes(rxs) : '0 B') + '/s';
        if (txCell) txCell.textContent = (txs > 0 ? fmtBytes(txs) : '0 B') + '/s';
      }
      netPrev[n.name] = { rx: n.rx, tx: n.tx };
      var tR = document.querySelector('[data-net-total-rx="' + i + '"]');
      var tT = document.querySelector('[data-net-total-tx="' + i + '"]');
      if (tR) tR.textContent = fmtBytes(n.rx);
      if (tT) tT.textContent = fmtBytes(n.tx);
    });
    netTimePrev = now;
  }

  // CPU 显示做指数滑动平均（EMA）：数据仍是真实的区间均值，
  // 平滑的是视觉上的秒级跳变（空闲 CPU 本来就在 0~几% 间真实波动）
  var cpuEma = null;
  function renderCpu(cpu) {
    if (!cpu) return;
    var total = cpu.total;
    if (total === undefined || total === null) return;
    cpuEma = (cpuEma === null) ? total : cpuEma * 0.6 + total * 0.4;
    var sm = Math.round(cpuEma * 10) / 10;
    setText('cpu-total', total);
    setText('stat-cpu', sm + '%');
    setBar('bar-cpu', sm);
  }

  // 磁盘 I/O 累计总量与实时吞吐（Linux）
  function renderIo(io) {
    if (!io) return;
    if (io.totalRead !== undefined) setText('io-total-read', fmtBytes(io.totalRead));
    if (io.totalWrite !== undefined) setText('io-total-write', fmtBytes(io.totalWrite));
    if (io.read !== undefined) setText('io-read', fmtBytes(io.read) + '/s');
    if (io.write !== undefined) setText('io-write', fmtBytes(io.write) + '/s');
    if (io.devices) {
      Object.keys(io.devices).forEach(function (dev) {
        var d = io.devices[dev];
        var tr = document.querySelector('[data-io-total-read="' + dev + '"]');
        var tw = document.querySelector('[data-io-total-write="' + dev + '"]');
        var r = document.querySelector('[data-io-read="' + dev + '"]');
        var w = document.querySelector('[data-io-write="' + dev + '"]');
        if (tr) tr.textContent = fmtBytes(d.totalRead);
        if (tw) tw.textContent = fmtBytes(d.totalWrite);
        if (r) r.textContent = fmtBytes(d.read) + '/s';
        if (w) w.textContent = fmtBytes(d.write) + '/s';
      });
    }
  }

  function tick() {
    fetch(SELF + '?act=rt', { headers: { 'Accept': 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) throw new Error('bad payload');
        setText('rt-time', '时间 ' + d.time);
        setText('uptime', d.uptime); setText('stat-uptime', d.uptime);
        if (Array.isArray(d.load) && d.load.length) {
          setText('loadavg', d.load.join(' / ')); setText('stat-load', d.load.join(' '));
        }
        renderCpu(d.cpu);
        renderIo(d.io);

        var m = d.mem;
        if (m && m.total) {
          setText('mem-used', fmtBytes(m.used));
          setText('mem-free', fmtBytes(m.free));
          setText('mem-cache', fmtBytes(m.cached));
          setText('mem-buf', fmtBytes(m.buffers));
          setText('mem-pct', m.percent); setText('mem-real', m.realPercent);
          setBar('bar-mem', m.percent);
          setText('stat-mem', m.percent + '%');
          if ($('swap-pct')) { setText('swap-pct', m.swapPercent); setBar('bar-swap', m.swapPercent); }
        }
        var dk = d.disk;
        if (dk && dk.total) {
          setText('disk-used', fmtBytes(dk.used));
          setText('disk-free', fmtBytes(dk.free));
          setText('disk-pct', dk.percent);
          setBar('bar-disk', dk.percent);
          setText('stat-disk', dk.percent + '%');
        }
        renderNet(d.net);
        setLive(true);
      })
      .catch(function () { setLive(false); });
  }

  function setLive(on) {
    var dot = $('live-dot');
    var body = document.body;
    if (on) { body.classList.remove('off'); if (dot) dot.title = '实时刷新中'; }
    else { body.classList.add('off'); if (dot) dot.title = '刷新中断'; }
  }

  // 首次立即执行（带一次采样），随后每 2s 轮询（采样窗 = 轮询间隔）
  tick();
  setInterval(tick, 2000);
})();
</script>
</body>
</html>
