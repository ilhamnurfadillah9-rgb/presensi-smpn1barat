<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/dashboard_data.php';

if (!defined('REQUIRED_ROLE_CODE')) {
    http_response_code(404);
    exit('Halaman tidak ditemukan.');
}

$user = require_role(REQUIRED_ROLE_CODE);

try {
    $dashboard = dashboard_load_data($user);
} catch (PDOException | RuntimeException $exception) {
    error_log('Dashboard data error: ' . $exception->getMessage());
    http_response_code(503);
    ?>
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Dashboard tidak tersedia | SMPN 1 Barat</title>
        <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    </head>
    <body class="dashboard-error-page">
        <main class="dashboard-error-card">
            <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="50" height="64">
            <p class="eyebrow">SMPN 1 BARAT</p>
            <h1>Dashboard belum dapat dimuat</h1>
            <p>Data dari database tidak dapat diambil. Periksa koneksi database, lalu muat ulang halaman.</p>
            <a class="landing-cta" href="<?= escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) ?>">Coba lagi</a>
            <form action="<?= escape_html(app_url('logout.php')) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <button class="dashboard-error-logout" type="submit">Keluar</button>
            </form>
        </main>
    </body>
    </html>
    <?php
    exit;
}

$isOperatorDashboard = $user['role_code'] === 'operator';

$statusClasses = [
    'Hadir' => 'badge-green',
    'Normal' => 'badge-green',
    'Disetujui' => 'badge-green',
    'Terlambat' => 'badge-amber',
    'Menunggu' => 'badge-amber',
    'Izin' => 'badge-blue',
    'Sakit' => 'badge-violet',
    'Alpa' => 'badge-red',
    'Ditolak' => 'badge-red',
    'Lebih Awal' => 'badge-blue',
    'Aktif' => 'badge-green',
    'Lulus' => 'badge-slate',
    'Pindah' => 'badge-slate',
    'Nonaktif' => 'badge-slate',
];
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#102f5c">
    <title>Dashboard <?= escape_html($user['role_name']) ?> | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
