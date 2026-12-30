<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/attendance_reports.php';

$user = require_authentication();
$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');
if (!attendance_report_role_allowed($user['role_code'])) {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki kewenangan mengakses rekapitulasi dan laporan presensi.</p>';
    echo '<p><a href="' . escape_html($homeUrl) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
$jakarta = new DateTimeZone('Asia/Jakarta');
$today = new DateTimeImmutable('today', $jakarta);
$todayDate = $today->format('Y-m-d');
$todayLabel = attendance_correction_indonesian_date($todayDate, true, false);
$baseUrl = app_url('pages/rekap-presensi.php');
$exportUrl = app_url('pages/rekap-presensi-export.php');
$printUrl = app_url('pages/rekap-presensi-print.php');
$errorMessage = null;

$months = attendance_report_months();
$yearsOptions = range((int) $today->format('Y') - 3, (int) $today->format('Y') + 1);

$schoolYears = [];
$allowedClasses = [];
$allowedStudents = [];
$filters = null;
$context = null;
$summary = [
    'arrival' => ['total' => 0, 'hadir' => 0, 'terlambat' => 0, 'menit_terlambat' => 0, 'persen_hadir' => null, 'persen_tepat_waktu' => null],
    'departure' => ['total' => 0, 'normal' => 0, 'lebih_awal' => 0],
    'class' => ['total' => 0, 'hadir' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'persen_hadir' => null],
];
$trend = ['source' => '', 'basis_label' => '', 'rows' => []];
$classRows = [];
$studentRows = [];
$detailResult = ['rows' => [], 'total' => 0, 'page' => 1, 'page_count' => 1];
$selectedStudent = null;
$selectedClass = null;

try {
    $context = attendance_report_context($pdo, $user);
    $schoolYears = attendance_report_school_years($pdo);
    $allowedClasses = attendance_report_classes($pdo, $context, 0);
    $filters = attendance_report_parse_filters($_GET, $context, $schoolYears, $allowedClasses);
    if ($filters['errors'] !== []) {
        http_response_code(400);
        $errorMessage = implode(' ', $filters['errors']);
    }

    $allowedStudents = attendance_report_students($pdo, $context, $filters['id_kelas'], $filters['id_tahun_ajaran']);

    if ($filters['view'] === 'siswa' && $filters['id_siswa'] > 0) {
        $selectedStudent = attendance_report_find_student($pdo, $context, $filters['id_siswa']);
        if ($selectedStudent === null) {
            http_response_code(404);
            $errorMessage = 'Siswa tidak ditemukan atau berada di luar kewenangan akun ini.';
            $filters['id_siswa'] = 0;
        }
    }

    if ($filters['view'] === 'kelas' && $filters['id_kelas'] > 0) {
        $selectedClass = attendance_report_find_class($pdo, $context, $filters['id_kelas']);
        if ($selectedClass === null) {
            http_response_code(404);
            $errorMessage = 'Kelas tidak ditemukan atau berada di luar kewenangan akun ini.';
            $filters['id_kelas'] = 0;
        }
    }

    $summary = attendance_report_summary($pdo, $context, $filters);
    $trend = attendance_report_trend($pdo, $context, $filters);
    $classRows = attendance_report_class_breakdown($pdo, $context, $filters);
    if (in_array($filters['view'], ['siswa', 'kelas', 'ekspor'], true)) {
        $studentRows = attendance_report_student_breakdown($pdo, $context, $filters);
    }
    if ($filters['view'] !== 'ekspor') {
        $detailResult = attendance_report_detail_records($pdo, $context, $filters, $filters['page'], 25, false);
    }
} catch (RuntimeException $exception) {
    http_response_code(403);
    exit($exception->getMessage());
} catch (PDOException $exception) {
    error_log('Attendance report error: ' . $exception->getMessage());
    http_response_code(503);
    $errorMessage = 'Laporan presensi belum dapat dimuat karena terjadi kesalahan database.';
}

$view = $filters['view'] ?? 'harian';
$period = $filters['period'] ?? ['mode' => 'harian', 'start' => $todayDate, 'end' => $todayDate, 'tanggal' => $todayDate, 'bulan' => (int) $today->format('n'), 'tahun' => (int) $today->format('Y'), 'label' => $todayLabel, 'short_label' => $todayLabel];

$viewTitles = [
    'harian' => ['title' => 'Rekap Presensi Harian', 'subtitle' => 'Lihat ringkasan presensi terpisah untuk satu tanggal.'],
    'mingguan' => ['title' => 'Rekap Presensi Mingguan', 'subtitle' => 'Pantau kehadiran dan ketidakhadiran dalam rentang satu minggu.'],
    'bulanan' => ['title' => 'Rekap Presensi Bulanan', 'subtitle' => 'Pantau perkembangan presensi dalam satu bulan penuh.'],
    'rentang' => ['title' => 'Rekap Rentang & Semester', 'subtitle' => 'Analisis rekapitulasi presensi berdasarkan rentang tanggal dan tahun ajaran.'],
    'siswa' => ['title' => $selectedStudent !== null ? 'Detail Laporan Siswa' : 'Laporan Per Siswa', 'subtitle' => 'Lihat laporan individual atau bandingkan rekap setiap siswa.'],
    'kelas' => ['title' => $selectedClass !== null ? 'Detail Laporan Kelas' : 'Laporan Per Kelas', 'subtitle' => 'Lihat tren kelas dan rekap presensi per siswa.'],
    'ekspor' => ['title' => 'Ekspor Laporan', 'subtitle' => 'Periksa parameter sebelum mencetak atau mengunduh Excel (.xlsx) dan PDF (.pdf).'],
];
$currentMeta = $viewTitles[$view] ?? $viewTitles['harian'];

$buildQuery = static function (array $overrides = []) use ($filters, $period): string {
    $base = [
        'view' => $filters['view'],
        'periode' => $period['mode'],
        'tanggal' => $period['tanggal'],
        'bulan' => (string) $period['bulan'],
        'tahun' => (string) $period['tahun'],
        'tanggal_mulai' => $period['start'],
        'tanggal_selesai' => $period['end'],
        'id_tahun_ajaran' => (string) $filters['id_tahun_ajaran'],
        'id_kelas' => $filters['id_kelas'] > 0 ? (string) $filters['id_kelas'] : '',
        'id_siswa' => $filters['id_siswa'] > 0 ? (string) $filters['id_siswa'] : '',
        'jenis' => $filters['jenis'],
        'status' => $filters['status'],
        'q' => $filters['q'],
    ];
    $merged = array_merge($base, $overrides);
    $clean = [];
    foreach ($merged as $k => $v) {
        if ($v !== '' && $v !== null) {
            $clean[$k] = $v;
        }
    }
    return http_build_query($clean);
};

$selectedClassLabel = 'Semua kelas';
foreach ($allowedClasses as $c) {
    if ((int) $c['id_kelas'] === ($filters['id_kelas'] ?? 0)) {
        $selectedClassLabel = (string) $c['nama_kelas'];
        break;
    }
}
$selectedYearLabel = 'Semua tahun ajaran';
foreach ($schoolYears as $y) {
    if ((int) $y['id_tahun_ajaran'] === ($filters['id_tahun_ajaran'] ?? 0)) {
        $selectedYearLabel = (string) $y['nama_tahun'] . ' · ' . (string) $y['semester'];
        break;
    }
}

$exportQueryBase = $buildQuery(['page' => '']);

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#103b80">
    <title><?= escape_html($currentMeta['title']) ?> | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
</head>
<body class="correction-page">
    <div class="correction-shell" id="dashboard-shell">
        <aside class="correction-sidebar" id="dashboard-sidebar">
            <a class="correction-brand" href="<?= escape_html($homeUrl) ?>">
                <span class="correction-brand-logo">
                    <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="32" height="32">
                </span>
                <span class="correction-brand-copy">
                    <strong>SMPN 1 BARAT</strong>
                    <small>Sistem Informasi Presensi Siswa</small>
                </span>
            </a>

            <nav class="correction-nav" aria-label="Navigasi rekapitulasi dan laporan">
                <a class="correction-nav-link" href="<?= escape_html($homeUrl) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg>
                    <span>Dashboard</span>
                </a>
                <a class="correction-nav-link<?= $view === 'harian' ? ' active' : '' ?>" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'harian', 'periode' => 'harian', 'page' => ''])) ?>"<?= $view === 'harian' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 10h18M8 2v4M16 2v4"/></svg>
                    <span>Rekap Harian</span>
                </a>
                <a class="correction-nav-link<?= $view === 'mingguan' ? ' active' : '' ?>" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'mingguan', 'periode' => 'mingguan', 'page' => ''])) ?>"<?= $view === 'mingguan' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10"/></svg>
                    <span>Rekap Mingguan</span>
                </a>
                <a class="correction-nav-link<?= $view === 'bulanan' ? ' active' : '' ?>" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'bulanan', 'periode' => 'bulanan', 'page' => ''])) ?>"<?= $view === 'bulanan' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/></svg>
                    <span>Rekap Bulanan</span>
                </a>
                <a class="correction-nav-link<?= $view === 'rentang' ? ' active' : '' ?>" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'rentang', 'periode' => 'rentang', 'page' => ''])) ?>"<?= $view === 'rentang' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                    <span>Rekap Semester / Rentang</span>
                </a>
                <a class="correction-nav-link<?= $view === 'siswa' ? ' active' : '' ?>" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'siswa', 'page' => ''])) ?>"<?= $view === 'siswa' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><path d="M7 14v4M12 10v8M17 6v12"/></svg>
                    <span>Laporan Siswa</span>
                </a>
                <a class="correction-nav-link<?= $view === 'kelas' ? ' active' : '' ?>" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'kelas', 'page' => ''])) ?>"<?= $view === 'kelas' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                    <span>Laporan Kelas</span>
                </a>
                <a class="correction-nav-link<?= $view === 'ekspor' ? ' active' : '' ?>" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'ekspor', 'page' => ''])) ?>"<?= $view === 'ekspor' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M12 18v-6M9 15l3 3 3-3"/></svg>
                    <span>Ekspor Laporan</span>
                </a>
            </nav>

            <div class="correction-role-block">
                <span>Akses Pengguna</span>
                <strong><?= escape_html($user['role_name']) ?><?= !empty($context['is_read_only']) ? ' (Baca Saja)' : '' ?></strong>
            </div>

            <div class="correction-sidebar-footer">
                <form action="<?= escape_html(app_url('logout.php')) ?>" method="post">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <button class="correction-logout-btn" type="submit">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5M21 12H9"/></svg>
                        <span>Keluar dari akun</span>
                    </button>
                </form>
            </div>
        </aside>

        <div class="correction-main">
            <header class="correction-header">
                <div class="correction-header-left">
                    <button class="dashboard-menu-toggle" type="button" aria-label="Buka navigasi" aria-expanded="false" aria-controls="dashboard-sidebar">
                        <span></span><span></span><span></span>
                    </button>
                    <div class="correction-header-copy">
                        <strong>Rekapitulasi dan Laporan</strong>
                        <span><?= escape_html($todayLabel) ?></span>
                    </div>
                </div>
                <div class="correction-account-chip">
                    <span class="correction-account-avatar" aria-hidden="true">
                        <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
                    </span>
                    <strong><?= escape_html($user['role_name']) ?></strong>
                </div>
            </header>

            <main class="correction-content">
                <p class="correction-breadcrumb">Rekapitulasi dan Laporan <span>/</span> <?= escape_html($currentMeta['title']) ?></p>

                <div class="correction-title-block">
                    <h1><?= escape_html($currentMeta['title']) ?></h1>
                    <p><?= escape_html($currentMeta['subtitle']) ?></p>
                    <div class="correction-title-actions">
                        <?php if ($view === 'siswa' && $selectedStudent !== null): ?>
                            <a class="correction-btn" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'siswa', 'id_siswa' => '', 'page' => ''])) ?>">Kembali</a>
                        <?php elseif ($view === 'kelas' && $selectedClass !== null): ?>
                            <a class="correction-btn" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'kelas', 'id_kelas' => '', 'page' => ''])) ?>">Kembali</a>
                        <?php endif; ?>
                        <?php if ($view !== 'ekspor'): ?>
                            <a class="correction-btn primary" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'ekspor', 'page' => ''])) ?>">Ekspor</a>
                            <a class="correction-btn" href="<?= escape_html($printUrl . '?' . $exportQueryBase) ?>" target="_blank" rel="noopener">Cetak Laporan</a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($errorMessage !== null): ?>
                    <div class="correction-alert error" role="alert"><?= escape_html($errorMessage) ?></div>
                <?php endif; ?>

                <?php if ($view === 'ekspor'): ?>
                    <form method="get" action="<?= escape_html($exportUrl) ?>">
                        <section class="correction-card correction-section-gap" aria-labelledby="export-params-title">
                            <div class="correction-card-header">
                                <h2 id="export-params-title">Parameter laporan</h2>
                                <span class="correction-badge-demo">DATA AKTUAL</span>
                            </div>
                            <div class="correction-form-grid">
                                <div class="correction-field">
                                    <label for="exp-mode">Jenis laporan*</label>
                                    <select id="exp-mode" name="periode">
                                        <option value="harian"<?= $period['mode'] === 'harian' ? ' selected' : '' ?>>Harian</option>
                                        <option value="mingguan"<?= $period['mode'] === 'mingguan' ? ' selected' : '' ?>>Mingguan</option>
                                        <option value="bulanan"<?= $period['mode'] === 'bulanan' ? ' selected' : '' ?>>Bulanan</option>
                                        <option value="rentang"<?= $period['mode'] === 'rentang' ? ' selected' : '' ?>>Rentang tanggal / Semester</option>
                                    </select>
                                </div>
                                <div class="correction-field">
                                    <label for="exp-year">Tahun ajaran</label>
                                    <select id="exp-year" name="id_tahun_ajaran">
                                        <option value="0">Semua tahun ajaran</option>
                                        <?php foreach ($schoolYears as $y): ?>
                                            <option value="<?= (int) $y['id_tahun_ajaran'] ?>"<?= (int) $y['id_tahun_ajaran'] === $filters['id_tahun_ajaran'] ? ' selected' : '' ?>><?= escape_html($y['nama_tahun'] . ' · ' . $y['semester'] . ((int) $y['is_aktif'] === 1 ? ' (Aktif)' : '')) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="correction-field">
                                    <label for="exp-date">Tanggal (untuk harian / acuan mingguan)</label>
                                    <input id="exp-date" type="date" name="tanggal" value="<?= escape_html($period['tanggal']) ?>">
                                </div>
                                <div class="correction-field">
                                    <label for="exp-start">Tanggal mulai (untuk rentang / semester)</label>
                                    <input id="exp-start" type="date" name="tanggal_mulai" value="<?= escape_html($period['start']) ?>">
                                </div>
                                <div class="correction-field">
                                    <label for="exp-end">Tanggal selesai (untuk rentang / semester)</label>
                                    <input id="exp-end" type="date" name="tanggal_selesai" value="<?= escape_html($period['end']) ?>">
                                </div>
                                <div class="correction-field">
                                    <label for="exp-month">Bulan (untuk bulanan)</label>
                                    <select id="exp-month" name="bulan">
                                        <?php foreach ($months as $num => $name): ?>
                                            <option value="<?= $num ?>"<?= $num === $period['bulan'] ? ' selected' : '' ?>><?= escape_html($name) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="correction-field">
                                    <label for="exp-year-num">Tahun (untuk bulanan)</label>
                                    <select id="exp-year-num" name="tahun">
                                        <?php foreach ($yearsOptions as $yr): ?>
                                            <option value="<?= $yr ?>"<?= $yr === $period['tahun'] ? ' selected' : '' ?>><?= $yr ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="correction-field">
                                    <label for="exp-class">Kelas</label>
                                    <select id="exp-class" name="id_kelas">
                                        <option value="">Semua kelas (sesuai kewenangan)</option>
                                        <?php foreach ($allowedClasses as $c): ?>
                                            <option value="<?= (int) $c['id_kelas'] ?>"<?= (int) $c['id_kelas'] === $filters['id_kelas'] ? ' selected' : '' ?>><?= escape_html($c['nama_kelas']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="correction-field">
                                    <label for="exp-student">Siswa jika individual</label>
                                    <select id="exp-student" name="id_siswa">
                                        <option value="">Semua siswa</option>
                                        <?php foreach ($allowedStudents as $s): ?>
                                            <option value="<?= (int) $s['id_siswa'] ?>"<?= (int) $s['id_siswa'] === $filters['id_siswa'] ? ' selected' : '' ?>><?= escape_html($s['nama_lengkap'] . ' (' . $s['nama_kelas'] . ')') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="correction-field">
                                    <label for="exp-type">Jenis presensi</label>
                                    <select id="exp-type" name="jenis">
                                        <option value="">Semua sesuai kewenangan</option>
                                        <?php foreach ($filters['allowed_types'] as $t): ?>
                                            <option value="<?= escape_html($t) ?>"<?= $filters['jenis'] === $t ? ' selected' : '' ?>><?= escape_html($t) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="correction-field">
                                    <label for="exp-status">Status</label>
                                    <select id="exp-status" name="status">
                                        <option value="">Semua status</option>
                                        <?php foreach ($filters['allowed_statuses'] as $st): ?>
                                            <option value="<?= escape_html($st) ?>"<?= $filters['status'] === $st ? ' selected' : '' ?>><?= escape_html($st) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </section>

                        <section class="correction-card correction-section-gap" aria-labelledby="export-summary-title">
                            <div class="correction-card-header">
                                <h2 id="export-summary-title">Ringkasan ekspor</h2>
                            </div>
                            <div class="correction-info-grid">
                                <div class="correction-info-item">
                                    <span>Lingkup</span>
                                    <strong><?= escape_html($selectedClassLabel) ?> · <?= escape_html($selectedYearLabel) ?></strong>
                                </div>
                                <div class="correction-info-item">
                                    <span>Periode saat ini</span>
                                    <strong><?= escape_html($period['label']) ?></strong>
                                </div>
                                <div class="correction-info-item">
                                    <span>Data tercatat</span>
                                    <strong><?= count($studentRows) ?> siswa · <?= count($classRows) ?> kelas</strong>
                                </div>
                                <div class="correction-info-item">
                                    <span>Isi berkas</span>
                                    <strong>Ringkasan terpisah (gerbang &amp; kelas), rekap per kelas, per siswa, dan detail catatan</strong>
                                </div>
                            </div>
                        </section>

                        <section class="correction-card action-card">
                            <div class="correction-btn-row">
                                <a class="correction-btn" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'bulanan', 'page' => ''])) ?>">Batal</a>
                                <button class="correction-btn" type="submit" formaction="<?= escape_html($printUrl) ?>" formtarget="_blank">Pratinjau Cetak</button>
                                <button class="correction-btn" type="submit" name="format" value="xlsx">Unduh Excel (.xlsx)</button>
                                <button class="correction-btn primary" type="submit" name="format" value="pdf">Unduh PDF (.pdf)</button>
                            </div>
                        </section>
                    </form>
                <?php else: ?>
                    <?php if ($view === 'siswa' && $selectedStudent !== null): ?>
                        <section class="correction-card report-identity-card">
                            <div class="correction-account-avatar report-identity-avatar" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
                            </div>
                            <div>
                                <h2><?= escape_html((string) $selectedStudent['nama_lengkap']) ?></h2>
                                <p>NIS <?= escape_html((string) ($selectedStudent['nis'] ?: $selectedStudent['nisn'])) ?> · <?= escape_html((string) $selectedStudent['nama_kelas']) ?> · <?= escape_html((string) $selectedStudent['nama_tahun'] . ' ' . (string) $selectedStudent['semester']) ?> · <?= escape_html($period['label']) ?></p>
                            </div>
                        </section>
                    <?php elseif ($view === 'kelas' && $selectedClass !== null): ?>
                        <section class="correction-card">
                            <div class="correction-card-header"><h2>Identitas kelas</h2></div>
                            <div class="correction-info-grid">
                                <div class="correction-info-item"><span>Kelas</span><strong><?= escape_html((string) $selectedClass['nama_kelas']) ?></strong></div>
                                <div class="correction-info-item"><span>Wali kelas</span><strong><?= escape_html((string) ($selectedClass['wali_nama'] ?? 'Belum ditentukan')) ?></strong></div>
                                <div class="correction-info-item"><span>Tahun ajaran</span><strong><?= escape_html((string) $selectedClass['nama_tahun'] . ' · ' . (string) $selectedClass['semester']) ?></strong></div>
                                <div class="correction-info-item"><span>Periode</span><strong><?= escape_html($period['label']) ?></strong></div>
                                <div class="correction-info-item"><span>Jumlah siswa aktif</span><strong><?= (int) $selectedClass['jumlah_siswa'] ?></strong></div>
                            </div>
                        </section>
                    <?php endif; ?>

                    <!-- KPI Summary Cards (Strictly Separated: Gate vs Class) -->
                    <?php if ($context['can_class']): ?>
                        <div class="report-kpi-section">
                            <div class="report-kpi-label-row">
                                <span>Presensi Kelas</span>
                                <small>Dasar %: Hadir ÷ catatan presensi kelas yang tercatat (terpisah dari gerbang)</small>
                            </div>
                            <div class="report-kpi-grid">
                                <article class="report-kpi-card"><span>Total Catatan</span><strong><?= number_format($summary['class']['total'], 0, ',', '.') ?></strong><small>Data aktual</small></article>
                                <article class="report-kpi-card"><span>Hadir</span><strong><?= number_format($summary['class']['hadir'], 0, ',', '.') ?></strong><small>Data aktual</small></article>
                                <article class="report-kpi-card"><span>Sakit</span><strong><?= number_format($summary['class']['sakit'], 0, ',', '.') ?></strong><small>Status terverifikasi</small></article>
                                <article class="report-kpi-card"><span>Izin</span><strong><?= number_format($summary['class']['izin'], 0, ',', '.') ?></strong><small>Status terverifikasi</small></article>
                                <article class="report-kpi-card"><span>Alpa</span><strong><?= number_format($summary['class']['alpa'], 0, ',', '.') ?></strong><small>Tanpa keterangan</small></article>
                                <article class="report-kpi-card"><span>Kehadiran</span><strong><?= escape_html(attendance_report_format_percent($summary['class']['persen_hadir'])) ?></strong><small>Presensi kelas</small></article>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($context['can_gate']): ?>
                        <div class="report-kpi-section">
                            <div class="report-kpi-label-row">
                                <span>Presensi Gerbang (Kedatangan &amp; Kepulangan)</span>
                                <small>Dasar %: (Hadir + Terlambat) ÷ catatan kedatangan tercatat; hari libur/tanpa catatan tidak dianggap Alpa</small>
                            </div>
                            <div class="report-kpi-grid">
                                <article class="report-kpi-card"><span>Datang Tepat Waktu</span><strong><?= number_format($summary['arrival']['hadir'], 0, ',', '.') ?></strong><small>Pukul ≤ 07.00 WIB</small></article>
                                <article class="report-kpi-card"><span>Terlambat</span><strong><?= number_format($summary['arrival']['terlambat'], 0, ',', '.') ?></strong><small><?= number_format($summary['arrival']['menit_terlambat'], 0, ',', '.') ?> total menit</small></article>
                                <article class="report-kpi-card"><span>Total Kedatangan</span><strong><?= number_format($summary['arrival']['total'], 0, ',', '.') ?></strong><small>% hadir: <?= escape_html(attendance_report_format_percent($summary['arrival']['persen_hadir'])) ?></small></article>
                                <article class="report-kpi-card"><span>Tepat Waktu</span><strong><?= escape_html(attendance_report_format_percent($summary['arrival']['persen_tepat_waktu'])) ?></strong><small>Dari total kedatangan</small></article>
                                <article class="report-kpi-card"><span>Pulang Normal</span><strong><?= number_format($summary['departure']['normal'], 0, ',', '.') ?></strong><small>Presensi kepulangan</small></article>
                                <article class="report-kpi-card"><span>Pulang Lebih Awal</span><strong><?= number_format($summary['departure']['lebih_awal'], 0, ',', '.') ?></strong><small>Izin pulang awal</small></article>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Filter Bar Card -->
                    <section class="correction-card audit-card" aria-label="Filter laporan">
                        <form class="correction-filter-bar" method="get" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="view" value="<?= escape_html($view) ?>">
                            <input type="hidden" name="periode" value="<?= escape_html($period['mode']) ?>">
                            <?php if ($view === 'siswa' && $selectedStudent !== null): ?>
                                <input type="hidden" name="id_siswa" value="<?= (int) $selectedStudent['id_siswa'] ?>">
                            <?php endif; ?>

                            <?php if ($period['mode'] === 'harian' || $period['mode'] === 'mingguan'): ?>
                                <input class="correction-filter-input" type="date" name="tanggal" value="<?= escape_html($period['tanggal']) ?>" aria-label="Tanggal acuan">
                            <?php elseif ($period['mode'] === 'bulanan'): ?>
                                <select class="correction-filter-select" name="bulan" aria-label="Bulan">
                                    <?php foreach ($months as $num => $name): ?>
                                        <option value="<?= $num ?>"<?= $num === $period['bulan'] ? ' selected' : '' ?>><?= escape_html($name) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select class="correction-filter-select" name="tahun" aria-label="Tahun">
                                    <?php foreach ($yearsOptions as $yr): ?>
                                        <option value="<?= $yr ?>"<?= $yr === $period['tahun'] ? ' selected' : '' ?>><?= $yr ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <input class="correction-filter-input" type="date" name="tanggal_mulai" value="<?= escape_html($period['start']) ?>" aria-label="Tanggal mulai">
                                <input class="correction-filter-input" type="date" name="tanggal_selesai" value="<?= escape_html($period['end']) ?>" aria-label="Tanggal selesai">
                            <?php endif; ?>

                            <select class="correction-filter-select" name="id_tahun_ajaran" aria-label="Tahun ajaran">
                                <option value="0">Semua tahun ajaran</option>
                                <?php foreach ($schoolYears as $y): ?>
                                    <option value="<?= (int) $y['id_tahun_ajaran'] ?>"<?= (int) $y['id_tahun_ajaran'] === $filters['id_tahun_ajaran'] ? ' selected' : '' ?>><?= escape_html($y['nama_tahun'] . ' · ' . $y['semester']) ?></option>
                                <?php endforeach; ?>
                            </select>

                            <select class="correction-filter-select" name="id_kelas" aria-label="Kelas">
                                <option value="">Semua kelas</option>
                                <?php foreach ($allowedClasses as $c): ?>
                                    <option value="<?= (int) $c['id_kelas'] ?>"<?= (int) $c['id_kelas'] === $filters['id_kelas'] ? ' selected' : '' ?>><?= escape_html($c['nama_kelas']) ?></option>
                                <?php endforeach; ?>
                            </select>

                            <select class="correction-filter-select" name="jenis" aria-label="Jenis presensi">
                                <option value="">Semua jenis</option>
                                <?php foreach ($filters['allowed_types'] as $t): ?>
                                    <option value="<?= escape_html($t) ?>"<?= $filters['jenis'] === $t ? ' selected' : '' ?>><?= escape_html($t) ?></option>
                                <?php endforeach; ?>
                            </select>

                            <select class="correction-filter-select" name="status" aria-label="Status">
                                <option value="">Semua status</option>
                                <?php foreach ($filters['allowed_statuses'] as $st): ?>
                                    <option value="<?= escape_html($st) ?>"<?= $filters['status'] === $st ? ' selected' : '' ?>><?= escape_html($st) ?></option>
                                <?php endforeach; ?>
                            </select>

                            <div class="correction-search-wrap">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                                <input name="q" maxlength="100" value="<?= escape_html($filters['q']) ?>" placeholder="Cari siswa atau NIS" aria-label="Cari nama siswa atau NIS">
                            </div>

                            <div class="correction-btn-row">
                                <button class="correction-btn primary" type="submit">Terapkan</button>
                                <a class="correction-btn" href="<?= escape_html($baseUrl . '?view=' . urlencode($view)) ?>">Reset</a>
                            </div>
                        </form>
                    </section>

                    <!-- Visualizations (Real DB Data Only) -->
                    <div class="report-charts-grid">
                        <!-- Trend Chart (Figma 48 style) -->
                        <section class="correction-card audit-card" aria-labelledby="trend-title">
                            <div class="correction-card-header">
                                <div>
                                    <h2 id="trend-title">Perkembangan kehadiran · <?= escape_html($period['short_label']) ?></h2>
                                    <p><?= escape_html($trend['basis_label']) ?> (Sumber: <?= escape_html($trend['source']) ?>)</p>
                                </div>
                            </div>
                            <?php if ($trend['rows'] === []): ?>
                                <p class="report-empty-chart">Belum ada data presensi aktual pada periode ini untuk ditampilkan sebagai grafik tren.</p>
                            <?php else: ?>
                                <?php
                                $trendRows = $trend['rows'];
                                $maxPercent = max(1.0, ...array_column($trendRows, 'percent'));
                                $lastIdx = count($trendRows) - 1;
                                ?>
                                <div class="report-bar-chart" role="img" aria-label="Grafik tren kehadiran berdasarkan periode">
                                    <?php foreach ($trendRows as $idx => $bar): ?>
                                        <?php
                                        $heightPct = max(10, (int) round(($bar['percent'] / $maxPercent) * 100));
                                        $barY = 120 - (int) round(($heightPct / 100) * 120);
                                        $barH = 120 - $barY;
                                        $isHighlight = $idx === $lastIdx;
                                        ?>
                                        <div class="report-bar-col" title="<?= escape_html($bar['label'] . ': ' . attendance_report_format_percent($bar['percent']) . ' (' . $bar['detail'] . ')') ?>">
                                            <span class="report-bar-pct"><?= escape_html(number_format($bar['percent'], 0) . '%') ?></span>
                                            <svg class="report-bar-svg" viewBox="0 0 80 120" preserveAspectRatio="none" aria-hidden="true">
                                                <rect x="0" y="0" width="80" height="120" rx="8" fill="#f4f8ff"/>
                                                <rect x="0" y="<?= $barY ?>" width="80" height="<?= $barH ?>" rx="8" fill="<?= $isHighlight ? '#1455c0' : '#dce8fc' ?>"/>
                                            </svg>
                                            <span class="report-bar-label"><?= escape_html($bar['label']) ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </section>

                        <!-- Status Distribution Chart -->
                        <section class="correction-card audit-card" aria-labelledby="dist-title">
                            <div class="correction-card-header">
                                <div>
                                    <h2 id="dist-title">Distribusi status kehadiran</h2>
                                    <p>Dipisahkan berdasarkan sumber catatan (gerbang &amp; kelas)</p>
                                </div>
                            </div>
                            <div class="report-dist-list">
                                <?php if ($context['can_class']): ?>
                                    <?php
                                    $clsTotal = max(1, $summary['class']['total']);
                                    $clsBars = [
                                        ['label' => 'Kelas · Hadir', 'value' => $summary['class']['hadir'], 'color' => 'is-green'],
                                        ['label' => 'Kelas · Sakit', 'value' => $summary['class']['sakit'], 'color' => 'is-blue'],
                                        ['label' => 'Kelas · Izin', 'value' => $summary['class']['izin'], 'color' => 'is-amber'],
                                        ['label' => 'Kelas · Alpa', 'value' => $summary['class']['alpa'], 'color' => 'is-red'],
                                    ];
                                    ?>
                                    <?php foreach ($clsBars as $item): ?>
                                        <?php $val = $summary['class']['total'] > 0 ? round(($item['value'] / $clsTotal) * 100, 1) : 0; ?>
                                        <div class="report-dist-row">
                                            <span><?= escape_html($item['label']) ?></span>
                                            <progress class="report-dist-progress <?= $item['color'] ?>" max="100" value="<?= $val ?>"><?= $val ?>%</progress>
                                            <strong><?= $item['value'] ?></strong>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <?php if ($context['can_gate']): ?>
                                    <?php
                                    $arrTotal = max(1, $summary['arrival']['total']);
                                    $depTotal = max(1, $summary['departure']['total']);
                                    $gateBars = [
                                        ['label' => 'Datang · Tepat waktu', 'value' => $summary['arrival']['hadir'], 'denom' => $arrTotal, 'has' => $summary['arrival']['total'] > 0, 'color' => 'is-green'],
                                        ['label' => 'Datang · Terlambat', 'value' => $summary['arrival']['terlambat'], 'denom' => $arrTotal, 'has' => $summary['arrival']['total'] > 0, 'color' => 'is-amber'],
                                        ['label' => 'Pulang · Normal', 'value' => $summary['departure']['normal'], 'denom' => $depTotal, 'has' => $summary['departure']['total'] > 0, 'color' => 'is-blue'],
                                        ['label' => 'Pulang · Lebih awal', 'value' => $summary['departure']['lebih_awal'], 'denom' => $depTotal, 'has' => $summary['departure']['total'] > 0, 'color' => 'is-amber'],
                                    ];
                                    ?>
                                    <?php foreach ($gateBars as $item): ?>
                                        <?php $val = $item['has'] ? round(($item['value'] / $item['denom']) * 100, 1) : 0; ?>
                                        <div class="report-dist-row">
                                            <span><?= escape_html($item['label']) ?></span>
                                            <progress class="report-dist-progress <?= $item['color'] ?>" max="100" value="<?= $val ?>"><?= $val ?>%</progress>
                                            <strong><?= $item['value'] ?></strong>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </section>
                    </div>

                    <?php if (count($classRows) > 1 && $view !== 'siswa'): ?>
                        <section class="correction-card audit-card" aria-labelledby="compare-class-title">
                            <div class="correction-card-header">
                                <div>
                                    <h2 id="compare-class-title">Perbandingan kehadiran antar kelas</h2>
                                    <p><?= $context['can_class'] ? 'Persentase Hadir presensi kelas' : 'Persentase Tepat Waktu kedatangan' ?> · <?= escape_html($period['label']) ?></p>
                                </div>
                            </div>
                            <div class="report-dist-list">
                                <?php foreach ($classRows as $cr): ?>
                                    <?php
                                    $pct = $context['can_class'] ? $cr['class_percent'] : $cr['arrival_ontime_percent'];
                                    $width = $pct ?? 0.0;
                                    ?>
                                    <div class="report-dist-row">
                                        <span><?= escape_html($cr['nama_kelas']) ?></span>
                                        <progress class="report-dist-progress is-primary" max="100" value="<?= $width ?>"><?= $width ?>%</progress>
                                        <strong><?= escape_html(attendance_report_format_percent($pct)) ?></strong>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endif; ?>

                    <!-- Class / Student Summary Table -->
                    <?php if ($view === 'siswa' && $selectedStudent === null): ?>
                        <section class="correction-card audit-card" aria-labelledby="student-table-title">
                            <div class="correction-card-header">
                                <h2 id="student-table-title">Rekap per siswa</h2>
                                <span class="correction-badge-demo">DATA AKTUAL</span>
                            </div>
                            <div class="correction-table-scroll">
                                <table class="correction-table">
                                    <thead>
                                        <tr>
                                            <th>Siswa</th>
                                            <th>Kelas</th>
                                            <?php if ($context['can_gate']): ?>
                                                <th>Datang Hadir</th>
                                                <th>Terlambat</th>
                                                <th>Pulang</th>
                                            <?php endif; ?>
                                            <?php if ($context['can_class']): ?>
                                                <th>Kls Hadir</th>
                                                <th>Sakit</th>
                                                <th>Izin</th>
                                                <th>Alpa</th>
                                                <th>% Kelas</th>
                                            <?php endif; ?>
                                            <th>Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($studentRows === []): ?>
                                            <tr><td class="correction-empty" colspan="11">Belum ada data presensi siswa pada periode ini.</td></tr>
                                        <?php else: foreach ($studentRows as $sr): ?>
                                            <tr>
                                                <td><strong><?= escape_html($sr['nama_lengkap']) ?></strong><small>NIS <?= escape_html($sr['nis'] ?: $sr['nisn']) ?></small></td>
                                                <td><?= escape_html($sr['nama_kelas']) ?></td>
                                                <?php if ($context['can_gate']): ?>
                                                    <td><?= $sr['arrival_hadir'] ?></td>
                                                    <td><?= $sr['arrival_terlambat'] ?></td>
                                                    <td><?= $sr['departure_total'] ?></td>
                                                <?php endif; ?>
                                                <?php if ($context['can_class']): ?>
                                                    <td><?= $sr['class_hadir'] ?></td>
                                                    <td><?= $sr['class_sakit'] ?></td>
                                                    <td><?= $sr['class_izin'] ?></td>
                                                    <td><?= $sr['class_alpa'] ?></td>
                                                    <td><?= escape_html(attendance_report_format_percent($sr['class_percent'])) ?></td>
                                                <?php endif; ?>
                                                <td><a class="correction-link-action" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'siswa', 'id_siswa' => (string) $sr['id_siswa'], 'page' => ''])) ?>">Detail</a></td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    <?php elseif ($view === 'kelas' && $selectedClass !== null): ?>
                        <section class="correction-card audit-card" aria-labelledby="class-students-title">
                            <div class="correction-card-header">
                                <h2 id="class-students-title">Rekap per siswa · <?= escape_html((string) $selectedClass['nama_kelas']) ?></h2>
                                <span class="correction-badge-demo">DATA AKTUAL</span>
                            </div>
                            <div class="correction-table-scroll">
                                <table class="correction-table">
                                    <thead>
                                        <tr>
                                            <th>Siswa</th>
                                            <?php if ($context['can_gate']): ?>
                                                <th>Datang Hadir</th>
                                                <th>Terlambat</th>
                                                <th>Pulang Normal</th>
                                                <th>Pulang Awal</th>
                                            <?php endif; ?>
                                            <?php if ($context['can_class']): ?>
                                                <th>Kls Hadir</th>
                                                <th>Sakit</th>
                                                <th>Izin</th>
                                                <th>Alpa</th>
                                                <th>% Kelas</th>
                                            <?php endif; ?>
                                            <th>Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($studentRows === []): ?>
                                            <tr><td class="correction-empty" colspan="11">Belum ada catatan presensi siswa di kelas ini pada periode terpilih.</td></tr>
                                        <?php else: foreach ($studentRows as $sr): ?>
                                            <tr>
                                                <td><strong><?= escape_html($sr['nama_lengkap']) ?></strong><small>NIS <?= escape_html($sr['nis'] ?: $sr['nisn']) ?></small></td>
                                                <?php if ($context['can_gate']): ?>
                                                    <td><?= $sr['arrival_hadir'] ?></td>
                                                    <td><?= $sr['arrival_terlambat'] ?></td>
                                                    <td><?= $sr['departure_normal'] ?></td>
                                                    <td><?= $sr['departure_awal'] ?></td>
                                                <?php endif; ?>
                                                <?php if ($context['can_class']): ?>
                                                    <td><?= $sr['class_hadir'] ?></td>
                                                    <td><?= $sr['class_sakit'] ?></td>
                                                    <td><?= $sr['class_izin'] ?></td>
                                                    <td><?= $sr['class_alpa'] ?></td>
                                                    <td><?= escape_html(attendance_report_format_percent($sr['class_percent'])) ?></td>
                                                <?php endif; ?>
                                                <td><a class="correction-link-action" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'siswa', 'id_siswa' => (string) $sr['id_siswa'], 'id_kelas' => (string) $selectedClass['id_kelas'], 'page' => ''])) ?>">Detail</a></td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    <?php elseif ($view !== 'siswa'): ?>
                        <section class="correction-card audit-card" aria-labelledby="class-table-title">
                            <div class="correction-card-header">
                                <h2 id="class-table-title">Rekap per kelas</h2>
                                <span class="correction-badge-demo">DATA AKTUAL</span>
                            </div>
                            <div class="correction-table-scroll">
                                <table class="correction-table">
                                    <thead>
                                        <tr>
                                            <th>Kelas</th>
                                            <?php if ($context['can_gate']): ?>
                                                <th>Datang Hadir</th>
                                                <th>Terlambat</th>
                                                <th>% Tepat Waktu</th>
                                                <th>Pulang Normal</th>
                                                <th>Pulang Awal</th>
                                            <?php endif; ?>
                                            <?php if ($context['can_class']): ?>
                                                <th>Kls Hadir</th>
                                                <th>Sakit</th>
                                                <th>Izin</th>
                                                <th>Alpa</th>
                                                <th>% Kelas</th>
                                            <?php endif; ?>
                                            <th>Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($classRows === []): ?>
                                            <tr><td class="correction-empty" colspan="12">Belum ada data rekap per kelas pada periode dan filter ini.</td></tr>
                                        <?php else: foreach ($classRows as $cr): ?>
                                            <tr>
                                                <td><strong><?= escape_html($cr['nama_kelas']) ?></strong></td>
                                                <?php if ($context['can_gate']): ?>
                                                    <td><?= $cr['arrival_hadir'] ?></td>
                                                    <td><?= $cr['arrival_terlambat'] ?></td>
                                                    <td><?= escape_html(attendance_report_format_percent($cr['arrival_ontime_percent'])) ?></td>
                                                    <td><?= $cr['departure_normal'] ?></td>
                                                    <td><?= $cr['departure_awal'] ?></td>
                                                <?php endif; ?>
                                                <?php if ($context['can_class']): ?>
                                                    <td><?= $cr['class_hadir'] ?></td>
                                                    <td><?= $cr['class_sakit'] ?></td>
                                                    <td><?= $cr['class_izin'] ?></td>
                                                    <td><?= $cr['class_alpa'] ?></td>
                                                    <td><?= escape_html(attendance_report_format_percent($cr['class_percent'])) ?></td>
                                                <?php endif; ?>
                                                <td><a class="correction-link-action" href="<?= escape_html($baseUrl . '?' . $buildQuery(['view' => 'kelas', 'id_kelas' => (string) $cr['id_kelas'], 'page' => ''])) ?>">Detail</a></td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    <?php endif; ?>

                    <!-- Detailed Attendance Table -->
                    <section class="correction-card audit-card" aria-labelledby="detail-rows-title">
                        <div class="correction-card-header">
                            <div>
                                <h2 id="detail-rows-title"><?= $selectedStudent !== null ? 'Riwayat presensi siswa' : 'Rincian catatan presensi' ?></h2>
                                <p>Menampilkan <?= count($detailResult['rows']) ?> dari <?= (int) $detailResult['total'] ?> catatan sesuai filter aktif.</p>
                            </div>
                        </div>
                        <div class="correction-table-scroll">
                            <table class="correction-table">
                                <thead>
                                    <tr>
                                        <th>Tanggal</th>
                                        <th>Siswa</th>
                                        <th>Kelas</th>
                                        <th>Jenis</th>
                                        <th>Mata pelajaran</th>
                                        <th>Waktu</th>
                                        <th>Status</th>
                                        <th>Keterangan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($detailResult['rows'] === []): ?>
                                        <tr><td class="correction-empty" colspan="8">Tidak ada catatan presensi yang sesuai dengan filter.</td></tr>
                                    <?php else: foreach ($detailResult['rows'] as $row): ?>
                                        <tr>
                                            <td><?= escape_html(attendance_correction_indonesian_date((string) $row['tanggal'], false, true)) ?></td>
                                            <td><strong><?= escape_html((string) $row['nama_lengkap']) ?></strong></td>
                                            <td><?= escape_html((string) ($row['nama_kelas'] ?? '—')) ?></td>
                                            <td><?= escape_html((string) $row['jenis']) ?></td>
                                            <td><?= escape_html((string) ($row['mata_pelajaran'] ?? '—')) ?></td>
                                            <td><?= escape_html(attendance_correction_format_time_wib((string) $row['waktu'])) ?></td>
                                            <td><span class="audit-pill <?= escape_html(attendance_correction_pill_class((string) $row['status'])) ?>"><?= escape_html((string) $row['status']) ?></span></td>
                                            <td><?= escape_html((string) ($row['keterangan'] ?? '—')) ?></td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="correction-table-footer">
                            <span><?= count($detailResult['rows']) ?> dari <?= (int) $detailResult['total'] ?> catatan ditampilkan</span>
                            <nav class="correction-pagination" aria-label="Halaman laporan">
                                <?php if ($filters['page'] > 1): ?>
                                    <a href="<?= escape_html($baseUrl . '?' . $buildQuery(['page' => (string) ($filters['page'] - 1)])) ?>" aria-label="Halaman sebelumnya"><?= ui_icon('chevron-left', 'ui-icon ui-icon-sm') ?></a>
                                <?php else: ?>
                                    <span class="is-disabled" aria-hidden="true"><?= ui_icon('chevron-left', 'ui-icon ui-icon-sm') ?></span>
                                <?php endif; ?>
                                <?php
                                $sp = max(1, $filters['page'] - 2);
                                $ep = min((int) $detailResult['page_count'], $filters['page'] + 2);
                                for ($p = $sp; $p <= $ep; $p++):
                                ?>
                                    <a class="<?= $p === $filters['page'] ? 'is-current' : '' ?>" href="<?= escape_html($baseUrl . '?' . $buildQuery(['page' => (string) $p])) ?>"<?= $p === $filters['page'] ? ' aria-current="page"' : '' ?>><?= $p ?></a>
                                <?php endfor; ?>
                                <?php if ($filters['page'] < (int) $detailResult['page_count']): ?>
                                    <a href="<?= escape_html($baseUrl . '?' . $buildQuery(['page' => (string) ($filters['page'] + 1)])) ?>" aria-label="Halaman berikutnya"><?= ui_icon('chevron-right', 'ui-icon ui-icon-sm') ?></a>
                                <?php else: ?>
                                    <span class="is-disabled" aria-hidden="true"><?= ui_icon('chevron-right', 'ui-icon ui-icon-sm') ?></span>
                                <?php endif; ?>
                            </nav>
                        </div>
                        <p class="correction-mobile-hint">Geser tabel untuk melihat kolom lainnya.</p>
                    </section>
                <?php endif; ?>

                <p class="correction-footer">© 2026 Sistem Informasi Presensi Siswa SMPN 1 Barat.</p>
            </main>
        </div>
    </div>
</body>
</html>
