CREATE TABLE IF NOT EXISTS `riwayat_kelas_siswa` (
    `id_riwayat` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_siswa` INT UNSIGNED NOT NULL,
    `id_kelas` SMALLINT UNSIGNED NOT NULL,
    `tanggal_mulai` DATE DEFAULT NULL,
    `tanggal_selesai` DATE DEFAULT NULL,
    `id_operator` INT UNSIGNED DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id_riwayat`),
    KEY `idx_riwayat_siswa_tanggal` (`id_siswa`, `tanggal_mulai`, `tanggal_selesai`),
    KEY `idx_riwayat_kelas_tanggal` (`id_kelas`, `tanggal_mulai`, `tanggal_selesai`),
    CONSTRAINT `fk_riwayat_kelas_siswa` FOREIGN KEY (`id_siswa`)
        REFERENCES `siswa` (`id_siswa`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_riwayat_kelas_kelas` FOREIGN KEY (`id_kelas`)
        REFERENCES `kelas` (`id_kelas`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_riwayat_kelas_operator` FOREIGN KEY (`id_operator`)
        REFERENCES `users` (`id_user`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `riwayat_kelas_siswa` (`id_siswa`, `id_kelas`, `tanggal_mulai`, `tanggal_selesai`, `id_operator`)
SELECT s.`id_siswa`, s.`id_kelas`, NULL, NULL, NULL
FROM `siswa` AS s
WHERE NOT EXISTS (
    SELECT 1
    FROM `riwayat_kelas_siswa` AS r
    WHERE r.`id_siswa` = s.`id_siswa`
      AND r.`tanggal_selesai` IS NULL
);
