<?php

declare(strict_types=1);

function attendance_correction_specs(): array
{
    return [
        'presensi_kedatangan' => [
            'primary_key' => 'id_kedatangan',
            'kind' => 'Kedatangan',
            'fields' => ['tanggal', 'waktu_kejadian', 'status', 'menit_terlambat'],
            'statuses' => ['Hadir', 'Terlambat'],
        ],
        'presensi_kepulangan' => [
            'primary_key' => 'id_kepulangan',
            'kind' => 'Kepulangan',
            'fields' => ['tanggal', 'waktu_kejadian', 'jenis_pulang'],
            'statuses' => ['Normal', 'Lebih Awal'],
        ],
        'presensi_kelas' => [
            'primary_key' => 'id_presensi_kelas',
            'kind' => 'Kelas',
            'fields' => ['tanggal', 'status'],
            'statuses' => ['Hadir', 'Izin', 'Sakit', 'Alpa'],
        ],
    ];
}

function attendance_correction_indonesian_date(string $dateValue, bool $withWeekday = false, bool $shortMonth = false): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue, new DateTimeZone('Asia/Jakarta'));
    if ($date === false) {
        return $dateValue;
    }

    $days = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];
    $monthsLong = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];
    $monthsShort = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    $day = (int) $date->format('j');
    $month = (int) $date->format('n');
    $year = $date->format('Y');
    $label = $day . ' ' . ($shortMonth ? $monthsShort[$month] : $monthsLong[$month]);
    if (!$shortMonth) {
        $label .= ' ' . $year;
    }
    if ($withWeekday) {
        $label = $days[(int) $date->format('N')] . ', ' . $label;
    }

    return $label;
}

function attendance_correction_format_datetime_short(string $dateTimeValue): string
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateTimeValue, new DateTimeZone('Asia/Jakarta'));
    if ($dt === false) {
        return $dateTimeValue;
    }

    return attendance_correction_indonesian_date($dt->format('Y-m-d'), false, true)
        . ' · ' . $dt->format('H.i');
}

function attendance_correction_format_time_wib(?string $timeValue): string
{
    if ($timeValue === null || $timeValue === '') {
        return '—';
    }
    $parts = explode(':', $timeValue);
    if (count($parts) < 2) {
        return $timeValue;
    }
    $base = $parts[0] . '.' . $parts[1];
    if (isset($parts[2]) && $parts[2] !== '00') {
        $base .= '.' . $parts[2];
    }

    return $base . ' WIB';
}

function attendance_correction_status_values(): array
{
    return ['Hadir', 'Terlambat', 'Normal', 'Lebih Awal', 'Izin', 'Sakit', 'Alpa'];
}

function attendance_correction_field_labels(): array
{
    return [
        'id_kedatangan' => 'ID catatan kedatangan',
        'id_kepulangan' => 'ID catatan kepulangan',
        'id_presensi_kelas' => 'ID catatan presensi kelas',
        'id_siswa' => 'ID siswa',
        'id_pencatat' => 'ID pegawai pencatat',
        'id_jadwal' => 'ID jadwal',
        'tanggal' => 'Tanggal presensi',
        'waktu_kejadian' => 'Waktu kejadian',
        'status' => 'Status',
        'jenis_pulang' => 'Jenis kepulangan',
        'menit_terlambat' => 'Menit keterlambatan',
        'sumber_input' => 'Sumber input',
        'waktu_input' => 'Waktu input',
        'kepulangan_awal_id' => 'ID persetujuan kepulangan awal',
    ];
}

function attendance_correction_officer_display(PDO $pdo, array $user): string
{
    $query = $pdo->prepare(
        'SELECT COALESCE(p.nama_lengkap, u.username) FROM users AS u '
        . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'WHERE u.id_user = :user_id LIMIT 1'
    );
    $query->execute(['user_id' => (int) $user['id_user']]);
    $name = $query->fetchColumn();

    return is_string($name) && $name !== '' ? $name : (string) $user['username'];
}

function attendance_correction_pill_class(string $label): string
{
    return match ($label) {
        'Hadir', 'Normal', 'Disetujui' => 'audit-pill-green',
        'Izin', 'Terlambat', 'Menunggu', 'Lebih Awal' => 'audit-pill-amber',
        'Sakit' => 'audit-pill-blue',
        'Alpa', 'Ditolak' => 'audit-pill-red',
        default => 'audit-pill-slate',
    };
}

function attendance_correction_normalize_compare_value(string $field, mixed $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    if ($field === 'menit_terlambat' && is_numeric($value)) {
        return (string) (int) $value;
    }
    if ($field === 'waktu_kejadian' && is_string($value) && strlen($value) === 5) {
        return $value . ':00';
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_scalar($value)) {
        return (string) $value;
    }

    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
}

