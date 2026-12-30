<?php

declare(strict_types=1);

$readEnv = static function (string $name): ?string {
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
};

$normalizeSslMode = static function (?string $mode): ?string {
    if ($mode === null || trim($mode) === '') {
        return null;
    }

    $normalized = strtoupper(trim($mode));
    $allowed = ['DISABLED', 'PREFERRED', 'REQUIRED', 'VERIFY_CA', 'VERIFY_IDENTITY'];

    return in_array($normalized, $allowed, true) ? $normalized : null;
};

$localConfigPath = __DIR__ . '/database.local.php';
$localConfig = is_file($localConfigPath) ? require $localConfigPath : [];

if (!is_array($localConfig)) {
    throw new RuntimeException('Konfigurasi database lokal harus mengembalikan array.');
}

$databaseUrl = $readEnv('DATABASE_URL');
$sslCa = $readEnv('PRESENSI_DB_SSL_CA') ?? ($localConfig['ssl_ca'] ?? null);
$sslMode = $normalizeSslMode($readEnv('PRESENSI_DB_SSL_MODE') ?? ($localConfig['ssl_mode'] ?? null));
$charset = 'utf8mb4';
$source = 'local';

if ($databaseUrl !== null) {
    $parsed = parse_url($databaseUrl);
    if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])) {
        throw new RuntimeException('Format environment variable DATABASE_URL tidak valid.');
    }

    $scheme = strtolower((string) $parsed['scheme']);
    if (!in_array($scheme, ['mysql', 'mariadb'], true)) {
        throw new RuntimeException('Skema DATABASE_URL harus mysql:// atau mariadb://.');
    }

    $queryParams = [];
    if (isset($parsed['query']) && is_string($parsed['query'])) {
        parse_str($parsed['query'], $queryParams);
    }

    $urlDatabase = isset($parsed['path']) ? ltrim(rawurldecode((string) $parsed['path']), '/') : '';
    $urlSslMode = $queryParams['ssl-mode'] ?? ($queryParams['sslmode'] ?? null);
    if (is_string($urlSslMode) && $sslMode === null) {
        $sslMode = $normalizeSslMode($urlSslMode);
    }

    $urlCharset = $queryParams['charset'] ?? null;
    if (is_string($urlCharset) && in_array(strtolower($urlCharset), ['utf8mb4', 'utf8'], true)) {
        $charset = strtolower($urlCharset);
    }

    $configuration = [
        'host' => (string) $parsed['host'],
        'port' => isset($parsed['port']) ? (int) $parsed['port'] : 3306,
        'database' => $urlDatabase,
        'username' => isset($parsed['user']) ? rawurldecode((string) $parsed['user']) : '',
        'password' => isset($parsed['pass']) ? rawurldecode((string) $parsed['pass']) : '',
    ];
    $source = 'database_url';
} else {
    $getSetting = static function (string $environmentName, string $configKey, mixed $default = null) use ($localConfig, $readEnv): mixed {
        $environmentValue = $readEnv($environmentName);

        if ($environmentValue !== null) {
            return $environmentValue;
        }

        return $localConfig[$configKey] ?? $default;
    };

    $hasEnvOverride = $readEnv('PRESENSI_DB_HOST') !== null
        || $readEnv('PRESENSI_DB_NAME') !== null
        || $readEnv('PRESENSI_DB_USER') !== null;

    $configuration = [
        'host' => $getSetting('PRESENSI_DB_HOST', 'host', '127.0.0.1'),
        'port' => $getSetting('PRESENSI_DB_PORT', 'port', 3306),
        'database' => $getSetting('PRESENSI_DB_NAME', 'database', 'db_presensi_smpn1barat'),
        'username' => $getSetting('PRESENSI_DB_USER', 'username'),
        'password' => $getSetting('PRESENSI_DB_PASSWORD', 'password', ''),
    ];
    $source = $hasEnvOverride ? 'env' : 'local';
}

foreach (['host', 'database', 'username'] as $requiredKey) {
    if (!is_string($configuration[$requiredKey]) || $configuration[$requiredKey] === '') {
        throw new RuntimeException(
            'Konfigurasi database belum lengkap. Atur DATABASE_URL pada hosting atau '
            . $requiredKey . ' di config/database.local.php.'
        );
    }
}

if (!is_numeric($configuration['port']) || (int) $configuration['port'] < 1 || (int) $configuration['port'] > 65535) {
    throw new RuntimeException('Port database tidak valid.');
}

if (!is_string($configuration['password'])) {
    throw new RuntimeException('Password database harus berupa teks.');
}

if ($sslCa !== null && (!is_string($sslCa) || $sslCa === '')) {
    $sslCa = null;
}

return [
    'host' => $configuration['host'],
    'port' => (int) $configuration['port'],
    'database' => $configuration['database'],
    'username' => $configuration['username'],
    'password' => $configuration['password'],
    'charset' => $charset,
    'ssl_mode' => $sslMode,
    'ssl_ca' => $sslCa,
    'source' => $source,
];
