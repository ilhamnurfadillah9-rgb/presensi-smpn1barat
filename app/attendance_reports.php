<?php

declare(strict_types=1);

require_once __DIR__ . '/attendance_corrections.php';

function attendance_report_allowed_roles(): array
{
    return [
        'operator',
        'waka_kesiswaan',
        'kepala_sekolah',
        'guru_bk',
        'wali_kelas',
        'guru_mapel',
        'guru_piket',
    ];
}

function attendance_report_role_allowed(string $roleCode): bool
{
    return in_array($roleCode, attendance_report_allowed_roles(), true);
}

function attendance_report_context(PDO $pdo, array $user): array
{
    $roleCode = $user['role_code'] ?? '';
    if (!is_string($roleCode) || !attendance_report_role_allowed($roleCode)) {
        throw new RuntimeException('Akun ini tidak memiliki kewenangan mengakses rekapitulasi dan laporan presensi.');
    }

    $query = $pdo->prepare(
        'SELECT r.kode_role, u.is_active, p.id_pegawai, COALESCE(p.nama_lengkap, u.username) AS nama_lengkap '
        . 'FROM users AS u '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'WHERE u.id_user = :user_id LIMIT 1'
    );
    $query->execute(['user_id' => (int) ($user['id_user'] ?? 0)]);
    $account = $query->fetch(PDO::FETCH_ASSOC);

    if (!is_array($account)
        || (int) $account['is_active'] !== 1
        || (string) $account['kode_role'] !== $roleCode) {
        throw new RuntimeException('Akun tidak aktif atau kewenangan sesi telah berubah.');
    }

    $employeeId = $account['id_pegawai'] === null ? null : (int) $account['id_pegawai'];
    if (in_array($roleCode, ['wali_kelas', 'guru_mapel'], true) && $employeeId === null) {
        throw new RuntimeException('Data pegawai belum terhubung dengan akun ini.');
    }

    $canGate = $roleCode !== 'guru_mapel';
    $canClass = $roleCode !== 'guru_piket';

    return [
        'role_code' => $roleCode,
        'role_name' => (string) $user['role_name'],
        'user_id' => (int) $user['id_user'],
        'employee_id' => $employeeId,
        'display_name' => (string) $account['nama_lengkap'],
        'can_gate' => $canGate,
        'can_class' => $canClass,
        'is_school_wide' => in_array($roleCode, ['operator', 'waka_kesiswaan', 'kepala_sekolah', 'guru_bk', 'guru_piket'], true),
        'is_read_only' => $roleCode === 'kepala_sekolah',
    ];
}