function attendance_correction_summarize_change(string $target, mixed $before, mixed $after): array
{
    if (!is_array($before)) {
        $before = [];
    }
    if (!is_array($after)) {
        $after = [];
    }

    $keys = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
    $changed = [];
    foreach ($keys as $key) {
        $oldVal = $before[$key] ?? null;
        $newVal = $after[$key] ?? null;
        if (attendance_correction_normalize_compare_value((string) $key, $oldVal)
            !== attendance_correction_normalize_compare_value((string) $key, $newVal)) {
            $changed[] = [
                'field' => (string) $key,
                'before' => $oldVal,
                'after' => $newVal,
            ];
        }
    }

    $statusValues = attendance_correction_status_values();
    $formatCell = static function (string $field, mixed $value): string {
        if ($value === null || $value === '') {
            return '—';
        }
        if ($field === 'waktu_kejadian' && is_string($value)) {
            return attendance_correction_format_time_wib($value);
        }
        if ($field === 'tanggal' && is_string($value)) {
            return attendance_correction_indonesian_date($value, false, true);
        }
        if ($field === 'menit_terlambat' && is_numeric($value)) {
            return (int) $value . ' mnt';
        }

        return is_scalar($value) ? (string) $value : '—';
    };

    if ($changed === []) {
        return [
            'changed_fields' => [],
            'before_label' => '—',
            'after_label' => '—',
            'before_is_status' => false,
            'after_is_status' => false,
            'extra_count' => 0,
            'summary_text' => 'Tidak ada perubahan terdeteksi',
        ];
    }

    $primaryField = $changed[0]['field'];
    $priorityOrder = ['status', 'jenis_pulang', 'waktu_kejadian', 'tanggal', 'menit_terlambat'];
    if ($target === 'presensi_kedatangan') {
        $priorityOrder = ['waktu_kejadian', 'status', 'menit_terlambat', 'tanggal'];
    } elseif ($target === 'presensi_kepulangan') {
        $priorityOrder = ['jenis_pulang', 'waktu_kejadian', 'tanggal'];
    }
    $byField = [];
    foreach ($changed as $item) {
        $byField[$item['field']] = $item;
    }
    foreach ($priorityOrder as $candidate) {
        if (isset($byField[$candidate])) {
            $primaryField = $candidate;
            break;
        }
    }

    $primary = $byField[$primaryField];
    $beforeLabel = $formatCell($primaryField, $primary['before']);
    $afterLabel = $formatCell($primaryField, $primary['after']);
    $fieldLabels = attendance_correction_field_labels();
    $parts = [];
    foreach ($changed as $item) {
        $label = $fieldLabels[$item['field']] ?? $item['field'];
        $parts[] = $label . ': ' . $formatCell($item['field'], $item['before'])
            . ' → ' . $formatCell($item['field'], $item['after']);
    }

    return [
        'changed_fields' => array_column($changed, 'field'),
        'primary_field' => $primaryField,
        'before_label' => $beforeLabel,
        'after_label' => $afterLabel,
        'before_is_status' => in_array($beforeLabel, $statusValues, true),
        'after_is_status' => in_array($afterLabel, $statusValues, true),
        'extra_count' => max(0, count($changed) - 1),
        'summary_text' => implode('; ', $parts),
    ];
}

function attendance_correction_record_relations(PDO $pdo, string $target, array $record): array
{
    $relations = [
        'approved_leave' => null,
        'early_departure' => null,
    ];

    if ($target === 'presensi_kepulangan') {
        $query = $pdo->prepare(
            'SELECT id_pulang_awal, tanggal, status, alasan, '
            . "TIME_FORMAT(perkiraan_waktu_pulang, '%H:%i:%s') AS perkiraan_waktu_pulang "
            . 'FROM kepulangan_awal WHERE id_kepulangan = :departure_id LIMIT 1'
        );
        $query->execute(['departure_id' => (int) $record['id_kepulangan']]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            $relations['early_departure'] = $row;
        }
    } elseif ($target === 'presensi_kelas') {
        $query = $pdo->prepare(
            'SELECT pi.id_pengajuan, pi.jenis_pengajuan, '
            . "DATE_FORMAT(pi.tanggal_mulai, '%Y-%m-%d') AS tanggal_mulai, "
            . "DATE_FORMAT(pi.tanggal_selesai, '%Y-%m-%d') AS tanggal_selesai, "
            . 'pi.alasan, v.keputusan, v.catatan_verifikasi '
            . 'FROM pengajuan_izin AS pi '
            . 'INNER JOIN verifikasi_izin AS v ON v.id_pengajuan = pi.id_pengajuan '
            . 'WHERE pi.id_siswa = :student_id AND pi.status_pengajuan = :request_status '
            . 'AND v.keputusan = :decision AND pi.tanggal_mulai <= :date_end '
            . 'AND pi.tanggal_selesai >= :date_start LIMIT 1'
        );
        $query->execute([
            'student_id' => (int) $record['id_siswa'],
            'request_status' => 'Disetujui',
            'decision' => 'Disetujui',
            'date_end' => (string) $record['tanggal'],
            'date_start' => (string) $record['tanggal'],
        ]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            $relations['approved_leave'] = $row;
        }
    }

    return $relations;
}

function attendance_correction_role_allowed(string $roleCode): bool
{
    return $roleCode === 'operator';
}

function attendance_correction_history_role_allowed(string $roleCode): bool
{
    return in_array($roleCode, ['operator', 'guru_bk', 'wali_kelas', 'guru_mapel', 'guru_piket'], true);
}

function attendance_correction_assert_user(PDO $pdo, array $user, array $roleCodes): void
{
    $roleCode = $user['role_code'] ?? null;
    $userId = $user['id_user'] ?? null;
    if (!is_string($roleCode) || !in_array($roleCode, $roleCodes, true)
        || !is_int($userId) || $userId < 1) {
        throw new RuntimeException('Akun ini tidak memiliki kewenangan untuk mengakses data koreksi.');
    }

    $query = $pdo->prepare(
        'SELECT 1 FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'WHERE u.id_user = :user_id AND u.is_active = 1 AND r.kode_role = :role_code LIMIT 1'
    );
    $query->execute(['user_id' => $userId, 'role_code' => $roleCode]);
    if ($query->fetchColumn() === false) {
        throw new RuntimeException('Akun tidak aktif atau kewenangannya telah berubah.');
    }
}

function attendance_correction_date_is_valid(string $value): bool
{
    if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
        return false;
    }

    $timezone = new DateTimeZone('Asia/Jakarta');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $errors = DateTimeImmutable::getLastErrors();

    return $date !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
}

function attendance_correction_time_is_valid(string $value): bool
{
    return preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/', $value) === 1;
}

