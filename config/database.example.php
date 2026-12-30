<?php

declare(strict_types=1);

/**
 * Contoh konfigurasi database lokal / hosting.
 *
 * Salin file ini menjadi `config/database.local.php`, lalu sesuaikan nilai
 * kredensial dengan database MySQL/MariaDB Anda.
 * File `config/database.local.php` sudah diabaikan oleh `.gitignore`.
 *
 * Sebagai alternatif yang lebih aman di server produksi, atur environment
 * variable berikut pada server hosting:
 * - PRESENSI_DB_HOST
 * - PRESENSI_DB_PORT
 * - PRESENSI_DB_NAME
 * - PRESENSI_DB_USER
 * - PRESENSI_DB_PASSWORD
 */

return [
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'nama_database_anda',
    'username' => 'user_database_anda',
    'password' => '',
];
