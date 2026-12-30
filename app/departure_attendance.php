<?php

declare(strict_types=1);

function departure_attendance_weekday(DateTimeImmutable $date): string
{
    $days = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
    ];

    return $days[(int) $date->format('N')] ?? '';
}

function departure_attendance_existing(PDO $pdo, int $studentId, string $date): ?array
{
    $query = $pdo->prepare(
        'SELECT id_kepulangan, jenis_pulang, '
        . "DATE_FORMAT(tanggal, '%Y-%m-%d') AS tanggal, "
        . "TIME_FORMAT(waktu_kejadian, '%H:%i:%s') AS waktu_kejadian, sumber_input, "
        . "DATE_FORMAT(waktu_input, '%Y-%m-%d %H:%i:%s') AS waktu_input "
        . 'FROM presensi_kepulangan WHERE id_siswa = :student_id AND tanggal = :attendance_date LIMIT 1'
    );
    $query->execute(['student_id' => $studentId, 'attendance_date' => $date]);
    $record = $query->fetch(PDO::FETCH_ASSOC);

    return $record === false ? null : $record;
}

function departure_attendance_cutoff(PDO $pdo, int $classId, string $weekday): ?string
{
    $configured = $pdo->prepare(
        'SELECT jam_pulang FROM jadwal_kepulangan_sekolah '
        . 'WHERE hari = :weekday AND is_aktif = 1 LIMIT 1'
    );
    $configured->execute(['weekday' => $weekday]);
    $configuredTime = $configured->fetchColumn();
    if ($configuredTime !== false) {
        return (string) $configuredTime;
    }

    $timetable = $pdo->prepare(
        'SELECT MAX(jam_selesai) FROM jadwal_pelajaran '
        . 'WHERE id_kelas = :class_id AND hari = :weekday'
    );
    $timetable->execute(['class_id' => $classId, 'weekday' => $weekday]);
    $timetableTime = $timetable->fetchColumn();

    return $timetableTime === false || $timetableTime === null ? null : (string) $timetableTime;
}