</head>
<body class="dashboard-page">
    <div class="dashboard-shell<?= $isOperatorDashboard ? ' operator-dashboard-shell' : '' ?>" id="dashboard-shell">
        <aside class="dashboard-sidebar" id="dashboard-sidebar">
            <a class="dashboard-brand" href="<?= escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) ?>">
                <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="44" height="56">
                <span>
                    <strong>SMPN 1 BARAT</strong>
                    <small>Portal Presensi</small>
                </span>
            </a>

            <?php if ($isOperatorDashboard): ?>
                <button
                    class="dashboard-sidebar-collapse"
                    type="button"
                    aria-label="Ciutkan navigasi"
                    aria-expanded="true"
                >
                    <span aria-hidden="true">‹</span>
                </button>
            <?php endif; ?>

            <div class="sidebar-section-label">MENU UTAMA</div>
            <nav class="dashboard-navigation" aria-label="Navigasi dashboard">
                <a class="dashboard-nav-link active" href="#ringkasan"<?= $isOperatorDashboard ? ' title="Dashboard"' : '' ?>>
                    <span class="nav-marker" aria-hidden="true"></span>
                    <span><?= $isOperatorDashboard ? 'Dashboard' : 'Ringkasan' ?></span>
                </a>
                <?php foreach ($dashboard['panels'] as $panel): ?>
                    <?php
                    $operatorNavLabels = [
                        'tren' => 'Rekap Presensi',
                        'perhatian' => 'Perlu Perhatian',
                        'aktivitas' => 'Riwayat Aktivitas',
                    ];
                    $panelNavLabel = $isOperatorDashboard
                        ? ($operatorNavLabels[$panel['id']] ?? $panel['title'])
                        : $panel['title'];
                    ?>
                    <a
                        class="dashboard-nav-link"
                        href="#<?= escape_html($panel['id']) ?>"
                        <?= $isOperatorDashboard ? 'title="' . escape_html($panelNavLabel) . '"' : '' ?>
                    >
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span><?= escape_html($panelNavLabel) ?></span>
                    </a>
                <?php endforeach; ?>
                <?php if ($isOperatorDashboard): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-users.php')) ?>" title="Manajemen Pengguna">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Manajemen Pengguna</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-classes.php')) ?>" title="Manajemen Kelas dan Tahun Ajaran">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Manajemen Kelas</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-qr.php')) ?>" title="Pengelolaan QR Code Siswa">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>QR Code Siswa</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>" title="Presensi Kedatangan Siswa">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Presensi Kedatangan</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>" title="Presensi Kepulangan Siswa">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Presensi Kepulangan</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/kepulangan-awal.php')) ?>" title="Pengajuan dan Persetujuan Kepulangan Awal">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Kepulangan Awal</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-schedule.php')) ?>" title="Manajemen Mata Pelajaran dan Jadwal">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Mata Pelajaran &amp; Jadwal</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-koreksi-presensi.php')) ?>" title="Koreksi Presensi dan Audit Log">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Koreksi Presensi</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/riwayat-koreksi-presensi.php')) ?>" title="Riwayat Koreksi Presensi">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Audit Log Koreksi</span>
                    </a>
                <?php endif; ?>
                <?php if (in_array($user['role_code'], ['operator', 'waka_kesiswaan', 'kepala_sekolah', 'guru_bk', 'wali_kelas', 'guru_mapel', 'guru_piket'], true)): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/rekap-presensi.php')) ?>" title="Rekapitulasi dan Laporan Presensi">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Rekapitulasi Presensi</span>
                    </a>
                <?php endif; ?>
                <?php if (in_array($user['role_code'], ['siswa', 'operator', 'wali_kelas', 'guru_bk', 'guru_mapel', 'guru_piket'], true)): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/riwayat-presensi.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span><?= $user['role_code'] === 'siswa' ? 'Riwayat Presensi Saya' : 'Riwayat Presensi' ?></span>
                    </a>
                <?php endif; ?>
                <?php if (in_array($user['role_code'], ['operator', 'guru_bk', 'wali_kelas'], true)): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/verifikasi-izin.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Verifikasi Izin dan Sakit</span>
                    </a>
                <?php endif; ?>
                <?php if (in_array($user['role_code'], ['guru_bk', 'wali_kelas', 'guru_mapel', 'guru_piket'], true)): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/riwayat-koreksi-presensi.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Riwayat Koreksi</span>
                    </a>
                <?php endif; ?>
                <?php if ($user['role_code'] === 'siswa'): ?>
                    <a class="dashboard-nav-link" href="#qr-siswa">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>QR Code Saya</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/pengajuan-izin.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Pengajuan Izin dan Sakit</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/kepulangan-awal.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Pengajuan Kepulangan Awal</span>
                    </a>
                <?php endif; ?>
                <?php if ($user['role_code'] === 'guru_mapel'): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kelas.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Presensi Kelas</span>
                    </a>
                <?php endif; ?>
                <?php if ($user['role_code'] === 'guru_piket'): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Presensi Kedatangan</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Presensi Kepulangan</span>
                    </a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/kepulangan-awal.php')) ?>">
                        <span class="nav-marker" aria-hidden="true"></span>
                        <span>Kepulangan Awal</span>
                    </a>
                <?php endif; ?>
            </nav>

            <div class="dashboard-sidebar-bottom">
                <div class="dashboard-account">
                    <span class="account-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span>
                    <span class="account-copy">
                        <strong><?= escape_html($user['username']) ?></strong>
                        <small><?= escape_html($user['role_name']) ?></small>
                    </span>
                </div>
                <form action="<?= escape_html(app_url('logout.php')) ?>" method="post">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <button class="sidebar-logout" type="submit">
                        <span aria-hidden="true">↗</span>
                        Keluar dari akun
                    </button>
                </form>
            </div>
        </aside>

        <main class="dashboard-main">
            <header class="dashboard-topbar">
                <button
                    class="dashboard-menu-toggle"
                    type="button"
                    aria-label="Buka navigasi"
                    aria-expanded="false"
                    aria-controls="dashboard-sidebar"
                >
                    <span></span><span></span><span></span>
                </button>
                <div class="dashboard-heading">
                    <?php if (!$isOperatorDashboard): ?>
                        <p class="dashboard-breadcrumb">PORTAL PRESENSI <span>/</span> <?= escape_html($user['role_name']) ?></p>
                    <?php endif; ?>
                    <h1>Dashboard</h1>
                    <?php if ($isOperatorDashboard): ?>
                        <p class="operator-current-date"><?= escape_html($dashboard['weekday']) ?>, <?= escape_html($dashboard['date_label']) ?></p>
                    <?php else: ?>
                        <p><?= escape_html($dashboard['intro']) ?></p>
                    <?php endif; ?>
                </div>
                <?php if ($isOperatorDashboard): ?>
                    <div class="operator-user-label">
                        <span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span>
                        <strong><?= escape_html($user['role_name']) ?></strong>
                    </div>
                <?php else: ?>
                    <div class="dashboard-date">
                        <span><?= escape_html($dashboard['weekday']) ?></span>
                        <strong><?= escape_html($dashboard['date_label']) ?></strong>
                    </div>
                <?php endif; ?>
            </header>

            <div class="dashboard-content">
                <section class="dashboard-welcome" id="ringkasan">
                    <div>
                        <?php if (!$isOperatorDashboard): ?>
                            <p>RINGKASAN HARIAN</p>
                        <?php endif; ?>
                        <h2>Selamat datang, <?= escape_html($dashboard['display_name']) ?></h2>
                        <span><?= escape_html($isOperatorDashboard ? $dashboard['intro'] : 'Berikut informasi terbaru yang tersedia untuk akun Anda.') ?></span>
                    </div>
                    <span class="<?= $isOperatorDashboard ? 'operator-data-chip' : 'welcome-role' ?>">
                        <?= $isOperatorDashboard ? 'DATA AKTUAL' : escape_html($user['role_name']) ?>
                    </span>
                </section>

                <?php if ($user['role_code'] === 'siswa'): ?>
                    <section class="student-qr-panel" id="qr-siswa" aria-labelledby="student-qr-title">
                        <div class="student-qr-copy">
                            <p class="qr-eyebrow">IDENTITAS PRESENSI</p>
                            <h2 id="student-qr-title">QR Code Saya</h2>
                            <p>Tampilkan kode ini saat diminta petugas. QR hanya berisi token acak, bukan data identitas pribadi.</p>
                            <?php if (is_string($dashboard['qr_token'] ?? null) && $dashboard['qr_token'] !== ''): ?>
                                <span class="qr-active-status">QR aktif</span>
                                <button class="management-button" type="button" data-print-qr>Cetak QR</button>
                            <?php else: ?>
                                <span class="management-status inactive">QR belum tersedia</span>
                                <p class="qr-help-text">Hubungi Operator/TU untuk membuat atau mengaktifkan QR Code akun Anda.</p>
                            <?php endif; ?>
                        </div>
                        <?php if (is_string($dashboard['qr_token'] ?? null) && $dashboard['qr_token'] !== ''): ?>
                            <div class="qr-code student-qr-code" data-qr-value="<?= escape_html($dashboard['qr_token']) ?>" role="img" aria-label="QR Code presensi milik Anda"></div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <section class="dashboard-metrics" aria-label="Statistik ringkasan">
                    <?php foreach ($dashboard['metrics'] as $metric): ?>
                        <article class="dashboard-metric metric-<?= escape_html($metric['tone']) ?>">
                            <span class="metric-label"><?= escape_html($metric['label']) ?></span>
                            <strong class="metric-value">
                                <?= is_int($metric['value']) ? number_format($metric['value'], 0, ',', '.') : escape_html((string) $metric['value']) ?>
                            </strong>
                            <span class="metric-detail"><?= escape_html($metric['detail']) ?></span>
                        </article>
                    <?php endforeach; ?>
                </section>

                <div class="dashboard-panels">
                    <?php foreach ($dashboard['panels'] as $panel): ?>
                        <section
                            class="dashboard-panel<?= $panel['wide'] ? ' panel-wide' : '' ?>"
                            id="<?= escape_html($panel['id']) ?>"
                        >
                            <header class="panel-heading">
                                <div>
                                    <h2><?= escape_html($panel['title']) ?></h2>
                                    <?php if ($panel['description'] !== ''): ?>
                                        <p><?= escape_html($panel['description']) ?></p>
                                    <?php endif; ?>
                                </div>
                            </header>

                            <?php if ($panel['kind'] === 'table'): ?>
                                <?php if ($panel['rows'] === []): ?>
                                    <p class="dashboard-empty"><?= escape_html($panel['empty']) ?></p>
                                <?php else: ?>
                                    <div class="dashboard-table-scroll">
                                        <table class="dashboard-table">
                                            <thead>
                                                <tr>
                                                    <?php foreach ($panel['columns'] as $column): ?>
                                                        <th scope="col"><?= escape_html($column) ?></th>
                                                    <?php endforeach; ?>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($panel['rows'] as $row): ?>
                                                    <tr>
                                                        <?php foreach ($row as $cell): ?>
                                                            <td>
                                                                <?php if (isset($statusClasses[$cell])): ?>
                                                                    <span class="status-badge <?= escape_html($statusClasses[$cell]) ?>"><?= escape_html($cell) ?></span>
                                                                <?php else: ?>
                                                                    <?= escape_html($cell) ?>
                                                                <?php endif; ?>
                                                            </td>
                                                        <?php endforeach; ?>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            <?php elseif ($panel['kind'] === 'summary'): ?>
                                <div class="summary-items">
                                    <?php foreach ($panel['items'] as $item): ?>
                                        <div class="summary-item tone-<?= escape_html($item['tone']) ?>">
                                            <span class="summary-dot" aria-hidden="true"></span>
                                            <span class="summary-copy">
                                                <strong><?= escape_html($item['label']) ?></strong>
                                                <small><?= escape_html($item['detail']) ?></small>
                                            </span>
                                            <b><?= is_int($item['value']) ? number_format($item['value'], 0, ',', '.') : escape_html((string) $item['value']) ?></b>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php elseif ($panel['kind'] === 'chart'): ?>
                                <?php if ($panel['rows'] === []): ?>
                                    <p class="dashboard-empty"><?= escape_html($panel['empty']) ?></p>
                                <?php else: ?>
                                    <?php
                                    $chartMaximum = max(1, ...array_column($panel['rows'], 'value'));
                                    ?>
                                    <div class="dashboard-chart">
                                        <?php foreach ($panel['rows'] as $chartRow): ?>
                                            <div class="chart-row">
                                                <div class="chart-label">
                                                    <strong><?= escape_html($chartRow['label']) ?></strong>
                                                    <span><?= escape_html($chartRow['detail']) ?></span>
                                                </div>
                                                <progress max="<?= $chartMaximum ?>" value="<?= (int) $chartRow['value'] ?>">
                                                    <?= (int) $chartRow['value'] ?>
                                                </progress>
                                                <b><?= number_format((int) $chartRow['value'], 0, ',', '.') ?></b>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            <?php elseif ($panel['kind'] === 'line_chart'): ?>
                                <?php if ($panel['rows'] === []): ?>
                                    <p class="dashboard-empty"><?= escape_html($panel['empty']) ?></p>
                                <?php else: ?>
                                    <?php
                                    $lineChartMaximum = max(1, ...array_column($panel['rows'], 'value'));
                                    $lineChartCoordinates = [];
                                    $lineChartWidth = 600;
                                    $lineChartLeft = 24;
                                    $lineChartRight = 576;
                                    $lineChartTop = 16;
                                    $lineChartBottom = 100;
                                    $lineChartCount = count($panel['rows']);
                                    foreach ($panel['rows'] as $lineChartIndex => $lineChartRow) {
                                        $lineChartX = $lineChartCount === 1
                                            ? ($lineChartWidth / 2)
                                            : $lineChartLeft + ($lineChartIndex * ($lineChartRight - $lineChartLeft) / ($lineChartCount - 1));
                                        $lineChartY = $lineChartBottom
                                            - ((int) $lineChartRow['value'] / $lineChartMaximum) * ($lineChartBottom - $lineChartTop);
                                        $lineChartCoordinates[] = [
                                            'x' => $lineChartX,
                                            'y' => $lineChartY,
                                            'label' => (string) $lineChartRow['label'],
                                            'value' => (int) $lineChartRow['value'],
                                            'detail' => (string) $lineChartRow['detail'],
                                        ];
                                    }
                                    $lineChartPoints = implode(
                                        ' ',
                                        array_map(
                                            static fn (array $point): string => $point['x'] . ',' . $point['y'],
                                            $lineChartCoordinates
                                        )
                                    );
                                    ?>
                                    <div class="operator-line-chart">
                                        <svg viewBox="0 0 600 145" role="img" aria-labelledby="<?= escape_html($panel['id']) ?>-chart-title <?= escape_html($panel['id']) ?>-chart-description">
                                            <title id="<?= escape_html($panel['id']) ?>-chart-title"><?= escape_html($panel['title']) ?></title>
                                            <desc id="<?= escape_html($panel['id']) ?>-chart-description"><?= escape_html($panel['description']) ?></desc>
                                            <line class="line-chart-grid" x1="24" y1="16" x2="576" y2="16"></line>
                                            <line class="line-chart-grid" x1="24" y1="58" x2="576" y2="58"></line>
                                            <line class="line-chart-grid" x1="24" y1="100" x2="576" y2="100"></line>
                                            <?php if ($lineChartCount > 1): ?>
                                                <polyline class="line-chart-path" points="<?= escape_html($lineChartPoints) ?>"></polyline>
                                            <?php endif; ?>
                                            <?php foreach ($lineChartCoordinates as $point): ?>
                                                <circle class="line-chart-point" cx="<?= $point['x'] ?>" cy="<?= $point['y'] ?>" r="3.5">
                                                    <title><?= escape_html($point['label'] . ': ' . $point['value'] . ' catatan, ' . $point['detail']) ?></title>
                                                </circle>
                                                <text class="line-chart-label" x="<?= $point['x'] ?>" y="128" text-anchor="middle"><?= escape_html($point['label']) ?></text>
                                            <?php endforeach; ?>
                                        </svg>
                                    </div>
                                <?php endif; ?>
                            <?php elseif ($panel['kind'] === 'profile'): ?>
                                <dl class="dashboard-profile-list">
                                    <?php foreach ($panel['items'] as $item): ?>
                                        <div>
                                            <dt><?= escape_html($item['label']) ?></dt>
                                            <dd><?= escape_html($item['value']) ?></dd>
                                        </div>
                                    <?php endforeach; ?>
                                </dl>
                            <?php elseif ($panel['kind'] === 'highlight'): ?>
                                <?php if ($panel['item'] === null): ?>
                                    <p class="dashboard-empty"><?= escape_html($panel['empty']) ?></p>
                                <?php else: ?>
                                    <div class="next-lesson">
                                        <span class="next-lesson-time"><?= escape_html($panel['item']['time']) ?></span>
                                        <strong><?= escape_html($panel['item']['subject']) ?></strong>
                                        <span><?= escape_html($panel['item']['class']) ?></span>
                                    </div>
                                <?php endif; ?>
                            <?php elseif ($panel['kind'] === 'notice'): ?>
                                <p class="dashboard-notice"><?= escape_html($panel['message']) ?></p>
                            <?php endif; ?>
                        </section>
                    <?php endforeach; ?>
                </div>
                <footer class="dashboard-footer">Sistem Informasi Presensi Siswa SMPN 1 Barat</footer>
            </div>
        </main>
    </div>
    <?php if ($user['role_code'] === 'siswa'): ?>
        <script src="<?= escape_html(app_url('assets/js/qrcode-generator.js')) ?>" defer></script>
        <script src="<?= escape_html(app_url('assets/js/qr-codes.js')) ?>" defer></script>
    <?php endif; ?>
</body>
</html>
