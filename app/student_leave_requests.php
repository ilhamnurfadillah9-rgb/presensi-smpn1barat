<?php

declare(strict_types=1);

function student_leave_env(string $name): ?string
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

function student_leave_is_ephemeral_environment(): bool
{
    $forcedFlag = student_leave_env('PRESENSI_EPHEMERAL_FS');
    if ($forcedFlag === '1' || strtolower((string) $forcedFlag) === 'true') {
        return true;
    }
    if ($forcedFlag === '0' || strtolower((string) $forcedFlag) === 'false') {
        return false;
    }

    // Hosting PaaS (seperti EthioDeploy) menyediakan DATABASE_URL dan filesystem sementara.
    return student_leave_env('DATABASE_URL') !== null
        && student_leave_env('PRESENSI_UPLOAD_DIR') === null;
}

function student_leave_upload_allowed(): bool
{
    if (!student_leave_is_ephemeral_environment()) {
        return true;
    }

    return student_leave_env('PRESENSI_ALLOW_EPHEMERAL_UPLOADS') === '1';
}

function student_leave_upload_notice(): ?string
{
    if (!student_leave_is_ephemeral_environment()) {
        return null;
    }

    if (student_leave_upload_allowed()) {
        return 'Peringatan hosting: server menggunakan penyimpanan sementara. Berkas lampiran dapat hilang saat container dimulai ulang atau di-deploy ulang; serahkan bukti fisik ke petugas bila diperlukan.';
    }

    return 'Lampiran berkas dinonaktifkan pada server hosting ini karena filesystem bersifat sementara (menghindari kehilangan bukti). Anda tetap dapat mengirim pengajuan tanpa lampiran dan menyerahkan bukti fisik ke petugas sekolah.';
}

function student_leave_upload_directory(): string
{
    $configured = student_leave_env('PRESENSI_UPLOAD_DIR');
    if ($configured !== null && trim($configured) !== '') {
        return rtrim(trim($configured), '/\\');
    }

    if (student_leave_is_ephemeral_environment()) {
        return rtrim(sys_get_temp_dir(), '/\\')
            . DIRECTORY_SEPARATOR . 'presensi-private'
            . DIRECTORY_SEPARATOR . 'uploads'
            . DIRECTORY_SEPARATOR . 'izin';
    }

    return dirname(__DIR__, 3)
        . DIRECTORY_SEPARATOR . 'presensi-private'
        . DIRECTORY_SEPARATOR . 'uploads'
        . DIRECTORY_SEPARATOR . 'izin';
}

function student_leave_proof_is_available(?string $relativePath): bool
{
    return is_string($relativePath)
        && $relativePath !== ''
        && student_leave_proof_absolute_path($relativePath) !== null;
}

function student_leave_validate_dates(string $startDate, string $endDate): void
{
    foreach ([$startDate, $endDate] as $dateValue) {
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $dateValue) !== 1) {
            throw new RuntimeException('Tanggal pengajuan tidak valid.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $dateValue) {
            throw new RuntimeException('Tanggal pengajuan tidak valid.');
        }
    }

    if ($endDate < $startDate) {
        throw new RuntimeException('Tanggal selesai tidak boleh lebih awal daripada tanggal mulai.');
    }
}

function student_leave_store_proof(?array $upload): ?string
{
    if ($upload === null) {
        return null;
    }

    $error = $upload['error'] ?? null;
    if (!is_int($error)) {
        throw new RuntimeException('Informasi berkas pendukung tidak valid.');
    }
    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (!student_leave_upload_allowed()) {
        throw new RuntimeException(
            'Penyimpanan berkas permanen belum dikonfigurasi pada server hosting ini. '
            . 'Kirim pengajuan tanpa lampiran dan serahkan bukti fisik kepada petugas sekolah.'
        );
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Unggah berkas gagal. Periksa ukuran berkas dan coba kembali.');
    }

    $temporaryPath = $upload['tmp_name'] ?? null;
    if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException('Berkas unggahan tidak valid.');
    }

    $fileSize = filesize($temporaryPath);
    if ($fileSize === false || $fileSize < 1 || $fileSize > 5 * 1024 * 1024) {
        throw new RuntimeException('Ukuran berkas pendukung harus lebih dari 0 dan maksimal 5 MB.');
    }
    if (!class_exists(finfo::class)) {
        throw new RuntimeException('Validasi tipe berkas tidak tersedia pada server.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($temporaryPath);
    $extensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    if (!is_string($mimeType) || !isset($extensions[$mimeType])) {
        throw new RuntimeException('Format berkas harus PDF, JPG/JPEG, atau PNG.');
    }

    $directory = student_leave_upload_directory();
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Direktori privat untuk berkas pengajuan tidak dapat disiapkan.');
    }
    $realDirectory = realpath($directory);
    if ($realDirectory === false || !is_writable($realDirectory)) {
        throw new RuntimeException('Direktori privat untuk berkas pengajuan tidak dapat ditulis.');
    }

    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $realDocumentRoot = is_string($documentRoot) && $documentRoot !== '' ? realpath($documentRoot) : false;
    if ($realDocumentRoot !== false) {
        $root = rtrim(str_replace('\\', '/', $realDocumentRoot), '/');
        $target = str_replace('\\', '/', $realDirectory);
        if (strcasecmp($target, $root) === 0 || strncasecmp($target, $root . '/', strlen($root) + 1) === 0) {
            throw new RuntimeException('Berkas pengajuan harus disimpan di luar document root.');
        }
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
    $destination = $realDirectory . DIRECTORY_SEPARATOR . $fileName;
    if (!move_uploaded_file($temporaryPath, $destination)) {
        throw new RuntimeException('Berkas pendukung tidak dapat disimpan.');
    }

    return 'izin/' . $fileName;
}

function student_leave_proof_absolute_path(string $relativePath): ?string
{
    if (preg_match('/\Aizin\/[a-f0-9]{32}\.(?:pdf|jpg|png)\z/', $relativePath) !== 1) {
        return null;
    }

    $directory = realpath(student_leave_upload_directory());
    if ($directory === false) {
        return null;
    }
    $path = realpath($directory . DIRECTORY_SEPARATOR . basename($relativePath));
    if ($path === false || !is_file($path) || !is_readable($path)) {
        return null;
    }

    $prefix = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strncmp($path, $prefix, strlen($prefix)) !== 0) {
        return null;
    }

    return $path;
}

