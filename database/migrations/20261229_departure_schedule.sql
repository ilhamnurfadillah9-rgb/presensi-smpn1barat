CREATE TABLE IF NOT EXISTS `jadwal_kepulangan_sekolah` (
    `hari` ENUM('Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu') NOT NULL,
    `jam_pulang` TIME NOT NULL,
    `is_aktif` TINYINT(1) NOT NULL DEFAULT 1,
    `id_pengubah` INT UNSIGNED DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`hari`),
    CONSTRAINT `fk_jadwal_kepulangan_pengubah` FOREIGN KEY (`id_pengubah`)
        REFERENCES `users` (`id_user`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
