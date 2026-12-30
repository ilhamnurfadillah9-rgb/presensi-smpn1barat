<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';

function dashboard_fetch_rows(PDO $pdo, string $sql, array $parameters = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function dashboard_fetch_row(PDO $pdo, string $sql, array $parameters = []): ?array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    $row = $statement->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

function dashboard_count(PDO $pdo, string $sql, array $parameters = []): int
{
    $row = dashboard_fetch_row($pdo, $sql, $parameters);

    return (int) ($row['total'] ?? 0);
}

function dashboard_table_panel(
    string $id,
    string $title,
    string $description,
    array $columns,
    array $rows,
    string $emptyMessage,
    bool $wide = false
): array {
    return [
        'id' => $id,
        'title' => $title,
        'description' => $description,
        'kind' => 'table',
        'columns' => $columns,
        'rows' => $rows,
        'empty' => $emptyMessage,
        'wide' => $wide,
    ];
}

function dashboard_summary_panel(
    string $id,
    string $title,
    string $description,
    array $items,
    bool $wide = false
): array {
    return [
        'id' => $id,
        'title' => $title,
        'description' => $description,
        'kind' => 'summary',
        'items' => $items,
        'wide' => $wide,
    ];
}

function dashboard_notice_panel(string $id, string $title, string $message): array
{
    return [
        'id' => $id,
        'title' => $title,
        'description' => '',
        'kind' => 'notice',
        'message' => $message,
        'wide' => true,
    ];
}

function dashboard_chart_panel(
    string $id,
    string $title,
    string $description,
    array $rows,
    string $emptyMessage,
    bool $wide = false
): array {
    return [
        'id' => $id,
        'title' => $title,
        'description' => $description,
        'kind' => 'chart',
        'rows' => $rows,
        'empty' => $emptyMessage,
        'wide' => $wide,
    ];
}

function dashboard_line_chart_panel(
    string $id,
    string $title,
    string $description,
    array $rows,
    string $emptyMessage,
    bool $wide = false
): array {
    return [
        'id' => $id,
        'title' => $title,
        'description' => $description,
        'kind' => 'line_chart',
        'rows' => $rows,
        'empty' => $emptyMessage,
        'wide' => $wide,
    ];
}

function dashboard_calendar(PDO $pdo): array
{
    $row = dashboard_fetch_row(
        $pdo,
        "SELECT DATE_FORMAT(CURRENT_DATE, '%d/%m/%Y') AS date_label, "
        . 'DAYOFWEEK(CURRENT_DATE) AS weekday_number, '
        . "TIME_FORMAT(CURRENT_TIME, '%H:%i') AS waktu_sekarang"
    );
    $weekdays = [
        1 => 'Minggu',
        2 => 'Senin',
        3 => 'Selasa',
        4 => 'Rabu',
        5 => 'Kamis',
        6 => 'Jumat',
        7 => 'Sabtu',
    ];

    return [
        'date_label' => (string) ($row['date_label'] ?? ''),
        'weekday' => $weekdays[(int) ($row['weekday_number'] ?? 0)] ?? '',
        'current_time' => (string) ($row['waktu_sekarang'] ?? ''),
    ];
}

function dashboard_current_year_filter(): string
{
    return 'JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran AND ta.is_aktif = 1';
}

function dashboard_active_student_total(PDO $pdo): int
{
    return dashboard_count($pdo, "SELECT COUNT(*) AS total FROM siswa WHERE status_siswa = 'Aktif'");
}

function dashboard_arrival_totals(PDO $pdo): array
{
    $row = dashboard_fetch_row(
        $pdo,
        "SELECT COUNT(DISTINCT s.id_siswa) AS active_total, "
        . 'COUNT(DISTINCT a.id_siswa) AS recorded, '
        . "COUNT(DISTINCT CASE WHEN a.status = 'Hadir' THEN a.id_siswa END) AS present, "
        . "COUNT(DISTINCT CASE WHEN a.status = 'Terlambat' THEN a.id_siswa END) AS late "
        . 'FROM siswa AS s '
        . 'LEFT JOIN presensi_kedatangan AS a '
        . 'ON a.id_siswa = s.id_siswa AND a.tanggal = CURRENT_DATE '
        . "WHERE s.status_siswa = 'Aktif'"
    );
    $activeTotal = (int) ($row['active_total'] ?? 0);
    $recorded = (int) ($row['recorded'] ?? 0);

    return [
        'active_total' => $activeTotal,
        'recorded' => $recorded,
        'present' => (int) ($row['present'] ?? 0),
        'late' => (int) ($row['late'] ?? 0),
        'missing' => max(0, $activeTotal - $recorded),
    ];
}

function dashboard_request_status_rows(PDO $pdo): array
{
    $rows = dashboard_fetch_rows(
        $pdo,
        "SELECT jenis_pengajuan, "
        . "SUM(status_pengajuan = 'Menunggu') AS pending, "
        . "SUM(status_pengajuan = 'Disetujui') AS approved, "
        . "SUM(status_pengajuan = 'Ditolak') AS rejected "
        . 'FROM pengajuan_izin GROUP BY jenis_pengajuan ORDER BY jenis_pengajuan'
    );

    return array_map(
        static fn (array $row): array => [
            (string) $row['jenis_pengajuan'],
            (string) $row['pending'],
            (string) $row['approved'],
            (string) $row['rejected'],
        ],
        $rows
    );
}

function dashboard_request_panel(PDO $pdo): array
{
    return dashboard_table_panel(
        'pengajuan',
        'Pengajuan Izin dan Sakit',
        'Jumlah pengajuan yang tersimpan menurut statusnya.',
        ['Jenis', 'Menunggu', 'Disetujui', 'Ditolak'],
        dashboard_request_status_rows($pdo),
        'Belum ada pengajuan izin atau sakit.'
    );
}

function dashboard_staff_name(PDO $pdo, int $userId, string $fallback): string
{
    $row = dashboard_fetch_row(
        $pdo,
        'SELECT nama_lengkap FROM pegawai WHERE id_user = :user_id LIMIT 1',
        ['user_id' => $userId]
    );

    return $row === null ? $fallback : (string) $row['nama_lengkap'];
}

function dashboard_daily_arrival_panel(array $totals, string $title = 'Kedatangan Hari Ini'): array
{
    return dashboard_summary_panel(
        'kedatangan',
        $title,
        'Perhitungan berdasarkan siswa aktif dan catatan tanggal hari ini.',
        [
            ['label' => 'Hadir', 'value' => $totals['present'], 'detail' => 'tercatat hadir', 'tone' => 'green'],
            ['label' => 'Terlambat', 'value' => $totals['late'], 'detail' => 'tercatat terlambat', 'tone' => 'amber'],
            ['label' => 'Belum tercatat', 'value' => $totals['missing'], 'detail' => 'belum ada catatan kedatangan', 'tone' => 'blue'],
        ]
    );
}

function dashboard_class_attendance_statuses(PDO $pdo): array
{
    return dashboard_fetch_row(
        $pdo,
        "SELECT COUNT(DISTINCT CASE WHEN pc.status = 'Hadir' THEN s.id_siswa END) AS hadir, "
        . "COUNT(DISTINCT CASE WHEN pc.status = 'Sakit' THEN s.id_siswa END) AS sakit, "
        . "COUNT(DISTINCT CASE WHEN pc.status = 'Izin' THEN s.id_siswa END) AS izin, "
        . "COUNT(DISTINCT CASE WHEN pc.status = 'Alpa' THEN s.id_siswa END) AS alpa "
        . 'FROM presensi_kelas AS pc JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
        . "WHERE pc.tanggal = CURRENT_DATE AND s.status_siswa = 'Aktif'"
    ) ?? [];
}

function dashboard_operator_data(PDO $pdo, array $user): array
{
    $students = dashboard_active_student_total($pdo);
    $staff = dashboard_count($pdo, 'SELECT COUNT(*) AS total FROM pegawai');
    $classes = dashboard_count(
        $pdo,
        'SELECT COUNT(*) AS total FROM kelas AS k ' . dashboard_current_year_filter()
    );
    $users = dashboard_count($pdo, 'SELECT COUNT(*) AS total FROM users');
    $arrivals = dashboard_arrival_totals($pdo);
    $classAttendance = dashboard_class_attendance_statuses($pdo);
    $pendingRequests = dashboard_count(
        $pdo,
        "SELECT COUNT(*) AS total FROM pengajuan_izin WHERE status_pengajuan = 'Menunggu'"
    );

    $activityRows = dashboard_fetch_rows(
        $pdo,
        "SELECT DATE_FORMAT(l.waktu_perubahan, '%d/%m/%Y %H:%i') AS waktu, "
        . 'COALESCE(p.nama_lengkap, u.username) AS pelaku, l.tabel_target, l.alasan_koreksi '
        . 'FROM log_koreksi_presensi AS l '
        . 'JOIN users AS u ON u.id_user = l.id_pengubah '
        . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'ORDER BY l.waktu_perubahan DESC LIMIT 8'
    );
    $activityTable = array_map(
        static fn (array $row): array => [
            (string) $row['pelaku'],
            'Koreksi ' . (string) $row['tabel_target'],
            (string) $row['alasan_koreksi'],
            (string) $row['waktu'],
        ],
        $activityRows
    );

    return [
        'display_name' => dashboard_staff_name($pdo, (int) $user['id_user'], 'Operator'),
        'intro' => 'Pantau administrasi dan presensi sekolah hari ini.',
        'metrics' => [
            ['label' => 'Total siswa aktif', 'value' => $students, 'detail' => 'terdaftar sebagai siswa aktif', 'tone' => 'blue'],
            ['label' => 'Total pegawai', 'value' => $staff, 'detail' => 'terdaftar di sekolah', 'tone' => 'green'],
            ['label' => 'Total kelas', 'value' => $classes, 'detail' => 'pada tahun ajaran aktif', 'tone' => 'violet'],
            ['label' => 'Akun pengguna', 'value' => $users, 'detail' => 'semua akun terdaftar', 'tone' => 'amber'],
            ['label' => 'Hadir di kelas', 'value' => (int) ($classAttendance['hadir'] ?? 0), 'detail' => 'siswa tercatat hari ini', 'tone' => 'green'],
            ['label' => 'Sakit hari ini', 'value' => (int) ($classAttendance['sakit'] ?? 0), 'detail' => 'siswa tercatat di kelas', 'tone' => 'violet'],
            ['label' => 'Izin hari ini', 'value' => (int) ($classAttendance['izin'] ?? 0), 'detail' => 'siswa tercatat di kelas', 'tone' => 'blue'],
            ['label' => 'Alpa hari ini', 'value' => (int) ($classAttendance['alpa'] ?? 0), 'detail' => 'siswa tercatat di kelas', 'tone' => 'red'],
        ],
        'panels' => [
            dashboard_line_chart_panel(
                'tren',
                'Rekap presensi harian',
                'Jumlah catatan kedatangan pada tanggal yang memiliki data, dalam 5 hari terakhir.',
                dashboard_attendance_trend_rows($pdo, 5),
                'Belum ada data presensi pada 5 hari terakhir.'
            ),
            dashboard_summary_panel(
                'perhatian',
                'Perlu perhatian',
                'Ringkasan aktivitas sekolah hari ini.',
                [
                    ['label' => 'Siswa terlambat', 'value' => $arrivals['late'], 'detail' => 'tercatat pada kedatangan hari ini', 'tone' => 'amber'],
                    ['label' => 'Pengajuan menunggu', 'value' => $pendingRequests, 'detail' => 'izin atau sakit menunggu proses', 'tone' => 'blue'],
                    ['label' => 'Belum tercatat datang', 'value' => $arrivals['missing'], 'detail' => 'siswa aktif tanpa catatan hari ini', 'tone' => 'violet'],
                ]
            ),
            dashboard_table_panel(
                'aktivitas',
                'Aktivitas sistem terbaru',
                'Koreksi administrasi terbaru dari log sistem.',
                ['Pelaku', 'Aktivitas', 'Alasan', 'Waktu'],
                $activityTable,
                'Belum ada aktivitas koreksi yang tercatat.',
                true
            ),
        ],
    ];
}

function dashboard_teacher_data(PDO $pdo, array $user, array $calendar): array
{
    $parameters = [
        'user_id' => (int) $user['id_user'],
        'weekday' => $calendar['weekday'],
    ];
    $scheduleSql = 'SELECT TIME_FORMAT(jp.jam_mulai, \'%H:%i\') AS mulai, '
        . 'TIME_FORMAT(jp.jam_selesai, \'%H:%i\') AS selesai, mp.nama_mapel, k.nama_kelas '
        . 'FROM jadwal_pelajaran AS jp '
        . 'JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
        . 'JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
        . dashboard_current_year_filter() . ' '
        . 'JOIN mata_pelajaran AS mp ON mp.id_mapel = jp.id_mapel '
        . 'WHERE p.id_user = :user_id AND jp.hari = :weekday ';
    $scheduleRows = dashboard_fetch_rows($pdo, $scheduleSql . 'ORDER BY jp.jam_mulai', $parameters);
    $scheduleTable = array_map(
        static fn (array $row): array => [
            (string) $row['mulai'] . '–' . (string) $row['selesai'],
            (string) $row['nama_mapel'],
            (string) $row['nama_kelas'],
        ],
        $scheduleRows
    );
    $nextLesson = dashboard_fetch_row(
        $pdo,
        $scheduleSql . 'AND jp.jam_mulai > CURRENT_TIME() ORDER BY jp.jam_mulai LIMIT 1',
        $parameters
    );
    $attendance = dashboard_fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total, "
        . "SUM(pc.status = 'Hadir') AS hadir, "
        . "SUM(pc.status = 'Izin') AS izin, "
        . "SUM(pc.status = 'Sakit') AS sakit, "
        . "SUM(pc.status = 'Alpa') AS alpa "
        . 'FROM presensi_kelas AS pc '
        . 'JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
        . 'JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
        . 'JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
        . dashboard_current_year_filter() . ' '
        . 'WHERE p.id_user = :user_id AND pc.tanggal = CURRENT_DATE',
        ['user_id' => (int) $user['id_user']]
    ) ?? [];
    $lessonCount = count($scheduleRows);
    $nextTime = $nextLesson === null
        ? null
        : (string) $nextLesson['mulai'] . '–' . (string) $nextLesson['selesai'];
    $panels = [
        dashboard_table_panel(
            'jadwal',
            'Jadwal Mengajar Hari Ini',
            'Jadwal pada tahun ajaran aktif, diurutkan menurut waktu mulai.',
            ['Waktu', 'Mata Pelajaran', 'Kelas'],
            $scheduleTable,
            'Tidak ada jadwal mengajar yang tercatat untuk hari ini.',
            true
        ),
        dashboard_summary_panel(
            'presensi-kelas',
            'Ringkasan Presensi Kelas',
            'Jumlah catatan presensi per pertemuan kelas hari ini.',
            [
                ['label' => 'Hadir', 'value' => (int) ($attendance['hadir'] ?? 0), 'detail' => 'catatan', 'tone' => 'green'],
                ['label' => 'Izin', 'value' => (int) ($attendance['izin'] ?? 0), 'detail' => 'catatan', 'tone' => 'blue'],
                ['label' => 'Sakit', 'value' => (int) ($attendance['sakit'] ?? 0), 'detail' => 'catatan', 'tone' => 'amber'],
                ['label' => 'Alpa', 'value' => (int) ($attendance['alpa'] ?? 0), 'detail' => 'catatan', 'tone' => 'red'],
            ]
        ),
        [
            'id' => 'berikutnya',
            'title' => 'Pembelajaran Berikutnya',
            'description' => 'Jadwal mendatang hari ini.',
            'kind' => 'highlight',
            'item' => $nextLesson === null ? null : [
                'time' => $nextTime,
                'subject' => (string) $nextLesson['nama_mapel'],
                'class' => (string) $nextLesson['nama_kelas'],
            ],
            'empty' => $lessonCount === 0
                ? 'Belum ada jadwal mengajar hari ini.'
                : 'Tidak ada jadwal berikutnya hari ini.',
            'wide' => false,
        ],
    ];

    return [
        'display_name' => dashboard_staff_name($pdo, (int) $user['id_user'], (string) $user['username']),
        'intro' => 'Jadwal dan ringkasan kelas dibatasi pada penugasan mengajar akun Anda.',
        'metrics' => [
            ['label' => 'Jadwal Hari Ini', 'value' => $lessonCount, 'detail' => 'pertemuan terjadwal', 'tone' => 'blue'],
            ['label' => 'Kelas Diajar', 'value' => dashboard_count(
                $pdo,
                'SELECT COUNT(DISTINCT jp.id_kelas) AS total FROM jadwal_pelajaran AS jp '
                . 'JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
                . 'JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
                . dashboard_current_year_filter() . ' WHERE p.id_user = :user_id',
                ['user_id' => (int) $user['id_user']]
            ), 'detail' => 'kelas pada tahun ajaran aktif', 'tone' => 'violet'],
            ['label' => 'Catatan Hari Ini', 'value' => (int) ($attendance['total'] ?? 0), 'detail' => 'presensi pertemuan kelas', 'tone' => 'green'],
            ['label' => 'Jadwal Berikutnya', 'value' => $nextTime ?? '—', 'detail' => $nextLesson === null ? 'tidak ada jadwal mendatang' : (string) $nextLesson['nama_mapel'], 'tone' => 'amber'],
        ],
        'panels' => $panels,
    ];
}

