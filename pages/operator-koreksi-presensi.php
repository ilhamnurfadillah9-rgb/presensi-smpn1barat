<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/attendance_corrections.php';

$user = require_role('operator');
$pdo = database_connection();
$jakarta = new DateTimeZone('Asia/Jakarta');
$today = new DateTimeImmutable('today', $jakarta);
$todayDate = $today->format('Y-m-d');
$defaultStart = $today->sub(new DateInterval('P29D'))->format('Y-m-d');
$defaultEnd = $todayDate;
$baseUrl = app_url('pages/operator-koreksi-presensi.php');
$historyUrl = app_url('pages/riwayat-koreksi-presensi.php');
$errorMessage = null;
$noticeMessage = null;
$formValues = [];

try {
    attendance_correction_assert_user($pdo, $user, ['operator']);
} catch (RuntimeException $exception) {
    http_response_code(403);
    exit('Akun tidak memiliki kewenangan mengelola koreksi presensi.');
}

$filters = [
    'tanggal_mulai' => $defaultStart,
    'tanggal_selesai' => $defaultEnd,
    'jenis' => '',
    'id_kelas' => '',
    'q' => '',
];
$filterErrors = [];
foreach (array_keys($filters) as $key) {
    if (isset($_GET[$key]) && !is_string($_GET[$key])) {
        $filterErrors[] = 'Nilai filter tidak valid.';
    } elseif (isset($_GET[$key])) {
        $filters[$key] = trim($_GET[$key]);
    }
}
foreach (['tanggal_mulai', 'tanggal_selesai'] as $dateKey) {
    if (!attendance_correction_date_is_valid($filters[$dateKey])) {
        $filterErrors[] = 'Rentang tanggal tidak valid.';
        $filters[$dateKey] = $dateKey === 'tanggal_mulai' ? $defaultStart : $defaultEnd;
    }
}
if ($filters['tanggal_mulai'] > $filters['tanggal_selesai']) {
    $filterErrors[] = 'Tanggal mulai tidak boleh lebih besar daripada tanggal selesai.';
    $filters['tanggal_mulai'] = $defaultStart;
    $filters['tanggal_selesai'] = $defaultEnd;
}
if (!in_array($filters['jenis'], ['', 'presensi_kedatangan', 'presensi_kepulangan', 'presensi_kelas'], true)) {
    $filterErrors[] = 'Jenis presensi tidak valid.';
    $filters['jenis'] = '';
}
if ($filters['id_kelas'] !== '' && (!ctype_digit($filters['id_kelas']) || (int) $filters['id_kelas'] < 1)) {
    $filterErrors[] = 'Kelas tidak valid.';
    $filters['id_kelas'] = '';
}
if (preg_match('/\A.{0,100}\z/us', $filters['q']) !== 1) {
    $filterErrors[] = 'Pencarian maksimal 100 karakter.';
    $filters['q'] = '';
}
if ($filterErrors !== []) {
    http_response_code(400);
    $errorMessage = implode(' ', array_unique($filterErrors));
}

$pageValue = $_GET['page'] ?? '1';
$pageNumber = is_string($pageValue) && ctype_digit($pageValue) ? max(1, (int) $pageValue) : 1;
$editTarget = isset($_GET['edit_target']) && is_string($_GET['edit_target']) ? $_GET['edit_target'] : '';
$editIdValue = $_GET['edit_id'] ?? '';
$editId = is_string($editIdValue) && ctype_digit($editIdValue) ? (int) $editIdValue : 0;
$validTargets = array_keys(attendance_correction_specs());
if ($editTarget !== '' && (!in_array($editTarget, $validTargets, true) || $editId < 1)) {
    $editTarget = '';
    $editId = 0;
    $errorMessage = $errorMessage ?? 'Catatan yang dipilih untuk dikoreksi tidak valid.';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    foreach (['tanggal', 'waktu_kejadian', 'status', 'menit_terlambat', 'jenis_pulang', 'alasan_koreksi'] as $key) {
        if (isset($_POST[$key]) && is_string($_POST[$key])) {
            $formValues[$key] = $_POST[$key];
        }
    }
    $postedTarget = $_POST['tabel_target'] ?? null;
    $postedId = $_POST['id_record'] ?? null;
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba kembali.';
    } elseif (!is_string($postedTarget) || !in_array($postedTarget, $validTargets, true)
        || !is_string($postedId) || !ctype_digit($postedId) || (int) $postedId < 1) {
        http_response_code(400);
        $errorMessage = 'Jenis atau ID presensi tidak valid.';
    } else {
        $editTarget = $postedTarget;
        $editId = (int) $postedId;
        try {
            $result = attendance_correction_update(
                $pdo,
                $editTarget,
                $editId,
                $formValues,
                is_string($_POST['alasan_koreksi'] ?? null) ? $_POST['alasan_koreksi'] : '',
                $user
            );
            $query = array_merge($filters, [
                'page' => $pageNumber,
                'notice' => 'saved',
                'log_id' => $result['log_id'],
            ]);
            redirect($baseUrl . '?' . http_build_query($query));
        } catch (RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Attendance correction save failed: ' . $exception->getMessage());
            http_response_code(500);
            $errorMessage = 'Koreksi tidak dapat disimpan karena terjadi kesalahan database. Tidak ada perubahan yang diterapkan.';
        } catch (JsonException $exception) {
            error_log('Attendance correction audit JSON failed: ' . $exception->getMessage());
            http_response_code(500);
            $errorMessage = 'Audit koreksi tidak dapat dibuat. Perubahan presensi dibatalkan.';
        }
    }
}