function attendance_correction_normalize_time(string $value): string
{
    return strlen($value) === 5 ? $value . ':00' : $value;
}

function attendance_correction_minutes_late(string $time): int
{
    [$hour, $minute, $second] = array_map('intval', explode(':', $time));
    $secondsAfterMidnight = ($hour * 3600) + ($minute * 60) + $second;
    if ($secondsAfterMidnight <= 7 * 3600) {
        return 0;
    }

    return (int) ceil(($secondsAfterMidnight - (7 * 3600)) / 60);
}

function attendance_correction_class_join(string $recordAlias, string $studentAlias): string
{
    return 'LEFT JOIN riwayat_kelas_siswa AS history ON history.id_riwayat = ('
        . 'SELECT history_row.id_riwayat FROM riwayat_kelas_siswa AS history_row '
        . 'WHERE history_row.id_siswa = ' . $studentAlias . '.id_siswa '
        . 'AND (history_row.tanggal_mulai IS NULL OR history_row.tanggal_mulai <= ' . $recordAlias . '.tanggal) '
        . 'AND (history_row.tanggal_selesai IS NULL OR history_row.tanggal_selesai >= ' . $recordAlias . '.tanggal) '
        . "ORDER BY COALESCE(history_row.tanggal_mulai, '1000-01-01') DESC, "
        . 'history_row.id_riwayat DESC LIMIT 1) ';
}

function attendance_correction_list_sql(): string
{
    $arrivalClassJoin = attendance_correction_class_join('arrival', 'student');
    $departureClassJoin = attendance_correction_class_join('departure', 'student');
    $classClassJoin = attendance_correction_class_join('class_record', 'student');

    return 'SELECT arrival.id_kedatangan AS id_record, \'presensi_kedatangan\' AS tabel_target, '
        . '\'Kedatangan\' AS jenis, student.id_siswa, student.nama_lengkap, student.nis, student.nisn, '
        . 'COALESCE(history.id_kelas, student.id_kelas) AS id_kelas, class.nama_kelas, '
        . "DATE_FORMAT(arrival.tanggal, '%Y-%m-%d') AS tanggal, "
        . "TIME_FORMAT(arrival.waktu_kejadian, '%H:%i:%s') AS waktu_kejadian, "
        . 'arrival.status AS status, arrival.menit_terlambat, NULL AS mata_pelajaran, '
        . 'arrival.sumber_input, arrival.waktu_input '
        . 'FROM presensi_kedatangan AS arrival '
        . 'INNER JOIN siswa AS student ON student.id_siswa = arrival.id_siswa '
        . $arrivalClassJoin
        . 'LEFT JOIN kelas AS class ON class.id_kelas = COALESCE(history.id_kelas, student.id_kelas) '
        . 'UNION ALL '
        . 'SELECT departure.id_kepulangan AS id_record, \'presensi_kepulangan\' AS tabel_target, '
        . '\'Kepulangan\' AS jenis, student.id_siswa, student.nama_lengkap, student.nis, student.nisn, '
        . 'COALESCE(history.id_kelas, student.id_kelas) AS id_kelas, class.nama_kelas, '
        . "DATE_FORMAT(departure.tanggal, '%Y-%m-%d') AS tanggal, "
        . "TIME_FORMAT(departure.waktu_kejadian, '%H:%i:%s') AS waktu_kejadian, "
        . 'departure.jenis_pulang AS status, NULL AS menit_terlambat, NULL AS mata_pelajaran, '
        . 'departure.sumber_input, departure.waktu_input '
        . 'FROM presensi_kepulangan AS departure '
        . 'INNER JOIN siswa AS student ON student.id_siswa = departure.id_siswa '
        . $departureClassJoin
        . 'LEFT JOIN kelas AS class ON class.id_kelas = COALESCE(history.id_kelas, student.id_kelas) '
        . 'UNION ALL '
        . 'SELECT class_record.id_presensi_kelas AS id_record, \'presensi_kelas\' AS tabel_target, '
        . '\'Kelas\' AS jenis, student.id_siswa, student.nama_lengkap, student.nis, student.nisn, '
        . 'COALESCE(schedule.id_kelas, history.id_kelas, student.id_kelas) AS id_kelas, class.nama_kelas, '
        . "DATE_FORMAT(class_record.tanggal, '%Y-%m-%d') AS tanggal, "
        . 'NULL AS waktu_kejadian, class_record.status AS status, NULL AS menit_terlambat, '
        . 'subject.nama_mapel AS mata_pelajaran, class_record.sumber_input, class_record.waktu_input '
        . 'FROM presensi_kelas AS class_record '
        . 'INNER JOIN siswa AS student ON student.id_siswa = class_record.id_siswa '
        . 'INNER JOIN jadwal_pelajaran AS schedule ON schedule.id_jadwal = class_record.id_jadwal '
        . $classClassJoin
        . 'LEFT JOIN kelas AS class ON class.id_kelas = COALESCE(schedule.id_kelas, history.id_kelas, student.id_kelas) '
        . 'LEFT JOIN mata_pelajaran AS subject ON subject.id_mapel = schedule.id_mapel';
}

