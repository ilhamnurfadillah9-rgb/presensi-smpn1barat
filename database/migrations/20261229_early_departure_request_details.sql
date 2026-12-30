ALTER TABLE `kepulangan_awal`
    ADD COLUMN `perkiraan_waktu_pulang` TIME DEFAULT NULL AFTER `tanggal`,
    ADD COLUMN `catatan_persetujuan` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `waktu_persetujuan`;
