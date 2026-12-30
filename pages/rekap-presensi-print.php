<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/attendance_reports.php';

$user = require_authentication();
if (!attendance_report_role_allowed($user['role_code'])) {
    http_response_code(403);
    exit('Akun ini tidak memiliki kewenangan mencetak laporan presensi.');
}

$pdo = database_connection();
$errorMessage = null;
try {
    $context = attendance_report_context($pdo, $user);
    $schoolYears = attendance_report_school_years($pdo);
    $allowedClasses = attendance_report_classes($pdo, $context, 0);
    $filters = attendance_report_parse_filters($_GET, $context, $schoolYears, $allowedClasses);
    if ($filters['errors'] !== []) {
        http_response_code(400);
        $errorMessage = implode(' ', $filters['errors']);
    }
    $summary = attendance_report_summary($pdo, $context, $filters);
    $classRows = attendance_report_class_breakdown($pdo, $context, $filters);
    $studentRows = attendance_report_student_breakdown($pdo, $context, $filters);
    $detailResult = attendance_report_detail_records($pdo, $context, $filters, 1, 50, true);
} catch (RuntimeException $exception) {
    http_response_code(403);
    exit($exception->getMessage());
} catch (PDOException $exception) {
    error_log('Report print database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Laporan cetak belum dapat dimuat karena terjadi kesalahan database.');
}

