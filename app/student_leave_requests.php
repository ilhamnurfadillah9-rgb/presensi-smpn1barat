<?php

declare(strict_types=1);

function student_leave_upload_directory(): string
{
    $configured = getenv('PRESENSI_UPLOAD_DIR');
    if (is_string($configured) && trim($configured) !== '') {
        return rtrim(trim($configured), '/\\');
    }

    return dirname(__DIR__, 3)
        . DIRECTORY_SEPARATOR . 'presensi-private'
        . DIRECTORY_SEPARATOR . 'uploads'
        . DIRECTORY_SEPARATOR . 'izin';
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
