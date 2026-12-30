<?php

declare(strict_types=1);

function database_connection(): PDO
{
    static $connection;

    if ($connection instanceof PDO) {
        return $connection;
    }

    $configuration = require dirname(__DIR__) . '/config/database.php';
    $charset = $configuration['charset'] ?? 'utf8mb4';
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $configuration['host'],
        $configuration['port'],
        $configuration['database'],
        $charset
    );

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $sslCa = $configuration['ssl_ca'] ?? null;
    $sslMode = $configuration['ssl_mode'] ?? null;
    $sslCaAttr = defined('Pdo\\Mysql::ATTR_SSL_CA') ? constant('Pdo\\Mysql::ATTR_SSL_CA') : PDO::MYSQL_ATTR_SSL_CA;
    $sslVerifyAttr = defined('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
        ? constant('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
        : PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;

    if (is_string($sslCa) && $sslCa !== '' && is_file($sslCa)) {
        $options[$sslCaAttr] = $sslCa;
        $options[$sslVerifyAttr] = $sslMode !== 'REQUIRED';
    } elseif ($sslMode === 'REQUIRED') {
        $options[$sslVerifyAttr] = false;
    }

    $connection = new PDO($dsn, $configuration['username'], $configuration['password'], $options);
    $connection->exec("SET time_zone = '+07:00'");

    return $connection;
}