function student_leave_remove_proof(string $relativePath): void
{
    $path = student_leave_proof_absolute_path($relativePath);
    if ($path !== null && !unlink($path)) {
        error_log('Student leave request upload cleanup failed: ' . basename($path));
    }
}

function student_leave_create(
    PDO $pdo,
    int $userId,
    string $kind,
    string $startDate,
    string $endDate,
    string $reason,
    ?array $upload
): int {
    if (!in_array($kind, ['Izin', 'Sakit'], true)) {
        throw new RuntimeException('Jenis pengajuan harus Izin atau Sakit.');
    }
    student_leave_validate_dates($startDate, $endDate);
    $reason = trim($reason);
    if (preg_match('/\A.{1,2000}\z/us', $reason) !== 1) {
        throw new RuntimeException('Alasan wajib diisi dan maksimal 2.000 karakter.');
    }

    $storedFile = student_leave_store_proof($upload);
    try {
        $pdo->beginTransaction();
        $studentQuery = $pdo->prepare(
            'SELECT s.id_siswa FROM siswa AS s '
            . 'INNER JOIN users AS u ON u.id_user = s.id_user '
            . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
            . 'WHERE s.id_user = :user_id AND u.is_active = 1 '
            . 'AND s.status_siswa = :student_status AND r.kode_role = :student_role '
            . 'LIMIT 1 FOR UPDATE'
        );
        $studentQuery->execute([
            'user_id' => $userId,
            'student_status' => 'Aktif',
            'student_role' => 'siswa',
        ]);
        $studentIdValue = $studentQuery->fetchColumn();
        if ($studentIdValue === false) {
            throw new RuntimeException('Data siswa aktif tidak terhubung dengan akun ini.');
        }
        $studentId = (int) $studentIdValue;

        $overlapQuery = $pdo->prepare(
            'SELECT id_pengajuan FROM pengajuan_izin '
            . 'WHERE id_siswa = :student_id AND status_pengajuan IN (:pending_status, :approved_status) '
            . 'AND tanggal_mulai <= :requested_end AND tanggal_selesai >= :requested_start '
            . 'LIMIT 1 FOR UPDATE'
        );
        $overlapQuery->execute([
            'student_id' => $studentId,
            'pending_status' => 'Menunggu',
            'approved_status' => 'Disetujui',
            'requested_end' => $endDate,
            'requested_start' => $startDate,
        ]);
        if ($overlapQuery->fetchColumn() !== false) {
            throw new RuntimeException(
                'Sudah ada pengajuan Menunggu atau Disetujui yang bertumpang tindih dengan tanggal tersebut.'
            );
        }

        $insert = $pdo->prepare(
            'INSERT INTO pengajuan_izin '
            . '(id_siswa, jenis_pengajuan, tanggal_mulai, tanggal_selesai, alasan, bukti_file, status_pengajuan) '
            . 'VALUES (:student_id, :kind, :start_date, :end_date, :reason, :proof_file, :initial_status)'
        );
        $insert->execute([
            'student_id' => $studentId,
            'kind' => $kind,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'reason' => $reason,
            'proof_file' => $storedFile,
            'initial_status' => 'Menunggu',
        ]);
        $requestId = (int) $pdo->lastInsertId();
        $pdo->commit();

        return $requestId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($storedFile !== null) {
            student_leave_remove_proof($storedFile);
        }
        throw $exception;
    }
}
