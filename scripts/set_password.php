<?php
/**
 * 404-checker 服务端密码初始化/修改工具 (仅限 CLI 运行)
 * 用法: php scripts/set_password.php "<新密码>"
 * 若不传密码参数，将自动生成 20 位高强度随机密码并写入网站目录之外的 .404-checker-auth/auth.json
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

$webRoot = dirname(__DIR__);
$authDir = dirname($webRoot) . '/.404-checker-auth';
$authFile = $authDir . '/auth.json';

$password = isset($argv[1]) ? trim((string)$argv[1]) : '';
$generated = false;

if ($password === '') {
    $bytes = random_bytes(15);
    $password = rtrim(strtr(base64_encode($bytes), '+/', 'Ab'), '=');
    $generated = true;
}

if (strlen($password) < 6) {
    fwrite(STDERR, "Error: Password must be at least 6 characters long.\n");
    exit(1);
}

if (!is_dir($authDir)) {
    if (!mkdir($authDir, 0700, true)) {
        fwrite(STDERR, "Error: Failed to create directory {$authDir}\n");
        exit(1);
    }
}

$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
$payload = [
    'enabled' => true,
    'password_hash' => $hash,
    'title' => '安全访问验证',
    'subtitle' => '本站点已开启访问控制，请输入访问密码以解锁',
    'updated_at' => date('c'),
];

if (file_put_contents($authFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX) === false) {
    fwrite(STDERR, "Error: Failed to write {$authFile}\n");
    exit(1);
}
@chmod($authFile, 0600);

echo "Auth config saved outside webroot: {$authFile}\n";
if ($generated) {
    echo "Generated strong password: {$password}\n";
} else {
    echo "Password updated successfully.\n";
}