function attendance_correction_records(PDO $pdo, array $filters, int $page = 1, int $pageSize = 50): array
{
    $startDate = $filters['tanggal_mulai'] ?? null;
    $endDate = $filters['tanggal_selesai'] ?? null;
    $type = $filters['jenis'] ?? '';
    $classId = $filters['id_kelas'] ?? '';
    $search = $filters['q'] ?? '';
    if (!is_string($startDate) || !attendance_correction_date_is_valid($startDate)
        || !is_string($endDate) || !attendance_correction_date_is_valid($endDate)
        || $startDate > $endDate || !is_string($type) || !is_string($classId)
        || !is_string($search) || preg_match('/\A.{0,100}\z/us', $search) !== 1
        || !in_array($type, ['', 'presensi_kedatangan', 'presensi_kepulangan', 'presensi_kelas'], true)
        || ($classId !== '' && (!ctype_digit($classId) || (int) $classId < 1))) {
        throw new RuntimeException('Filter daftar koreksi tidak valid.');
    }
    if ($page < 1 || $pageSize < 1 || $pageSize > 100) {
        throw new RuntimeException('Halaman daftar koreksi tidak valid.');
    }

    $where = ['records.tanggal BETWEEN :start_date AND :end_date'];
    $parameters = ['start_date' => $startDate, 'end_date' => $endDate];
    if ($type !== '') {
        $where[] = 'records.tabel_target = :target_type';
        $parameters['target_type'] = $type;
    }
    if ($classId !== '') {
        $where[] = 'records.id_kelas = :class_id';
        $parameters['class_id'] = (int) $classId;
    }
    if ($search !== '') {
        $where[] = '(records.nama_lengkap LIKE :search_name OR records.nama_kelas LIKE :search_class OR records.nis LIKE :search_nis OR records.nisn LIKE :search_nisn)';
        $parameters['search_name'] = '%' . $search . '%';
        $parameters['search_class'] = '%' . $search . '%';
        $parameters['search_nis'] = '%' . $search . '%';
        $parameters['search_nisn'] = '%' . $search . '%';
    }
    $whereSql = implode(' AND ', $where);
    $fromSql = ' FROM (' . attendance_correction_list_sql() . ') AS records WHERE ' . $whereSql;

    $count = $pdo->prepare('SELECT COUNT(*)' . $fromSql);
    $count->execute($parameters);
    $total = (int) $count->fetchColumn();

    $offset = ($page - 1) * $pageSize;
    $query = $pdo->prepare(
        'SELECT records.*' . $fromSql
        . ' ORDER BY records.tanggal DESC, records.nama_kelas, records.nama_lengkap, records.jenis '
        . 'LIMIT :row_limit OFFSET :row_offset'
    );
    foreach ($parameters as $key => $value) {
        $query->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $query->bindValue(':row_limit', $pageSize, PDO::PARAM_INT);
    $query->bindValue(':row_offset', $offset, PDO::PARAM_INT);
    $query->execute();

    return [
        'rows' => $query->fetchAll(PDO::FETCH_ASSOC),
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'page_count' => max(1, (int) ceil($total / $pageSize)),
    ];
}

function attendance_correction_classes(PDO $pdo): array
{
    return $pdo->query('SELECT id_kelas, nama_kelas, tingkat FROM kelas ORDER BY tingkat, nama_kelas')
        ->fetchAll(PDO::FETCH_ASSOC);
}

function attendance_correction_record(PDO $pdo, string $target, int $recordId, bool $forUpdate = false): ?array
{
    $specs = attendance_correction_specs();
    $spec = $specs[$target] ?? null;
    if ($spec === null || $recordId < 1) {
        throw new RuntimeException('Jenis atau ID presensi tidak valid.');
    }

    $table = $target;
    $primaryKey = $spec['primary_key'];
    $sql = 'SELECT record.*, student.nama_lengkap, student.nisn, student.nis, '
        . 'COALESCE(schedule.id_kelas, history.id_kelas, student.id_kelas) AS id_kelas, '
        . 'class.nama_kelas, subject.nama_mapel '
        . 'FROM ' . $table . ' AS record '
        . 'INNER JOIN siswa AS student ON student.id_siswa = record.id_siswa '
        . attendance_correction_class_join('record', 'student')
        . 'LEFT JOIN jadwal_pelajaran AS schedule ON '
        . ($target === 'presensi_kelas' ? 'schedule.id_jadwal = record.id_jadwal ' : '1 = 0 ')
        . 'LEFT JOIN kelas AS class ON class.id_kelas = COALESCE(schedule.id_kelas, history.id_kelas, student.id_kelas) '
        . 'LEFT JOIN mata_pelajaran AS subject ON subject.id_mapel = schedule.id_mapel '
        . 'WHERE record.' . $primaryKey . ' = :record_id LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }

    $query = $pdo->prepare($sql);
    $query->execute(['record_id' => $recordId]);
    $record = $query->fetch(PDO::FETCH_ASSOC);

    return $record === false ? null : $record;
}

function attendance_correction_duplicate_exists(PDO $pdo, string $target, array $record, string $newDate): bool
{
    $specs = attendance_correction_specs();
    $spec = $specs[$target] ?? null;
    if ($spec === null) {
        throw new RuntimeException('Jenis presensi tidak valid.');
    }

    if ($target === 'presensi_kelas') {
        $query = $pdo->prepare(
            'SELECT 1 FROM presensi_kelas WHERE id_jadwal = :schedule_id AND id_siswa = :student_id '
            . 'AND tanggal = :attendance_date AND id_presensi_kelas <> :record_id LIMIT 1'
        );
        $query->execute([
            'schedule_id' => (int) $record['id_jadwal'],
            'student_id' => (int) $record['id_siswa'],
            'attendance_date' => $newDate,
            'record_id' => (int) $record['id_presensi_kelas'],
        ]);
    } else {
        $query = $pdo->prepare(
            'SELECT 1 FROM ' . $target . ' WHERE id_siswa = :student_id AND tanggal = :attendance_date '
            . 'AND ' . $spec['primary_key'] . ' <> :record_id LIMIT 1'
        );
        $query->execute([
            'student_id' => (int) $record['id_siswa'],
            'attendance_date' => $newDate,
            'record_id' => (int) $record[$spec['primary_key']],
        ]);
    }

    return $query->fetchColumn() !== false;
}

function attendance_correction_approved_leave(PDO $pdo, int $studentId, string $date): ?array
{
    $query = $pdo->prepare(
        'SELECT pi.id_pengajuan, pi.jenis_pengajuan, pi.tanggal_mulai, pi.tanggal_selesai '
        . 'FROM pengajuan_izin AS pi INNER JOIN verifikasi_izin AS verification '
        . 'ON verification.id_pengajuan = pi.id_pengajuan '
        . 'WHERE pi.id_siswa = :student_id AND pi.status_pengajuan = :request_status '
        . 'AND verification.keputusan = :decision AND pi.tanggal_mulai <= :date_end '
        . 'AND pi.tanggal_selesai >= :date_start LIMIT 2 FOR UPDATE'
    );
    $query->execute([
        'student_id' => $studentId,
        'request_status' => 'Disetujui',
        'decision' => 'Disetujui',
        'date_end' => $date,
        'date_start' => $date,
    ]);
    $requests = $query->fetchAll(PDO::FETCH_ASSOC);
    if (count($requests) > 1) {
        throw new RuntimeException('Terdapat lebih dari satu pengajuan disetujui pada tanggal ini. Minta Operator/TU meninjau data terkait.');
    }

    return $requests[0] ?? null;
}

function attendance_correction_linked_early_request(PDO $pdo, int $departureId): ?array
{
    $query = $pdo->prepare(
        'SELECT id_pulang_awal, id_siswa, tanggal, status FROM kepulangan_awal '
        . 'WHERE id_kepulangan = :departure_id LIMIT 1 FOR UPDATE'
    );
    $query->execute(['departure_id' => $departureId]);
    $request = $query->fetch(PDO::FETCH_ASSOC);

    return $request === false ? null : $request;
}

function attendance_correction_available_early_request(PDO $pdo, int $studentId, string $date): ?array
{
    $query = $pdo->prepare(
        'SELECT id_pulang_awal, id_siswa, tanggal, status FROM kepulangan_awal '
        . 'WHERE id_siswa = :student_id AND tanggal = :request_date '
        . 'AND status = :approved_status AND id_kepulangan IS NULL '
        . 'ORDER BY id_pulang_awal LIMIT 2 FOR UPDATE'
    );
    $query->execute([
        'student_id' => $studentId,
        'request_date' => $date,
        'approved_status' => 'Disetujui',
    ]);
    $requests = $query->fetchAll(PDO::FETCH_ASSOC);
    if (count($requests) > 1) {
        throw new RuntimeException('Terdapat beberapa persetujuan kepulangan awal yang belum tertaut. Tinjau data tersebut sebelum mengoreksi.');
    }

    return $requests[0] ?? null;
}

function attendance_correction_update(
    PDO $pdo,
    string $target,
    int $recordId,
    array $submitted,
    string $reason,
    array $user
): array {
    $specs = attendance_correction_specs();
    $spec = $specs[$target] ?? null;
    if ($spec === null) {
        throw new RuntimeException('Jenis presensi tidak valid.');
    }
    if (preg_match('/\A.{1,255}\z/us', trim($reason)) !== 1 || preg_match('/\p{C}/u', $reason) === 1) {
        throw new RuntimeException('Alasan koreksi wajib diisi dan maksimal 255 karakter.');
    }
    $reason = trim($reason);
    foreach ($spec['fields'] as $field) {
        if (!array_key_exists($field, $submitted) || !is_string($submitted[$field])) {
            throw new RuntimeException('Data koreksi tidak lengkap atau tidak valid.');
        }
    }
    $newDate = $submitted['tanggal'];
    if (!attendance_correction_date_is_valid($newDate)) {
        throw new RuntimeException('Tanggal presensi tidak valid.');
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
    if ($newDate > $today->format('Y-m-d')) {
        throw new RuntimeException('Tanggal presensi tidak boleh berada di masa depan.');
    }

    $newValues = ['tanggal' => $newDate];
    if (in_array('waktu_kejadian', $spec['fields'], true)) {
        $newTime = $submitted['waktu_kejadian'];
        if (!attendance_correction_time_is_valid($newTime)) {
            throw new RuntimeException('Waktu kejadian tidak valid.');
        }
        $newValues['waktu_kejadian'] = attendance_correction_normalize_time($newTime);
    }
    if ($target === 'presensi_kedatangan') {
        $status = $submitted['status'];
        $minutesValue = $submitted['menit_terlambat'];
        if (!in_array($status, $spec['statuses'], true) || !ctype_digit($minutesValue)) {
            throw new RuntimeException('Status atau menit keterlambatan tidak valid.');
        }
        $minutesLate = (int) $minutesValue;
        if ($minutesLate > 65535
            || $minutesLate !== attendance_correction_minutes_late($newValues['waktu_kejadian'])
            || $status !== ($minutesLate === 0 ? 'Hadir' : 'Terlambat')) {
            throw new RuntimeException('Status dan menit keterlambatan harus sesuai waktu kejadian (batas Hadir pukul 07.00).');
        }
        $newValues['status'] = $status;
        $newValues['menit_terlambat'] = $minutesLate;
    } elseif ($target === 'presensi_kepulangan') {
        $departureType = $submitted['jenis_pulang'];
        if (!in_array($departureType, $spec['statuses'], true)) {
            throw new RuntimeException('Jenis kepulangan tidak valid.');
        }
        $newValues['jenis_pulang'] = $departureType;
    } else {
        $status = $submitted['status'];
        if (!in_array($status, $spec['statuses'], true)) {
            throw new RuntimeException('Status presensi kelas tidak valid.');
        }
        $newValues['status'] = $status;
    }

    $pdo->beginTransaction();
    try {
        attendance_correction_assert_user($pdo, $user, ['operator']);
        $actorLock = $pdo->prepare(
            'SELECT u.id_user FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
            . 'WHERE u.id_user = :user_id AND u.is_active = 1 AND r.kode_role = :role_code '
            . 'LIMIT 1 FOR UPDATE'
        );
        $actorLock->execute([
            'user_id' => (int) $user['id_user'],
            'role_code' => 'operator',
        ]);
        if ($actorLock->fetchColumn() === false) {
            throw new RuntimeException('Akun Operator/TU tidak aktif.');
        }

        $primaryKey = $spec['primary_key'];
        $lock = $pdo->prepare(
            'SELECT * FROM ' . $target . ' WHERE ' . $primaryKey . ' = :record_id LIMIT 1 FOR UPDATE'
        );
        $lock->execute(['record_id' => $recordId]);
        $before = $lock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($before)) {
            throw new RuntimeException('Catatan presensi tidak ditemukan.');
        }
        if (attendance_correction_duplicate_exists($pdo, $target, $before, $newDate)) {
            throw new RuntimeException('Tanggal baru akan membuat catatan presensi ganda untuk siswa atau jadwal tersebut.');
        }

        $linkedEarlyRequest = null;
        $newlyLinkedRequest = null;
        if ($target === 'presensi_kepulangan') {
            $linkedEarlyRequest = attendance_correction_linked_early_request($pdo, (int) $before['id_kepulangan']);
            if ($linkedEarlyRequest !== null) {
                if ($linkedEarlyRequest['status'] !== 'Disetujui'
                    || (int) $linkedEarlyRequest['id_siswa'] !== (int) $before['id_siswa']
                    || $linkedEarlyRequest['tanggal'] !== $before['tanggal']
                    || $newDate !== $before['tanggal']
                    || $newValues['jenis_pulang'] !== 'Lebih Awal') {
                    throw new RuntimeException('Koreksi ini akan memutus atau mengubah persetujuan kepulangan awal. Koreksi tanggal/status tidak diizinkan.');
                }
            } elseif ($newValues['jenis_pulang'] === 'Lebih Awal') {
                $newlyLinkedRequest = attendance_correction_available_early_request(
                    $pdo,
                    (int) $before['id_siswa'],
                    $newDate
                );
                if ($newlyLinkedRequest === null) {
                    throw new RuntimeException('Kepulangan Lebih Awal harus memiliki persetujuan pada tanggal yang sama.');
                }
            }
        }

        if ($target === 'presensi_kelas') {
            $approvedOnOldDate = attendance_correction_approved_leave(
                $pdo,
                (int) $before['id_siswa'],
                (string) $before['tanggal']
            );
            $approvedOnNewDate = $newDate === $before['tanggal']
                ? $approvedOnOldDate
                : attendance_correction_approved_leave($pdo, (int) $before['id_siswa'], $newDate);
            if ($approvedOnOldDate !== null
                && ((string) $before['status'] !== (string) $approvedOnOldDate['jenis_pengajuan']
                    || $newDate !== $before['tanggal']
                    || $newValues['status'] !== (string) $approvedOnOldDate['jenis_pengajuan'])) {
                throw new RuntimeException('Presensi ini terkait pengajuan izin/sakit yang disetujui. Tanggal dan status tersebut tidak dapat dilepaskan melalui koreksi biasa.');
            }
            if ($approvedOnNewDate !== null && $newValues['status'] !== (string) $approvedOnNewDate['jenis_pengajuan']) {
                throw new RuntimeException('Status harus tetap sesuai pengajuan izin/sakit yang telah disetujui pada tanggal tersebut.');
            }
        }

        $changed = [];
        foreach ($newValues as $field => $value) {
            $oldValue = $before[$field];
            if ($field === 'menit_terlambat') {
                $oldValue = (string) (int) $oldValue;
            } else {
                $oldValue = (string) $oldValue;
            }
            if ($oldValue !== (string) $value) {
                $changed[$field] = $value;
            }
        }
        if ($changed === []) {
            throw new RuntimeException('Tidak ada perubahan pada catatan presensi.');
        }

        $after = $before;
        foreach ($changed as $field => $value) {
            $after[$field] = $value;
        }

        $setParts = [];
        $updateParameters = ['record_id' => $recordId];
        foreach ($changed as $field => $value) {
            $setParts[] = $field . ' = :' . $field;
            $updateParameters[$field] = $value;
        }
        $update = $pdo->prepare(
            'UPDATE ' . $target . ' SET ' . implode(', ', $setParts)
            . ' WHERE ' . $primaryKey . ' = :record_id'
        );
        $update->execute($updateParameters);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Catatan presensi berubah bersamaan. Muat ulang halaman sebelum mencoba lagi.');
        }

        if ($newlyLinkedRequest !== null) {
            $link = $pdo->prepare(
                'UPDATE kepulangan_awal SET id_kepulangan = :departure_id '
                . 'WHERE id_pulang_awal = :request_id AND id_kepulangan IS NULL AND status = :approved_status'
            );
            $link->execute([
                'departure_id' => (int) $before['id_kepulangan'],
                'request_id' => (int) $newlyLinkedRequest['id_pulang_awal'],
                'approved_status' => 'Disetujui',
            ]);
            if ($link->rowCount() !== 1) {
                throw new RuntimeException('Persetujuan kepulangan awal telah berubah. Muat ulang sebelum mencoba kembali.');
            }
            $after['kepulangan_awal_id'] = (int) $newlyLinkedRequest['id_pulang_awal'];
        } elseif ($linkedEarlyRequest !== null) {
            $before['kepulangan_awal_id'] = (int) $linkedEarlyRequest['id_pulang_awal'];
            $after['kepulangan_awal_id'] = (int) $linkedEarlyRequest['id_pulang_awal'];
        }

        $insertLog = $pdo->prepare(
            'INSERT INTO log_koreksi_presensi '
            . '(tabel_target, id_record_target, id_pengubah, data_sebelum, data_sesudah, alasan_koreksi) '
            . 'VALUES (:target, :record_id, :user_id, :data_before, :data_after, :reason)'
        );
        $insertLog->execute([
            'target' => $target,
            'record_id' => $recordId,
            'user_id' => (int) $user['id_user'],
            'data_before' => json_encode($before, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'data_after' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'reason' => $reason,
        ]);
        $logId = (int) $pdo->lastInsertId();

        $pdo->commit();

        return ['log_id' => $logId, 'before' => $before, 'after' => $after];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
            throw new RuntimeException('Koreksi menyebabkan duplikasi presensi atau relasi kepulangan awal.');
        }
        throw $exception;
    }
}

