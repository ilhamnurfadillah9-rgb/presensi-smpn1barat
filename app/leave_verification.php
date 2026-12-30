<?php

declare(strict_types=1);

function leave_verification_role_allowed(string $roleCode): bool
{
    return in_array($roleCode, ['operator', 'guru_bk', 'wali_kelas'], true);
}

function leave_verification_scope_sql(string $roleCode, int $employeeId): string
{
    if ($roleCode === 'operator' || $roleCode === 'guru_bk') {
        return '1 = 1';
    }

    if ($roleCode !== 'wali_kelas') {
        return '1 = 0';
    }

    return 'EXISTS ('
        . 'SELECT 1 FROM riwayat_kelas_siswa AS h '
        . 'INNER JOIN kelas AS assigned_class ON assigned_class.id_kelas = h.id_kelas '
        . 'WHERE h.id_siswa = pi.id_siswa '
        . 'AND assigned_class.id_wali_kelas = :scope_employee_id '
        . 'AND (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= pi.tanggal_mulai) '
        . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= pi.tanggal_selesai)'
        . ')';
}

function leave_verification_scope_parameters(string $roleCode, int $employeeId): array
{
    if ($roleCode !== 'wali_kelas') {
        return [];
    }

    return ['scope_employee_id' => $employeeId];
}

function leave_verification_current_employee(PDO $pdo, int $userId, string $roleCode): ?int
{
    $query = $pdo->prepare(
        'SELECT p.id_pegawai FROM users AS u '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'INNER JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'WHERE u.id_user = :user_id AND u.is_active = 1 AND r.kode_role = :role_code LIMIT 1'
    );
    $query->execute(['user_id' => $userId, 'role_code' => $roleCode]);
    $employeeId = $query->fetchColumn();

    return $employeeId === false ? null : (int) $employeeId;
}

