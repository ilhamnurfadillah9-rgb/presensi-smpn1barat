<?php

declare(strict_types=1);

function class_attendance_day_name(DateTimeImmutable $date): string
{
    $days = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    return $days[(int) $date->format('N')];
}

function class_attendance_schedules(PDO $pdo, int $userId): array
{
    $query = $pdo->prepare(
        'SELECT jp.id_jadwal, jp.id_kelas, jp.id_mapel, jp.id_guru, jp.hari, '
        . "TIME_FORMAT(jp.jam_mulai, '%H:%i') AS jam_mulai, "
        . "TIME_FORMAT(jp.jam_selesai, '%H:%i') AS jam_selesai, "
        . 'k.nama_kelas, k.tingkat, mp.nama_mapel, ta.nama_tahun, ta.semester '
        . 'FROM jadwal_pelajaran AS jp '
        . 'INNER JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
        . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
        . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran AND ta.is_aktif = 1 '
        . 'INNER JOIN mata_pelajaran AS mp ON mp.id_mapel = jp.id_mapel '
        . 'WHERE p.id_user = :user_id '
        . "ORDER BY FIELD(jp.hari, 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'), jp.jam_mulai, k.nama_kelas"
    );
    $query->execute(['user_id' => $userId]);

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function class_attendance_schedule(PDO $pdo, int $userId, int $scheduleId, bool $forUpdate = false): ?array
{
    $sql =
        'SELECT jp.id_jadwal, jp.id_kelas, jp.id_mapel, jp.id_guru, jp.hari, '
        . "TIME_FORMAT(jp.jam_mulai, '%H:%i') AS jam_mulai, "
        . "TIME_FORMAT(jp.jam_selesai, '%H:%i') AS jam_selesai, "
        . 'k.nama_kelas, k.tingkat, mp.nama_mapel, ta.nama_tahun, ta.semester '
        . 'FROM jadwal_pelajaran AS jp '
        . 'INNER JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
        . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
        . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran AND ta.is_aktif = 1 '
        . 'INNER JOIN mata_pelajaran AS mp ON mp.id_mapel = jp.id_mapel '
        . 'WHERE p.id_user = :user_id AND jp.id_jadwal = :schedule_id LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $query = $pdo->prepare($sql);
    $query->execute(['user_id' => $userId, 'schedule_id' => $scheduleId]);
    $schedule = $query->fetch(PDO::FETCH_ASSOC);

    return $schedule === false ? null : $schedule;
}

function class_attendance_roster(PDO $pdo, int $classId, int $scheduleId, string $date, bool $forUpdate = false): array
{
    $sql = 'SELECT s.id_siswa, s.nisn, s.nis, s.nama_lengkap, s.jenis_kelamin, '
        . 'pc.id_presensi_kelas, pc.status AS status_presensi '
        . 'FROM siswa AS s '
        . 'INNER JOIN users AS u ON u.id_user = s.id_user '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_riwayat = ('
        . 'SELECT history.id_riwayat FROM riwayat_kelas_siswa AS history '
        . 'WHERE history.id_siswa = s.id_siswa '
        . 'AND (history.tanggal_mulai IS NULL OR history.tanggal_mulai <= :history_date_start) '
        . 'AND (history.tanggal_selesai IS NULL OR history.tanggal_selesai >= :history_date_end) '
        . "ORDER BY COALESCE(history.tanggal_mulai, '1000-01-01') DESC, history.id_riwayat DESC LIMIT 1) "
        . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
        . 'LEFT JOIN presensi_kelas AS pc ON pc.id_siswa = s.id_siswa '
        . 'AND pc.id_jadwal = :attendance_schedule_id AND pc.tanggal = :attendance_date '
        . 'WHERE s.status_siswa = :student_status AND u.is_active = 1 AND r.kode_role = :student_role '
        . 'AND COALESCE(h.id_kelas, s.id_kelas) = :class_id '
        . 'ORDER BY s.nama_lengkap';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $query = $pdo->prepare($sql);
    $query->execute([
        'history_date_start' => $date,
        'history_date_end' => $date,
        'attendance_schedule_id' => $scheduleId,
        'attendance_date' => $date,
        'student_status' => 'Aktif',
        'student_role' => 'siswa',
        'class_id' => $classId,
    ]);

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function class_attendance_save(
    PDO $pdo,
    array $schedule,
    string $date,
    array $submittedStatuses,
    ?int $singleStudentId,
    string $correctionReason,
    int $userId,
    DateTimeImmutable $inputAt
): array {
    $pdo->beginTransaction();
    try {
        $ownedSchedule = class_attendance_schedule(
            $pdo,
            $userId,
            (int) $schedule['id_jadwal'],
            true
        );
        if ($ownedSchedule === null) {
            throw new RuntimeException('Jadwal tidak lagi menjadi penugasan Anda pada tahun ajaran aktif.');
        }
        $schedule = $ownedSchedule;

        $roster = class_attendance_roster(
            $pdo,
            (int) $schedule['id_kelas'],
            (int) $schedule['id_jadwal'],
            $date,
            true
        );
        if ($roster === []) {
            throw new RuntimeException('Tidak ada siswa aktif yang terdaftar pada kelas untuk tanggal ini.');
        }

        $rosterById = [];
        foreach ($roster as $student) {
            $rosterById[(int) $student['id_siswa']] = $student;
        }

        $statuses = [];
        foreach ($submittedStatuses as $studentId => $status) {
            if ((!is_int($studentId) && (!is_string($studentId) || !ctype_digit($studentId)))
                || !is_string($status)) {
                throw new RuntimeException('Data status presensi tidak valid.');
            }
            $statuses[(int) $studentId] = $status;
        }

        if ($singleStudentId !== null) {
            if (!isset($rosterById[$singleStudentId]) || !array_key_exists($singleStudentId, $statuses)) {
                throw new RuntimeException('Siswa tidak termasuk dalam jadwal kelas ini.');
            }
            $statuses = [$singleStudentId => $statuses[$singleStudentId]];
        } elseif (array_diff(array_keys($rosterById), array_keys($statuses)) !== []
            || array_diff(array_keys($statuses), array_keys($rosterById)) !== []) {
            throw new RuntimeException('Pilih status untuk seluruh siswa sebelum menyimpan sekaligus.');
        }

        foreach ($statuses as $studentId => $status) {
            if (!isset($rosterById[$studentId])
                || !in_array($status, ['Hadir', 'Izin', 'Sakit', 'Alpa'], true)) {
                throw new RuntimeException('Status presensi atau siswa tidak valid.');
            }
        }

        $existingQuery = $pdo->prepare(
            'SELECT * FROM presensi_kelas '
            . 'WHERE id_jadwal = :schedule_id AND tanggal = :attendance_date FOR UPDATE'
        );
        $existingQuery->execute([
            'schedule_id' => (int) $schedule['id_jadwal'],
            'attendance_date' => $date,
        ]);
        $existingByStudent = [];
        foreach ($existingQuery->fetchAll(PDO::FETCH_ASSOC) as $record) {
            $existingByStudent[(int) $record['id_siswa']] = $record;
        }

        $changes = [];
        $insertions = [];
        $unchanged = 0;
        foreach ($statuses as $studentId => $status) {
            $existing = $existingByStudent[$studentId] ?? null;
            if ($existing === null) {
                $insertions[$studentId] = $status;
            } elseif ($existing['status'] !== $status) {
                $changes[$studentId] = [
                    'record_id' => (int) $existing['id_presensi_kelas'],
                    'before_row' => $existing,
                    'before' => (string) $existing['status'],
                    'after' => $status,
                ];
            } else {
                $unchanged++;
            }
        }

        if ($changes !== []) {
            if (preg_match('/\A.{1,255}\z/us', $correctionReason) !== 1) {
                throw new RuntimeException('Alasan koreksi wajib diisi (maksimal 255 karakter) saat mengubah presensi yang sudah tersimpan.');
            }
        }

        $insert = $pdo->prepare(
            'INSERT INTO presensi_kelas '
            . '(id_jadwal, id_siswa, id_pencatat, tanggal, status, sumber_input) '
            . 'VALUES (:schedule_id, :student_id, :recorder_id, :attendance_date, :status, :source)'
        );
        foreach ($insertions as $studentId => $status) {
            try {
                $insert->execute([
                    'schedule_id' => (int) $schedule['id_jadwal'],
                    'student_id' => $studentId,
                    'recorder_id' => (int) $schedule['id_guru'],
                    'attendance_date' => $date,
                    'status' => $status,
                    'source' => 'Aplikasi',
                ]);
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                    throw new RuntimeException('Catatan presensi berubah bersamaan. Muat ulang halaman sebelum menyimpan kembali.');
                }
                throw $exception;
            }
        }

        $update = $pdo->prepare(
            'UPDATE presensi_kelas SET status = :status WHERE id_presensi_kelas = :record_id'
        );
        $log = $pdo->prepare(
            'INSERT INTO log_koreksi_presensi '
            . '(tabel_target, id_record_target, id_pengubah, data_sebelum, data_sesudah, alasan_koreksi) '
            . 'VALUES (:target_table, :record_id, :user_id, :data_before, :data_after, :reason)'
        );
        foreach ($changes as $studentId => $change) {
            $before = $change['before_row'];
            $after = $before;
            $after['status'] = $change['after'];
            $update->execute([
                'status' => $change['after'],
                'record_id' => $change['record_id'],
            ]);
            $log->execute([
                'target_table' => 'presensi_kelas',
                'record_id' => $change['record_id'],
                'user_id' => $userId,
                'data_before' => json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'data_after' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'reason' => $correctionReason,
            ]);
        }

        $pdo->commit();

        return [
            'inserted' => count($insertions),
            'updated' => count($changes),
            'unchanged' => $unchanged,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