function attendance_correction_history_scope(string $roleCode): string
{
    if ($roleCode === 'operator' || $roleCode === 'guru_bk') {
        return '1 = 1';
    }
    if ($roleCode === 'guru_piket') {
        return 'log.tabel_target IN (\'presensi_kedatangan\', \'presensi_kepulangan\')';
    }
    if ($roleCode === 'guru_mapel') {
        return 'log.tabel_target = \'presensi_kelas\' AND EXISTS ('
            . 'SELECT 1 FROM jadwal_pelajaran AS scoped_schedule '
            . 'INNER JOIN pegawai AS scoped_teacher ON scoped_teacher.id_pegawai = scoped_schedule.id_guru '
            . 'WHERE scoped_schedule.id_jadwal = CAST(JSON_UNQUOTE(JSON_EXTRACT(log.data_sebelum, \'$.id_jadwal\')) AS UNSIGNED) '
            . 'AND scoped_teacher.id_user = :scope_teacher_user)';
    }

    if ($roleCode === 'wali_kelas') {
        $eventDate = 'COALESCE(JSON_UNQUOTE(JSON_EXTRACT(log.data_sebelum, \'$.tanggal\')), '
            . 'DATE_FORMAT(log.waktu_perubahan, \'%Y-%m-%d\'))';
        $studentId = 'CAST(JSON_UNQUOTE(JSON_EXTRACT(log.data_sebelum, \'$.id_siswa\')) AS UNSIGNED)';

        return 'EXISTS (SELECT 1 FROM riwayat_kelas_siswa AS scoped_history '
            . 'INNER JOIN kelas AS scoped_class ON scoped_class.id_kelas = scoped_history.id_kelas '
            . 'WHERE scoped_history.id_siswa = ' . $studentId . ' '
            . 'AND scoped_class.id_wali_kelas = :scope_homeroom_employee '
            . 'AND (scoped_history.tanggal_mulai IS NULL OR scoped_history.tanggal_mulai <= ' . $eventDate . ') '
            . 'AND (scoped_history.tanggal_selesai IS NULL OR scoped_history.tanggal_selesai >= ' . $eventDate . '))';
    }

    return '1 = 0';
}

