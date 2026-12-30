<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/arrival_attendance.php';

$user = require_authentication();
$allowedRoles = ['guru_piket', 'operator'];
if (!in_array($user['role_code'], $allowedRoles, true)) {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki akses ke pencatatan kedatangan.</p>';
    echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
$jakarta = new DateTimeZone('Asia/Jakarta');
$now = new DateTimeImmutable('now', $jakarta);
$today = $now->format('Y-m-d');
$baseUrl = app_url('pages/presensi-kedatangan.php');

function arrival_page_json(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function arrival_page_post_id(string $key, string $label): int
{
    $value = $_POST[$key] ?? null;
    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    return (int) $value;
}

function arrival_page_recovery_datetime(string $value, DateTimeZone $timezone): DateTimeImmutable
{
    if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}\z/', $value) !== 1) {
        throw new RuntimeException('Waktu kejadian pemulihan tidak valid.');
    }

    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $timezone);
    $errors = DateTimeImmutable::getLastErrors();
    if ($dateTime === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $dateTime->format('Y-m-d\TH:i') !== $value) {
        throw new RuntimeException('Waktu kejadian pemulihan tidak valid.');
    }

    return $dateTime;
}

function arrival_page_date_filter(string $value, DateTimeZone $timezone): bool
{
    if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $errors = DateTimeImmutable::getLastErrors();

    return $date !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
}

$recorderQuery = $pdo->prepare('SELECT id_pegawai FROM pegawai WHERE id_user = :user_id LIMIT 1');
$recorderQuery->execute(['user_id' => (int) $user['id_user']]);
$recorderValue = $recorderQuery->fetchColumn();
$recorderId = $recorderValue === false ? null : (int) $recorderValue;

$errorMessage = null;
$noticeMessage = null;
$formValues = [];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    foreach (['id_siswa', 'waktu_kejadian'] as $field) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) {
            $formValues[$field] = $_POST[$field];
        }
    }

    $operation = $_POST['operation'] ?? null;
    if ($operation === 'scan_token') {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            arrival_page_json(400, ['ok' => false, 'message' => 'Sesi formulir tidak valid. Muat ulang halaman.']);
        }

        $token = $_POST['token'] ?? null;
        $source = $_POST['source'] ?? null;
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/i', trim($token)) !== 1
            || !is_string($source) || !in_array($source, ['QR', 'Manual'], true)) {
            arrival_page_json(422, ['ok' => false, 'message' => 'Token atau metode pencatatan tidak valid.']);
        }

        try {
            $scanTime = new DateTimeImmutable('now', $jakarta);
            $result = arrival_attendance_record(
                $pdo,
                null,
                strtolower(trim($token)),
                $source,
                $scanTime,
                $recorderId,
                new DateTimeImmutable('now', $jakarta)
            );
            $attendance = $result['attendance'];
            arrival_page_json(200, [
                'ok' => true,
                'recorded' => $result['recorded'],
                'message' => $result['recorded']
                    ? 'Kedatangan berhasil dicatat.'
                    : 'Presensi kedatangan siswa ini sudah tercatat dan tidak diubah.',
                'student' => [
                    'name' => (string) $result['student']['nama_lengkap'],
                    'class' => (string) $result['student']['nama_kelas'],
                ],
                'attendance' => [
                    'date' => (string) ($attendance['tanggal'] ?? $scanTime->format('Y-m-d')),
                    'time' => (string) $attendance['waktu_kejadian'],
                    'input_time' => (string) $attendance['waktu_input'],
                    'status' => (string) $attendance['status'],
                    'minutes_late' => (int) $attendance['menit_terlambat'],
                    'source' => (string) $attendance['sumber_input'],
                ],
            ]);
        } catch (RuntimeException $exception) {
            arrival_page_json(404, ['ok' => false, 'message' => $exception->getMessage()]);
        } catch (PDOException $exception) {
            error_log('Arrival QR recording database error: ' . $exception->getMessage());
            arrival_page_json(500, ['ok' => false, 'message' => 'Kedatangan tidak dapat disimpan karena terjadi kesalahan database.']);
        }
    }

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } else {
        try {
            if ($operation === 'manual_arrival') {
                $studentId = arrival_page_post_id('id_siswa', 'Siswa');
                $source = 'Manual';
                $eventTime = new DateTimeImmutable('now', $jakarta);
            } elseif ($operation === 'recover_arrival') {
                $studentId = arrival_page_post_id('id_siswa', 'Siswa');
                $source = 'Manual_Recovery';
                $eventTimeValue = $_POST['waktu_kejadian'] ?? null;
                if (!is_string($eventTimeValue)) {
                    throw new RuntimeException('Waktu kejadian pemulihan wajib diisi.');
                }
                $eventTime = arrival_page_recovery_datetime($eventTimeValue, $jakarta);
                if ($eventTime > $now) {
                    throw new RuntimeException('Waktu kejadian pemulihan tidak boleh berada di masa depan.');
                }
            } else {
                throw new RuntimeException('Operasi pencatatan tidak valid.');
            }

            $result = arrival_attendance_record(
                $pdo,
                $studentId,
                null,
                $source,
                $eventTime,
                $recorderId,
                new DateTimeImmutable('now', $jakarta)
            );
            redirect(
                $baseUrl . '?notice=' . ($result['recorded'] ? 'recorded' : 'duplicate')
                . '&date=' . rawurlencode($eventTime->format('Y-m-d'))
            );
        } catch (RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Arrival manual recording database error: ' . $exception->getMessage());
            http_response_code(500);
            $errorMessage = 'Kedatangan tidak dapat disimpan karena terjadi kesalahan database.';
        }
    }
}