function dashboard_picket_data(PDO $pdo, array $user): array
{
    $activeStudents = dashboard_active_student_total($pdo);
    $arrivals = dashboard_arrival_totals($pdo);
    $departures = dashboard_fetch_row(
        $pdo,
        "SELECT COUNT(DISTINCT id_siswa) AS total, "
        . "COUNT(DISTINCT CASE WHEN jenis_pulang = 'Normal' THEN id_siswa END) AS normal, "
        . "COUNT(DISTINCT CASE WHEN jenis_pulang = 'Lebih Awal' THEN id_siswa END) AS early "
        . 'FROM presensi_kepulangan WHERE tanggal = CURRENT_DATE'
    ) ?? [];
    $pendingEarly = dashboard_count(
        $pdo,
        "SELECT COUNT(*) AS total FROM kepulangan_awal WHERE status = 'Menunggu'"
    );
    $earlyRows = dashboard_fetch_rows(
        $pdo,
        "SELECT DATE_FORMAT(ka.waktu_pengajuan, '%d/%m/%Y %H:%i') AS diajukan, "
        . 's.nama_lengkap, k.nama_kelas, ka.alasan, ka.status '
        . 'FROM kepulangan_awal AS ka '
        . 'JOIN siswa AS s ON s.id_siswa = ka.id_siswa '
        . 'LEFT JOIN riwayat_kelas_siswa AS r ON r.id_siswa = s.id_siswa '
        . 'AND (r.tanggal_mulai IS NULL OR r.tanggal_mulai <= ka.tanggal) '
        . 'AND (r.tanggal_selesai IS NULL OR r.tanggal_selesai >= ka.tanggal) '
        . 'LEFT JOIN kelas AS k ON k.id_kelas = COALESCE(r.id_kelas, s.id_kelas) '
        . 'ORDER BY ka.waktu_pengajuan DESC LIMIT 8'
    );
    $earlyTable = array_map(
        static fn (array $row): array => [
            (string) $row['diajukan'],
            (string) $row['nama_lengkap'],
            (string) ($row['nama_kelas'] ?? '—'),
            (string) $row['alasan'],
            (string) $row['status'],
        ],
        $earlyRows
    );

    return [
        'display_name' => dashboard_staff_name($pdo, (int) $user['id_user'], (string) $user['username']),
        'intro' => 'Pantau kedatangan, keterlambatan, dan kepulangan berdasarkan catatan hari ini.',
        'metrics' => [
            ['label' => 'Siswa Hadir', 'value' => $arrivals['present'], 'detail' => 'catatan berstatus hadir', 'tone' => 'green'],
            ['label' => 'Siswa Terlambat', 'value' => $arrivals['late'], 'detail' => 'catatan kedatangan terlambat', 'tone' => 'amber'],
            ['label' => 'Belum Tercatat', 'value' => $arrivals['missing'], 'detail' => 'dari ' . $activeStudents . ' siswa aktif', 'tone' => 'blue'],
            ['label' => 'Pulang Hari Ini', 'value' => (int) ($departures['total'] ?? 0), 'detail' => 'siswa dengan catatan pulang', 'tone' => 'violet'],
        ],
        'panels' => [
            dashboard_daily_arrival_panel($arrivals),
            dashboard_summary_panel(
                'kepulangan',
                'Ringkasan Kepulangan Hari Ini',
                'Siswa dengan catatan kepulangan.',
                [
                    ['label' => 'Normal', 'value' => (int) ($departures['normal'] ?? 0), 'detail' => 'catatan', 'tone' => 'green'],
                    ['label' => 'Lebih awal', 'value' => (int) ($departures['early'] ?? 0), 'detail' => 'catatan', 'tone' => 'amber'],
                ]
            ),
            dashboard_table_panel(
                'pulang-awal',
                'Pengajuan Kepulangan Awal',
                'Pengajuan terbaru dari tabel kepulangan awal; ' . $pendingEarly . ' masih menunggu.',
                ['Diajukan', 'Siswa', 'Kelas', 'Alasan', 'Status'],
                $earlyTable,
                'Belum ada pengajuan kepulangan awal.',
                true
            ),
        ],
    ];
}

