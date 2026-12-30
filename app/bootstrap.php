<?php

declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$configuredBasePath = getenv('PRESENSI_APP_BASE_PATH');
if (is_string($configuredBasePath) && trim($configuredBasePath) !== '') {
    $trimmedBase = trim(str_replace('\\', '/', $configuredBasePath));
    $scriptDirectory = $trimmedBase === '/' ? '' : '/' . trim($trimmedBase, '/');
} else {
    $scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $scriptDirectory = rtrim(str_replace('\\', '/', dirname($scriptPath)), '/');

    if (basename($scriptDirectory) === 'pages') {
        $scriptDirectory = rtrim(str_replace('\\', '/', dirname($scriptDirectory)), '/');
    }
}

define('APP_BASE_PATH', $scriptDirectory === '' ? '' : $scriptDirectory);
define('APP_NAME', 'Sistem Informasi Presensi Siswa SMPN 1 Barat');

function app_url(string $path = ''): string
{
    return APP_BASE_PATH . '/' . ltrim($path, '/');
}

function redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$sessionPath = APP_BASE_PATH === '' ? '/' : APP_BASE_PATH . '/';
$rememberSession = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['remember_me'] ?? null) === '1';
$sessionLifetime = $rememberSession ? 30 * 24 * 60 * 60 : 0;
session_name('PRESENSI_SMPN1BARAT');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.gc_maxlifetime', (string) (30 * 24 * 60 * 60));
session_set_cookie_params([
    'lifetime' => $sessionLifetime,
    'path' => $sessionPath,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
header('Cache-Control: no-store, private');