if (($_GET['notice'] ?? '') === 'saved') {
    $noticeMessage = 'Koreksi presensi dan catatan audit berhasil disimpan.';
}

$selectedRecord = null;
$selectedRelations = ['approved_leave' => null, 'early_departure' => null];
$recordList = ['rows' => [], 'total' => 0, 'page' => 1, 'page_size' => 50, 'page_count' => 1];
$classes = [];
$officerDisplay = $user['username'];
try {
    $officerDisplay = attendance_correction_officer_display($pdo, $user);
    $classes = attendance_correction_classes($pdo);
    if ($editTarget !== '' && $editId > 0) {
        $selectedRecord = attendance_correction_record($pdo, $editTarget, $editId);
        if ($selectedRecord === null) {
            $errorMessage = $errorMessage ?? 'Catatan presensi tidak ditemukan.';
            $editTarget = '';
        } else {
            $selectedRelations = attendance_correction_record_relations($pdo, $editTarget, $selectedRecord);
        }
    }
    $recordList = attendance_correction_records($pdo, $filters, $pageNumber);
} catch (RuntimeException $exception) {
    $errorMessage = $errorMessage ?? $exception->getMessage();
} catch (PDOException $exception) {
    error_log('Attendance correction page query failed: ' . $exception->getMessage());
    http_response_code(503);
    $errorMessage = 'Daftar presensi belum dapat dimuat karena terjadi kesalahan database.';
}

$selectedData = [];
$beforeSummary = '';
if (is_array($selectedRecord)) {
    $selectedData = [
        'tanggal' => $selectedRecord['tanggal'],
        'waktu_kejadian' => $selectedRecord['waktu_kejadian'] ?? '',
        'status' => $selectedRecord['status'] ?? '',
        'menit_terlambat' => (string) ($selectedRecord['menit_terlambat'] ?? '0'),
        'jenis_pulang' => $selectedRecord['jenis_pulang'] ?? '',
    ];
    $selectedData = array_merge($selectedData, $formValues);

    if ($editTarget === 'presensi_kedatangan') {
        $beforeSummary = 'Kedatangan · ' . attendance_correction_format_time_wib((string) ($selectedRecord['waktu_kejadian'] ?? ''))
            . ' · ' . (string) $selectedRecord['status']
            . ((int) $selectedRecord['menit_terlambat'] > 0 ? ' (' . (int) $selectedRecord['menit_terlambat'] . ' menit)' : '');
    } elseif ($editTarget === 'presensi_kepulangan') {
        $beforeSummary = 'Kepulangan · ' . attendance_correction_format_time_wib((string) ($selectedRecord['waktu_kejadian'] ?? ''))
            . ' · ' . (string) $selectedRecord['jenis_pulang'];
    } else {
        $beforeSummary = 'Presensi kelas'
            . (isset($selectedRecord['nama_mapel']) && $selectedRecord['nama_mapel'] !== null ? ' (' . (string) $selectedRecord['nama_mapel'] . ')' : '')
            . ' · ' . (string) $selectedRecord['status'];
    }
}