$notice = $_GET['notice'] ?? '';
if ($notice === 'recorded') {
    $noticeMessage = 'Kedatangan berhasil dicatat.';
} elseif ($notice === 'duplicate') {
    $noticeMessage = 'Siswa sudah memiliki catatan kedatangan untuk tanggal tersebut. Catatan lama tidak diubah.';
}

$reportDate = isset($_GET['date']) && is_string($_GET['date']) ? $_GET['date'] : $today;
if (!arrival_page_date_filter($reportDate, $jakarta)) {
    $reportDate = $today;
    $errorMessage = $errorMessage ?? 'Tanggal filter tidak valid.';
}
$statusFilter = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : '';
if (!in_array($statusFilter, ['', 'Hadir', 'Terlambat'], true)) {
    $statusFilter = '';
}
$search = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';

$studentOptions = $pdo->query(
    'SELECT s.id_siswa, s.nama_lengkap, s.nisn, k.nama_kelas '
    . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
    . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
    . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
    . 'WHERE s.status_siswa = \'Aktif\' AND u.is_active = 1 AND r.kode_role = \'siswa\' '
    . 'ORDER BY k.tingkat, k.nama_kelas, s.nama_lengkap'
)->fetchAll();
$recoveryStudentOptions = $pdo->query(
    'SELECT s.id_siswa, s.nama_lengkap, s.nisn, s.status_siswa, u.is_active, k.nama_kelas '
    . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
    . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
    . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
    . 'WHERE r.kode_role = \'siswa\' ORDER BY k.tingkat, k.nama_kelas, s.nama_lengkap'
)->fetchAll();

$arrivalTotalsQuery = $pdo->prepare(
    'SELECT COUNT(*) AS total, SUM(status = :present_status) AS hadir, SUM(status = :late_status) AS terlambat '
    . 'FROM presensi_kedatangan WHERE tanggal = :attendance_date'
);
$arrivalTotalsQuery->execute([
    'present_status' => 'Hadir',
    'late_status' => 'Terlambat',
    'attendance_date' => $reportDate,
]);
$arrivalTotals = $arrivalTotalsQuery->fetch() ?: ['total' => 0, 'hadir' => 0, 'terlambat' => 0];

$activeStudentTotal = (int) $pdo->query(
    'SELECT COUNT(*) FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
    . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
    . 'WHERE s.status_siswa = \'Aktif\' AND u.is_active = 1 AND r.kode_role = \'siswa\''
)->fetchColumn();
$missingCountQuery = $pdo->prepare(
    'SELECT COUNT(*) FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
    . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
    . 'LEFT JOIN presensi_kedatangan AS a ON a.id_siswa = s.id_siswa AND a.tanggal = :attendance_date '
    . 'WHERE s.status_siswa = :student_status AND u.is_active = 1 AND r.kode_role = :student_role '
    . 'AND a.id_kedatangan IS NULL'
);
$missingCountQuery->execute([
    'attendance_date' => $reportDate,
    'student_status' => 'Aktif',
    'student_role' => 'siswa',
]);
$missingCount = (int) $missingCountQuery->fetchColumn();

