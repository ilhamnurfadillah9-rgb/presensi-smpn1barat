<?php

declare(strict_types=1);

function early_departure_validate_date(string $dateValue, DateTimeImmutable $now): void
{
    if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $dateValue) !== 1) {
        throw new RuntimeException('Tanggal kepulangan awal tidak valid.');
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue, $now->getTimezone());
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d') !== $dateValue) {
        throw new RuntimeException('Tanggal kepulangan awal tidak valid.');
    }
    if ($dateValue < $now->format('Y-m-d')) {
        throw new RuntimeException('Tanggal pengajuan tidak boleh berada di masa lalu.');
    }
}

function early_departure_create(
    PDO $pdo,
    int $userId,
    string $date,
    string $estimatedTime,
    string $reason,
    DateTimeImmutable $now
): int {
    early_departure_validate_date($date, $now);
    if (preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $estimatedTime) !== 1) {
        throw new RuntimeException('Perkiraan waktu pulang tidak valid.');
    }
    $reason = trim($reason);
    if (preg_match('/\A.{1,2000}\z/us', $reason) !== 1) {
        throw new RuntimeException('Alasan wajib diisi dan maksimal 2.000 karakter.');
    }

    $pdo->beginTransaction();
    try {
        $studentQuery = $pdo->prepare(
            'SELECT s.id_siswa FROM siswa AS s '
            . 'INNER JOIN users AS u ON u.id_user = s.id_user '
            . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
            . 'WHERE s.id_user = :user_id AND s.status_siswa = :student_status '
            . 'AND u.is_active = 1 AND r.kode_role = :student_role LIMIT 1 FOR UPDATE'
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

        $existingQuery = $pdo->prepare(
            'SELECT id_pulang_awal FROM kepulangan_awal '
            . 'WHERE id_siswa = :student_id AND tanggal = :request_date '
            . 'AND status IN (:pending_status, :approved_status) '
            . 'ORDER BY id_pulang_awal LIMIT 1 FOR UPDATE'
        );
        $existingQuery->execute([
            'student_id' => $studentId,
            'request_date' => $date,
            'pending_status' => 'Menunggu',
            'approved_status' => 'Disetujui',
        ]);
        if ($existingQuery->fetchColumn() !== false) {
            throw new RuntimeException(
                'Sudah ada pengajuan kepulangan awal Menunggu atau Disetujui untuk tanggal tersebut.'
            );
        }

        $insert = $pdo->prepare(
            'INSERT INTO kepulangan_awal '
            . '(id_siswa, tanggal, perkiraan_waktu_pulang, alasan, status) '
            . 'VALUES (:student_id, :request_date, :estimated_time, :reason, :initial_status)'
        );
        $insert->execute([
            'student_id' => $studentId,
            'request_date' => $date,
            'estimated_time' => $estimatedTime . ':00',
            'reason' => $reason,
            'initial_status' => 'Menunggu',
        ]);
        $requestId = (int) $pdo->lastInsertId();
        $pdo->commit();

        return $requestId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function early_departure_decide(
    PDO $pdo,
    int $requestId,
    string $decision,
    string $note,
    int $userId,
    string $roleCode,
    int $employeeId,
    DateTimeImmutable $decidedAt
): void {
    if (!in_array($roleCode, ['operator', 'guru_piket'], true)) {
        throw new RuntimeException('Role ini tidak memiliki kewenangan memproses kepulangan awal.');
    }
    if (!in_array($decision, ['Disetujui', 'Ditolak'], true)) {
        throw new RuntimeException('Keputusan kepulangan awal tidak valid.');
    }
    $note = trim($note);
    if (($decision === 'Ditolak' && preg_match('/\A.{1,255}\z/us', $note) !== 1)
        || ($decision === 'Disetujui' && preg_match('/\A.{0,255}\z/us', $note) !== 1)) {
        throw new RuntimeException(
            $decision === 'Ditolak'
                ? 'Alasan penolakan wajib diisi dan maksimal 255 karakter.'
                : 'Catatan persetujuan maksimal 255 karakter.'
        );
    }

    $pdo->beginTransaction();
    try {
        $actorQuery = $pdo->prepare(
            'SELECT p.id_pegawai FROM users AS u '
            . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
            . 'INNER JOIN pegawai AS p ON p.id_user = u.id_user '
            . 'WHERE u.id_user = :user_id AND u.is_active = 1 '
            . 'AND r.kode_role = :role_code AND p.id_pegawai = :employee_id LIMIT 1 FOR UPDATE'
        );
        $actorQuery->execute([
            'user_id' => $userId,
            'role_code' => $roleCode,
            'employee_id' => $employeeId,
        ]);
        if ($actorQuery->fetchColumn() === false) {
            throw new RuntimeException('Akun petugas tidak aktif atau tidak memiliki kewenangan.');
        }

        $requestQuery = $pdo->prepare(
            'SELECT id_pulang_awal, id_siswa, tanggal, status, id_kepulangan '
            . 'FROM kepulangan_awal WHERE id_pulang_awal = :request_id LIMIT 1 FOR UPDATE'
        );
        $requestQuery->execute(['request_id' => $requestId]);
        $request = $requestQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($request)) {
            throw new RuntimeException('Pengajuan kepulangan awal tidak ditemukan.');
        }
        if ($request['status'] !== 'Menunggu' || $request['id_kepulangan'] !== null) {
            throw new RuntimeException('Pengajuan ini sudah diproses atau sudah terhubung dengan kepulangan.');
        }

        if ($decision === 'Disetujui') {
            $departureQuery = $pdo->prepare(
                'SELECT id_kepulangan FROM presensi_kepulangan '
                . 'WHERE id_siswa = :student_id AND tanggal = :departure_date LIMIT 1 FOR UPDATE'
            );
            $departureQuery->execute([
                'student_id' => (int) $request['id_siswa'],
                'departure_date' => $request['tanggal'],
            ]);
            if ($departureQuery->fetchColumn() !== false) {
                throw new RuntimeException(
                    'Kepulangan siswa pada tanggal ini sudah tercatat; pengajuan tidak dapat disetujui.'
                );
            }
        }

        $update = $pdo->prepare(
            'UPDATE kepulangan_awal SET status = :decision, id_penyetuju = :employee_id, '
            . 'waktu_persetujuan = :decided_at, catatan_persetujuan = :note '
            . 'WHERE id_pulang_awal = :request_id AND status = :pending_status AND id_kepulangan IS NULL'
        );
        $update->execute([
            'decision' => $decision,
            'employee_id' => $employeeId,
            'decided_at' => $decidedAt->format('Y-m-d H:i:s'),
            'note' => $note === '' ? null : $note,
            'request_id' => $requestId,
            'pending_status' => 'Menunggu',
        ]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Status pengajuan berubah. Muat ulang halaman sebelum mencoba lagi.');
        }

        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
            throw new RuntimeException('Pengajuan kepulangan awal sudah diproses oleh petugas lain.');
        }
        throw $exception;
    }
}
