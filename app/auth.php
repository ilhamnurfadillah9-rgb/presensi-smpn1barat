<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function role_home_url(string $roleCode): ?string
{
    $rolePages = [
        'operator' => 'pages/operator.php',
        'guru_mapel' => 'pages/guru-mapel.php',
        'guru_piket' => 'pages/guru-piket.php',
        'wali_kelas' => 'pages/wali-kelas.php',
        'guru_bk' => 'pages/guru-bk.php',
        'waka_kesiswaan' => 'pages/waka-kesiswaan.php',
        'kepala_sekolah' => 'pages/kepala-sekolah.php',
        'siswa' => 'pages/siswa.php',
    ];

    return isset($rolePages[$roleCode]) ? app_url($rolePages[$roleCode]) : null;
}

function current_user(): ?array
{
    $user = $_SESSION['auth_user'] ?? null;

    if (
        !is_array($user)
        || !isset($user['id_user'], $user['username'], $user['id_role'], $user['role_code'], $user['role_name'])
        || !is_int($user['id_user'])
        || !is_int($user['id_role'])
        || !is_string($user['username'])
        || !is_string($user['role_code'])
        || !is_string($user['role_name'])
        || role_home_url($user['role_code']) === null
    ) {
        unset($_SESSION['auth_user']);
        return null;
    }

    return $user;
}

function is_authenticated(): bool
{
    return current_user() !== null;
}

function require_authentication(): array
{
    $user = current_user();

    if ($user === null) {
        redirect(app_url('login.php'));
    }

    return $user;
}

function require_role(string $roleCode): array
{
    $user = require_authentication();

    if (!hash_equals($roleCode, $user['role_code'])) {
        http_response_code(403);
        echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
        echo '<p>Akun ini tidak memiliki akses ke halaman tersebut.</p>';
        echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
        exit;
    }

    return $user;
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_token_is_valid(mixed $submittedToken): bool
{
    return is_string($submittedToken)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $submittedToken);
}