function dashboard_homeroom_data(PDO $pdo, array $user, array $calendar): array
{
    $parameters = [
        'user_id' => (int) $user['id_user'],
        'weekday' => $calendar['weekday'],
    ];
    $classRows = dashboard_fetch_rows(
        $pdo,
        'SELECT k.nama_kelas, k.tingkat, ta.nama_tahun, ta.semester, '
        . 'COUNT(DISTINCT CASE WHEN s.status_siswa = \'Aktif\' THEN s.id_siswa END) AS students, '
        . 'COUNT(DISTINCT CASE WHEN a.status = \'Hadir\' THEN s.id_siswa END) AS present, '
        . 'COUNT(DISTINCT CASE WHEN a.status = \'Terlambat\' THEN s.id_siswa END) AS late, '
        . 'COUNT(DISTINCT CASE WHEN a.id_siswa IS NOT NULL THEN s.id_siswa END) AS recorded '
        . 'FROM pegawai AS p JOIN kelas AS k ON k.id_wali_kelas = p.id_pegawai '
        . dashboard_current_year_filter() . ' '
        . 'LEFT JOIN siswa AS s ON s.id_kelas = k.id_kelas AND s.status_siswa = \'Aktif\' '
        . 'LEFT JOIN presensi_kedatangan AS a ON a.id_siswa = s.id_siswa AND a.tanggal = CURRENT_DATE '
        . 'WHERE p.id_user = :user_id '
        . 'GROUP BY k.id_kelas, k.nama_kelas, k.tingkat, ta.nama_tahun, ta.semester '
        . 'ORDER BY k.tingkat, k.nama_kelas',
        ['user_id' => $parameters['user_id']]
    );
    $classTable = [];
    $totalStudents = 0;
    $totalPresent = 0;
    $totalLate = 0;
    $totalMissing = 0;
    foreach ($classRows as $row) {
        $students = (int) $row['students'];
        $present = (int) $row['present'];
        $late = (int) $row['late'];
        $recorded = (int) $row['recorded'];
        $totalStudents += $students;
        $totalPresent += $present;
        $totalLate += $late;
        $totalMissing += max(0, $students - $recorded);
        $classTable[] = [
            (string) $row['nama_kelas'],
            (string) $students,
            (string) $present,
            (string) $late,
            (string) max(0, $students - $recorded),
        ];
    }

    $classStatusRows = dashboard_fetch_rows(
        $pdo,
        'SELECT k.nama_kelas, '
        . 'COUNT(DISTINCT CASE WHEN pc.status = \'Hadir\' THEN s.id_siswa END) AS hadir, '
        . 'COUNT(DISTINCT CASE WHEN pc.status = \'Izin\' THEN s.id_siswa END) AS izin, '
        . 'COUNT(DISTINCT CASE WHEN pc.status = \'Sakit\' THEN s.id_siswa END) AS sakit, '
        . 'COUNT(DISTINCT CASE WHEN pc.status = \'Alpa\' THEN s.id_siswa END) AS alpa '
        . 'FROM pegawai AS p JOIN kelas AS k ON k.id_wali_kelas = p.id_pegawai '
        . dashboard_current_year_filter() . ' '
        . 'LEFT JOIN jadwal_pelajaran AS jp ON jp.id_kelas = k.id_kelas AND jp.hari = :weekday '
        . 'LEFT JOIN presensi_kelas AS pc ON pc.id_jadwal = jp.id_jadwal AND pc.tanggal = CURRENT_DATE '
        . 'LEFT JOIN siswa AS s ON s.id_siswa = pc.id_siswa AND s.status_siswa = \'Aktif\' '
        . 'WHERE p.id_user = :user_id '
        . 'GROUP BY k.id_kelas, k.nama_kelas ORDER BY k.nama_kelas',
        $parameters
    );
    $classStatusTable = array_map(
        static fn (array $row): array => [
            (string) $row['nama_kelas'],
            (string) $row['hadir'],
            (string) $row['izin'],
            (string) $row['sakit'],
            (string) $row['alpa'],
        ],
        $classStatusRows
    );
    $historyRows = dashboard_fetch_rows(
        $pdo,
        "SELECT DATE_FORMAT(pc.tanggal, '%d/%m/%Y') AS tanggal, "
        . 's.nama_lengkap, k.nama_kelas, mp.nama_mapel, pc.status '
        . 'FROM pegawai AS p JOIN kelas AS k ON k.id_wali_kelas = p.id_pegawai '
        . dashboard_current_year_filter() . ' '
        . 'JOIN jadwal_pelajaran AS jp ON jp.id_kelas = k.id_kelas '
        . 'JOIN presensi_kelas AS pc ON pc.id_jadwal = jp.id_jadwal '
        . 'JOIN siswa AS s ON s.id_siswa = pc.id_siswa AND s.status_siswa = \'Aktif\' '
        . 'JOIN mata_pelajaran AS mp ON mp.id_mapel = jp.id_mapel '
        . 'WHERE p.id_user = :user_id '
        . 'ORDER BY pc.tanggal DESC, pc.waktu_input DESC LIMIT 10',
        ['user_id' => (int) $user['id_user']]
    );
    $historyTable = array_map(
        static fn (array $row): array => [
            (string) $row['tanggal'],
            (string) $row['nama_lengkap'],
            (string) $row['nama_kelas'],
            (string) $row['nama_mapel'],
            (string) $row['status'],
        ],
        $historyRows
    );

    return [
        'display_name' => dashboard_staff_name($pdo, (int) $user['id_user'], (string) $user['username']),
        'intro' => 'Informasi berikut hanya mencakup kelas yang ditugaskan kepada Anda pada tahun ajaran aktif.',
        'metrics' => [
            ['label' => 'Kelas Wali', 'value' => count($classRows), 'detail' => 'kelas yang ditugaskan', 'tone' => 'violet'],
            ['label' => 'Siswa Aktif', 'value' => $totalStudents, 'detail' => 'pada kelas yang diampu', 'tone' => 'blue'],
            ['label' => 'Hadir Hari Ini', 'value' => $totalPresent, 'detail' => 'catatan kedatangan', 'tone' => 'green'],
            ['label' => 'Terlambat Hari Ini', 'value' => $totalLate, 'detail' => $totalMissing . ' belum tercatat', 'tone' => 'amber'],
        ],
        'panels' => [
            dashboard_table_panel(
                'kelas',
                'Identitas dan Kehadiran Kelas',
                'Ringkasan kedatangan siswa aktif di kelas wali.',
                ['Kelas', 'Siswa Aktif', 'Hadir', 'Terlambat', 'Belum Tercatat'],
                $classTable,
                'Belum ada kelas yang ditugaskan pada tahun ajaran aktif.',
                true
            ),
            dashboard_table_panel(
                'status-kelas',
                'Presensi Siswa di Kelas Hari Ini',
                'Jumlah siswa berbeda per status pada jadwal hari ini.',
                ['Kelas', 'Hadir', 'Izin', 'Sakit', 'Alpa'],
                $classStatusTable,
                'Belum ada jadwal atau catatan presensi kelas untuk hari ini.'
            ),
            dashboard_table_panel(
                'riwayat',
                'Riwayat Presensi Kelas',
                'Catatan terbaru hanya dari kelas wali Anda.',
                ['Tanggal', 'Siswa', 'Kelas', 'Mata Pelajaran', 'Status'],
                $historyTable,
                'Belum ada riwayat presensi kelas.',
                true
            ),
        ],
    ];
}

