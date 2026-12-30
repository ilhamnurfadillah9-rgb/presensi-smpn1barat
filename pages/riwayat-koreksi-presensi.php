<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/attendance_corrections.php';

$user = require_authentication();
$baseUrl = app_url('pages/riwayat-koreksi-presensi.php');
$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');
if (!attendance_correction_history_role_allowed($user['role_code'])) {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki kewenangan melihat riwayat koreksi presensi.</p>';
    echo '<p><a href="' . escape_html($homeUrl) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
$jakarta = new DateTimeZone('Asia/Jakarta');
$today = new DateTimeImmutable('today', $jakarta);
$todayDate = $today->format('Y-m-d');
$defaultStart = $today->sub(new DateInterval('P29D'))->format('Y-m-d');
$defaultEnd = $todayDate;
$filters = [
    'tanggal_mulai' => $defaultStart,
    'tanggal_selesai' => $defaultEnd,
    'siswa' => '',
    'petugas' => '',
    'jenis' => '',
];
$errorMessage = null;
$historyResult = ['detail' => null, 'rows' => [], 'total' => 0, 'page' => 1, 'page_count' => 1];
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
        $filterErrors[] = 'Rentang tanggal koreksi tidak valid.';
        $filters[$dateKey] = $dateKey === 'tanggal_mulai' ? $defaultStart : $defaultEnd;
    }
}
if ($filters['tanggal_mulai'] > $filters['tanggal_selesai']) {
    $filterErrors[] = 'Tanggal mulai tidak boleh lebih besar daripada tanggal selesai.';
    $filters['tanggal_mulai'] = $defaultStart;
    $filters['tanggal_selesai'] = $defaultEnd;
}
foreach (['siswa', 'petugas'] as $searchKey) {
    if (preg_match('/\A.{0,100}\z/us', $filters[$searchKey]) !== 1) {
        $filterErrors[] = 'Pencarian maksimal 100 karakter.';
        $filters[$searchKey] = '';
    }
}
if (!in_array($filters['jenis'], ['', 'presensi_kedatangan', 'presensi_kepulangan', 'presensi_kelas'], true)) {
    $filterErrors[] = 'Jenis presensi tidak valid.';
    $filters['jenis'] = '';
}
if ($filterErrors !== []) {
    http_response_code(400);
    $errorMessage = implode(' ', array_unique($filterErrors));
}

$viewValue = $_GET['view'] ?? null;
$viewLogId = is_string($viewValue) && ctype_digit($viewValue) ? (int) $viewValue : null;
$pageValue = $_GET['page'] ?? '1';
$pageNumber = is_string($pageValue) && ctype_digit($pageValue) ? max(1, (int) $pageValue) : 1;
$targetLabels = [
    'presensi_kedatangan' => 'Kedatangan',
    'presensi_kepulangan' => 'Kepulangan',
    'presensi_kelas' => 'Presensi kelas',
];
$fieldLabels = attendance_correction_field_labels();
$statusValues = attendance_correction_status_values();

try {
    attendance_correction_assert_user(
        $pdo,
        $user,
        ['operator', 'guru_bk', 'wali_kelas', 'guru_mapel', 'guru_piket']
    );
    if ($viewLogId !== null) {
        $historyResult = attendance_correction_history_query($pdo, $user, $filters, $viewLogId);
        if ($historyResult['detail'] === null) {
            http_response_code(404);
            $errorMessage = 'Detail audit tidak ditemukan atau berada di luar kewenangan akun ini.';
        }
    } elseif ($viewValue !== null) {
        http_response_code(400);
        $errorMessage = 'ID detail audit tidak valid.';
    } else {
        $historyResult = attendance_correction_history_query($pdo, $user, $filters, null, $pageNumber);
    }
} catch (RuntimeException $exception) {
    http_response_code(403);
    $errorMessage = $exception->getMessage();
} catch (PDOException $exception) {
    error_log('Attendance correction history query failed: ' . $exception->getMessage());
    http_response_code(503);
    $errorMessage = 'Riwayat koreksi belum dapat dimuat karena terjadi kesalahan database.';
}