$selectedYearLabel = 'Semua Tahun Ajaran';
foreach ($schoolYears as $y) {
    if ((int) $y['id_tahun_ajaran'] === $filters['id_tahun_ajaran']) {
        $selectedYearLabel = $y['nama_tahun'] . ' · ' . $y['semester'];
        break;
    }
}
$selectedClassLabel = 'Semua kelas (sesuai kewenangan)';
foreach ($allowedClasses as $c) {
    if ((int) $c['id_kelas'] === $filters['id_kelas']) {
        $selectedClassLabel = (string) $c['nama_kelas'];
        break;
    }
}
$selectedStudentLabel = 'Semua siswa';
if ($filters['id_siswa'] > 0) {
    $st = attendance_report_find_student($pdo, $context, $filters['id_siswa']);
    if ($st !== null) {
        $selectedStudentLabel = (string) $st['nama_lengkap'] . ' (' . (string) $st['nama_kelas'] . ')';
    }
}
$nowLabel = attendance_correction_indonesian_date(
    (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d'),
    true,
    false
);
$exportParams = $_GET;
unset($exportParams['format']);

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cetak Laporan Presensi | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(asset_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(asset_url('assets/js/report-print.js')) ?>" defer></script>
</head>
<body class="report-print-page">
    <div class="report-print-toolbar no-print">
        <div>
            <strong>Pratinjau Cetak Laporan Presensi</strong>
            <span><?= escape_html($filters['period']['label']) ?> · <?= escape_html($selectedClassLabel) ?></span>
        </div>
        <div class="correction-btn-row">
            <a class="correction-btn" href="<?= escape_html(app_url('pages/rekap-presensi.php') . ($exportParams !== [] ? '?' . http_build_query($exportParams) : '')) ?>">Kembali</a>
            <a class="correction-btn" href="<?= escape_html(app_url('pages/rekap-presensi-export.php') . '?' . http_build_query(array_merge($exportParams, ['format' => 'xlsx']))) ?>">Unduh Excel</a>
            <a class="correction-btn" href="<?= escape_html(app_url('pages/rekap-presensi-export.php') . '?' . http_build_query(array_merge($exportParams, ['format' => 'pdf']))) ?>">Unduh PDF</a>
            <button class="correction-btn primary" id="report-print-button" type="button">Cetak Laporan</button>
        </div>
    </div>

    <main class="report-print-sheet">
        <header class="report-print-letterhead">
            <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="Logo SMPN 1 Barat" width="52" height="66">
            <div>
                <h1>SMPN 1 BARAT</h1>
                <p>Laporan Rekapitulasi Presensi Siswa</p>
                <small>Dicetak <?= escape_html($nowLabel) ?> (Asia/Jakarta · WIB)</small>
            </div>
        </header>

        <?php if ($errorMessage !== null): ?>
            <div class="correction-alert error" role="alert"><?= escape_html($errorMessage) ?></div>
        <?php endif; ?>

        <section class="report-print-meta">
            <div><span>Periode</span><strong><?= escape_html($filters['period']['label']) ?></strong></div>
            <div><span>Tahun ajaran</span><strong><?= escape_html($selectedYearLabel) ?></strong></div>
            <div><span>Kelas</span><strong><?= escape_html($selectedClassLabel) ?></strong></div>
            <div><span>Siswa</span><strong><?= escape_html($selectedStudentLabel) ?></strong></div>
            <div><span>Jenis presensi</span><strong><?= escape_html($filters['jenis'] !== '' ? $filters['jenis'] : 'Semua sesuai kewenangan') ?></strong></div>
            <div><span>Filter status</span><strong><?= escape_html($filters['status'] !== '' ? $filters['status'] : 'Semua status') ?></strong></div>
        </section>

        <?php if ($context['can_gate']): ?>
            <section class="report-print-section">
                <h2>Ringkasan Presensi Gerbang (Kedatangan &amp; Kepulangan)</h2>
                <div class="report-print-kpis">
                    <div><span>Hadir Tepat Waktu</span><strong><?= $summary['arrival']['hadir'] ?></strong></div>
                    <div><span>Terlambat</span><strong><?= $summary['arrival']['terlambat'] ?></strong></div>
                    <div><span>Total Kedatangan</span><strong><?= $summary['arrival']['total'] ?></strong></div>
                    <div><span>% Kehadiran</span><strong><?= escape_html(attendance_report_format_percent($summary['arrival']['persen_hadir'])) ?></strong></div>
                    <div><span>Pulang Normal</span><strong><?= $summary['departure']['normal'] ?></strong></div>
                    <div><span>Pulang Lebih Awal</span><strong><?= $summary['departure']['lebih_awal'] ?></strong></div>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($context['can_class']): ?>
            <section class="report-print-section">
                <h2>Ringkasan Presensi Kelas (Terpisah dari Gerbang)</h2>
                <div class="report-print-kpis">
                    <div><span>Hadir</span><strong><?= $summary['class']['hadir'] ?></strong></div>
                    <div><span>Izin</span><strong><?= $summary['class']['izin'] ?></strong></div>
                    <div><span>Sakit</span><strong><?= $summary['class']['sakit'] ?></strong></div>
                    <div><span>Alpa</span><strong><?= $summary['class']['alpa'] ?></strong></div>
                    <div><span>Total Catatan</span><strong><?= $summary['class']['total'] ?></strong></div>
                    <div><span>% Kehadiran</span><strong><?= escape_html(attendance_report_format_percent($summary['class']['persen_hadir'])) ?></strong></div>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($classRows !== []): ?>
            <section class="report-print-section">
                <h2>Rekap Per Kelas</h2>
                <table class="report-print-table">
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
                                <th>Kelas Hadir</th>
                                <th>Izin</th>
                                <th>Sakit</th>
                                <th>Alpa</th>
                                <th>% Kelas</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($classRows as $r): ?>
                            <tr>
                                <td><strong><?= escape_html($r['nama_kelas']) ?></strong></td>
                                <?php if ($context['can_gate']): ?>
                                    <td><?= $r['arrival_hadir'] ?></td>
                                    <td><?= $r['arrival_terlambat'] ?></td>
                                    <td><?= escape_html(attendance_report_format_percent($r['arrival_ontime_percent'])) ?></td>
                                    <td><?= $r['departure_normal'] ?></td>
                                    <td><?= $r['departure_awal'] ?></td>
                                <?php endif; ?>
                                <?php if ($context['can_class']): ?>
                                    <td><?= $r['class_hadir'] ?></td>
                                    <td><?= $r['class_izin'] ?></td>
                                    <td><?= $r['class_sakit'] ?></td>
                                    <td><?= $r['class_alpa'] ?></td>
                                    <td><?= escape_html(attendance_report_format_percent($r['class_percent'])) ?></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>

        <section class="report-print-section">
            <h2>Detail Catatan Presensi (<?= count($detailResult['rows']) ?> dari <?= $detailResult['total'] ?> baris)</h2>
            <table class="report-print-table">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>Jenis</th>
                        <th>Waktu</th>
                        <th>Siswa</th>
                        <th>Kelas</th>
                        <th>Mapel</th>
                        <th>Status</th>
                        <th>Keterangan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($detailResult['rows'] === []): ?>
                        <tr><td colspan="8" class="report-print-empty">Tidak ada data presensi pada periode dan filter yang dipilih.</td></tr>
                    <?php else: ?>
                        <?php foreach ($detailResult['rows'] as $r): ?>
                            <tr>
                                <td><?= escape_html((string) $r['tanggal']) ?></td>
                                <td><?= escape_html((string) $r['jenis']) ?></td>
                                <td><?= escape_html(substr((string) $r['waktu'], 0, 5)) ?> WIB</td>
                                <td><?= escape_html((string) $r['nama_lengkap']) ?></td>
                                <td><?= escape_html((string) ($r['nama_kelas'] ?? '—')) ?></td>
                                <td><?= escape_html((string) ($r['mata_pelajaran'] ?? '—')) ?></td>
                                <td><?= escape_html((string) $r['status']) ?></td>
                                <td><?= escape_html((string) ($r['keterangan'] ?? '—')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </section>

        <p class="report-print-note">
            Catatan metodologi: Rekap presensi gerbang (kedatangan/kepulangan) dipisahkan dari presensi kelas agar tidak terjadi penghitungan ganda. Persentase dihitung hanya dari catatan aktual; hari libur, hari tanpa jadwal, atau data belum tercatat tidak otomatis dihitung sebagai Alpa. Izin dan sakit mengikuti status akhir setelah verifikasi.
        </p>

        <footer class="report-print-sign">
            <div>
                <p>Dicetak oleh,</p>
                <strong><?= escape_html($context['display_name']) ?></strong>
                <span><?= escape_html($context['role_name']) ?></span>
            </div>
        </footer>
    </main>
</body>
</html>