function dashboard_guidance_data(PDO $pdo, array $user): array
{
    $students = dashboard_active_student_total($pdo);
    $lateness = dashboard_fetch_row(
        $pdo,
        "SELECT COUNT(DISTINCT a.id_siswa) AS total FROM presensi_kedatangan AS a "
        . "JOIN siswa AS s ON s.id_siswa = a.id_siswa "
        . "WHERE a.tanggal = CURRENT_DATE AND a.status = 'Terlambat' AND s.status_siswa = 'Aktif'"
    );
    $classStatuses = dashboard_fetch_row(
        $pdo,
        "SELECT COUNT(DISTINCT CASE WHEN pc.status = 'Izin' THEN pc.id_siswa END) AS izin, "
        . "COUNT(DISTINCT CASE WHEN pc.status = 'Sakit' THEN pc.id_siswa END) AS sakit, "
        . "COUNT(DISTINCT CASE WHEN pc.status = 'Alpa' THEN pc.id_siswa END) AS alpa "
        . 'FROM presensi_kelas AS pc JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
        . "WHERE pc.tanggal = CURRENT_DATE AND s.status_siswa = 'Aktif'"
    ) ?? [];
    $monitoringRows = dashboard_fetch_rows(
        $pdo,
        'WITH terlambat AS ('
        . 'SELECT id_siswa, COUNT(DISTINCT tanggal) AS hari_terlambat '
        . 'FROM presensi_kedatangan '
        . "WHERE status = 'Terlambat' AND tanggal >= CURRENT_DATE - INTERVAL 29 DAY "
        . 'GROUP BY id_siswa'
        . '), ketidakhadiran AS ('
        . 'SELECT id_siswa, COUNT(DISTINCT tanggal) AS hari_tidak_hadir '
        . 'FROM presensi_kelas '
        . "WHERE status IN ('Izin', 'Sakit', 'Alpa') AND tanggal >= CURRENT_DATE - INTERVAL 29 DAY "
        . 'GROUP BY id_siswa'
        . ') '
        . 'SELECT s.nama_lengkap, k.nama_kelas, '
        . 'COALESCE(t.hari_terlambat, 0) AS hari_terlambat, '
        . 'COALESCE(n.hari_tidak_hadir, 0) AS hari_tidak_hadir '
        . 'FROM siswa AS s LEFT JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . 'LEFT JOIN terlambat AS t ON t.id_siswa = s.id_siswa '
        . 'LEFT JOIN ketidakhadiran AS n ON n.id_siswa = s.id_siswa '
        . "WHERE s.status_siswa = 'Aktif' AND (t.id_siswa IS NOT NULL OR n.id_siswa IS NOT NULL) "
        . 'ORDER BY hari_terlambat DESC, hari_tidak_hadir DESC, s.nama_lengkap LIMIT 10'
    );
    $monitoringTable = array_map(
        static fn (array $row): array => [
            (string) $row['nama_lengkap'],
            (string) $row['nama_kelas'],
            (string) $row['hari_terlambat'],
            (string) $row['hari_tidak_hadir'],
        ],
        $monitoringRows
    );
    $lateRows = dashboard_fetch_rows(
        $pdo,
        "SELECT DATE_FORMAT(a.tanggal, '%d/%m/%Y') AS tanggal, s.nama_lengkap, "
        . 'k.nama_kelas, a.menit_terlambat '
        . 'FROM presensi_kedatangan AS a '
        . 'JOIN siswa AS s ON s.id_siswa = a.id_siswa '
        . 'LEFT JOIN riwayat_kelas_siswa AS r ON r.id_siswa = s.id_siswa '
        . 'AND (r.tanggal_mulai IS NULL OR r.tanggal_mulai <= a.tanggal) '
        . 'AND (r.tanggal_selesai IS NULL OR r.tanggal_selesai >= a.tanggal) '
        . 'LEFT JOIN kelas AS k ON k.id_kelas = COALESCE(r.id_kelas, s.id_kelas) '
        . "WHERE a.status = 'Terlambat' AND a.tanggal >= CURRENT_DATE - INTERVAL 29 DAY "
        . "AND s.status_siswa = 'Aktif' "
        . 'ORDER BY a.tanggal DESC, a.waktu_kejadian DESC LIMIT 8'
    );
    $lateTable = array_map(
        static fn (array $row): array => [
            (string) $row['tanggal'],
            (string) $row['nama_lengkap'],
            (string) ($row['nama_kelas'] ?? '—'),
            (string) $row['menit_terlambat'] . ' menit',
        ],
        $lateRows
    );

    return [
        'display_name' => dashboard_staff_name($pdo, (int) $user['id_user'], (string) $user['username']),
        'intro' => 'Pemantauan berikut merangkum pola kehadiran dari catatan yang tersedia, tanpa modul pelanggaran.',
        'metrics' => [
            ['label' => 'Terlambat Hari Ini', 'value' => (int) ($lateness['total'] ?? 0), 'detail' => 'siswa aktif', 'tone' => 'amber'],
            ['label' => 'Izin Hari Ini', 'value' => (int) ($classStatuses['izin'] ?? 0), 'detail' => 'siswa dengan catatan kelas', 'tone' => 'blue'],
            ['label' => 'Sakit Hari Ini', 'value' => (int) ($classStatuses['sakit'] ?? 0), 'detail' => 'siswa dengan catatan kelas', 'tone' => 'violet'],
            ['label' => 'Alpa Hari Ini', 'value' => (int) ($classStatuses['alpa'] ?? 0), 'detail' => 'siswa dengan catatan kelas', 'tone' => 'red'],
        ],
        'panels' => [
            dashboard_table_panel(
                'pemantauan',
                'Pola Presensi 30 Hari Terakhir',
                'Siswa diurutkan berdasarkan jumlah hari keterlambatan dan ketidakhadiran yang tercatat.',
                ['Siswa', 'Kelas', 'Hari Terlambat', 'Hari Izin/Sakit/Alpa'],
                $monitoringTable,
                'Belum ada pola keterlambatan atau ketidakhadiran pada periode ini.',
                true
            ),
            dashboard_table_panel(
                'keterlambatan',
                'Catatan Keterlambatan Terbaru',
                'Catatan keterlambatan dalam 30 hari terakhir.',
                ['Tanggal', 'Siswa', 'Kelas', 'Durasi'],
                $lateTable,
                'Belum ada catatan keterlambatan pada periode ini.'
            ),
        ],
    ];
}

