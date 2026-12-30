<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/attendance_history.php';

$user = require_authentication();
if (!attendance_history_role_allowed($user['role_code'])) {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki kewenangan untuk melihat riwayat presensi.</p>';
    echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
try {
    $context = attendance_history_context($pdo, $user);
    $subjects = attendance_history_subjects($pdo, $context);
} catch (RuntimeException $exception) {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Riwayat tidak tersedia</title>';
    echo '<p>' . escape_html($exception->getMessage()) . '</p>';
    echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
    exit;
} catch (PDOException $exception) {
    error_log('Attendance history access error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Data riwayat presensi belum dapat diakses.');
}

$jakarta = new DateTimeZone('Asia/Jakarta');
$today = new DateTimeImmutable('today', $jakarta);
$defaultStart = $today->sub(new DateInterval('P29D'))->format('Y-m-d');
$defaultEnd = $today->format('Y-m-d');
$baseUrl = app_url('pages/riwayat-presensi.php');
$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');
$errorMessage = null;
$historyResult = ['rows' => [], 'summary_rows' => []];
$filters = [
    'tanggal_mulai' => $defaultStart,
    'tanggal_selesai' => $defaultEnd,
    'jenis' => '',
    'status' => '',
    'id_mapel' => '',
    'q' => '',
];

foreach (array_keys($filters) as $filterKey) {
    if (isset($_GET[$filterKey]) && !is_string($_GET[$filterKey])) {
        http_response_code(400);
        $errorMessage = 'Nilai filter tidak valid.';
        continue;
    }
    if (isset($_GET[$filterKey]) && is_string($_GET[$filterKey])) {
        $filters[$filterKey] = trim($_GET[$filterKey]);
    }
}

foreach (['tanggal_mulai', 'tanggal_selesai'] as $dateKey) {
    $dateValue = $filters[$dateKey];
    $date = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $dateValue) === 1
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue, $jakarta)
        : false;
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($date === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $date->format('Y-m-d') !== $dateValue) {
        http_response_code(400);
        $errorMessage = 'Rentang tanggal tidak valid.';
        $filters[$dateKey] = $dateKey === 'tanggal_mulai' ? $defaultStart : $defaultEnd;
    }
}
if ($filters['tanggal_mulai'] > $filters['tanggal_selesai']) {
    http_response_code(400);
    $errorMessage = 'Tanggal mulai tidak boleh lebih besar daripada tanggal selesai.';
    $filters['tanggal_mulai'] = $defaultStart;
    $filters['tanggal_selesai'] = $defaultEnd;
}

$allowedTypes = ['Kedatangan', 'Kepulangan', 'Kelas'];
if ($context['role_code'] === 'guru_mapel') {
    $allowedTypes = ['Kelas'];
} elseif ($context['role_code'] === 'guru_piket') {
    $allowedTypes = ['Kedatangan', 'Kepulangan'];
}
if ($filters['jenis'] !== '' && !in_array($filters['jenis'], $allowedTypes, true)) {
    http_response_code(400);
    $errorMessage = 'Jenis presensi pada filter tidak valid untuk role ini.';
    $filters['jenis'] = '';
}

$allowedStatuses = ['Hadir', 'Terlambat', 'Normal', 'Lebih Awal', 'Izin', 'Sakit', 'Alpa'];
if ($context['role_code'] === 'guru_mapel') {
    $allowedStatuses = ['Hadir', 'Izin', 'Sakit', 'Alpa'];
} elseif ($context['role_code'] === 'guru_piket') {
    $allowedStatuses = ['Hadir', 'Terlambat', 'Normal', 'Lebih Awal'];
}
if ($filters['status'] !== '' && !in_array($filters['status'], $allowedStatuses, true)) {
    http_response_code(400);
    $errorMessage = 'Status pada filter tidak valid untuk role ini.';
    $filters['status'] = '';
}

$subjectIds = [];
foreach ($subjects as $subject) {
    $subjectIds[(int) $subject['id_mapel']] = true;
}
if ($filters['id_mapel'] !== ''
    && (!ctype_digit($filters['id_mapel']) || !isset($subjectIds[(int) $filters['id_mapel']]))) {
    http_response_code(400);
    $errorMessage = 'Mata pelajaran tidak tersedia untuk kewenangan akun ini.';
    $filters['id_mapel'] = '';
}
if (preg_match('/\A.{0,100}\z/us', $filters['q']) !== 1) {
    http_response_code(400);
    $errorMessage = 'Pencarian maksimal 100 karakter.';
    $filters['q'] = '';
}