$displayValue = static function (string $field, mixed $value): string {
    if ($value === null || $value === '') {
        return '—';
    }
    if (is_bool($value)) {
        return $value ? 'Ya' : 'Tidak';
    }
    if ($field === 'waktu_kejadian' && is_string($value)) {
        return attendance_correction_format_time_wib($value);
    }
    if ($field === 'tanggal' && is_string($value)) {
        return attendance_correction_indonesian_date($value);
    }
    if (is_scalar($value)) {
        return (string) $value;
    }

    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '—';
};
$queryFilters = http_build_query($filters);
$roleCode = $user['role_code'];
$todayLabel = attendance_correction_indonesian_date($todayDate, true, false);
$isDetailView = is_array($historyResult['detail']);
$backUrl = $isDetailView ? $baseUrl . '?' . $queryFilters : $homeUrl;

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#103b80">
    <title>Riwayat Perubahan Data | SMPN 1 Barat</title>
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

            <nav class="correction-nav" aria-label="Navigasi riwayat perubahan data">
                <a class="correction-nav-link" href="<?= escape_html($homeUrl) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                    <span>Dashboard</span>
                </a>
                <?php if (in_array($roleCode, ['operator', 'guru_bk', 'wali_kelas'], true)): ?>
                    <a class="correction-nav-link" href="<?= escape_html(app_url('pages/verifikasi-izin.php')) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m16 11 2 2 4-4"/></svg>
                        <span>Verifikasi Pengajuan</span>
                    </a>
                <?php endif; ?>
                <?php if (in_array($roleCode, ['operator', 'wali_kelas', 'guru_bk', 'guru_mapel', 'guru_piket'], true)): ?>
                    <a class="correction-nav-link" href="<?= escape_html(app_url('pages/riwayat-presensi.php')) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                        <span>Riwayat Presensi Siswa</span>
                    </a>
                <?php endif; ?>
                <?php if ($roleCode === 'operator'): ?>
                    <a class="correction-nav-link" href="<?= escape_html(app_url('pages/operator-koreksi-presensi.php')) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><path d="M7 14v4M12 10v8M17 6v12"/></svg>
                        <span>Koreksi Presensi</span>
                    </a>
                <?php endif; ?>
                <a class="correction-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10"/></svg>
                    <span>Riwayat Perubahan</span>
                </a>
                <?php if ($roleCode === 'guru_mapel'): ?>
                    <a class="correction-nav-link" href="<?= escape_html(app_url('pages/presensi-kelas.php')) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg>
                        <span>Presensi Kelas</span>
                    </a>
                <?php elseif (in_array($roleCode, ['operator', 'guru_piket'], true)): ?>
                    <a class="correction-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg>
                        <span>Presensi Kedatangan</span>
                    </a>
                <?php endif; ?>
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
                <p class="correction-breadcrumb">Riwayat dan Koreksi Presensi <span>/</span> Riwayat Perubahan Data<?= $isDetailView ? ' <span>/</span> #' . (int) $historyResult['detail']['id_log'] : '' ?></p>

                <div class="correction-title-block">
                    <h1>Riwayat Perubahan Data</h1>
                    <p>Bandingkan data sebelum dan sesudah koreksi presensi.</p>
                    <div class="correction-title-actions">
                        <a class="correction-btn primary" href="<?= escape_html($backUrl) ?>">Kembali</a>
                    </div>
                </div>

                <?php if ($errorMessage !== null): ?>
                    <div class="correction-alert error" role="alert"><?= escape_html($errorMessage) ?></div>
                <?php endif; ?>

                <?php if ($isDetailView): ?>
                    <?php
                    $detail = $historyResult['detail'];
                    $before = is_array($detail['data_sebelum']) ? $detail['data_sebelum'] : [];
                    $after = is_array($detail['data_sesudah']) ? $detail['data_sesudah'] : [];
                    $fieldKeys = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
                    ?>
                    <section class="correction-card audit-card" aria-labelledby="detail-card-title">
                        <div class="correction-card-header">
                            <div>
                                <h2 id="detail-card-title">Detail koreksi #<?= (int) $detail['id_log'] ?></h2>
                                <p>
                                    <?= escape_html($targetLabels[$detail['tabel_target']] ?? $detail['tabel_target']) ?>
                                    · <?= escape_html($detail['nama_siswa'] ?? 'Siswa tidak tersedia') ?>
                                    · <?= escape_html($detail['nama_kelas'] ?? 'Kelas tidak tersedia') ?>
                                </p>
                            </div>
                            <span class="correction-badge-demo">HANYA BACA</span>
                        </div>

                        <div class="correction-summary-grid">
                            <article class="correction-summary-card">
                                <span>Petugas</span>
                                <strong><?= escape_html((string) $detail['nama_petugas']) ?></strong>
                                <small><?= escape_html((string) $detail['role_petugas']) ?><?= isset($detail['username_petugas']) && $detail['username_petugas'] !== $detail['nama_petugas'] ? ' · @' . escape_html((string) $detail['username_petugas']) : '' ?></small>
                            </article>
                            <article class="correction-summary-card">
                                <span>Waktu koreksi</span>
                                <strong><?= escape_html(attendance_correction_format_datetime_short((string) $detail['waktu_perubahan'])) ?></strong>
                                <small><?= escape_html((string) $detail['waktu_perubahan']) ?> WIB</small>
                            </article>
                            <article class="correction-summary-card">
                                <span>Target record</span>
                                <strong><?= escape_html((string) $detail['tabel_target']) ?></strong>
                                <small>ID #<?= (int) $detail['id_record_target'] ?></small>
                            </article>
                            <article class="correction-summary-card">
                                <span>Alasan koreksi</span>
                                <strong><?= escape_html((string) $detail['alasan_koreksi']) ?></strong>
                            </article>
                        </div>

                        <div class="correction-table-scroll">
                            <table class="correction-table">
                                <thead>
                                    <tr>
                                        <th>Kolom</th>
                                        <th>Sebelum</th>
                                        <th>Sesudah</th>
                                        <th>Perubahan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($fieldKeys as $key): ?>
                                        <?php
                                        $keyString = (string) $key;
                                        $beforeValue = $before[$keyString] ?? null;
                                        $afterValue = $after[$keyString] ?? null;
                                        $isChanged = attendance_correction_normalize_compare_value($keyString, $beforeValue)
                                            !== attendance_correction_normalize_compare_value($keyString, $afterValue);
                                        $beforeDisplay = $displayValue($keyString, $beforeValue);
                                        $afterDisplay = $displayValue($keyString, $afterValue);
                                        ?>
                                        <tr class="<?= $isChanged ? 'audit-row-changed' : '' ?>">
                                            <th class="audit-field-col" scope="row"><?= escape_html($fieldLabels[$keyString] ?? $keyString) ?></th>
                                            <td>
                                                <?php if (in_array($beforeDisplay, $statusValues, true)): ?>
                                                    <span class="audit-pill <?= escape_html(attendance_correction_pill_class($beforeDisplay)) ?>"><?= escape_html($beforeDisplay) ?></span>
                                                <?php else: ?>
                                                    <?= escape_html($beforeDisplay) ?>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (in_array($afterDisplay, $statusValues, true)): ?>
                                                    <span class="audit-pill <?= escape_html(attendance_correction_pill_class($afterDisplay)) ?>"><?= escape_html($afterDisplay) ?></span>
                                                <?php else: ?>
                                                    <?= escape_html($afterDisplay) ?>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($isChanged): ?>
                                                    <span class="audit-pill audit-pill-blue">Berubah</span>
                                                <?php else: ?>
                                                    <span class="audit-pill audit-pill-slate">Tetap</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="correction-mobile-hint">Geser tabel untuk melihat kolom lainnya.</p>
                    </section>
                <?php else: ?>
                    <section class="correction-card audit-card" aria-labelledby="audit-list-title">
                        <div class="correction-card-header">
                            <h2 id="audit-list-title">Jejak audit</h2>
                            <span class="correction-badge-demo">AUDIT PERMANEN</span>
                        </div>

                        <form class="correction-filter-bar" method="get" action="<?= escape_html($baseUrl) ?>">
                            <div class="correction-search-wrap">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                                <input id="audit-student" name="siswa" maxlength="100" value="<?= escape_html($filters['siswa']) ?>" placeholder="Cari siswa" aria-label="Cari nama siswa">
                            </div>

                            <input class="correction-filter-input" id="audit-start" type="date" name="tanggal_mulai" value="<?= escape_html($filters['tanggal_mulai']) ?>" aria-label="Tanggal koreksi mulai" required>
                            <input class="correction-filter-input" id="audit-end" type="date" name="tanggal_selesai" value="<?= escape_html($filters['tanggal_selesai']) ?>" aria-label="Tanggal koreksi selesai" required>

                            <select class="correction-filter-select" id="audit-type" name="jenis" aria-label="Jenis presensi">
                                <option value="">Semua jenis</option>
                                <?php foreach ($targetLabels as $target => $label): ?>
                                    <option value="<?= escape_html($target) ?>"<?= $filters['jenis'] === $target ? ' selected' : '' ?>><?= escape_html($label) ?></option>
                                <?php endforeach; ?>
                            </select>

                            <input class="correction-filter-input" id="audit-officer" name="petugas" maxlength="100" value="<?= escape_html($filters['petugas']) ?>" placeholder="Semua petugas" aria-label="Filter nama atau username petugas">

                            <div class="correction-btn-row">
                                <button class="correction-btn primary" type="submit">Terapkan</button>
                                <a class="correction-btn" href="<?= escape_html($baseUrl) ?>">Reset</a>
                            </div>
                        </form>

                        <div class="correction-table-scroll">
                            <table class="correction-table">
                                <thead>
                                    <tr>
                                        <th>Waktu perubahan</th>
                                        <th>Siswa</th>
                                        <th>Jenis</th>
                                        <th>Sebelum</th>
                                        <th>Sesudah</th>
                                        <th>Alasan</th>
                                        <th>Petugas</th>
                                        <th>Peran</th>
                                        <th>Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($historyResult['rows'] === []): ?>
                                        <tr>
                                            <td class="correction-empty" colspan="9">Belum ada riwayat koreksi yang sesuai filter dan kewenangan.</td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($historyResult['rows'] as $row): ?>
                                            <?php $summary = $row['summary']; ?>
                                            <tr>
                                                <td><?= escape_html(attendance_correction_format_datetime_short((string) $row['waktu_perubahan'])) ?></td>
                                                <td>
                                                    <strong><?= escape_html($row['nama_siswa'] ?? 'Siswa tidak tersedia') ?></strong>
                                                    <small><?= escape_html($row['nama_kelas'] ?? '—') ?><?= isset($row['tanggal_presensi']) && $row['tanggal_presensi'] !== null ? ' · ' . escape_html(attendance_correction_indonesian_date((string) $row['tanggal_presensi'], false, true)) : '' ?></small>
                                                </td>
                                                <td><?= escape_html($targetLabels[$row['tabel_target']] ?? $row['tabel_target']) ?></td>
                                                <td>
                                                    <?php if ($summary['before_is_status']): ?>
                                                        <span class="audit-pill <?= escape_html(attendance_correction_pill_class((string) $summary['before_label'])) ?>"><?= escape_html((string) $summary['before_label']) ?></span>
                                                    <?php else: ?>
                                                        <?= escape_html((string) $summary['before_label']) ?>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($summary['after_is_status']): ?>
                                                        <span class="audit-pill <?= escape_html(attendance_correction_pill_class((string) $summary['after_label'])) ?>"><?= escape_html((string) $summary['after_label']) ?></span>
                                                    <?php else: ?>
                                                        <?= escape_html((string) $summary['after_label']) ?>
                                                    <?php endif; ?>
                                                    <?php if ((int) $summary['extra_count'] > 0): ?>
                                                        <small>+<?= (int) $summary['extra_count'] ?> kolom lain</small>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= escape_html((string) $row['alasan_koreksi']) ?></td>
                                                <td><?= escape_html((string) $row['nama_petugas']) ?></td>
                                                <td><?= escape_html((string) $row['role_petugas']) ?></td>
                                                <td>
                                                    <a class="correction-link-action" href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['view' => (int) $row['id_log']]))) ?>">Detail</a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="correction-table-footer">
                            <span><?= count($historyResult['rows']) ?> dari <?= (int) $historyResult['total'] ?> catatan ditampilkan · Riwayat tidak dapat diubah atau dihapus</span>
                            <nav class="correction-pagination" aria-label="Halaman riwayat koreksi">
                                <?php if ($pageNumber > 1): ?>
                                    <a href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['page' => $pageNumber - 1]))) ?>" aria-label="Halaman sebelumnya"><?= ui_icon('chevron-left', 'ui-icon ui-icon-sm') ?></a>
                                <?php else: ?>
                                    <span class="is-disabled" aria-hidden="true"><?= ui_icon('chevron-left', 'ui-icon ui-icon-sm') ?></span>
                                <?php endif; ?>
                                <?php
                                $startPage = max(1, $pageNumber - 2);
                                $endPage = min((int) $historyResult['page_count'], $pageNumber + 2);
                                for ($page = $startPage; $page <= $endPage; $page++):
                                ?>
                                    <a class="<?= $page === $pageNumber ? 'is-current' : '' ?>" href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['page' => $page]))) ?>"<?= $page === $pageNumber ? ' aria-current="page"' : '' ?>><?= $page ?></a>
                                <?php endfor; ?>
                                <?php if ($pageNumber < (int) $historyResult['page_count']): ?>
                                    <a href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge($filters, ['page' => $pageNumber + 1]))) ?>" aria-label="Halaman berikutnya"><?= ui_icon('chevron-right', 'ui-icon ui-icon-sm') ?></a>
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