function dashboard_early_pickup_rows(PDO $pdo): array
{
    $rows = dashboard_fetch_rows(
        $pdo,
        "SELECT DATE_FORMAT(ka.tanggal, '%d/%m/%Y') AS tanggal, s.nama_lengkap, "
        . 'k.nama_kelas, ka.status, DATE_FORMAT(ka.waktu_pengajuan, \'%H:%i\') AS waktu '
        . 'FROM kepulangan_awal AS ka '
        . 'JOIN siswa AS s ON s.id_siswa = ka.id_siswa '
        . 'LEFT JOIN riwayat_kelas_siswa AS r ON r.id_siswa = s.id_siswa '
        . 'AND (r.tanggal_mulai IS NULL OR r.tanggal_mulai <= ka.tanggal) '
        . 'AND (r.tanggal_selesai IS NULL OR r.tanggal_selesai >= ka.tanggal) '
        . 'LEFT JOIN kelas AS k ON k.id_kelas = COALESCE(r.id_kelas, s.id_kelas) '
        . 'ORDER BY ka.waktu_pengajuan DESC LIMIT 8'
    );

    return array_map(
        static fn (array $row): array => [
            (string) $row['tanggal'],
            (string) $row['nama_lengkap'],
            (string) ($row['nama_kelas'] ?? '—'),
            (string) $row['waktu'],
            (string) $row['status'],
        ],
        $rows
    );
}