try {
    $historyResult = attendance_history_query($pdo, $context, $filters);
} catch (PDOException $exception) {
    error_log('Attendance history query error: ' . $exception->getMessage());
    http_response_code(503);
    $errorMessage = 'Riwayat presensi belum dapat dimuat karena terjadi kesalahan database.';
}

$summary = [
    'Kedatangan' => ['total' => 0, 'Hadir' => 0, 'Terlambat' => 0],
    'Kepulangan' => ['total' => 0, 'Normal' => 0, 'Lebih Awal' => 0],
    'Kelas' => ['total' => 0, 'Hadir' => 0, 'Izin' => 0, 'Sakit' => 0, 'Alpa' => 0],
];
foreach ($historyResult['summary_rows'] as $row) {
    if (!isset($summary[$row['jenis']])) {
        continue;
    }
    $summary[$row['jenis']]['total'] += (int) $row['jumlah'];
    if (array_key_exists($row['status'], $summary[$row['jenis']])) {
        $summary[$row['jenis']][$row['status']] += (int) $row['jumlah'];
    }
}

$canViewArrival = $context['role_code'] !== 'guru_mapel';
$canViewClass = $context['role_code'] !== 'guru_piket';
$includeArrivalSummary = $canViewArrival
    && ($filters['jenis'] === '' || $filters['jenis'] === 'Kedatangan')
    && $filters['id_mapel'] === '';
$includeClassSummary = $canViewClass && ($filters['jenis'] === '' || $filters['jenis'] === 'Kelas');
$includeDepartureOnly = $filters['jenis'] === 'Kepulangan';
$subjectFilterDoesNotApply = $filters['id_mapel'] !== ''
    && $filters['jenis'] !== ''
    && $filters['jenis'] !== 'Kelas';