function attendance_report_months(): array
{
    return [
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
}

function attendance_report_percent(int $numerator, int $denominator): ?float
{
    if ($denominator <= 0) {
        return null;
    }

    return round(($numerator / $denominator) * 100, 1);
}

function attendance_report_format_percent(?float $percent): string
{
    if ($percent === null) {
        return '—';
    }

    return number_format($percent, 1, ',', '.') . '%';
}

function attendance_report_school_years(PDO $pdo): array
{
    return $pdo->query(
        'SELECT id_tahun_ajaran, nama_tahun, semester, is_aktif '
        . 'FROM tahun_ajaran '
        . "ORDER BY nama_tahun DESC, FIELD(semester, 'Ganjil', 'Genap')"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function attendance_report_classes(PDO $pdo, array $context, int $yearId = 0): array
{
    $roleCode = $context['role_code'];
    $conditions = [];
    $parameters = [];

    if ($yearId > 0) {
        $conditions[] = 'k.id_tahun_ajaran = :year_id';
        $parameters['year_id'] = $yearId;
    }
    if ($roleCode === 'wali_kelas') {
        $conditions[] = 'k.id_wali_kelas = :homeroom_id';
        $parameters['homeroom_id'] = $context['employee_id'];
    } elseif ($roleCode === 'guru_mapel') {
        $conditions[] = 'EXISTS (SELECT 1 FROM jadwal_pelajaran AS jp '
            . 'WHERE jp.id_kelas = k.id_kelas AND jp.id_guru = :teacher_id)';
        $parameters['teacher_id'] = $context['employee_id'];
    }

    $where = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions) . ' ';
    $query = $pdo->prepare(
        'SELECT k.id_kelas, k.id_tahun_ajaran, k.nama_kelas, k.tingkat, '
        . 'ta.nama_tahun, ta.semester, ta.is_aktif, '
        . 'p.nama_lengkap AS wali_nama '
        . 'FROM kelas AS k '
        . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'LEFT JOIN pegawai AS p ON p.id_pegawai = k.id_wali_kelas '
        . $where
        . 'ORDER BY ta.nama_tahun DESC, k.tingkat, k.nama_kelas'
    );
    $query->execute($parameters);

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function attendance_report_students(PDO $pdo, array $context, int $classId = 0, int $yearId = 0): array
{
    $roleCode = $context['role_code'];
    $conditions = [];
    $parameters = [];

    if ($classId > 0) {
        $conditions[] = 'k.id_kelas = :class_id';
        $parameters['class_id'] = $classId;
    }
    if ($yearId > 0) {
        $conditions[] = 'k.id_tahun_ajaran = :year_id';
        $parameters['year_id'] = $yearId;
    }
    if ($roleCode === 'wali_kelas') {
        $conditions[] = 'k.id_wali_kelas = :homeroom_id';
        $parameters['homeroom_id'] = $context['employee_id'];
    } elseif ($roleCode === 'guru_mapel') {
        $conditions[] = 'EXISTS (SELECT 1 FROM jadwal_pelajaran AS jp '
            . 'WHERE jp.id_kelas = k.id_kelas AND jp.id_guru = :teacher_id)';
        $parameters['teacher_id'] = $context['employee_id'];
    }

    $where = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions) . ' ';
    $query = $pdo->prepare(
        'SELECT DISTINCT s.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.id_kelas, k.nama_kelas '
        . 'FROM siswa AS s '
        . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . $where
        . 'ORDER BY k.nama_kelas, s.nama_lengkap'
    );
    $query->execute($parameters);

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function attendance_report_resolve_period(string $mode, array $input, DateTimeImmutable $today): array
{
    $jakarta = new DateTimeZone('Asia/Jakarta');
    $months = attendance_report_months();

    if ($mode === 'harian') {
        $date = isset($input['tanggal']) && is_string($input['tanggal']) && attendance_correction_date_is_valid($input['tanggal'])
            ? $input['tanggal']
            : $today->format('Y-m-d');
        return [
            'mode' => 'harian',
            'start' => $date,
            'end' => $date,
            'tanggal' => $date,
            'bulan' => (int) substr($date, 5, 2),
            'tahun' => (int) substr($date, 0, 4),
            'label' => attendance_correction_indonesian_date($date, true, false),
            'short_label' => attendance_correction_indonesian_date($date, false, false),
        ];
    }

    if ($mode === 'mingguan') {
        $anchor = isset($input['tanggal']) && is_string($input['tanggal']) && attendance_correction_date_is_valid($input['tanggal'])
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $input['tanggal'], $jakarta)
            : $today;
        $dayOfWeek = (int) $anchor->format('N'); // 1=Mon..7=Sun
        $startObj = $anchor->sub(new DateInterval('P' . ($dayOfWeek - 1) . 'D'));
        $endObj = $startObj->add(new DateInterval('P6D'));
        $start = $startObj->format('Y-m-d');
        $end = $endObj->format('Y-m-d');
        return [
            'mode' => 'mingguan',
            'start' => $start,
            'end' => $end,
            'tanggal' => $anchor->format('Y-m-d'),
            'bulan' => (int) $anchor->format('n'),
            'tahun' => (int) $anchor->format('Y'),
            'label' => 'Minggu ' . attendance_correction_indonesian_date($start, false, true)
                . ' – ' . attendance_correction_indonesian_date($end, false, false),
            'short_label' => attendance_correction_indonesian_date($start, false, true)
                . ' – ' . attendance_correction_indonesian_date($end, false, true),
        ];
    }

    if ($mode === 'bulanan') {
        $month = isset($input['bulan']) && is_string($input['bulan']) && ctype_digit($input['bulan'])
            ? (int) $input['bulan']
            : (int) $today->format('n');
        $year = isset($input['tahun']) && is_string($input['tahun']) && ctype_digit($input['tahun'])
            ? (int) $input['tahun']
            : (int) $today->format('Y');
        if ($month < 1 || $month > 12) {
            $month = (int) $today->format('n');
        }
        if ($year < 2000 || $year > 2100) {
            $year = (int) $today->format('Y');
        }
        $startObj = DateTimeImmutable::createFromFormat('!Y-n-j', $year . '-' . $month . '-1', $jakarta);
        $endObj = $startObj->modify('last day of this month');
        $start = $startObj->format('Y-m-d');
        $end = $endObj->format('Y-m-d');
        return [
            'mode' => 'bulanan',
            'start' => $start,
            'end' => $end,
            'tanggal' => $today->format('Y-m-d'),
            'bulan' => $month,
            'tahun' => $year,
            'label' => $months[$month] . ' ' . $year,
            'short_label' => $months[$month] . ' ' . $year,
        ];
    }

    // rentang / semester / custom
    $defaultStart = $today->sub(new DateInterval('P29D'))->format('Y-m-d');
    $defaultEnd = $today->format('Y-m-d');
    $start = isset($input['tanggal_mulai']) && is_string($input['tanggal_mulai']) && attendance_correction_date_is_valid($input['tanggal_mulai'])
        ? $input['tanggal_mulai']
        : $defaultStart;
    $end = isset($input['tanggal_selesai']) && is_string($input['tanggal_selesai']) && attendance_correction_date_is_valid($input['tanggal_selesai'])
        ? $input['tanggal_selesai']
        : $defaultEnd;
    if ($start > $end) {
        $start = $defaultStart;
        $end = $defaultEnd;
    }

    return [
        'mode' => 'rentang',
        'start' => $start,
        'end' => $end,
        'tanggal' => $end,
        'bulan' => (int) substr($end, 5, 2),
        'tahun' => (int) substr($end, 0, 4),
        'label' => attendance_correction_indonesian_date($start) . ' – ' . attendance_correction_indonesian_date($end),
        'short_label' => attendance_correction_indonesian_date($start, false, true)
            . ' – ' . attendance_correction_indonesian_date($end, false, true),
    ];
}

function attendance_report_parse_filters(array $input, array $context, array $schoolYears, array $allowedClasses): array
{
    $jakarta = new DateTimeZone('Asia/Jakarta');
    $today = new DateTimeImmutable('today', $jakarta);

    $allowedViews = ['harian', 'mingguan', 'bulanan', 'rentang', 'siswa', 'kelas', 'ekspor'];
    $view = isset($input['view']) && is_string($input['view']) && in_array($input['view'], $allowedViews, true)
        ? $input['view']
        : 'harian';

    $periodMode = $view;
    if (in_array($view, ['siswa', 'kelas', 'ekspor'], true)) {
        $periodMode = isset($input['periode']) && is_string($input['periode']) && in_array($input['periode'], ['harian', 'mingguan', 'bulanan', 'rentang'], true)
            ? $input['periode']
            : 'bulanan';
    }
    $period = attendance_report_resolve_period($periodMode, $input, $today);

    $validYearIds = [];
    $activeYearId = 0;
    foreach ($schoolYears as $y) {
        $yid = (int) $y['id_tahun_ajaran'];
        $validYearIds[$yid] = $y;
        if ((int) $y['is_aktif'] === 1) {
            $activeYearId = $yid;
        }
    }
    $yearId = 0;
    if (isset($input['id_tahun_ajaran']) && is_string($input['id_tahun_ajaran']) && ctype_digit($input['id_tahun_ajaran'])) {
        $candidate = (int) $input['id_tahun_ajaran'];
        if (isset($validYearIds[$candidate])) {
            $yearId = $candidate;
        }
    } elseif (!isset($input['id_tahun_ajaran']) && $activeYearId > 0) {
        $yearId = $activeYearId;
    }

    $validClassIds = [];
    foreach ($allowedClasses as $c) {
        $validClassIds[(int) $c['id_kelas']] = $c;
    }
    $classId = 0;
    $errors = [];
    if (isset($input['id_kelas']) && is_string($input['id_kelas']) && $input['id_kelas'] !== '') {
        if (!ctype_digit($input['id_kelas']) || !isset($validClassIds[(int) $input['id_kelas']])) {
            $errors[] = 'Kelas yang dipilih tidak tersedia dalam kewenangan akun Anda.';
        } else {
            $classId = (int) $input['id_kelas'];
        }
    }

    $studentId = 0;
    if (isset($input['id_siswa']) && is_string($input['id_siswa']) && $input['id_siswa'] !== '') {
        if (!ctype_digit($input['id_siswa']) || (int) $input['id_siswa'] < 1) {
            $errors[] = 'Siswa tidak valid.';
        } else {
            $studentId = (int) $input['id_siswa'];
        }
    }

    $allowedTypes = [];
    if ($context['can_gate']) {
        $allowedTypes[] = 'Kedatangan';
        $allowedTypes[] = 'Kepulangan';
    }
    if ($context['can_class']) {
        $allowedTypes[] = 'Kelas';
    }
    $type = '';
    if (isset($input['jenis']) && is_string($input['jenis']) && $input['jenis'] !== '') {
        if (!in_array($input['jenis'], $allowedTypes, true)) {
            $errors[] = 'Jenis presensi tidak tersedia untuk kewenangan akun Anda.';
        } else {
            $type = $input['jenis'];
        }
    }

    $allowedStatuses = [];
    if ($context['can_gate']) {
        $allowedStatuses = array_merge($allowedStatuses, ['Hadir', 'Terlambat', 'Normal', 'Lebih Awal']);
    }
    if ($context['can_class']) {
        $allowedStatuses = array_merge($allowedStatuses, ['Hadir', 'Izin', 'Sakit', 'Alpa']);
    }
    $allowedStatuses = array_values(array_unique($allowedStatuses));
    $status = '';
    if (isset($input['status']) && is_string($input['status']) && $input['status'] !== '') {
        if (!in_array($input['status'], $allowedStatuses, true)) {
            $errors[] = 'Status yang dipilih tidak valid untuk kewenangan akun Anda.';
        } else {
            $status = $input['status'];
        }
    }

    $search = '';
    if (isset($input['q']) && is_string($input['q'])) {
        $trimmed = trim($input['q']);
        if (preg_match('/\A.{0,100}\z/us', $trimmed) !== 1) {
            $errors[] = 'Kata kunci pencarian maksimal 100 karakter.';
        } else {
            $search = $trimmed;
        }
    }

    $page = isset($input['page']) && is_string($input['page']) && ctype_digit($input['page'])
        ? max(1, (int) $input['page'])
        : 1;

    return [
        'view' => $view,
        'period' => $period,
        'id_tahun_ajaran' => $yearId,
        'id_kelas' => $classId,
        'id_siswa' => $studentId,
        'jenis' => $type,
        'status' => $status,
        'q' => $search,
        'page' => $page,
        'allowed_types' => $allowedTypes,
        'allowed_statuses' => $allowedStatuses,
        'errors' => $errors,
    ];
}

function attendance_report_history_join(string $recordAlias, string $studentAlias): string
{
    return 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_riwayat = ('
        . 'SELECT hr.id_riwayat FROM riwayat_kelas_siswa AS hr '
        . 'WHERE hr.id_siswa = ' . $studentAlias . '.id_siswa '
        . 'AND (hr.tanggal_mulai IS NULL OR hr.tanggal_mulai <= ' . $recordAlias . '.tanggal) '
        . 'AND (hr.tanggal_selesai IS NULL OR hr.tanggal_selesai >= ' . $recordAlias . '.tanggal) '
        . "ORDER BY COALESCE(hr.tanggal_mulai, '1000-01-01') DESC, hr.id_riwayat DESC LIMIT 1) ";
}

function attendance_report_gate_where(
    string $alias,
    array $context,
    array $filters,
    string $prefix
): array {
    $where = [$alias . '.tanggal BETWEEN :' . $prefix . '_start AND :' . $prefix . '_end'];
    $params = [
        $prefix . '_start' => $filters['period']['start'],
        $prefix . '_end' => $filters['period']['end'],
    ];

    if ($context['role_code'] === 'wali_kelas') {
        $where[] = 'k.id_wali_kelas = :' . $prefix . '_homeroom';
        $params[$prefix . '_homeroom'] = $context['employee_id'];
    }
    if ($filters['id_tahun_ajaran'] > 0) {
        $where[] = 'k.id_tahun_ajaran = :' . $prefix . '_year';
        $params[$prefix . '_year'] = $filters['id_tahun_ajaran'];
    }
    if ($filters['id_kelas'] > 0) {
        $where[] = 'k.id_kelas = :' . $prefix . '_class';
        $params[$prefix . '_class'] = $filters['id_kelas'];
    }
    if ($filters['id_siswa'] > 0) {
        $where[] = 's.id_siswa = :' . $prefix . '_student';
        $params[$prefix . '_student'] = $filters['id_siswa'];
    }
    if ($filters['q'] !== '') {
        $where[] = '(s.nama_lengkap LIKE :' . $prefix . '_q1 OR s.nis LIKE :' . $prefix . '_q2 OR s.nisn LIKE :' . $prefix . '_q3 OR k.nama_kelas LIKE :' . $prefix . '_q4)';
        $pattern = '%' . $filters['q'] . '%';
        $params[$prefix . '_q1'] = $pattern;
        $params[$prefix . '_q2'] = $pattern;
        $params[$prefix . '_q3'] = $pattern;
        $params[$prefix . '_q4'] = $pattern;
    }

    return ['sql' => implode(' AND ', $where), 'params' => $params];
}

function attendance_report_class_where(
    array $context,
    array $filters,
    string $prefix
): array {
    $where = ['pc.tanggal BETWEEN :' . $prefix . '_start AND :' . $prefix . '_end'];
    $params = [
        $prefix . '_start' => $filters['period']['start'],
        $prefix . '_end' => $filters['period']['end'],
    ];

    if ($context['role_code'] === 'wali_kelas') {
        $where[] = 'k.id_wali_kelas = :' . $prefix . '_homeroom';
        $params[$prefix . '_homeroom'] = $context['employee_id'];
    } elseif ($context['role_code'] === 'guru_mapel') {
        $where[] = 'jp.id_guru = :' . $prefix . '_teacher';
        $params[$prefix . '_teacher'] = $context['employee_id'];
    }
    if ($filters['id_tahun_ajaran'] > 0) {
        $where[] = 'k.id_tahun_ajaran = :' . $prefix . '_year';
        $params[$prefix . '_year'] = $filters['id_tahun_ajaran'];
    }
    if ($filters['id_kelas'] > 0) {
        $where[] = 'k.id_kelas = :' . $prefix . '_class';
        $params[$prefix . '_class'] = $filters['id_kelas'];
    }
    if ($filters['id_siswa'] > 0) {
        $where[] = 's.id_siswa = :' . $prefix . '_student';
        $params[$prefix . '_student'] = $filters['id_siswa'];
    }
    if ($filters['q'] !== '') {
        $where[] = '(s.nama_lengkap LIKE :' . $prefix . '_q1 OR s.nis LIKE :' . $prefix . '_q2 OR s.nisn LIKE :' . $prefix . '_q3 OR k.nama_kelas LIKE :' . $prefix . '_q4)';
        $pattern = '%' . $filters['q'] . '%';
        $params[$prefix . '_q1'] = $pattern;
        $params[$prefix . '_q2'] = $pattern;
        $params[$prefix . '_q3'] = $pattern;
        $params[$prefix . '_q4'] = $pattern;
    }

    return ['sql' => implode(' AND ', $where), 'params' => $params];
}

function attendance_report_summary(PDO $pdo, array $context, array $filters): array
{
    $arrival = [
        'total' => 0,
        'hadir' => 0,
        'terlambat' => 0,
        'menit_terlambat' => 0,
        'persen_hadir' => null,
        'persen_tepat_waktu' => null,
    ];
    $departure = [
        'total' => 0,
        'normal' => 0,
        'lebih_awal' => 0,
    ];
    $class = [
        'total' => 0,
        'hadir' => 0,
        'izin' => 0,
        'sakit' => 0,
        'alpa' => 0,
        'persen_hadir' => null,
    ];

    if ($context['can_gate']) {
        $aw = attendance_report_gate_where('a', $context, $filters, 'arr');
        $aq = $pdo->prepare(
            'SELECT COUNT(*) AS total, '
            . "SUM(a.status = 'Hadir') AS hadir, "
            . "SUM(a.status = 'Terlambat') AS terlambat, "
            . 'COALESCE(SUM(a.menit_terlambat), 0) AS menit_terlambat '
            . 'FROM presensi_kedatangan AS a '
            . 'INNER JOIN siswa AS s ON s.id_siswa = a.id_siswa '
            . attendance_report_history_join('a', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $aw['sql']
        );
        $aq->execute($aw['params']);
        $ar = $aq->fetch(PDO::FETCH_ASSOC) ?: [];
        $arrival['total'] = (int) ($ar['total'] ?? 0);
        $arrival['hadir'] = (int) ($ar['hadir'] ?? 0);
        $arrival['terlambat'] = (int) ($ar['terlambat'] ?? 0);
        $arrival['menit_terlambat'] = (int) ($ar['menit_terlambat'] ?? 0);
        $arrival['persen_hadir'] = attendance_report_percent($arrival['hadir'] + $arrival['terlambat'], $arrival['total']);
        $arrival['persen_tepat_waktu'] = attendance_report_percent($arrival['hadir'], $arrival['total']);

        $dw = attendance_report_gate_where('d', $context, $filters, 'dep');
        $dq = $pdo->prepare(
            'SELECT COUNT(*) AS total, '
            . "SUM(d.jenis_pulang = 'Normal') AS normal_count, "
            . "SUM(d.jenis_pulang = 'Lebih Awal') AS early_count "
            . 'FROM presensi_kepulangan AS d '
            . 'INNER JOIN siswa AS s ON s.id_siswa = d.id_siswa '
            . attendance_report_history_join('d', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $dw['sql']
        );
        $dq->execute($dw['params']);
        $dr = $dq->fetch(PDO::FETCH_ASSOC) ?: [];
        $departure['total'] = (int) ($dr['total'] ?? 0);
        $departure['normal'] = (int) ($dr['normal_count'] ?? 0);
        $departure['lebih_awal'] = (int) ($dr['early_count'] ?? 0);
    }

    if ($context['can_class']) {
        $cw = attendance_report_class_where($context, $filters, 'cls');
        $cq = $pdo->prepare(
            'SELECT COUNT(*) AS total, '
            . "SUM(pc.status = 'Hadir') AS hadir, "
            . "SUM(pc.status = 'Izin') AS izin, "
            . "SUM(pc.status = 'Sakit') AS sakit, "
            . "SUM(pc.status = 'Alpa') AS alpa "
            . 'FROM presensi_kelas AS pc '
            . 'INNER JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
            . 'INNER JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
            . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
            . 'WHERE ' . $cw['sql']
        );
        $cq->execute($cw['params']);
        $cr = $cq->fetch(PDO::FETCH_ASSOC) ?: [];
        $class['total'] = (int) ($cr['total'] ?? 0);
        $class['hadir'] = (int) ($cr['hadir'] ?? 0);
        $class['izin'] = (int) ($cr['izin'] ?? 0);
        $class['sakit'] = (int) ($cr['sakit'] ?? 0);
        $class['alpa'] = (int) ($cr['alpa'] ?? 0);
        $class['persen_hadir'] = attendance_report_percent($class['hadir'], $class['total']);
    }

    return [
        'arrival' => $arrival,
        'departure' => $departure,
        'class' => $class,
    ];
}

function attendance_report_trend(PDO $pdo, array $context, array $filters): array
{
    $mode = $filters['period']['mode'];
    $useWeeklyBuckets = $mode === 'bulanan';

    $rows = [];
    if ($context['can_class']) {
        $cw = attendance_report_class_where($context, $filters, 'tc');
        $bucketExpr = $useWeeklyBuckets
            ? "CONCAT('Pekan ', LEAST(5, FLOOR((DAY(pc.tanggal) - 1) / 7) + 1))"
            : "DATE_FORMAT(pc.tanggal, '%Y-%m-%d')";
        $orderExpr = $useWeeklyBuckets
            ? 'MIN(pc.tanggal)'
            : 'pc.tanggal';
        $sql = 'SELECT ' . $bucketExpr . ' AS bucket, '
            . 'COUNT(*) AS total, '
            . "SUM(pc.status = 'Hadir') AS hadir, "
            . "SUM(pc.status = 'Izin') AS izin, "
            . "SUM(pc.status = 'Sakit') AS sakit, "
            . "SUM(pc.status = 'Alpa') AS alpa "
            . 'FROM presensi_kelas AS pc '
            . 'INNER JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
            . 'INNER JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
            . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
            . 'WHERE ' . $cw['sql']
            . ' GROUP BY bucket ORDER BY ' . $orderExpr;
        $q = $pdo->prepare($sql);
        $q->execute($cw['params']);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $total = (int) $r['total'];
            $hadir = (int) $r['hadir'];
            $label = $useWeeklyBuckets
                ? (string) $r['bucket']
                : attendance_correction_indonesian_date((string) $r['bucket'], false, true);
            $rows[] = [
                'key' => (string) $r['bucket'],
                'label' => $label,
                'source' => 'Presensi Kelas',
                'total' => $total,
                'hadir' => $hadir,
                'secondary' => (int) $r['izin'] + (int) $r['sakit'] + (int) $r['alpa'],
                'detail' => $hadir . ' hadir · ' . (int) $r['izin'] . ' izin · ' . (int) $r['sakit'] . ' sakit · ' . (int) $r['alpa'] . ' alpa',
                'percent' => attendance_report_percent($hadir, $total) ?? 0.0,
            ];
        }
    } elseif ($context['can_gate']) {
        $aw = attendance_report_gate_where('a', $context, $filters, 'ta');
        $bucketExpr = $useWeeklyBuckets
            ? "CONCAT('Pekan ', LEAST(5, FLOOR((DAY(a.tanggal) - 1) / 7) + 1))"
            : "DATE_FORMAT(a.tanggal, '%Y-%m-%d')";
        $orderExpr = $useWeeklyBuckets
            ? 'MIN(a.tanggal)'
            : 'a.tanggal';
        $sql = 'SELECT ' . $bucketExpr . ' AS bucket, '
            . 'COUNT(*) AS total, '
            . "SUM(a.status = 'Hadir') AS hadir, "
            . "SUM(a.status = 'Terlambat') AS terlambat "
            . 'FROM presensi_kedatangan AS a '
            . 'INNER JOIN siswa AS s ON s.id_siswa = a.id_siswa '
            . attendance_report_history_join('a', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $aw['sql']
            . ' GROUP BY bucket ORDER BY ' . $orderExpr;
        $q = $pdo->prepare($sql);
        $q->execute($aw['params']);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $total = (int) $r['total'];
            $hadir = (int) $r['hadir'];
            $terlambat = (int) $r['terlambat'];
            $label = $useWeeklyBuckets
                ? (string) $r['bucket']
                : attendance_correction_indonesian_date((string) $r['bucket'], false, true);
            $rows[] = [
                'key' => (string) $r['bucket'],
                'label' => $label,
                'source' => 'Kedatangan',
                'total' => $total,
                'hadir' => $hadir,
                'secondary' => $terlambat,
                'detail' => $hadir . ' tepat waktu · ' . $terlambat . ' terlambat',
                'percent' => attendance_report_percent($hadir, $total) ?? 0.0,
            ];
        }
    }

    return [
        'source' => $context['can_class'] ? 'Presensi Kelas' : 'Presensi Kedatangan',
        'basis_label' => $context['can_class']
            ? 'Persentase Hadir terhadap catatan presensi kelas'
            : 'Persentase Tepat Waktu terhadap catatan kedatangan',
        'rows' => $rows,
    ];
}

function attendance_report_class_breakdown(PDO $pdo, array $context, array $filters): array
{
    $byClass = [];

    if ($context['can_gate']) {
        $aw = attendance_report_gate_where('a', $context, $filters, 'bca');
        $aq = $pdo->prepare(
            'SELECT k.id_kelas, k.nama_kelas, k.tingkat, '
            . 'COUNT(*) AS arrival_total, '
            . "SUM(a.status = 'Hadir') AS arrival_hadir, "
            . "SUM(a.status = 'Terlambat') AS arrival_terlambat "
            . 'FROM presensi_kedatangan AS a '
            . 'INNER JOIN siswa AS s ON s.id_siswa = a.id_siswa '
            . attendance_report_history_join('a', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $aw['sql']
            . ' GROUP BY k.id_kelas, k.nama_kelas, k.tingkat'
        );
        $aq->execute($aw['params']);
        foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id_kelas'];
            $byClass[$id] = $byClass[$id] ?? [
                'id_kelas' => $id,
                'nama_kelas' => (string) $r['nama_kelas'],
                'tingkat' => (int) $r['tingkat'],
                'arrival_total' => 0,
                'arrival_hadir' => 0,
                'arrival_terlambat' => 0,
                'departure_total' => 0,
                'departure_normal' => 0,
                'departure_awal' => 0,
                'class_total' => 0,
                'class_hadir' => 0,
                'class_izin' => 0,
                'class_sakit' => 0,
                'class_alpa' => 0,
            ];
            $byClass[$id]['arrival_total'] = (int) $r['arrival_total'];
            $byClass[$id]['arrival_hadir'] = (int) $r['arrival_hadir'];
            $byClass[$id]['arrival_terlambat'] = (int) $r['arrival_terlambat'];
        }

        $dw = attendance_report_gate_where('d', $context, $filters, 'bcd');
        $dq = $pdo->prepare(
            'SELECT k.id_kelas, k.nama_kelas, k.tingkat, '
            . 'COUNT(*) AS dep_total, '
            . "SUM(d.jenis_pulang = 'Normal') AS dep_normal, "
            . "SUM(d.jenis_pulang = 'Lebih Awal') AS dep_awal "
            . 'FROM presensi_kepulangan AS d '
            . 'INNER JOIN siswa AS s ON s.id_siswa = d.id_siswa '
            . attendance_report_history_join('d', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $dw['sql']
            . ' GROUP BY k.id_kelas, k.nama_kelas, k.tingkat'
        );
        $dq->execute($dw['params']);
        foreach ($dq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id_kelas'];
            $byClass[$id] = $byClass[$id] ?? [
                'id_kelas' => $id,
                'nama_kelas' => (string) $r['nama_kelas'],
                'tingkat' => (int) $r['tingkat'],
                'arrival_total' => 0,
                'arrival_hadir' => 0,
                'arrival_terlambat' => 0,
                'departure_total' => 0,
                'departure_normal' => 0,
                'departure_awal' => 0,
                'class_total' => 0,
                'class_hadir' => 0,
                'class_izin' => 0,
                'class_sakit' => 0,
                'class_alpa' => 0,
            ];
            $byClass[$id]['departure_total'] = (int) $r['dep_total'];
            $byClass[$id]['departure_normal'] = (int) $r['dep_normal'];
            $byClass[$id]['departure_awal'] = (int) $r['dep_awal'];
        }
    }

    if ($context['can_class']) {
        $cw = attendance_report_class_where($context, $filters, 'bcc');
        $cq = $pdo->prepare(
            'SELECT k.id_kelas, k.nama_kelas, k.tingkat, '
            . 'COUNT(*) AS class_total, '
            . "SUM(pc.status = 'Hadir') AS class_hadir, "
            . "SUM(pc.status = 'Izin') AS class_izin, "
            . "SUM(pc.status = 'Sakit') AS class_sakit, "
            . "SUM(pc.status = 'Alpa') AS class_alpa "
            . 'FROM presensi_kelas AS pc '
            . 'INNER JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
            . 'INNER JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
            . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
            . 'WHERE ' . $cw['sql']
            . ' GROUP BY k.id_kelas, k.nama_kelas, k.tingkat'
        );
        $cq->execute($cw['params']);
        foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id_kelas'];
            $byClass[$id] = $byClass[$id] ?? [
                'id_kelas' => $id,
                'nama_kelas' => (string) $r['nama_kelas'],
                'tingkat' => (int) $r['tingkat'],
                'arrival_total' => 0,
                'arrival_hadir' => 0,
                'arrival_terlambat' => 0,
                'departure_total' => 0,
                'departure_normal' => 0,
                'departure_awal' => 0,
                'class_total' => 0,
                'class_hadir' => 0,
                'class_izin' => 0,
                'class_sakit' => 0,
                'class_alpa' => 0,
            ];
            $byClass[$id]['class_total'] = (int) $r['class_total'];
            $byClass[$id]['class_hadir'] = (int) $r['class_hadir'];
            $byClass[$id]['class_izin'] = (int) $r['class_izin'];
            $byClass[$id]['class_sakit'] = (int) $r['class_sakit'];
            $byClass[$id]['class_alpa'] = (int) $r['class_alpa'];
        }
    }

    $rows = array_values($byClass);
    foreach ($rows as &$row) {
        $row['arrival_percent'] = attendance_report_percent(
            $row['arrival_hadir'] + $row['arrival_terlambat'],
            $row['arrival_total']
        );
        $row['arrival_ontime_percent'] = attendance_report_percent(
            $row['arrival_hadir'],
            $row['arrival_total']
        );
        $row['class_percent'] = attendance_report_percent(
            $row['class_hadir'],
            $row['class_total']
        );
    }
    unset($row);

    usort($rows, static function (array $a, array $b): int {
        return ($a['tingkat'] <=> $b['tingkat']) ?: strcmp($a['nama_kelas'], $b['nama_kelas']);
    });

    return $rows;
}

function attendance_report_student_breakdown(PDO $pdo, array $context, array $filters): array
{
    $byStudent = [];

    $initStudent = static function (array $r): array {
        return [
            'id_siswa' => (int) $r['id_siswa'],
            'nama_lengkap' => (string) $r['nama_lengkap'],
            'nis' => (string) ($r['nis'] ?? ''),
            'nisn' => (string) ($r['nisn'] ?? ''),
            'nama_kelas' => (string) ($r['nama_kelas'] ?? '—'),
            'arrival_total' => 0,
            'arrival_hadir' => 0,
            'arrival_terlambat' => 0,
            'departure_total' => 0,
            'departure_normal' => 0,
            'departure_awal' => 0,
            'class_total' => 0,
            'class_hadir' => 0,
            'class_izin' => 0,
            'class_sakit' => 0,
            'class_alpa' => 0,
        ];
    };

    if ($context['can_gate']) {
        $aw = attendance_report_gate_where('a', $context, $filters, 'bsa');
        $aq = $pdo->prepare(
            'SELECT s.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas, '
            . 'COUNT(*) AS arrival_total, '
            . "SUM(a.status = 'Hadir') AS arrival_hadir, "
            . "SUM(a.status = 'Terlambat') AS arrival_terlambat "
            . 'FROM presensi_kedatangan AS a '
            . 'INNER JOIN siswa AS s ON s.id_siswa = a.id_siswa '
            . attendance_report_history_join('a', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $aw['sql']
            . ' GROUP BY s.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas'
        );
        $aq->execute($aw['params']);
        foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id_siswa'];
            $byStudent[$id] = $byStudent[$id] ?? $initStudent($r);
            $byStudent[$id]['arrival_total'] += (int) $r['arrival_total'];
            $byStudent[$id]['arrival_hadir'] += (int) $r['arrival_hadir'];
            $byStudent[$id]['arrival_terlambat'] += (int) $r['arrival_terlambat'];
        }

        $dw = attendance_report_gate_where('d', $context, $filters, 'bsd');
        $dq = $pdo->prepare(
            'SELECT s.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas, '
            . 'COUNT(*) AS dep_total, '
            . "SUM(d.jenis_pulang = 'Normal') AS dep_normal, "
            . "SUM(d.jenis_pulang = 'Lebih Awal') AS dep_awal "
            . 'FROM presensi_kepulangan AS d '
            . 'INNER JOIN siswa AS s ON s.id_siswa = d.id_siswa '
            . attendance_report_history_join('d', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $dw['sql']
            . ' GROUP BY s.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas'
        );
        $dq->execute($dw['params']);
        foreach ($dq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id_siswa'];
            $byStudent[$id] = $byStudent[$id] ?? $initStudent($r);
            $byStudent[$id]['departure_total'] += (int) $r['dep_total'];
            $byStudent[$id]['departure_normal'] += (int) $r['dep_normal'];
            $byStudent[$id]['departure_awal'] += (int) $r['dep_awal'];
        }
    }

    if ($context['can_class']) {
        $cw = attendance_report_class_where($context, $filters, 'bsc');
        $cq = $pdo->prepare(
            'SELECT s.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas, '
            . 'COUNT(*) AS class_total, '
            . "SUM(pc.status = 'Hadir') AS class_hadir, "
            . "SUM(pc.status = 'Izin') AS class_izin, "
            . "SUM(pc.status = 'Sakit') AS class_sakit, "
            . "SUM(pc.status = 'Alpa') AS class_alpa "
            . 'FROM presensi_kelas AS pc '
            . 'INNER JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
            . 'INNER JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
            . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
            . 'WHERE ' . $cw['sql']
            . ' GROUP BY s.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas'
        );
        $cq->execute($cw['params']);
        foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (int) $r['id_siswa'];
            $byStudent[$id] = $byStudent[$id] ?? $initStudent($r);
            $byStudent[$id]['class_total'] += (int) $r['class_total'];
            $byStudent[$id]['class_hadir'] += (int) $r['class_hadir'];
            $byStudent[$id]['class_izin'] += (int) $r['class_izin'];
            $byStudent[$id]['class_sakit'] += (int) $r['class_sakit'];
            $byStudent[$id]['class_alpa'] += (int) $r['class_alpa'];
        }
    }

    $rows = array_values($byStudent);
    foreach ($rows as &$row) {
        $row['arrival_ontime_percent'] = attendance_report_percent($row['arrival_hadir'], $row['arrival_total']);
        $row['class_percent'] = attendance_report_percent($row['class_hadir'], $row['class_total']);
    }
    unset($row);

    usort($rows, static function (array $a, array $b): int {
        return strcmp($a['nama_kelas'], $b['nama_kelas']) ?: strcmp($a['nama_lengkap'], $b['nama_lengkap']);
    });

    return $rows;
}

function attendance_report_detail_records(
    PDO $pdo,
    array $context,
    array $filters,
    int $page = 1,
    int $pageSize = 50,
    bool $all = false
): array {
    $parts = [];
    $params = [];

    if ($context['can_gate'] && ($filters['jenis'] === '' || $filters['jenis'] === 'Kedatangan')) {
        $aw = attendance_report_gate_where('a', $context, $filters, 'da');
        $statusCond = '';
        if ($filters['status'] !== '') {
            if (!in_array($filters['status'], ['Hadir', 'Terlambat'], true)) {
                $statusCond = ' AND 1 = 0';
            } else {
                $statusCond = ' AND a.status = :da_status';
                $aw['params']['da_status'] = $filters['status'];
            }
        }
        $parts[] = 'SELECT a.tanggal, \'Kedatangan\' AS jenis, '
            . "TIME_FORMAT(a.waktu_kejadian, '%H:%i:%s') AS waktu, "
            . 's.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas, '
            . 'NULL AS mata_pelajaran, a.status, '
            . "CASE WHEN a.status = 'Terlambat' THEN CONCAT('Terlambat ', a.menit_terlambat, ' menit') ELSE 'Tepat waktu' END AS keterangan, "
            . 'a.sumber_input '
            . 'FROM presensi_kedatangan AS a '
            . 'INNER JOIN siswa AS s ON s.id_siswa = a.id_siswa '
            . attendance_report_history_join('a', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $aw['sql'] . $statusCond;
        $params = array_merge($params, $aw['params']);
    }

    if ($context['can_gate'] && ($filters['jenis'] === '' || $filters['jenis'] === 'Kepulangan')) {
        $dw = attendance_report_gate_where('d', $context, $filters, 'dd');
        $statusCond = '';
        if ($filters['status'] !== '') {
            if (!in_array($filters['status'], ['Normal', 'Lebih Awal'], true)) {
                $statusCond = ' AND 1 = 0';
            } else {
                $statusCond = ' AND d.jenis_pulang = :dd_status';
                $dw['params']['dd_status'] = $filters['status'];
            }
        }
        $parts[] = 'SELECT d.tanggal, \'Kepulangan\' AS jenis, '
            . "TIME_FORMAT(d.waktu_kejadian, '%H:%i:%s') AS waktu, "
            . 's.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas, '
            . 'NULL AS mata_pelajaran, d.jenis_pulang AS status, '
            . "CASE WHEN ka.id_pulang_awal IS NOT NULL THEN CONCAT('Pulang awal disetujui: ', ka.alasan) ELSE 'Kepulangan normal' END AS keterangan, "
            . 'd.sumber_input '
            . 'FROM presensi_kepulangan AS d '
            . 'INNER JOIN siswa AS s ON s.id_siswa = d.id_siswa '
            . 'LEFT JOIN kepulangan_awal AS ka ON ka.id_kepulangan = d.id_kepulangan '
            . attendance_report_history_join('d', 's')
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE ' . $dw['sql'] . $statusCond;
        $params = array_merge($params, $dw['params']);
    }

    if ($context['can_class'] && ($filters['jenis'] === '' || $filters['jenis'] === 'Kelas')) {
        $cw = attendance_report_class_where($context, $filters, 'dc');
        $statusCond = '';
        if ($filters['status'] !== '') {
            if (!in_array($filters['status'], ['Hadir', 'Izin', 'Sakit', 'Alpa'], true)) {
                $statusCond = ' AND 1 = 0';
            } else {
                $statusCond = ' AND pc.status = :dc_status';
                $cw['params']['dc_status'] = $filters['status'];
            }
        }
        $parts[] = 'SELECT pc.tanggal, \'Kelas\' AS jenis, '
            . "TIME_FORMAT(jp.jam_mulai, '%H:%i:%s') AS waktu, "
            . 's.id_siswa, s.nama_lengkap, s.nis, s.nisn, k.nama_kelas, '
            . 'mp.nama_mapel AS mata_pelajaran, pc.status, '
            . "CASE WHEN pc.status IN ('Izin', 'Sakit') THEN COALESCE(("
            . "SELECT CONCAT('Disetujui: ', pi.alasan) FROM pengajuan_izin AS pi "
            . 'INNER JOIN verifikasi_izin AS vi ON vi.id_pengajuan = pi.id_pengajuan '
            . "WHERE pi.id_siswa = pc.id_siswa AND pi.jenis_pengajuan = pc.status "
            . "AND pi.status_pengajuan = 'Disetujui' AND vi.keputusan = 'Disetujui' "
            . 'AND pi.tanggal_mulai <= pc.tanggal AND pi.tanggal_selesai >= pc.tanggal '
            . 'ORDER BY pi.waktu_pengajuan DESC LIMIT 1'
            . "), 'Tercatat di kelas') ELSE 'Tercatat di kelas' END AS keterangan, "
            . 'pc.sumber_input '
            . 'FROM presensi_kelas AS pc '
            . 'INNER JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
            . 'INNER JOIN mata_pelajaran AS mp ON mp.id_mapel = jp.id_mapel '
            . 'INNER JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
            . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
            . 'WHERE ' . $cw['sql'] . $statusCond;
        $params = array_merge($params, $cw['params']);
    }

    if ($parts === []) {
        return ['rows' => [], 'total' => 0, 'page' => 1, 'page_count' => 1];
    }

    $unionSql = implode(' UNION ALL ', $parts);
    $countQuery = $pdo->prepare('SELECT COUNT(*) FROM (' . $unionSql . ') AS rep');
    $countQuery->execute($params);
    $total = (int) $countQuery->fetchColumn();

    if ($all) {
        $limit = min(5000, max(1, $total));
        $sql = 'SELECT * FROM (' . $unionSql . ') AS rep ORDER BY rep.tanggal DESC, rep.nama_kelas, rep.nama_lengkap, rep.jenis, rep.waktu LIMIT :lim';
        $q = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $q->bindValue(':' . $k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $q->bindValue(':lim', $limit, PDO::PARAM_INT);
        $q->execute();
        return ['rows' => $q->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => 1, 'page_count' => 1];
    }

    $offset = ($page - 1) * $pageSize;
    $sql = 'SELECT * FROM (' . $unionSql . ') AS rep ORDER BY rep.tanggal DESC, rep.nama_kelas, rep.nama_lengkap, rep.jenis, rep.waktu LIMIT :lim OFFSET :off';
    $q = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $q->bindValue(':' . $k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $q->bindValue(':lim', $pageSize, PDO::PARAM_INT);
    $q->bindValue(':off', $offset, PDO::PARAM_INT);
    $q->execute();

    return [
        'rows' => $q->fetchAll(PDO::FETCH_ASSOC),
        'total' => $total,
        'page' => $page,
        'page_count' => max(1, (int) ceil($total / $pageSize)),
    ];
}

function attendance_report_find_student(PDO $pdo, array $context, int $studentId): ?array
{
    if ($studentId < 1) {
        return null;
    }

    $where = ['s.id_siswa = :student_id'];
    $params = ['student_id' => $studentId];
    if ($context['role_code'] === 'wali_kelas') {
        $where[] = 'k.id_wali_kelas = :homeroom_id';
        $params['homeroom_id'] = $context['employee_id'];
    } elseif ($context['role_code'] === 'guru_mapel') {
        $where[] = 'EXISTS (SELECT 1 FROM jadwal_pelajaran AS jp WHERE jp.id_kelas = k.id_kelas AND jp.id_guru = :teacher_id)';
        $params['teacher_id'] = $context['employee_id'];
    }

    $query = $pdo->prepare(
        'SELECT s.id_siswa, s.nama_lengkap, s.nis, s.nisn, s.status_siswa, '
        . 'k.id_kelas, k.nama_kelas, ta.nama_tahun, ta.semester '
        . 'FROM siswa AS s '
        . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'WHERE ' . implode(' AND ', $where) . ' LIMIT 1'
    );
    $query->execute($params);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

function attendance_report_find_class(PDO $pdo, array $context, int $classId): ?array
{
    if ($classId < 1) {
        return null;
    }

    $where = ['k.id_kelas = :class_id'];
    $params = ['class_id' => $classId];
    if ($context['role_code'] === 'wali_kelas') {
        $where[] = 'k.id_wali_kelas = :homeroom_id';
        $params['homeroom_id'] = $context['employee_id'];
    } elseif ($context['role_code'] === 'guru_mapel') {
        $where[] = 'EXISTS (SELECT 1 FROM jadwal_pelajaran AS jp WHERE jp.id_kelas = k.id_kelas AND jp.id_guru = :teacher_id)';
        $params['teacher_id'] = $context['employee_id'];
    }

    $query = $pdo->prepare(
        'SELECT k.id_kelas, k.nama_kelas, k.tingkat, k.id_tahun_ajaran, '
        . 'ta.nama_tahun, ta.semester, p.nama_lengkap AS wali_nama, '
        . "(SELECT COUNT(*) FROM siswa AS sx WHERE sx.id_kelas = k.id_kelas AND sx.status_siswa = 'Aktif') AS jumlah_siswa "
        . 'FROM kelas AS k '
        . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'LEFT JOIN pegawai AS p ON p.id_pegawai = k.id_wali_kelas '
        . 'WHERE ' . implode(' AND ', $where) . ' LIMIT 1'
    );
    $query->execute($params);
    $row = $query->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}
