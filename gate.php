<?php
/**
 * 404-checker 服务端鉴权网关 (PHP 7.4+ 兼容)
 * - 密码哈希存储于网站根目录之外 (dirname(__DIR__) . '/.404-checker-auth/auth.json')
 * - 使用 password_verify() (bcrypt/argon2id) 校验，绝不下发任何哈希或明文
 * - 内置基于 IP 的防爆破限速 (15 分钟内最多失败 5 次)
 * - 受保护的 targets.json / targets.local.json 仅在服务端 Session 验证通过后返回
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

// ================= 配置路径（网站根目录之外） =================
$authDir = dirname(__DIR__) . '/.404-checker-auth';
$envConfigFile = getenv('AUTH_CONFIG_FILE');
$authConfigFile = ($envConfigFile !== false && $envConfigFile !== '')
    ? $envConfigFile
    : ($authDir . '/auth.json');
$rateLimitFile = is_dir($authDir) && is_writable($authDir)
    ? ($authDir . '/ratelimit.json')
    : (rtrim(sys_get_temp_dir(), '/\\') . '/404_checker_ratelimit_' . md5(__DIR__) . '.json');

const SESSION_TTL_SECONDS = 604800; // 7 天
const RATE_LIMIT_WINDOW = 900;      // 15 分钟
const RATE_LIMIT_MAX_ATTEMPTS = 5;  // 最大连续失败次数

// ================= Session 初始化 =================
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

session_name('CHECKER404_SESS');
session_set_cookie_params([
    'lifetime' => SESSION_TTL_SECONDS,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ================= 工具函数 =================

function load_auth_config(string $path): array
{
    $default = [
        'enabled' => true, // Fail-closed: 未配置时默认锁定，防止意外裸奔
        'password_hash' => '',
        'title' => '安全访问验证',
        'subtitle' => '本站点已开启访问控制，请输入访问密码以解锁',
        'configured' => false,
    ];

    if (!is_file($path) || !is_readable($path)) {
        return $default;
    }

    $raw = @file_get_contents($path);
    if ($raw === false) {
        return $default;
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return $default;
    }

    $enabled = isset($data['enabled']) ? (bool)$data['enabled'] : true;
    $hash = isset($data['password_hash']) ? trim((string)$data['password_hash']) : '';

    return [
        'enabled' => $enabled,
        'password_hash' => $hash,
        'title' => !empty($data['title']) ? (string)$data['title'] : $default['title'],
        'subtitle' => !empty($data['subtitle']) ? (string)$data['subtitle'] : $default['subtitle'],
        'configured' => ($hash !== ''),
    ];
}

function is_authenticated(array $authConfig): bool
{
    if (!$authConfig['enabled']) {
        return true;
    }
    if (empty($_SESSION['404_checker_auth']) || $_SESSION['404_checker_auth'] !== true) {
        return false;
    }
    $authAt = isset($_SESSION['404_checker_auth_at']) ? (int)$_SESSION['404_checker_auth_at'] : 0;
    if ($authAt <= 0 || (time() - $authAt) > SESSION_TTL_SECONDS) {
        $_SESSION = [];
        return false;
    }
    return true;
}

function get_client_ip_key(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return hash('sha256', $ip . '|' . __DIR__);
}

function check_rate_limit(string $file, string $key): array
{
    $now = time();
    $records = [];
    if (is_file($file) && is_readable($file)) {
        $decoded = json_decode((string)@file_get_contents($file), true);
        if (is_array($decoded)) {
            $records = $decoded;
        }
    }

    // 清理过期记录
    foreach ($records as $k => $rec) {
        if (!is_array($rec) || ($now - (int)($rec['first_at'] ?? 0)) > RATE_LIMIT_WINDOW) {
            unset($records[$k]);
        }
    }

    $entry = $records[$key] ?? ['count' => 0, 'first_at' => $now];
    $remainingWindow = max(1, RATE_LIMIT_WINDOW - ($now - (int)$entry['first_at']));
    $blocked = ((int)$entry['count'] >= RATE_LIMIT_MAX_ATTEMPTS);

    return [
        'blocked' => $blocked,
        'retry_after' => $blocked ? $remainingWindow : 0,
        'records' => $records,
    ];
}

function save_rate_limit(string $file, array $records): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    @file_put_contents($file, json_encode($records), LOCK_EX);
    @chmod($file, 0600);
}

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// ================= 路由分发 =================
$authConfig = load_auth_config($authConfigFile);
$action = isset($_GET['action']) ? (string)$_GET['action'] : 'status';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

switch ($action) {
    case 'status':
        json_response([
            'enabled' => $authConfig['enabled'],
            'authenticated' => is_authenticated($authConfig),
            'title' => $authConfig['title'],
            'subtitle' => $authConfig['subtitle'],
        ]);

    case 'login':
        if ($method !== 'POST') {
            json_response(['ok' => false, 'error' => 'Method Not Allowed'], 405);
        }

        if (!$authConfig['enabled']) {
            json_response(['ok' => true]);
        }

        if (!$authConfig['configured']) {
            json_response([
                'ok' => false,
                'error' => '⚠️ 服务端尚未配置密码哈希，请管理员先运行 set_password.php 初始化'
            ], 503);
        }

        $ipKey = get_client_ip_key();
        $rl = check_rate_limit($rateLimitFile, $ipKey);
        if ($rl['blocked']) {
            $mins = (int)ceil($rl['retry_after'] / 60);
            json_response([
                'ok' => false,
                'error' => "⏳ 错误次数过多，已触发防爆破保护，请约 {$mins} 分钟后再试"
            ], 429);
        }

        $rawBody = file_get_contents('php://input');
        $body = json_decode((string)$rawBody, true);
        $password = '';
        if (is_array($body) && isset($body['password'])) {
            $password = trim((string)$body['password']);
        } elseif (isset($_POST['password'])) {
            $password = trim((string)$_POST['password']);
        }

        if ($password === '') {
            json_response(['ok' => false, 'error' => '请输入站点访问密码'], 400);
        }

        if (password_verify($password, $authConfig['password_hash'])) {
            // 登录成功：清除限速记录并轮换 Session ID
            $records = $rl['records'];
            unset($records[$ipKey]);
            save_rate_limit($rateLimitFile, $records);

            session_regenerate_id(true);
            $_SESSION['404_checker_auth'] = true;
            $_SESSION['404_checker_auth_at'] = time();

            json_response(['ok' => true]);
        }

        // 登录失败：记录限速并增加恒定延迟
        $records = $rl['records'];
        $now = time();
        if (!isset($records[$ipKey])) {
            $records[$ipKey] = ['count' => 1, 'first_at' => $now];
        } else {
            $records[$ipKey]['count'] = (int)$records[$ipKey]['count'] + 1;
        }
        save_rate_limit($rateLimitFile, $records);
        usleep(250000); // 250ms 延迟

        $left = max(0, RATE_LIMIT_MAX_ATTEMPTS - (int)$records[$ipKey]['count']);
        $msg = $left > 0
            ? "❌ 密码错误，还可尝试 {$left} 次"
            : '⏳ 密码错误次数已达上限，请 15 分钟后再试';
        json_response(['ok' => false, 'error' => $msg], 401);

    case 'logout':
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                (bool)$params['secure'],
                (bool)$params['httponly']
            );
        }
        session_destroy();
        json_response(['ok' => true]);

    case 'targets':
        if (!is_authenticated($authConfig)) {
            json_response(['error' => 'Unauthorized'], 401);
        }

        $type = isset($_GET['type']) ? (string)$_GET['type'] : 'public';
        if ($type === 'public') {
            $targetFile = __DIR__ . '/targets.json';
            if (!is_file($targetFile) || !is_readable($targetFile)) {
                json_response(['error' => 'targets.json not found'], 404);
            }
            readfile($targetFile);
            exit;
        } elseif ($type === 'local') {
            $targetFile = __DIR__ . '/targets.local.json';
            if (!is_file($targetFile) || !is_readable($targetFile)) {
                json_response(['targets' => []]);
            }
            readfile($targetFile);
            exit;
        } else {
            json_response(['error' => 'Invalid target type'], 400);
        }

    case 'asset':
        // 受保护静态资源：仅登录后下发 (目前仅 js/app.js)
        if (!is_authenticated($authConfig)) {
            json_response(['error' => 'Unauthorized'], 401);
        }
        $assetFile = __DIR__ . '/js/app.js';
        if (!is_file($assetFile) || !is_readable($assetFile)) {
            json_response(['error' => 'Asset not found'], 404);
        }
        header('Content-Type: application/javascript; charset=utf-8');
        readfile($assetFile);
        exit;

    default:
        json_response(['error' => 'Unknown action'], 400);
}