$arrivalRowsQuery = $pdo->prepare(
    'SELECT s.id_siswa, s.nisn, s.nama_lengkap, k.nama_kelas, a.tanggal, '
    . "TIME_FORMAT(a.waktu_kejadian, '%H:%i:%s') AS waktu_kejadian, "
    . "DATE_FORMAT(a.waktu_input, '%Y-%m-%d %H:%i:%s') AS waktu_input, a.status, a.menit_terlambat, "
    . 'a.sumber_input, p.nama_lengkap AS pencatat '
    . 'FROM presensi_kedatangan AS a INNER JOIN siswa AS s ON s.id_siswa = a.id_siswa '
    . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_siswa = s.id_siswa '
    . 'AND (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= a.tanggal) '
    . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= a.tanggal) '
    . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
    . 'LEFT JOIN pegawai AS p ON p.id_pegawai = a.id_pencatat '
    . 'WHERE a.tanggal = :attendance_date AND (:status_empty = \'\' OR a.status = :status_filter) '
    . 'AND (:search_empty = \'\' OR s.nama_lengkap LIKE :name_search OR k.nama_kelas LIKE :class_search) '
    . 'ORDER BY a.waktu_kejadian, s.nama_lengkap'
);
$searchPattern = '%' . $search . '%';
$arrivalRowsQuery->execute([
    'attendance_date' => $reportDate,
    'status_empty' => $statusFilter,
    'status_filter' => $statusFilter,
    'search_empty' => $search,
    'name_search' => $searchPattern,
    'class_search' => $searchPattern,
]);
$arrivalRows = $arrivalRowsQuery->fetchAll();

$missingRowsQuery = $pdo->prepare(
    'SELECT s.id_siswa, s.nisn, s.nama_lengkap, k.nama_kelas '
    . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
    . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
    . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_siswa = s.id_siswa '
    . 'AND (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= :history_date_start) '
    . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= :history_date_end) '
    . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
    . 'LEFT JOIN presensi_kedatangan AS a ON a.id_siswa = s.id_siswa AND a.tanggal = :attendance_date '
    . 'WHERE s.status_siswa = :student_status AND u.is_active = 1 AND r.kode_role = :student_role '
    . 'AND a.id_kedatangan IS NULL '
    . 'AND (:search_empty = \'\' OR s.nama_lengkap LIKE :name_search OR k.nama_kelas LIKE :class_search) '
    . 'ORDER BY k.tingkat, k.nama_kelas, s.nama_lengkap'
);
$missingRowsQuery->execute([
    'attendance_date' => $reportDate,
    'history_date_start' => $reportDate,
    'history_date_end' => $reportDate,
    'student_status' => 'Aktif',
    'student_role' => 'siswa',
    'search_empty' => $search,
    'name_search' => $searchPattern,
    'class_search' => $searchPattern,
]);
$missingRows = $missingRowsQuery->fetchAll();
$dateLabel = DateTimeImmutable::createFromFormat('!Y-m-d', $reportDate, $jakarta)->format('d/m/Y');
$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Presensi Kedatangan Siswa | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
    <script src="<?= escape_html(app_url('assets/js/arrival-scanner.js')) ?>" defer></script>
