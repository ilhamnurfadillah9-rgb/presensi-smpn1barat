<?php

declare(strict_types=1);

require_once __DIR__ . '/app/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Metode permintaan tidak diizinkan.');
}

require_authentication();

if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Permintaan logout tidak valid. Muat ulang halaman dan coba lagi.');
}

$_SESSION = [];
$cookieParameters = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires' => time() - 42000,
    'path' => $cookieParameters['path'],
    'domain' => $cookieParameters['domain'],
    'secure' => $cookieParameters['secure'],
    'httponly' => $cookieParameters['httponly'],
    'samesite' => $cookieParameters['samesite'] ?? 'Lax',
]);
session_destroy();

redirect(app_url('login.php?logged_out=1'));