function dashboard_attendance_trend_rows(PDO $pdo, int $days = 7): array
{
    $days = max(1, $days);
    $lookbackDays = $days - 1;
    $rows = dashboard_fetch_rows(
        $pdo,
        "SELECT DATE_FORMAT(tanggal, '%d/%m') AS label, "
        . 'COUNT(DISTINCT id_siswa) AS total, '
        . "COUNT(DISTINCT CASE WHEN status = 'Hadir' THEN id_siswa END) AS hadir, "
        . "COUNT(DISTINCT CASE WHEN status = 'Terlambat' THEN id_siswa END) AS terlambat "
        . 'FROM presensi_kedatangan '
        . 'WHERE tanggal >= CURRENT_DATE - INTERVAL ' . $lookbackDays . ' DAY '
        . 'GROUP BY tanggal ORDER BY tanggal'
    );

    return array_map(
        static fn (array $row): array => [
            'label' => (string) $row['label'],
            'value' => (int) $row['total'],
            'detail' => (string) $row['hadir'] . ' hadir · ' . (string) $row['terlambat'] . ' terlambat',
        ],
        $rows
    );
}

function dashboard_student_affairs_data(PDO $pdo, array $user): array
{
    $students = dashboard_active_student_total($pdo);
    $arrivals = dashboard_arrival_totals($pdo);
    $pendingRequests = dashboard_count(
        $pdo,
        "SELECT COUNT(*) AS total FROM pengajuan_izin WHERE status_pengajuan = 'Menunggu'"
    );
    $pendingEarly = dashboard_count(
        $pdo,
        "SELECT COUNT(*) AS total FROM kepulangan_awal WHERE status = 'Menunggu'"
    );
    $requestRows = dashboard_request_panel($pdo);
    $earlyRows = dashboard_early_pickup_rows($pdo);

    return [
        'display_name' => dashboard_staff_name($pdo, (int) $user['id_user'], (string) $user['username']),
        'intro' => 'Ringkasan kesiswaan disusun dari catatan presensi dan pengajuan yang tersimpan.',
        'metrics' => [
            ['label' => 'Siswa Aktif', 'value' => $students, 'detail' => 'data siswa berstatus aktif', 'tone' => 'blue'],
            ['label' => 'Hadir Hari Ini', 'value' => $arrivals['present'], 'detail' => 'catatan kedatangan hadir', 'tone' => 'green'],
            ['label' => 'Terlambat', 'value' => $arrivals['late'], 'detail' => 'catatan kedatangan hari ini', 'tone' => 'amber'],
            ['label' => 'Pengajuan Menunggu', 'value' => $pendingRequests + $pendingEarly, 'detail' => 'izin/sakit dan pulang awal', 'tone' => 'violet'],
        ],
        'panels' => [
            dashboard_chart_panel(
                'tren',
                'Tren Presensi 7 Hari',
                'Hanya tanggal yang memiliki catatan kedatangan tersimpan.',
                dashboard_attendance_trend_rows($pdo),
                'Belum ada data historis pada 7 hari terakhir.',
                true
            ),
            $requestRows,
            dashboard_table_panel(
                'pulang-awal',
                'Kepulangan Awal',
                $pendingEarly . ' pengajuan masih menunggu keputusan.',
                ['Tanggal', 'Siswa', 'Kelas', 'Waktu', 'Status'],
                $earlyRows,
                'Belum ada data kepulangan awal.',
                true
            ),
        ],
    ];
}

function dashboard_principal_class_rows(PDO $pdo): array
{
    $rows = dashboard_fetch_rows(
        $pdo,
        'SELECT k.nama_kelas, k.tingkat, '
        . 'COUNT(DISTINCT CASE WHEN s.status_siswa = \'Aktif\' THEN s.id_siswa END) AS students, '
        . 'COUNT(DISTINCT CASE WHEN a.status = \'Hadir\' THEN s.id_siswa END) AS present, '
        . 'COUNT(DISTINCT CASE WHEN a.status = \'Terlambat\' THEN s.id_siswa END) AS late, '
        . 'COUNT(DISTINCT CASE WHEN a.id_siswa IS NOT NULL THEN s.id_siswa END) AS recorded '
        . 'FROM kelas AS k ' . dashboard_current_year_filter() . ' '
        . 'LEFT JOIN siswa AS s ON s.id_kelas = k.id_kelas AND s.status_siswa = \'Aktif\' '
        . 'LEFT JOIN presensi_kedatangan AS a ON a.id_siswa = s.id_siswa AND a.tanggal = CURRENT_DATE '
        . 'GROUP BY k.id_kelas, k.nama_kelas, k.tingkat ORDER BY k.tingkat, k.nama_kelas'
    );

    return array_map(
        static function (array $row): array {
            $students = (int) $row['students'];
            $present = (int) $row['present'];
            $late = (int) $row['late'];
            $recorded = (int) $row['recorded'];

            return [
                (string) $row['nama_kelas'],
                (string) $students,
                (string) $present,
                (string) $late,
                (string) max(0, $students - $recorded),
            ];
        },
        $rows
    );
}