$periodStartLabel = DateTimeImmutable::createFromFormat('!Y-m-d', $filters['tanggal_mulai'], $jakarta)->format('d/m/Y');
$periodEndLabel = DateTimeImmutable::createFromFormat('!Y-m-d', $filters['tanggal_selesai'], $jakarta)->format('d/m/Y');
$isStudent = $context['role_code'] === 'siswa';
$statusClasses = [
    'Hadir' => 'active',
    'Normal' => 'active',
    'Terlambat' => 'early',
    'Lebih Awal' => 'early',
    'Izin' => 'blue',
    'Sakit' => 'violet',
    'Alpa' => 'red',
];
$typeLabels = [
    'Kedatangan' => 'Kedatangan',
    'Kepulangan' => 'Kepulangan',
    'Kelas' => 'Presensi Kelas',
];
$title = $isStudent ? 'Riwayat Presensi Saya' : 'Riwayat Presensi Siswa';

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title><?= escape_html($title) ?> | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
</head>
<body class="dashboard-page">
    <div class="dashboard-shell<?= $user['role_code'] === 'operator' ? ' operator-dashboard-shell' : '' ?>" id="dashboard-shell">
        <aside class="dashboard-sidebar" id="dashboard-sidebar">
            <a class="dashboard-brand" href="<?= escape_html($homeUrl) ?>">
                <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="44" height="56">
                <span><strong>SMPN 1 BARAT</strong><small>Portal Presensi</small></span>
            </a>
            <div class="sidebar-section-label">MENU UTAMA</div>
            <nav class="dashboard-navigation" aria-label="Navigasi riwayat presensi">
                <a class="dashboard-nav-link" href="<?= escape_html($homeUrl) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Dashboard</span></a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Riwayat Presensi</span></a>
                <?php if ($isStudent): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/pengajuan-izin.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Pengajuan Izin dan Sakit</span></a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/kepulangan-awal.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Pengajuan Kepulangan Awal</span></a>
                <?php elseif ($context['role_code'] === 'guru_mapel'): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kelas.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kelas</span></a>
                <?php elseif ($context['role_code'] === 'guru_piket'): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kedatangan</span></a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kepulangan</span></a>
                <?php endif; ?>
                <?php if ($context['role_code'] === 'operator'): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-koreksi-presensi.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Koreksi Presensi</span></a>
                <?php endif; ?>
                <?php if (in_array($context['role_code'], ['operator', 'wali_kelas', 'guru_bk', 'guru_mapel', 'guru_piket'], true)): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/riwayat-koreksi-presensi.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Riwayat Perubahan</span></a>
                <?php endif; ?>
            </nav>
            <div class="dashboard-sidebar-bottom">
                <div class="dashboard-account"><span class="account-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><span class="account-copy"><strong><?= escape_html($user['username']) ?></strong><small><?= escape_html($user['role_name']) ?></small></span></div>
                <form action="<?= escape_html(app_url('logout.php')) ?>" method="post"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><button class="sidebar-logout" type="submit"><span aria-hidden="true">↗</span>Keluar dari akun</button></form>
            </div>
        </aside>
        <main class="dashboard-main">
            <header class="dashboard-topbar">
                <button class="dashboard-menu-toggle" type="button" aria-label="Buka navigasi" aria-expanded="false" aria-controls="dashboard-sidebar"><span></span><span></span><span></span></button>
                <div class="dashboard-heading">
                    <h1><?= escape_html($title) ?></h1>
                    <p class="operator-current-date"><?= escape_html($user['role_name']) ?> · <?= escape_html($periodStartLabel . '–' . $periodEndLabel) ?></p>
                </div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><strong><?= escape_html($user['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>
                <?php if ($includeArrivalSummary): ?>
                    <?php
                    $arrivalTotal = $summary['Kedatangan']['total'];
                    $arrivalPercent = $arrivalTotal > 0
                        ? number_format(
                            (($summary['Kedatangan']['Hadir'] + $summary['Kedatangan']['Terlambat']) / $arrivalTotal) * 100,
                            1,
                            ',',
                            '.'
                        ) . '%'
                        : '—';
                    ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Rekap presensi kedatangan · <?= escape_html($periodStartLabel . '–' . $periodEndLabel) ?></h2><p>Persentase = (Hadir + Terlambat) ÷ jumlah catatan kedatangan yang tercatat. Tidak ada hari tanpa data yang dianggap absen.</p></div></div>
                        <div class="management-overview">
                            <article class="management-overview-card"><span>Hadir</span><strong><?= $summary['Kedatangan']['Hadir'] ?></strong></article>
                            <article class="management-overview-card"><span>Terlambat</span><strong><?= $summary['Kedatangan']['Terlambat'] ?></strong></article>
                            <article class="management-overview-card"><span>Total catatan</span><strong><?= $arrivalTotal ?></strong></article>
                            <article class="management-overview-card"><span>Persentase hadir</span><strong class="management-overview-active"><?= escape_html($arrivalTotal > 0 ? $arrivalPercent : 'Belum ada data') ?></strong></article>
                        </div>
                    </section>
                <?php endif; ?>
                <?php if ($includeClassSummary): ?>
                    <?php
                    $classTotal = $summary['Kelas']['total'];
                    $classPercent = $classTotal > 0
                        ? number_format(($summary['Kelas']['Hadir'] / $classTotal) * 100, 1, ',', '.') . '%'
                        : '—';
                    ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Rekap presensi kelas · <?= escape_html($periodStartLabel . '–' . $periodEndLabel) ?></h2><p>Persentase = Hadir ÷ jumlah catatan presensi kelas yang tercatat. Rekap kelas dipisahkan dari presensi kedatangan dan tidak menghitung sesi tanpa catatan.</p></div></div>
                        <div class="management-overview">
                            <article class="management-overview-card"><span>Hadir</span><strong><?= $summary['Kelas']['Hadir'] ?></strong></article>
                            <article class="management-overview-card"><span>Izin</span><strong><?= $summary['Kelas']['Izin'] ?></strong></article>
                            <article class="management-overview-card"><span>Sakit</span><strong><?= $summary['Kelas']['Sakit'] ?></strong></article>
                            <article class="management-overview-card"><span>Alpa</span><strong><?= $summary['Kelas']['Alpa'] ?></strong></article>
                            <article class="management-overview-card"><span>Total catatan kelas</span><strong><?= $classTotal ?></strong></article>
                            <article class="management-overview-card"><span>Persentase hadir</span><strong class="management-overview-active"><?= escape_html($classTotal > 0 ? $classPercent : 'Belum ada data') ?></strong></article>
                        </div>
                    </section>
                <?php endif; ?>
                <?php if ($includeDepartureOnly): ?><div class="management-alert info">Riwayat kepulangan menampilkan waktu kejadian aktual. Rekap persentase hanya menghitung presensi kedatangan dan presensi kelas.</div><?php endif; ?>
                <?php if ($subjectFilterDoesNotApply): ?><div class="management-alert info">Filter mata pelajaran hanya berlaku pada presensi kelas. Kombinasi dengan jenis presensi lain tidak menampilkan catatan.</div><?php endif; ?>
                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Filter riwayat</h2><p>Status filter hanya memengaruhi daftar; rekap tetap menampilkan distribusi status pada periode dan cakupan yang sama.</p></div></div>
                    <form class="management-filter-form" method="get" action="<?= escape_html($baseUrl) ?>">
                        <div class="management-filter-field"><label for="history-start">Tanggal mulai</label><input id="history-start" type="date" name="tanggal_mulai" value="<?= escape_html($filters['tanggal_mulai']) ?>" required></div>
                        <div class="management-filter-field"><label for="history-end">Tanggal selesai</label><input id="history-end" type="date" name="tanggal_selesai" value="<?= escape_html($filters['tanggal_selesai']) ?>" required></div>
                        <div class="management-filter-field"><label for="history-type">Jenis presensi</label><select id="history-type" name="jenis"><option value="">Semua jenis</option><?php foreach ($allowedTypes as $type): ?><option value="<?= escape_html($type) ?>"<?= $filters['jenis'] === $type ? ' selected' : '' ?>><?= escape_html($typeLabels[$type]) ?></option><?php endforeach; ?></select></div>
                        <div class="management-filter-field"><label for="history-status">Status</label><select id="history-status" name="status"><option value="">Semua status</option><?php foreach ($allowedStatuses as $status): ?><option value="<?= escape_html($status) ?>"<?= $filters['status'] === $status ? ' selected' : '' ?>><?= escape_html($status) ?></option><?php endforeach; ?></select></div>
                        <?php if ($subjects !== []): ?>
                            <div class="management-filter-field"><label for="history-subject">Mata pelajaran</label><select id="history-subject" name="id_mapel"><option value="">Semua mata pelajaran</option><?php foreach ($subjects as $subject): ?><option value="<?= (int) $subject['id_mapel'] ?>"<?= (string) $subject['id_mapel'] === $filters['id_mapel'] ? ' selected' : '' ?>><?= escape_html($subject['nama_mapel']) ?></option><?php endforeach; ?></select></div>
                        <?php endif; ?>
                        <?php if (!$isStudent): ?><div class="management-filter-field search-field"><label for="history-search">Nama, NISN, atau kelas</label><input id="history-search" name="q" value="<?= escape_html($filters['q']) ?>" maxlength="100" placeholder="Cari siswa atau kelas"></div><?php endif; ?>
                        <button class="management-button primary" type="submit">Terapkan filter</button>
                        <a class="management-button" href="<?= escape_html($baseUrl) ?>">Reset</a>
                    </form>
                </section>
                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Daftar riwayat</h2><p><?= count($historyResult['rows']) ?> catatan pada periode dan cakupan yang dipilih<?= $filters['status'] !== '' ? ' · status ' . escape_html($filters['status']) : '' ?>.</p></div></div>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><?php if (!$isStudent): ?><th>Siswa</th><?php endif; ?><th>Tanggal</th><th>Jenis presensi</th><?php if (!$isStudent): ?><th>Kelas</th><?php endif; ?><th>Mata pelajaran</th><th>Waktu</th><th>Status</th><th>Keterangan</th><th>Sumber</th></tr></thead>
                        <tbody>
                        <?php if ($historyResult['rows'] === []): ?><tr><td class="management-empty" colspan="<?= $isStudent ? 7 : 9 ?>">Belum ada data presensi yang sesuai dengan filter.</td></tr>
                        <?php else: foreach ($historyResult['rows'] as $row): ?>
                            <tr>
                                <?php if (!$isStudent): ?><td><strong><?= escape_html($row['nama_lengkap']) ?></strong><small>NISN <?= escape_html($row['nisn']) ?></small></td><?php endif; ?>
                                <td><?= escape_html(DateTimeImmutable::createFromFormat('!Y-m-d', $row['tanggal'], $jakarta)->format('d/m/Y')) ?></td>
                                <td><?= escape_html($typeLabels[$row['jenis']] ?? $row['jenis']) ?></td>
                                <?php if (!$isStudent): ?><td><?= escape_html($row['nama_kelas'] ?? '—') ?></td><?php endif; ?>
                                <td><?= escape_html($row['mata_pelajaran'] ?? '—') ?></td>
                                <td><?= escape_html($row['waktu']) ?> WIB</td>
                                <td><span class="management-status <?= escape_html($statusClasses[$row['status']] ?? 'inactive') ?>"><?= escape_html($row['status']) ?></span></td>
                                <td><?= escape_html($row['keterangan'] ?? '—') ?></td>
                                <td><?= escape_html($row['sumber_input'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>
            </section>
        </main>
    </div>
</body>
</html>