function attendance_correction_history_query(
    PDO $pdo,
    array $user,
    array $filters,
    ?int $logId = null,
    int $page = 1,
    int $pageSize = 50
): array {
    $roleCode = $user['role_code'] ?? null;
    if (!is_string($roleCode) || !attendance_correction_history_role_allowed($roleCode)) {
        throw new RuntimeException('Akun ini tidak memiliki kewenangan melihat riwayat koreksi.');
    }
    attendance_correction_assert_user($pdo, $user, [$roleCode]);
    if ($page < 1 || $pageSize < 1 || $pageSize > 100) {
        throw new RuntimeException('Halaman riwayat koreksi tidak valid.');
    }

    $startDate = $filters['tanggal_mulai'] ?? null;
    $endDate = $filters['tanggal_selesai'] ?? null;
    $searchStudent = $filters['siswa'] ?? '';
    $searchOfficer = $filters['petugas'] ?? '';
    $target = $filters['jenis'] ?? '';
    if (!is_string($startDate) || !attendance_correction_date_is_valid($startDate)
        || !is_string($endDate) || !attendance_correction_date_is_valid($endDate)
        || $startDate > $endDate || !is_string($searchStudent) || !is_string($searchOfficer)
        || preg_match('/\A.{0,100}\z/us', $searchStudent) !== 1
        || preg_match('/\A.{0,100}\z/us', $searchOfficer) !== 1
        || !is_string($target)
        || !in_array($target, ['', 'presensi_kedatangan', 'presensi_kepulangan', 'presensi_kelas'], true)) {
        throw new RuntimeException('Filter riwayat koreksi tidak valid.');
    }

    $scope = attendance_correction_history_scope($roleCode);
    $eventDate = 'COALESCE(JSON_UNQUOTE(JSON_EXTRACT(log.data_sebelum, \'$.tanggal\')), '
        . 'DATE_FORMAT(log.waktu_perubahan, \'%Y-%m-%d\'))';
    $studentId = 'CAST(JSON_UNQUOTE(JSON_EXTRACT(log.data_sebelum, \'$.id_siswa\')) AS UNSIGNED)';
    $scheduleId = 'CAST(JSON_UNQUOTE(JSON_EXTRACT(log.data_sebelum, \'$.id_jadwal\')) AS UNSIGNED)';
    $sql = 'SELECT log.id_log, log.tabel_target, log.id_record_target, log.data_sebelum, log.data_sesudah, '
        . 'log.alasan_koreksi, DATE_FORMAT(log.waktu_perubahan, \'%Y-%m-%d %H:%i:%s\') AS waktu_perubahan, '
        . 'COALESCE(officer_emp.nama_lengkap, officer.username) AS nama_petugas, '
        . 'officer.username AS username_petugas, officer_role.nama_role AS role_petugas, '
        . 'student.nama_lengkap AS nama_siswa, student.nis, student.nisn, class.nama_kelas, ' . $eventDate . ' AS tanggal_presensi '
        . 'FROM log_koreksi_presensi AS log '
        . 'INNER JOIN users AS officer ON officer.id_user = log.id_pengubah '
        . 'LEFT JOIN pegawai AS officer_emp ON officer_emp.id_user = officer.id_user '
        . 'INNER JOIN roles AS officer_role ON officer_role.id_role = officer.id_role '
        . 'LEFT JOIN siswa AS student ON student.id_siswa = ' . $studentId . ' '
        . 'LEFT JOIN jadwal_pelajaran AS schedule ON log.tabel_target = \'presensi_kelas\' '
        . 'AND schedule.id_jadwal = ' . $scheduleId . ' '
        . 'LEFT JOIN riwayat_kelas_siswa AS history ON history.id_riwayat = ('
        . 'SELECT history_row.id_riwayat FROM riwayat_kelas_siswa AS history_row '
        . 'WHERE history_row.id_siswa = ' . $studentId . ' '
        . 'AND (history_row.tanggal_mulai IS NULL OR history_row.tanggal_mulai <= ' . $eventDate . ') '
        . 'AND (history_row.tanggal_selesai IS NULL OR history_row.tanggal_selesai >= ' . $eventDate . ') '
        . "ORDER BY COALESCE(history_row.tanggal_mulai, '1000-01-01') DESC, "
        . 'history_row.id_riwayat DESC LIMIT 1) '
        . 'LEFT JOIN kelas AS class ON class.id_kelas = COALESCE(schedule.id_kelas, history.id_kelas, student.id_kelas) '
        . 'WHERE (' . $scope . ')';
    $parameters = [];
    if ($logId === null) {
        $sql .= ' AND DATE(log.waktu_perubahan) BETWEEN :start_date AND :end_date';
        $parameters['start_date'] = $startDate;
        $parameters['end_date'] = $endDate;
    }
    if ($roleCode === 'guru_mapel') {
        $parameters['scope_teacher_user'] = (int) $user['id_user'];
    } elseif ($roleCode === 'wali_kelas') {
        $employeeQuery = $pdo->prepare(
            'SELECT id_pegawai FROM pegawai WHERE id_user = :user_id LIMIT 1'
        );
        $employeeQuery->execute(['user_id' => (int) $user['id_user']]);
        $employeeId = $employeeQuery->fetchColumn();
        if ($employeeId === false) {
            throw new RuntimeException('Data pegawai wali kelas tidak ditemukan.');
        }
        $parameters['scope_homeroom_employee'] = (int) $employeeId;
    }
    if ($logId === null && $target !== '') {
        $sql .= ' AND log.tabel_target = :target_type';
        $parameters['target_type'] = $target;
    }
    if ($logId === null && $searchStudent !== '') {
        $sql .= ' AND (student.nama_lengkap LIKE :student_search OR student.nis LIKE :student_nis_search OR student.nisn LIKE :student_nisn_search)';
        $parameters['student_search'] = '%' . $searchStudent . '%';
        $parameters['student_nis_search'] = '%' . $searchStudent . '%';
        $parameters['student_nisn_search'] = '%' . $searchStudent . '%';
    }
    if ($logId === null && $searchOfficer !== '') {
        $sql .= ' AND (officer.username LIKE :officer_search OR officer_emp.nama_lengkap LIKE :officer_name_search)';
        $parameters['officer_search'] = '%' . $searchOfficer . '%';
        $parameters['officer_name_search'] = '%' . $searchOfficer . '%';
    }
    if ($logId !== null) {
        if ($logId < 1) {
            throw new RuntimeException('ID riwayat koreksi tidak valid.');
        }
        $sql .= ' AND log.id_log = :log_id';
        $parameters['log_id'] = $logId;
    }

    $countQuery = $pdo->prepare('SELECT COUNT(*) FROM (' . $sql . ') AS visible_logs');
    $countQuery->execute($parameters);
    $total = (int) $countQuery->fetchColumn();
    if ($logId !== null) {
        $query = $pdo->prepare($sql . ' LIMIT 1');
        $query->execute($parameters);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['detail' => null, 'rows' => [], 'total' => 0, 'page' => 1, 'page_count' => 1];
        }
        try {
            $row['data_sebelum'] = json_decode((string) $row['data_sebelum'], true, 512, JSON_THROW_ON_ERROR);
            $row['data_sesudah'] = json_decode((string) $row['data_sesudah'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Data audit log tidak dapat dibaca.', 0, $exception);
        }

        return ['detail' => $row, 'rows' => [], 'total' => 1, 'page' => 1, 'page_count' => 1];
    }

    $offset = ($page - 1) * $pageSize;
    $query = $pdo->prepare(
        $sql . ' ORDER BY log.waktu_perubahan DESC, log.id_log DESC LIMIT :row_limit OFFSET :row_offset'
    );
    foreach ($parameters as $key => $value) {
        $query->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $query->bindValue(':row_limit', $pageSize, PDO::PARAM_INT);
    $query->bindValue(':row_offset', $offset, PDO::PARAM_INT);
    $query->execute();
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $beforeDecoded = json_decode((string) $row['data_sebelum'], true);
        $afterDecoded = json_decode((string) $row['data_sesudah'], true);
        $row['data_sebelum_decoded'] = is_array($beforeDecoded) ? $beforeDecoded : [];
        $row['data_sesudah_decoded'] = is_array($afterDecoded) ? $afterDecoded : [];
        $row['summary'] = attendance_correction_summarize_change(
            (string) $row['tabel_target'],
            $row['data_sebelum_decoded'],
            $row['data_sesudah_decoded']
        );
    }
    unset($row);

    return [
        'detail' => null,
        'rows' => $rows,
        'total' => $total,
        'page' => $page,
        'page_count' => max(1, (int) ceil($total / $pageSize)),
    ];
}