$typeLabels = [
    'presensi_kedatangan' => 'Kedatangan',
    'presensi_kepulangan' => 'Kepulangan',
    'presensi_kelas' => 'Presensi kelas',
];
$filterQuery = http_build_query($filters);
$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');
$todayLabel = attendance_correction_indonesian_date($todayDate, true, false);
$savedLogId = isset($_GET['log_id']) && is_string($_GET['log_id']) && ctype_digit($_GET['log_id']) ? $_GET['log_id'] : null;

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#103b80">
    <title>Form Koreksi Presensi | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
    <script src="<?= escape_html(app_url('assets/js/attendance-correction.js')) ?>" defer></script>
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

            <nav class="correction-nav" aria-label="Navigasi riwayat dan koreksi presensi">
                <a class="correction-nav-link" href="<?= escape_html($homeUrl) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                    <span>Dashboard</span>
                </a>
                <a class="correction-nav-link" href="<?= escape_html(app_url('pages/verifikasi-izin.php')) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m16 11 2 2 4-4"/></svg>
                    <span>Verifikasi Pengajuan</span>
                </a>
                <a class="correction-nav-link" href="<?= escape_html(app_url('pages/riwayat-presensi.php')) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                    <span>Riwayat Presensi Siswa</span>
                </a>
                <a class="correction-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><path d="M7 14v4M12 10v8M17 6v12"/></svg>
                    <span>Koreksi Presensi</span>
                </a>
                <a class="correction-nav-link" href="<?= escape_html($historyUrl) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10"/></svg>
                    <span>Riwayat Perubahan</span>
                </a>
                <a class="correction-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg>
                    <span>Presensi Kedatangan</span>
                </a>
                <a class="correction-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5M21 12H9"/></svg>
                    <span>Presensi Kepulangan</span>
                </a>
            </nav>

            <div class="correction-role-block">
                <span>Akses Pengguna</span>
                <strong><?= escape_html($user['role_name']) ?></strong>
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
                        <strong>Riwayat dan Koreksi Presensi</strong>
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
                <p class="correction-breadcrumb">Riwayat dan Koreksi Presensi <span>/</span> Koreksi Presensi</p>

                <div class="correction-title-block">
                    <h1>Form Koreksi Presensi</h1>
                    <p>Perbaiki catatan yang keliru dan simpan jejak perubahannya.</p>
                </div>

                <?php if ($noticeMessage !== null): ?>
                    <div class="correction-alert success" role="status">
                        <?= escape_html($noticeMessage) ?>
                        <?php if ($savedLogId !== null): ?>
                            <a href="<?= escape_html($historyUrl . '?' . http_build_query(['view' => $savedLogId, 'tanggal_mulai' => $todayDate, 'tanggal_selesai' => $todayDate])) ?>">Lihat detail audit</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($errorMessage !== null): ?>
                    <div class="correction-alert error" role="alert"><?= escape_html($errorMessage) ?></div>
                <?php endif; ?>

                <?php if (is_array($selectedRecord)): ?>
                    <?php
                    $identityParts = [$selectedRecord['nama_lengkap']];
                    if (isset($selectedRecord['nis']) && $selectedRecord['nis'] !== null && $selectedRecord['nis'] !== '') {
                        $identityParts[] = (string) $selectedRecord['nis'];
                    } elseif (isset($selectedRecord['nisn']) && $selectedRecord['nisn'] !== null && $selectedRecord['nisn'] !== '') {
                        $identityParts[] = (string) $selectedRecord['nisn'];
                    }
                    $identityParts[] = (string) ($selectedRecord['nama_kelas'] ?? 'Kelas tidak tersedia');
                    ?>
                    <section class="correction-card" aria-labelledby="before-card-title">
                        <div class="correction-card-header">
                            <h2 id="before-card-title">Catatan sebelumnya</h2>
                            <span class="correction-badge-demo"><?= escape_html($typeLabels[$editTarget] ?? $editTarget) ?></span>
                        </div>
                        <div class="correction-info-grid">
                            <div class="correction-info-item">
                                <span>Siswa</span>
                                <strong><?= escape_html(implode(' · ', $identityParts)) ?></strong>
                            </div>
                            <div class="correction-info-item">
                                <span>Tanggal</span>
                                <strong><?= escape_html(attendance_correction_indonesian_date((string) $selectedRecord['tanggal'])) ?></strong>
                            </div>
                            <div class="correction-info-item">
                                <span>Data sebelumnya</span>
                                <strong><?= escape_html($beforeSummary) ?></strong>
                            </div>
                            <div class="correction-info-item">
                                <span>Sumber &amp; waktu input</span>
                                <strong><?= escape_html((string) $selectedRecord['sumber_input']) ?> · <?= escape_html((string) $selectedRecord['waktu_input']) ?> WIB</strong>
                            </div>
                        </div>
                    </section>

                    <form method="post" action="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['page' => $pageNumber, 'edit_target' => $editTarget, 'edit_id' => $editId]))) ?>">
                        <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                        <input type="hidden" name="tabel_target" value="<?= escape_html($editTarget) ?>">
                        <input type="hidden" name="id_record" value="<?= $editId ?>">

                        <section class="correction-card correction-section-gap" aria-labelledby="change-card-title">
                            <div class="correction-card-header">
                                <h2 id="change-card-title">Perubahan yang diajukan</h2>
                            </div>
                            <div class="correction-form-grid">
                                <div class="correction-field">
                                    <label for="correction-date">Tanggal presensi*</label>
                                    <input id="correction-date" type="date" name="tanggal" value="<?= escape_html((string) ($selectedData['tanggal'] ?? '')) ?>" max="<?= escape_html($todayDate) ?>" required>
                                </div>

                                <?php if ($editTarget !== 'presensi_kelas'): ?>
                                    <div class="correction-field">
                                        <label for="correction-time">Waktu kejadian aktual*</label>
                                        <input id="correction-time" type="time" step="1" name="waktu_kejadian" value="<?= escape_html(substr((string) ($selectedData['waktu_kejadian'] ?? ''), 0, 8)) ?>" required>
                                    </div>
                                <?php endif; ?>

                                <?php if ($editTarget === 'presensi_kedatangan'): ?>
                                    <div class="correction-field">
                                        <label for="correction-arrival-status">Status kedatangan*</label>
                                        <select id="correction-arrival-status" name="status" required>
                                            <?php foreach (['Hadir', 'Terlambat'] as $status): ?>
                                                <option value="<?= escape_html($status) ?>"<?= ($selectedData['status'] ?? '') === $status ? ' selected' : '' ?>><?= escape_html($status) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="correction-field">
                                        <label for="correction-minutes">Menit keterlambatan*</label>
                                        <input id="correction-minutes" type="number" min="0" max="65535" name="menit_terlambat" value="<?= escape_html((string) ($selectedData['menit_terlambat'] ?? '0')) ?>" required>
                                        <small>Sinkron otomatis dengan waktu kejadian: batas Hadir pukul 07.00 WIB.</small>
                                    </div>
                                <?php elseif ($editTarget === 'presensi_kepulangan'): ?>
                                    <div class="correction-field">
                                        <label for="correction-departure-type">Jenis kepulangan*</label>
                                        <select id="correction-departure-type" name="jenis_pulang" required>
                                            <?php foreach (['Normal', 'Lebih Awal'] as $kind): ?>
                                                <option value="<?= escape_html($kind) ?>"<?= ($selectedData['jenis_pulang'] ?? '') === $kind ? ' selected' : '' ?>><?= escape_html($kind) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                <?php else: ?>
                                    <div class="correction-field">
                                        <label for="correction-class-status">Status presensi kelas*</label>
                                        <select id="correction-class-status" name="status" required>
                                            <?php foreach (['Hadir', 'Izin', 'Sakit', 'Alpa'] as $status): ?>
                                                <option value="<?= escape_html($status) ?>"<?= ($selectedData['status'] ?? '') === $status ? ' selected' : '' ?>><?= escape_html($status) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                <?php endif; ?>

                                <div class="correction-field">
                                    <label for="correction-reason">Alasan koreksi*</label>
                                    <input id="correction-reason" type="text" name="alasan_koreksi" maxlength="255" placeholder="Contoh: Penyesuaian dengan catatan buku piket" value="<?= escape_html((string) ($formValues['alasan_koreksi'] ?? '')) ?>" required>
                                    <small>Wajib diisi sebelum perubahan dapat disimpan (maksimal 255 karakter).</small>
                                </div>

                                <div class="correction-field">
                                    <label for="correction-officer">Petugas</label>
                                    <input id="correction-officer" type="text" value="<?= escape_html($officerDisplay . ' · ' . $user['role_name']) ?>" readonly>
                                </div>
                            </div>
                        </section>

                        <section class="correction-card correction-section-gap" aria-labelledby="relation-card-title">
                            <div class="correction-card-header">
                                <h2 id="relation-card-title">Keterkaitan data &amp; perlindungan audit</h2>
                            </div>
                            <div class="correction-relation-box">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/></svg>
                                <?php if (is_array($selectedRelations['approved_leave'])): ?>
                                    <?php $leave = $selectedRelations['approved_leave']; ?>
                                    <strong>Terhubung dengan Pengajuan <?= escape_html((string) $leave['jenis_pengajuan']) ?> #<?= (int) $leave['id_pengajuan'] ?> (Disetujui)</strong>
                                    <p>Periode <?= escape_html(attendance_correction_indonesian_date((string) $leave['tanggal_mulai'])) ?> – <?= escape_html(attendance_correction_indonesian_date((string) $leave['tanggal_selesai'])) ?>. Tanggal dan status tidak dapat dilepaskan dari pengajuan yang telah disetujui.</p>
                                <?php elseif (is_array($selectedRelations['early_departure'])): ?>
                                    <?php $early = $selectedRelations['early_departure']; ?>
                                    <strong>Terhubung dengan Kepulangan Awal #<?= (int) $early['id_pulang_awal'] ?> (<?= escape_html((string) $early['status']) ?>)</strong>
                                    <p>Alasan: <?= escape_html((string) $early['alasan']) ?>. Tanggal dan jenis pulang Lebih Awal tetap dijaga agar relasi tidak terputus.</p>
                                <?php else: ?>
                                    <strong>Transaksi atomik &amp; audit permanen aktif</strong>
                                    <p>Identitas siswa, jadwal, pencatat, sumber, dan waktu input tidak diubah. Data sebelum dan sesudah koreksi disimpan ke <code>log_koreksi_presensi</code> dalam satu transaksi; jika audit gagal, perubahan otomatis dibatalkan.</p>
                                <?php endif; ?>
                            </div>
                        </section>

                        <section class="correction-card action-card">
                            <div class="correction-btn-row">
                                <a class="correction-btn" href="<?= escape_html($baseUrl . '?' . $filterQuery) ?>">Batal</a>
                                <button class="correction-btn primary" type="submit">Simpan Koreksi</button>
                            </div>
                        </section>
                    </form>
                <?php endif; ?>

                <section class="correction-card audit-card" aria-labelledby="search-records-title">
                    <div class="correction-card-header">
                        <div>
                            <h2 id="search-records-title">Cari catatan presensi</h2>
                            <p>Pilih salah satu catatan kedatangan, kepulangan, atau presensi kelas untuk dikoreksi.</p>
                        </div>
                        <span class="correction-badge-demo">DATA AKTUAL</span>
                    </div>

                    <form class="correction-filter-bar" method="get" action="<?= escape_html($baseUrl) ?>">
                        <div class="correction-search-wrap">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                            <input id="correction-search" name="q" maxlength="100" value="<?= escape_html($filters['q']) ?>" placeholder="Cari nama, NIS, atau kelas" aria-label="Cari nama siswa, NIS, atau kelas">
                        </div>

                        <select class="correction-filter-select" id="correction-type" name="jenis" aria-label="Jenis presensi">
                            <option value="">Semua jenis</option>
                            <?php foreach ($typeLabels as $target => $label): ?>
                                <option value="<?= escape_html($target) ?>"<?= $filters['jenis'] === $target ? ' selected' : '' ?>><?= escape_html($label) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <select class="correction-filter-select" id="correction-class" name="id_kelas" aria-label="Kelas">
                            <option value="">Semua kelas</option>
                            <?php foreach ($classes as $class): ?>
                                <option value="<?= (int) $class['id_kelas'] ?>"<?= (string) $class['id_kelas'] === $filters['id_kelas'] ? ' selected' : '' ?>><?= escape_html($class['nama_kelas']) ?></option>
                            <?php endforeach; ?>
                        </select>

                        <input class="correction-filter-input" id="correction-start" type="date" name="tanggal_mulai" value="<?= escape_html($filters['tanggal_mulai']) ?>" aria-label="Tanggal mulai" required>
                        <input class="correction-filter-input" id="correction-end" type="date" name="tanggal_selesai" value="<?= escape_html($filters['tanggal_selesai']) ?>" aria-label="Tanggal selesai" required>

                        <div class="correction-btn-row">
                            <button class="correction-btn primary" type="submit">Terapkan</button>
                            <a class="correction-btn" href="<?= escape_html($baseUrl) ?>">Reset</a>
                        </div>
                    </form>

                    <div class="correction-table-scroll">
                        <table class="correction-table">
                            <thead>
                                <tr>
                                    <th>Tanggal</th>
                                    <th>Nama siswa</th>
                                    <th>Kelas</th>
                                    <th>Jenis</th>
                                    <th>Waktu kejadian</th>
                                    <th>Status</th>
                                    <th>Sumber</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($recordList['rows'] === []): ?>
                                    <tr>
                                        <td class="correction-empty" colspan="8">Tidak ada catatan presensi yang sesuai dengan filter.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($recordList['rows'] as $row): ?>
                                        <tr>
                                            <td><?= escape_html(attendance_correction_indonesian_date((string) $row['tanggal'], false, true)) ?></td>
                                            <td>
                                                <strong><?= escape_html($row['nama_lengkap']) ?></strong>
                                                <?php if (isset($row['nis']) && $row['nis'] !== null && $row['nis'] !== ''): ?>
                                                    <small>NIS <?= escape_html((string) $row['nis']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?= escape_html($row['nama_kelas'] ?? '—') ?>
                                                <?php if ($row['mata_pelajaran'] !== null): ?>
                                                    <small><?= escape_html((string) $row['mata_pelajaran']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= escape_html($typeLabels[$row['tabel_target']] ?? $row['jenis']) ?></td>
                                            <td><?= escape_html(attendance_correction_format_time_wib($row['waktu_kejadian'] === null ? null : (string) $row['waktu_kejadian'])) ?></td>
                                            <td>
                                                <span class="audit-pill <?= escape_html(attendance_correction_pill_class((string) $row['status'])) ?>"><?= escape_html((string) $row['status']) ?></span>
                                                <?php if ($row['menit_terlambat'] !== null && (int) $row['menit_terlambat'] > 0): ?>
                                                    <small><?= (int) $row['menit_terlambat'] ?> menit</small>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= escape_html((string) $row['sumber_input']) ?></td>
                                            <td>
                                                <a class="correction-link-action" href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['page' => $pageNumber, 'edit_target' => $row['tabel_target'], 'edit_id' => (int) $row['id_record']]))) ?>">Koreksi</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="correction-table-footer">
                        <span><?= count($recordList['rows']) ?> dari <?= (int) $recordList['total'] ?> catatan ditampilkan</span>
                        <nav class="correction-pagination" aria-label="Halaman daftar presensi">
                            <?php if ($pageNumber > 1): ?>
                                <a href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['page' => $pageNumber - 1]))) ?>" aria-label="Halaman sebelumnya"><?= ui_icon('chevron-left', 'ui-icon ui-icon-sm') ?></a>
                            <?php else: ?>
                                <span class="is-disabled" aria-hidden="true"><?= ui_icon('chevron-left', 'ui-icon ui-icon-sm') ?></span>
                            <?php endif; ?>
                            <?php
                            $startPage = max(1, $pageNumber - 2);
                            $endPage = min((int) $recordList['page_count'], $pageNumber + 2);
                            for ($page = $startPage; $page <= $endPage; $page++):
                            ?>
                                <a class="<?= $page === $pageNumber ? 'is-current' : '' ?>" href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['page' => $page]))) ?>"<?= $page === $pageNumber ? ' aria-current="page"' : '' ?>><?= $page ?></a>
                            <?php endfor; ?>
                            <?php if ($pageNumber < (int) $recordList['page_count']): ?>
                                <a href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['page' => $pageNumber + 1]))) ?>" aria-label="Halaman berikutnya"><?= ui_icon('chevron-right', 'ui-icon ui-icon-sm') ?></a>
                            <?php else: ?>
                                <span class="is-disabled" aria-hidden="true"><?= ui_icon('chevron-right', 'ui-icon ui-icon-sm') ?></span>
                            <?php endif; ?>
                        </nav>
                    </div>
                    <p class="correction-mobile-hint">Geser tabel untuk melihat kolom lainnya.</p>
                </section>

                <p class="correction-footer">© 2026 Sistem Informasi Presensi Siswa SMPN 1 Barat.</p>
            </main>
        </div>
    </div>
</body>
</html>
