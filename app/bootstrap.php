<?php

declare(strict_types=1);

require_once __DIR__ . '/ui_icons.php';

date_default_timezone_set('Asia/Jakarta');

function app_env(string $name): ?string
{
    $value = getenv($name);
    if (is_string($value) && $value !== '') {
        return $value;
    }
    if (isset($_ENV[$name]) && is_string($_ENV[$name]) && $_ENV[$name] !== '') {
        return $_ENV[$name];
    }
    if (isset($_SERVER[$name]) && is_string($_SERVER[$name]) && $_SERVER[$name] !== '') {
        return $_SERVER[$name];
    }

    return null;
}

function app_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
    if (is_string($forwardedProto) && $forwardedProto !== '') {
        $firstProto = strtolower(trim(explode(',', $forwardedProto)[0]));
        if ($firstProto === 'https') {
            return true;
        }
    }

    $forwardedSsl = $_SERVER['HTTP_X_FORWARDED_SSL'] ?? '';
    if (is_string($forwardedSsl) && strtolower(trim($forwardedSsl)) === 'on') {
        return true;
    }

    $frontEndHttps = $_SERVER['HTTP_FRONT_END_HTTPS'] ?? '';
    if (is_string($frontEndHttps) && strtolower(trim($frontEndHttps)) === 'on') {
        return true;
    }

    return (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

$configuredBasePath = app_env('PRESENSI_APP_BASE_PATH');
if ($configuredBasePath !== null && trim($configuredBasePath) !== '') {
    $trimmedBase = trim(str_replace('\\', '/', $configuredBasePath));
    $scriptDirectory = ($trimmedBase === '/' || $trimmedBase === '.') ? '' : '/' . trim($trimmedBase, '/');
} else {
    $scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $scriptDirectory = rtrim(str_replace('\\', '/', dirname($scriptPath)), '/');

    if ($scriptDirectory === '.' || $scriptDirectory === '\\') {
        $scriptDirectory = '';
    }

    if (basename($scriptDirectory) === 'pages') {
        $scriptDirectory = rtrim(str_replace('\\', '/', dirname($scriptDirectory)), '/');
        if ($scriptDirectory === '.' || $scriptDirectory === '\\') {
            $scriptDirectory = '';
        }
    }
}

define('APP_BASE_PATH', $scriptDirectory === '' ? '' : $scriptDirectory);
define('APP_NAME', 'Sistem Informasi Presensi Siswa SMPN 1 Barat');

function app_url(string $path = ''): string
{
    return APP_BASE_PATH . '/' . ltrim($path, '/');
}

function asset_url(string $path): string
{
    static $versions = [];

    $normalized = ltrim(str_replace('\\', '/', $path), '/');
    $url = app_url($normalized);

    if (!array_key_exists($normalized, $versions)) {
        $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized);
        $hash = is_file($fullPath) ? @md5_file($fullPath) : false;
        $versions[$normalized] = is_string($hash) && $hash !== '' ? substr($hash, 0, 12) : null;
    }

    $version = $versions[$normalized];

    return $version === null ? $url : $url . '?v=' . $version;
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
    'secure' => app_is_https(),
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
header('Cache-Control: no-store, private');