function leave_verification_classes(PDO $pdo, string $roleCode, int $employeeId): array
{
    $sql = 'SELECT id_kelas, nama_kelas FROM kelas';
    $parameters = [];
    if ($roleCode === 'wali_kelas') {
        $sql .= ' WHERE id_wali_kelas = :employee_id';
        $parameters['employee_id'] = $employeeId;
    }
    $sql .= ' ORDER BY tingkat, nama_kelas';

    $query = $pdo->prepare($sql);
    $query->execute($parameters);

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function leave_verification_request_is_authorized(
    PDO $pdo,
    int $requestId,
    string $roleCode,
    int $employeeId
): bool {
    $scope = leave_verification_scope_sql($roleCode, $employeeId);
    $sql = 'SELECT 1 FROM pengajuan_izin AS pi '
        . 'INNER JOIN siswa AS s ON s.id_siswa = pi.id_siswa '
        . 'WHERE pi.id_pengajuan = :request_id AND (' . $scope . ') LIMIT 1';
    $query = $pdo->prepare($sql);
    $parameters = array_merge(
        ['request_id' => $requestId],
        leave_verification_scope_parameters($roleCode, $employeeId)
    );
    $query->execute($parameters);

    return $query->fetchColumn() !== false;
}

function leave_verification_process(
    PDO $pdo,
    int $requestId,
    string $decision,
    string $note,
    int $userId,
    string $roleCode,
    int $employeeId
): array {
    if (!in_array($decision, ['Disetujui', 'Ditolak'], true)) {
        throw new RuntimeException('Keputusan verifikasi tidak valid.');
    }
    $note = trim($note);
    if (($decision === 'Ditolak' && preg_match('/\A.{1,255}\z/us', $note) !== 1)
        || ($decision === 'Disetujui' && preg_match('/\A.{0,255}\z/us', $note) !== 1)) {
        throw new RuntimeException(
            $decision === 'Ditolak'
                ? 'Alasan penolakan wajib diisi dan maksimal 255 karakter.'
                : 'Catatan verifikasi maksimal 255 karakter.'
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
            throw new RuntimeException('Akun petugas tidak lagi aktif atau tidak memiliki kewenangan.');
        }

        $requestQuery = $pdo->prepare(
            'SELECT id_pengajuan, id_siswa, jenis_pengajuan, tanggal_mulai, tanggal_selesai, status_pengajuan '
            . 'FROM pengajuan_izin WHERE id_pengajuan = :request_id LIMIT 1 FOR UPDATE'
        );
        $requestQuery->execute(['request_id' => $requestId]);
        $request = $requestQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($request)
            || !leave_verification_request_is_authorized($pdo, $requestId, $roleCode, $employeeId)) {
            throw new RuntimeException('Pengajuan tidak ditemukan atau bukan kewenangan Anda.');
        }
        if ($request['status_pengajuan'] !== 'Menunggu') {
            throw new RuntimeException('Pengajuan ini sudah diproses dan tidak dapat diverifikasi ulang.');
        }

        $existingVerification = $pdo->prepare(
            'SELECT id_verifikasi FROM verifikasi_izin WHERE id_pengajuan = :request_id LIMIT 1'
        );
        $existingVerification->execute(['request_id' => $requestId]);
        if ($existingVerification->fetchColumn() !== false) {
            throw new RuntimeException('Riwayat verifikasi sudah tersedia untuk pengajuan ini.');
        }

        $insertVerification = $pdo->prepare(
            'INSERT INTO verifikasi_izin '
            . '(id_pengajuan, id_verifikator, keputusan, catatan_verifikasi) '
            . 'VALUES (:request_id, :employee_id, :decision, :note)'
        );
        $insertVerification->execute([
            'request_id' => $requestId,
            'employee_id' => $employeeId,
            'decision' => $decision,
            'note' => $note === '' ? null : $note,
        ]);

        $attendanceUpdated = 0;
        if ($decision === 'Disetujui') {
            $attendanceStatus = $request['jenis_pengajuan'];
            $attendanceQuery = $pdo->prepare(
                'SELECT * FROM presensi_kelas '
                . 'WHERE id_siswa = :student_id AND tanggal BETWEEN :start_date AND :end_date '
                . 'AND status <> :new_status FOR UPDATE'
            );
            $attendanceQuery->execute([
                'student_id' => (int) $request['id_siswa'],
                'start_date' => $request['tanggal_mulai'],
                'end_date' => $request['tanggal_selesai'],
                'new_status' => $attendanceStatus,
            ]);
            $attendanceRecords = $attendanceQuery->fetchAll(PDO::FETCH_ASSOC);

            $updateAttendance = $pdo->prepare(
                'UPDATE presensi_kelas SET status = :new_status '
                . 'WHERE id_presensi_kelas = :attendance_id'
            );
            $insertLog = $pdo->prepare(
                'INSERT INTO log_koreksi_presensi '
                . '(tabel_target, id_record_target, id_pengubah, data_sebelum, data_sesudah, alasan_koreksi) '
                . 'VALUES (:target_table, :record_id, :user_id, :data_before, :data_after, :reason)'
            );
            foreach ($attendanceRecords as $record) {
                $recordId = (int) $record['id_presensi_kelas'];
                $before = $record;
                $after = $before;
                $after['status'] = $attendanceStatus;

                $updateAttendance->execute([
                    'new_status' => $attendanceStatus,
                    'attendance_id' => $recordId,
                ]);
                $insertLog->execute([
                    'target_table' => 'presensi_kelas',
                    'record_id' => $recordId,
                    'user_id' => $userId,
                    'data_before' => json_encode(
                        $before,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                    ),
                    'data_after' => json_encode(
                        $after,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                    ),
                    'reason' => 'Status diperbarui setelah pengajuan #' . $requestId . ' disetujui.',
                ]);
                $attendanceUpdated++;
            }
        }

        $updateRequest = $pdo->prepare(
            'UPDATE pengajuan_izin SET status_pengajuan = :decision '
            . 'WHERE id_pengajuan = :request_id AND status_pengajuan = :pending_status'
        );
        $updateRequest->execute([
            'decision' => $decision,
            'request_id' => $requestId,
            'pending_status' => 'Menunggu',
        ]);
        if ($updateRequest->rowCount() !== 1) {
            throw new RuntimeException('Status pengajuan berubah. Muat ulang halaman sebelum mencoba lagi.');
        }

        $pdo->commit();

        return ['attendance_updated' => $attendanceUpdated];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
            throw new RuntimeException('Pengajuan ini sudah diverifikasi oleh petugas lain.');
        }
        throw $exception;
    }
}