</head>
<body class="dashboard-page">
    <div class="dashboard-shell<?= $user['role_code'] === 'operator' ? ' operator-dashboard-shell' : '' ?>" id="dashboard-shell">
        <aside class="dashboard-sidebar" id="dashboard-sidebar">
            <a class="dashboard-brand" href="<?= escape_html($homeUrl) ?>">
                <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="44" height="56">
                <span><strong>SMPN 1 BARAT</strong><small>Portal Presensi</small></span>
            </a>
            <button class="dashboard-sidebar-collapse" type="button" aria-label="Ciutkan navigasi" aria-expanded="true"><span aria-hidden="true">‹</span></button>
            <div class="sidebar-section-label">MENU UTAMA</div>
            <nav class="dashboard-navigation" aria-label="Navigasi presensi kedatangan">
                <a class="dashboard-nav-link" href="<?= escape_html($homeUrl) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Dashboard</span></a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kedatangan</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kepulangan</span></a>
                <?php if ($user['role_code'] === 'operator'): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-users.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Manajemen Pengguna</span></a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-classes.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Manajemen Kelas</span></a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-qr.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>QR Code Siswa</span></a>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-schedule.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Mata Pelajaran &amp; Jadwal</span></a>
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
                <div class="dashboard-heading"><h1>Presensi Kedatangan Siswa</h1><p class="operator-current-date"><?= escape_html($now->format('d/m/Y H:i')) ?> WIB · batas Hadir 07.00 WIB</p></div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><strong><?= escape_html($user['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <div class="management-overview">
                    <article class="management-overview-card"><span>Hadir · <?= escape_html($dateLabel) ?></span><strong><?= (int) $arrivalTotals['hadir'] ?></strong></article>
                    <article class="management-overview-card"><span>Terlambat · <?= escape_html($dateLabel) ?></span><strong><?= (int) $arrivalTotals['terlambat'] ?></strong></article>
                    <article class="management-overview-card"><span>Belum tercatat · <?= escape_html($dateLabel) ?></span><strong><?= $missingCount ?></strong></article>
                </div>
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>

                <div class="arrival-entry-grid">
                    <section class="management-card" id="pemindaian">
                        <div class="management-card-heading"><div><h2>Pindai QR dengan kamera</h2><p>Izinkan akses kamera, arahkan ke QR Code siswa, lalu tunggu hasil verifikasi.</p></div></div>
                        <div class="arrival-scanner" data-scan-endpoint="<?= escape_html($baseUrl) ?>" data-csrf="<?= escape_html(csrf_token()) ?>">
                            <video class="arrival-camera" id="arrival-camera" playsinline muted aria-label="Tampilan kamera pemindai QR"></video>
                            <div class="arrival-scanner-actions">
                                <button class="management-button primary" type="button" id="start-scanner">Mulai kamera</button>
                                <button class="management-button" type="button" id="stop-scanner" disabled>Hentikan kamera</button>
                            </div>
                            <p class="arrival-scan-message" id="camera-message" aria-live="polite">Kamera hanya digunakan untuk membaca QR di perangkat ini. Jika tidak didukung, gunakan input token manual.</p>
                            <div class="arrival-scan-result" id="scan-result" aria-live="polite"></div>
                        </div>
                    </section>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Input token QR manual</h2><p>Alternatif saat kamera tidak tersedia. Sumber catatan akan ditandai Manual.</p></div></div>
                        <form class="management-form" id="manual-token-form" action="<?= escape_html($baseUrl) ?>" method="post">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                            <input type="hidden" name="operation" value="scan_token">
                            <input type="hidden" name="source" value="Manual">
                            <div class="management-form-field"><label for="arrival-token">Token QR 64 karakter</label><input id="arrival-token" name="token" type="text" inputmode="latin" minlength="64" maxlength="64" pattern="[A-Fa-f0-9]{64}" autocomplete="off" spellcheck="false" required></div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit">Verifikasi dan catat</button></div>
                        </form>
                    </section>
                </div>

                <div class="arrival-entry-grid">
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Pencatatan manual</h2><p>Pilih siswa aktif bila QR tidak dapat dipindai. Waktu kejadian memakai waktu server saat ini.</p></div></div>
                        <form class="management-form" method="post" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="manual_arrival">
                            <div class="management-form-field"><label for="manual-student">Siswa</label><select id="manual-student" name="id_siswa" required><option value="">Pilih siswa</option><?php foreach ($studentOptions as $student): ?><option value="<?= (int) $student['id_siswa'] ?>"<?= ($formValues['id_siswa'] ?? '') === (string) $student['id_siswa'] ? ' selected' : '' ?>><?= escape_html($student['nama_lengkap'] . ' · ' . $student['nama_kelas'] . ' · NISN ' . $student['nisn']) ?></option><?php endforeach; ?></select></div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit"<?= $studentOptions === [] ? ' disabled' : '' ?>>Catat kedatangan sekarang</button></div>
                        </form>
                        <?php if ($studentOptions === []): ?><p class="management-empty">Tidak ada siswa aktif untuk dicatat.</p><?php endif; ?>
                    </section>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Pemulihan catatan offline</h2><p>Masukkan waktu kejadian yang sebelumnya dicatat manual saat koneksi tidak tersedia. Waktu input sistem dicatat terpisah; siswa yang sudah tidak aktif tetap dapat dipulihkan untuk tanggal sebelumnya.</p></div></div>
                        <form class="management-form" method="post" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="recover_arrival">
                            <div class="management-form-field"><label for="recovery-student">Siswa</label><select id="recovery-student" name="id_siswa" required><option value="">Pilih siswa</option><?php foreach ($recoveryStudentOptions as $student): ?><option value="<?= (int) $student['id_siswa'] ?>"<?= ($formValues['id_siswa'] ?? '') === (string) $student['id_siswa'] ? ' selected' : '' ?>><?= escape_html($student['nama_lengkap'] . ' · ' . $student['nama_kelas'] . ' · NISN ' . $student['nisn'] . ' · ' . $student['status_siswa'] . ((int) $student['is_active'] === 1 ? '' : ' (akun nonaktif)')) ?></option><?php endforeach; ?></select></div>
                            <div class="management-form-field"><label for="recovery-time">Waktu kejadian sebenarnya</label><input id="recovery-time" name="waktu_kejadian" type="datetime-local" max="<?= escape_html($now->format('Y-m-d\TH:i')) ?>" value="<?= escape_html($formValues['waktu_kejadian'] ?? '') ?>" required></div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit"<?= $recoveryStudentOptions === [] ? ' disabled' : '' ?>>Simpan pemulihan</button></div>
                        </form>
                    </section>
                </div>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Riwayat kedatangan</h2><p>Daftar untuk <?= escape_html($dateLabel) ?>. Catatan lama tidak ditimpa jika siswa sudah tercatat pada tanggal yang sama.</p></div></div>
                    <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                        <div class="management-filter-field"><label for="arrival-date-filter">Tanggal</label><input id="arrival-date-filter" type="date" name="date" value="<?= escape_html($reportDate) ?>" required></div>
                        <div class="management-filter-field"><label for="arrival-status-filter">Status</label><select id="arrival-status-filter" name="status"><option value="">Semua status</option><option value="Hadir"<?= $statusFilter === 'Hadir' ? ' selected' : '' ?>>Hadir</option><option value="Terlambat"<?= $statusFilter === 'Terlambat' ? ' selected' : '' ?>>Terlambat</option></select></div>
                        <div class="management-filter-field search-field"><label for="arrival-search">Nama atau kelas</label><input id="arrival-search" name="q" value="<?= escape_html($search) ?>" placeholder="Cari nama atau kelas"></div>
                        <button class="management-button" type="submit">Tampilkan</button>
                    </form>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Siswa</th><th>Kelas</th><th>Waktu kejadian</th><th>Waktu input</th><th>Status</th><th>Sumber</th><th>Dicatat oleh</th></tr></thead>
                        <tbody>
                        <?php if ($arrivalRows === []): ?><tr><td class="management-empty" colspan="7">Belum ada catatan kedatangan yang cocok dengan filter.</td></tr>
                        <?php else: foreach ($arrivalRows as $arrival): ?>
                            <tr>
                                <td><strong><?= escape_html($arrival['nama_lengkap']) ?></strong><small><?= escape_html('NISN ' . $arrival['nisn']) ?></small></td>
                                <td><?= escape_html($arrival['nama_kelas']) ?></td>
                                <td><?= escape_html($arrival['waktu_kejadian']) ?> WIB</td>
                                <td><?= escape_html($arrival['waktu_input']) ?> WIB</td>
                                <td><span class="management-status<?= $arrival['status'] === 'Hadir' ? ' active' : ' inactive' ?>"><?= escape_html($arrival['status']) ?></span><?php if ((int) $arrival['menit_terlambat'] > 0): ?><small><?= (int) $arrival['menit_terlambat'] ?> menit</small><?php endif; ?></td>
                                <td><?= escape_html($arrival['sumber_input']) ?></td>
                                <td><?= escape_html($arrival['pencatat'] ?? 'Tidak terhubung') ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Belum tercatat kedatangannya</h2><p><?= $missingCount ?> dari <?= $activeStudentTotal ?> siswa aktif belum memiliki catatan pada <?= escape_html($dateLabel) ?>. Pencarian nama/kelas di atas juga berlaku pada daftar ini.</p></div></div>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Siswa</th><th>Kelas</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php if ($missingRows === []): ?><tr><td class="management-empty" colspan="3"><?= $missingCount === 0 ? 'Semua siswa aktif telah memiliki catatan kedatangan untuk tanggal ini.' : 'Tidak ada siswa yang cocok dengan pencarian.' ?></td></tr>
                        <?php else: foreach ($missingRows as $student): ?>
                            <tr><td><strong><?= escape_html($student['nama_lengkap']) ?></strong><small><?= escape_html('NISN ' . $student['nisn']) ?></small></td><td><?= escape_html($student['nama_kelas']) ?></td><td><span class="management-status inactive">Belum tercatat</span></td></tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>
            </section>
        </main>
    </div>
</body>
</html>