function dashboard_principal_class_attendance(PDO $pdo): array
{
    $row = dashboard_fetch_row(
        $pdo,
        "SELECT COUNT(DISTINCT CASE WHEN pc.status = 'Hadir' THEN pc.id_siswa END) AS hadir, "
        . "COUNT(DISTINCT CASE WHEN pc.status = 'Izin' THEN pc.id_siswa END) AS izin, "
        . "COUNT(DISTINCT CASE WHEN pc.status = 'Sakit' THEN pc.id_siswa END) AS sakit, "
        . "COUNT(DISTINCT CASE WHEN pc.status = 'Alpa' THEN pc.id_siswa END) AS alpa "
        . 'FROM presensi_kelas AS pc JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
        . "WHERE pc.tanggal = CURRENT_DATE AND s.status_siswa = 'Aktif'"
    ) ?? [];

    return [
        ['label' => 'Hadir di kelas', 'value' => (int) ($row['hadir'] ?? 0), 'detail' => 'siswa tercatat', 'tone' => 'green'],
        ['label' => 'Izin', 'value' => (int) ($row['izin'] ?? 0), 'detail' => 'siswa tercatat', 'tone' => 'blue'],
        ['label' => 'Sakit', 'value' => (int) ($row['sakit'] ?? 0), 'detail' => 'siswa tercatat', 'tone' => 'amber'],
        ['label' => 'Alpa', 'value' => (int) ($row['alpa'] ?? 0), 'detail' => 'siswa tercatat', 'tone' => 'red'],
    ];
}

function dashboard_principal_data(PDO $pdo, array $user): array
{
    $students = dashboard_active_student_total($pdo);
    $employees = dashboard_count($pdo, 'SELECT COUNT(*) AS total FROM pegawai');
    $arrivals = dashboard_arrival_totals($pdo);

    return [
        'display_name' => dashboard_staff_name($pdo, (int) $user['id_user'], (string) $user['username']),
        'intro' => 'Ringkasan informatif sekolah; dashboard ini tidak menyediakan perubahan data operasional.',
        'metrics' => [
            ['label' => 'Siswa Aktif', 'value' => $students, 'detail' => 'data siswa aktif', 'tone' => 'blue'],
            ['label' => 'Pegawai', 'value' => $employees, 'detail' => 'data pegawai terdaftar', 'tone' => 'violet'],
            ['label' => 'Hadir Hari Ini', 'value' => $arrivals['present'], 'detail' => 'catatan kedatangan hadir', 'tone' => 'green'],
            ['label' => 'Terlambat', 'value' => $arrivals['late'], 'detail' => 'catatan kedatangan hari ini', 'tone' => 'amber'],
        ],
        'panels' => [
            dashboard_table_panel(
                'kelas',
                'Kehadiran Berdasarkan Kelas',
                'Kedatangan siswa aktif pada tahun ajaran aktif.',
                ['Kelas', 'Siswa Aktif', 'Hadir', 'Terlambat', 'Belum Tercatat'],
                dashboard_principal_class_rows($pdo),
                'Belum ada kelas pada tahun ajaran aktif.',
                true
            ),
            dashboard_summary_panel(
                'presensi-kelas',
                'Rekapitulasi Presensi Kelas',
                'Jumlah siswa berbeda yang memiliki catatan kelas hari ini.',
                dashboard_principal_class_attendance($pdo)
            ),
            dashboard_request_panel($pdo),
            dashboard_chart_panel(
                'tren',
                'Tren Kedatangan 7 Hari',
                'Hanya tanggal yang memiliki catatan kedatangan tersimpan.',
                dashboard_attendance_trend_rows($pdo),
                'Belum ada data historis pada 7 hari terakhir.'
            ),
        ],
    ];
}

function dashboard_student_profile(PDO $pdo, int $userId): ?array
{
    return dashboard_fetch_row(
        $pdo,
        'SELECT s.id_siswa, s.nisn, s.nis, s.nama_lengkap, s.jenis_kelamin, s.status_siswa, '
        . 'k.nama_kelas, k.tingkat, ta.nama_tahun, ta.semester '
        . 'FROM siswa AS s '
        . 'LEFT JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . 'LEFT JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'WHERE s.id_user = :user_id LIMIT 1',
        ['user_id' => $userId]
    );
}

