<?php

declare(strict_types=1);

$localConfigPath = __DIR__ . '/database.local.php';
$localConfig = is_file($localConfigPath) ? require $localConfigPath : [];

if (!is_array($localConfig)) {
    throw new RuntimeException('Konfigurasi database lokal harus mengembalikan array.');
}

$getSetting = static function (string $environmentName, string $configKey, mixed $default = null) use ($localConfig): mixed {
    $environmentValue = getenv($environmentName);

    if ($environmentValue !== false) {
        return $environmentValue;
    }

    return $localConfig[$configKey] ?? $default;
};

$configuration = [
    'host' => $getSetting('PRESENSI_DB_HOST', 'host', '127.0.0.1'),
    'port' => $getSetting('PRESENSI_DB_PORT', 'port', 3306),
    'database' => $getSetting('PRESENSI_DB_NAME', 'database', 'db_presensi_smpn1barat'),
    'username' => $getSetting('PRESENSI_DB_USER', 'username'),
    'password' => $getSetting('PRESENSI_DB_PASSWORD', 'password', ''),
];

foreach (['host', 'database', 'username'] as $requiredKey) {
    if (!is_string($configuration[$requiredKey]) || $configuration[$requiredKey] === '') {
        throw new RuntimeException(
            'Konfigurasi database belum lengkap. Atur ' . $requiredKey . ' di config/database.local.php.'
        );
    }
}

if (!is_numeric($configuration['port']) || (int) $configuration['port'] < 1 || (int) $configuration['port'] > 65535) {
    throw new RuntimeException('Port database tidak valid.');
}

if (!is_string($configuration['password'])) {
    throw new RuntimeException('Password database harus berupa teks.');
}

return [
    'host' => $configuration['host'],
    'port' => (int) $configuration['port'],
    'database' => $configuration['database'],
    'username' => $configuration['username'],
    'password' => $configuration['password'],
];