function departure_attendance_record(
    PDO $pdo,
    ?int $studentId,
    ?string $token,
    string $source,
    DateTimeImmutable $occurredAt,
    ?int $recorderId,
    DateTimeImmutable $inputAt
): array {
    if (!in_array($source, ['QR', 'Manual', 'Manual_Recovery'], true)) {
        throw new RuntimeException('Sumber presensi kepulangan tidak valid.');
    }

    $usesToken = $source === 'QR' || ($source === 'Manual' && $token !== null);
    if ($usesToken && ($studentId !== null || !is_string($token)
        || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1)) {
        throw new RuntimeException('Token QR tidak valid.');
    }
    if (!$usesToken && ($studentId === null || $studentId < 1 || $token !== null)) {
        throw new RuntimeException('Siswa untuk pencatatan kepulangan tidak valid.');
    }

    $pdo->beginTransaction();
    try {
        $historyJoin = 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_riwayat = ('
            . 'SELECT history.id_riwayat FROM riwayat_kelas_siswa AS history '
            . 'WHERE history.id_siswa = s.id_siswa '
            . 'AND (history.tanggal_mulai IS NULL OR history.tanggal_mulai <= :history_date_start) '
            . 'AND (history.tanggal_selesai IS NULL OR history.tanggal_selesai >= :history_date_end) '
            . "ORDER BY COALESCE(history.tanggal_mulai, '1000-01-01') DESC, history.id_riwayat DESC LIMIT 1)";
        $identityJoins = $historyJoin . ' INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) ';
        $activeConditions = $source === 'Manual_Recovery'
            ? ''
            : 'AND s.status_siswa = :student_status AND u.is_active = 1 ';
        $identityParameters = [
            'history_date_start' => $occurredAt->format('Y-m-d'),
            'history_date_end' => $occurredAt->format('Y-m-d'),
            'student_role' => 'siswa',
        ];
        if ($usesToken) {
            $identityQuery = $pdo->prepare(
                'SELECT s.id_siswa, s.nama_lengkap, s.nisn, COALESCE(h.id_kelas, s.id_kelas) AS id_kelas, k.nama_kelas '
                . 'FROM qr_tokens AS qt INNER JOIN siswa AS s ON s.id_siswa = qt.id_siswa '
                . 'INNER JOIN users AS u ON u.id_user = s.id_user '
                . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
                . $identityJoins
                . 'WHERE qt.token_kode = :token AND qt.is_aktif = 1 AND s.status_siswa = :student_status '
                . 'AND u.is_active = 1 AND r.kode_role = :student_role FOR UPDATE'
            );
            $identityParameters['token'] = $token;
            $identityParameters['student_status'] = 'Aktif';
        } else {
            $identityQuery = $pdo->prepare(
                'SELECT s.id_siswa, s.nama_lengkap, s.nisn, COALESCE(h.id_kelas, s.id_kelas) AS id_kelas, k.nama_kelas '
                . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
                . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
                . $identityJoins
                . 'WHERE s.id_siswa = :student_id AND r.kode_role = :student_role '
                . $activeConditions
                . 'FOR UPDATE'
            );
            $identityParameters['student_id'] = $studentId;
            if ($source !== 'Manual_Recovery') {
                $identityParameters['student_status'] = 'Aktif';
            }
        }
        $identityQuery->execute($identityParameters);
        $student = $identityQuery->fetch(PDO::FETCH_ASSOC);
        if ($student === false) {
            throw new RuntimeException(
                $source === 'QR'
                    ? 'QR tidak valid, tidak aktif, atau bukan milik akun siswa aktif.'
                    : 'Siswa tidak ditemukan atau akun/status siswa tidak aktif.'
            );
        }

        $studentId = (int) $student['id_siswa'];
        $attendanceDate = $occurredAt->format('Y-m-d');
        $arrivalQuery = $pdo->prepare(
            'SELECT id_kedatangan FROM presensi_kedatangan '
            . 'WHERE id_siswa = :student_id AND tanggal = :attendance_date LIMIT 1 FOR UPDATE'
        );
        $arrivalQuery->execute(['student_id' => $studentId, 'attendance_date' => $attendanceDate]);
        if ($arrivalQuery->fetchColumn() === false) {
            throw new RuntimeException('Presensi kedatangan pada tanggal tersebut belum tercatat.');
        }

        $existing = departure_attendance_existing($pdo, $studentId, $attendanceDate);
        if ($existing !== null) {
            $pdo->rollBack();

            return ['recorded' => false, 'student' => $student, 'attendance' => $existing];
        }

        $weekday = departure_attendance_weekday($occurredAt);
        $cutoff = departure_attendance_cutoff($pdo, (int) $student['id_kelas'], $weekday);
        $approvedRequestId = null;
        $requestStatuses = [];
        if ($cutoff === null || $occurredAt->format('H:i:s') < $cutoff) {
            $requests = $pdo->prepare(
                'SELECT id_pulang_awal, status, id_kepulangan FROM kepulangan_awal '
                . 'WHERE id_siswa = :student_id AND tanggal = :request_date '
                . 'ORDER BY id_pulang_awal FOR UPDATE'
            );
            $requests->execute(['student_id' => $studentId, 'request_date' => $attendanceDate]);
            foreach ($requests->fetchAll(PDO::FETCH_ASSOC) as $request) {
                $requestStatuses[] = (string) $request['status'];
                if ($approvedRequestId === null
                    && $request['status'] === 'Disetujui'
                    && $request['id_kepulangan'] === null) {
                    $approvedRequestId = (int) $request['id_pulang_awal'];
                }
            }
        }

        if ($cutoff === null && $approvedRequestId === null) {
            throw new RuntimeException(
                'Jadwal kepulangan untuk kelas dan hari ini belum tersedia. Operator/TU perlu mengatur jam resmi; kepulangan awal memerlukan persetujuan.'
            );
        }
        $isEarly = $cutoff === null || $occurredAt->format('H:i:s') < $cutoff;
        if ($isEarly && $approvedRequestId === null) {
            if (in_array('Menunggu', $requestStatuses, true)) {
                throw new RuntimeException('Pengajuan kepulangan awal masih menunggu persetujuan.');
            }
            if (in_array('Ditolak', $requestStatuses, true)) {
                throw new RuntimeException('Pengajuan kepulangan awal ditolak; kepulangan lebih awal tidak dapat dicatat.');
            }
            throw new RuntimeException('Kepulangan lebih awal memerlukan pengajuan berstatus Disetujui.');
        }

        $departureType = $isEarly ? 'Lebih Awal' : 'Normal';
        $insert = $pdo->prepare(
            'INSERT INTO presensi_kepulangan '
            . '(id_siswa, id_pencatat, tanggal, waktu_kejadian, jenis_pulang, sumber_input, waktu_input) '
            . 'VALUES (:student_id, :recorder_id, :attendance_date, :event_time, :departure_type, :source, :input_time)'
        );
        try {
            $insert->execute([
                'student_id' => $studentId,
                'recorder_id' => $recorderId,
                'attendance_date' => $attendanceDate,
                'event_time' => $occurredAt->format('H:i:s'),
                'departure_type' => $departureType,
                'source' => $source,
                'input_time' => $inputAt->format('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }

            $pdo->rollBack();
            $existing = departure_attendance_existing($pdo, $studentId, $attendanceDate);
            if ($existing === null) {
                throw $exception;
            }

            return ['recorded' => false, 'student' => $student, 'attendance' => $existing];
        }

        $departureId = (int) $pdo->lastInsertId();
        if ($approvedRequestId !== null && $isEarly) {
            $linkRequest = $pdo->prepare(
                'UPDATE kepulangan_awal SET id_kepulangan = :departure_id '
                . 'WHERE id_pulang_awal = :request_id AND status = :approved_status AND id_kepulangan IS NULL'
            );
            $linkRequest->execute([
                'departure_id' => $departureId,
                'request_id' => $approvedRequestId,
                'approved_status' => 'Disetujui',
            ]);
            if ($linkRequest->rowCount() !== 1) {
                throw new RuntimeException('Persetujuan kepulangan awal berubah. Muat ulang data sebelum mencoba kembali.');
            }
        }

        $pdo->commit();

        return [
            'recorded' => true,
            'student' => $student,
            'attendance' => [
                'id_kepulangan' => $departureId,
                'jenis_pulang' => $departureType,
                'tanggal' => $attendanceDate,
                'waktu_kejadian' => $occurredAt->format('H:i:s'),
                'waktu_input' => $inputAt->format('Y-m-d H:i:s'),
                'sumber_input' => $source,
                'jam_acuan' => $cutoff,
            ],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