function dashboard_student_data(PDO $pdo, array $user): array
{
    $student = dashboard_student_profile($pdo, (int) $user['id_user']);
    if ($student === null) {
        return [
            'display_name' => (string) $user['username'],
            'intro' => 'Dashboard hanya menampilkan data siswa yang terhubung dengan akun Anda.',
            'qr_token' => null,
            'metrics' => [
                ['label' => 'Identitas Siswa', 'value' => '—', 'detail' => 'belum ditautkan ke akun ini', 'tone' => 'blue'],
                ['label' => 'Kedatangan Hari Ini', 'value' => '—', 'detail' => 'data pribadi belum tersedia', 'tone' => 'green'],
                ['label' => 'Kepulangan Hari Ini', 'value' => '—', 'detail' => 'data pribadi belum tersedia', 'tone' => 'violet'],
            ],
            'panels' => [
                dashboard_notice_panel(
                    'identitas',
                    'Data Siswa Belum Terhubung',
                    'Akun ini belum memiliki data pada tabel siswa. Hubungi Operator/TU agar data akun dan siswa diperiksa.'
                ),
            ],
        ];
    }

    $studentId = (int) $student['id_siswa'];
    $parameters = ['student_id' => $studentId];
    $qr = dashboard_fetch_row(
        $pdo,
        'SELECT token_kode FROM qr_tokens WHERE id_siswa = :student_id AND is_aktif = 1 LIMIT 1',
        $parameters
    );
    $arrival = dashboard_fetch_row(
        $pdo,
        "SELECT status, TIME_FORMAT(waktu_kejadian, '%H:%i') AS waktu, menit_terlambat "
        . 'FROM presensi_kedatangan WHERE id_siswa = :student_id AND tanggal = CURRENT_DATE LIMIT 1',
        $parameters
    );
    $departure = dashboard_fetch_row(
        $pdo,
        "SELECT jenis_pulang AS status, TIME_FORMAT(waktu_kejadian, '%H:%i') AS waktu "
        . 'FROM presensi_kepulangan WHERE id_siswa = :student_id AND tanggal = CURRENT_DATE LIMIT 1',
        $parameters
    );
    $classStatus = dashboard_fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total, "
        . "SUM(status = 'Hadir') AS hadir, "
        . "SUM(status = 'Izin') AS izin, "
        . "SUM(status = 'Sakit') AS sakit, "
        . "SUM(status = 'Alpa') AS alpa "
        . 'FROM presensi_kelas WHERE id_siswa = :student_id AND tanggal = CURRENT_DATE',
        $parameters
    ) ?? [];

    $historyRows = dashboard_fetch_rows(
        $pdo,
        "SELECT event_date, DATE_FORMAT(event_date, '%d/%m/%Y') AS tanggal, jenis, status, waktu FROM ("
        . "SELECT a.tanggal AS event_date, 'Kedatangan' AS jenis, a.status, "
        . "TIME_FORMAT(a.waktu_kejadian, '%H:%i') AS waktu "
        . 'FROM presensi_kedatangan AS a WHERE a.id_siswa = :arrival_student '
        . 'UNION ALL '
        . "SELECT k.tanggal AS event_date, 'Kepulangan' AS jenis, k.jenis_pulang AS status, "
        . "TIME_FORMAT(k.waktu_kejadian, '%H:%i') AS waktu "
        . 'FROM presensi_kepulangan AS k WHERE k.id_siswa = :departure_student '
        . 'UNION ALL '
        . "SELECT pc.tanggal AS event_date, CONCAT('Kelas · ', mp.nama_mapel) AS jenis, pc.status, "
        . "DATE_FORMAT(pc.waktu_input, '%H:%i') AS waktu "
        . 'FROM presensi_kelas AS pc '
        . 'JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
        . 'JOIN mata_pelajaran AS mp ON mp.id_mapel = jp.id_mapel '
        . 'WHERE pc.id_siswa = :class_student'
        . ') AS riwayat ORDER BY event_date DESC, waktu DESC LIMIT 10',
        [
            'arrival_student' => $studentId,
            'departure_student' => $studentId,
            'class_student' => $studentId,
        ]
    );
    $historyTable = array_map(
        static fn (array $row): array => [
            (string) $row['tanggal'],
            (string) $row['jenis'],
            (string) $row['status'],
            (string) $row['waktu'],
        ],
        $historyRows
    );
    $requestRows = dashboard_fetch_rows(
        $pdo,
        "SELECT jenis_pengajuan, DATE_FORMAT(tanggal_mulai, '%d/%m/%Y') AS mulai, "
        . "DATE_FORMAT(tanggal_selesai, '%d/%m/%Y') AS selesai, status_pengajuan "
        . 'FROM pengajuan_izin WHERE id_siswa = :student_id '
        . 'ORDER BY waktu_pengajuan DESC LIMIT 8',
        $parameters
    );
    $requestTable = array_map(
        static fn (array $row): array => [
            (string) $row['jenis_pengajuan'],
            (string) $row['mulai'],
            (string) $row['selesai'],
            (string) $row['status_pengajuan'],
        ],
        $requestRows
    );

    $arrivalValue = $arrival === null ? 'Belum tercatat' : (string) $arrival['status'];
    $departureValue = $departure === null ? 'Belum tercatat' : (string) $departure['status'];
    $profileItems = [
        ['label' => 'Nama', 'value' => (string) $student['nama_lengkap']],
        ['label' => 'NISN', 'value' => (string) $student['nisn']],
        ['label' => 'NIS', 'value' => $student['nis'] === null ? '—' : (string) $student['nis']],
        ['label' => 'Kelas', 'value' => $student['nama_kelas'] === null ? '—' : (string) $student['nama_kelas']],
        ['label' => 'Tingkat', 'value' => $student['tingkat'] === null ? '—' : (string) $student['tingkat']],
        ['label' => 'Status Siswa', 'value' => (string) $student['status_siswa']],
    ];

    return [
        'display_name' => (string) $student['nama_lengkap'],
        'intro' => 'Informasi yang ditampilkan hanya berasal dari data siswa milik akun Anda.',
        'qr_token' => $qr === null ? null : (string) $qr['token_kode'],
        'metrics' => [
            ['label' => 'Kedatangan Hari Ini', 'value' => $arrivalValue, 'detail' => $arrival === null ? 'belum ada catatan' : 'pukul ' . (string) $arrival['waktu'], 'tone' => 'green'],
            ['label' => 'Kepulangan Hari Ini', 'value' => $departureValue, 'detail' => $departure === null ? 'belum ada catatan' : 'pukul ' . (string) $departure['waktu'], 'tone' => 'violet'],
            ['label' => 'Catatan Kelas Hari Ini', 'value' => (int) ($classStatus['total'] ?? 0), 'detail' => 'presensi pertemuan', 'tone' => 'blue'],
        ],
        'panels' => [
            [
                'id' => 'identitas',
                'title' => 'Identitas Siswa',
                'description' => 'Data profil yang terhubung dengan akun Anda.',
                'kind' => 'profile',
                'items' => $profileItems,
                'wide' => false,
            ],
            dashboard_summary_panel(
                'status-hari-ini',
                'Presensi Kelas Hari Ini',
                'Catatan pertemuan kelas pada hari ini.',
                [
                    ['label' => 'Hadir', 'value' => (int) ($classStatus['hadir'] ?? 0), 'detail' => 'catatan', 'tone' => 'green'],
                    ['label' => 'Izin', 'value' => (int) ($classStatus['izin'] ?? 0), 'detail' => 'catatan', 'tone' => 'blue'],
                    ['label' => 'Sakit', 'value' => (int) ($classStatus['sakit'] ?? 0), 'detail' => 'catatan', 'tone' => 'amber'],
                    ['label' => 'Alpa', 'value' => (int) ($classStatus['alpa'] ?? 0), 'detail' => 'catatan', 'tone' => 'red'],
                ]
            ),
            dashboard_table_panel(
                'riwayat',
                'Riwayat Presensi Saya',
                'Kedatangan, kepulangan, dan presensi kelas milik akun ini.',
                ['Tanggal', 'Jenis', 'Status', 'Waktu'],
                $historyTable,
                'Belum ada riwayat presensi.'
            ),
            dashboard_table_panel(
                'pengajuan',
                'Pengajuan Izin dan Sakit Saya',
                'Status pengajuan yang terhubung dengan data siswa Anda.',
                ['Jenis', 'Mulai', 'Selesai', 'Status'],
                $requestTable,
                'Belum ada pengajuan izin atau sakit.'
            ),
        ],
    ];
}

function dashboard_load_data(array $user): array
{
    $pdo = database_connection();
    $calendar = dashboard_calendar($pdo);

    $data = match ($user['role_code']) {
        'operator' => dashboard_operator_data($pdo, $user),
        'guru_mapel' => dashboard_teacher_data($pdo, $user, $calendar),
        'guru_piket' => dashboard_picket_data($pdo, $user),
        'wali_kelas' => dashboard_homeroom_data($pdo, $user, $calendar),
        'guru_bk' => dashboard_guidance_data($pdo, $user),
        'waka_kesiswaan' => dashboard_student_affairs_data($pdo, $user),
        'kepala_sekolah' => dashboard_principal_data($pdo, $user),
        'siswa' => dashboard_student_data($pdo, $user),
        default => throw new RuntimeException('Role belum memiliki dashboard.'),
    };

    $data['date_label'] = $calendar['date_label'];
    $data['weekday'] = $calendar['weekday'];
    $data['current_time'] = $calendar['current_time'];

    return $data;
}
