<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/departure_attendance.php';

$user = require_authentication();
$allowedRoles = ['guru_piket', 'operator'];
if (!in_array($user['role_code'], $allowedRoles, true)) {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki akses ke pencatatan kepulangan.</p>';
    echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
$jakarta = new DateTimeZone('Asia/Jakarta');
$now = new DateTimeImmutable('now', $jakarta);
$today = $now->format('Y-m-d');
$baseUrl = app_url('pages/presensi-kepulangan.php');
$weekdays = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

function departure_page_json(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function departure_page_post_id(string $key): int
{
    $value = $_POST[$key] ?? null;
    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
        throw new RuntimeException('Siswa tidak valid.');
    }

    return (int) $value;
}

function departure_page_datetime(string $value, DateTimeZone $timezone): DateTimeImmutable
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

function departure_page_date_is_valid(string $value, DateTimeZone $timezone): bool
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
    foreach (['id_siswa', 'waktu_kejadian', 'hari', 'jam_pulang'] as $field) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) {
            $formValues[$field] = $_POST[$field];
        }
    }

    $operation = $_POST['operation'] ?? null;
    if ($operation === 'scan_token') {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            departure_page_json(400, ['ok' => false, 'message' => 'Sesi formulir tidak valid. Muat ulang halaman.']);
        }

        $token = $_POST['token'] ?? null;
        $source = $_POST['source'] ?? null;
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/i', trim($token)) !== 1
            || !is_string($source) || !in_array($source, ['QR', 'Manual'], true)) {
            departure_page_json(422, ['ok' => false, 'message' => 'Token atau metode pencatatan tidak valid.']);
        }

        try {
            $scanTime = new DateTimeImmutable('now', $jakarta);
            $result = departure_attendance_record(
                $pdo,
                null,
                strtolower(trim($token)),
                $source,
                $scanTime,
                $recorderId,
                new DateTimeImmutable('now', $jakarta)
            );
            $attendance = $result['attendance'];
            departure_page_json(200, [
                'ok' => true,
                'recorded' => $result['recorded'],
                'message' => $result['recorded']
                    ? 'Kepulangan berhasil dicatat.'
                    : 'Presensi kepulangan siswa ini sudah tercatat dan tidak diubah.',
                'student' => [
                    'name' => (string) $result['student']['nama_lengkap'],
                    'class' => (string) $result['student']['nama_kelas'],
                ],
                'attendance' => [
                    'date' => (string) ($attendance['tanggal'] ?? $scanTime->format('Y-m-d')),
                    'time' => (string) $attendance['waktu_kejadian'],
                    'input_time' => (string) $attendance['waktu_input'],
                    'status' => (string) $attendance['jenis_pulang'],
                    'source' => (string) $attendance['sumber_input'],
                    'cutoff' => $attendance['jam_acuan'] ?? null,
                ],
            ]);
        } catch (RuntimeException $exception) {
            departure_page_json(422, ['ok' => false, 'message' => $exception->getMessage()]);
        } catch (PDOException $exception) {
            error_log('Departure QR recording database error: ' . $exception->getMessage());
            departure_page_json(500, ['ok' => false, 'message' => 'Kepulangan tidak dapat disimpan karena terjadi kesalahan database.']);
        }
    }

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } else {
        try {
            if ($operation === 'manual_departure') {
                $studentId = departure_page_post_id('id_siswa');
                $eventTime = new DateTimeImmutable('now', $jakarta);
                $result = departure_attendance_record(
                    $pdo,
                    $studentId,
                    null,
                    'Manual',
                    $eventTime,
                    $recorderId,
                    new DateTimeImmutable('now', $jakarta)
                );
                redirect(
                    $baseUrl . '?notice=' . ($result['recorded'] ? 'recorded' : 'duplicate')
                    . '&date=' . rawurlencode($eventTime->format('Y-m-d'))
                );
            }

            if ($operation === 'recover_departure') {
                $studentId = departure_page_post_id('id_siswa');
                $eventTimeValue = $_POST['waktu_kejadian'] ?? null;
                if (!is_string($eventTimeValue)) {
                    throw new RuntimeException('Waktu kejadian pemulihan wajib diisi.');
                }
                $eventTime = departure_page_datetime($eventTimeValue, $jakarta);
                if ($eventTime > $now) {
                    throw new RuntimeException('Waktu kejadian pemulihan tidak boleh berada di masa depan.');
                }
                $result = departure_attendance_record(
                    $pdo,
                    $studentId,
                    null,
                    'Manual_Recovery',
                    $eventTime,
                    $recorderId,
                    new DateTimeImmutable('now', $jakarta)
                );
                redirect(
                    $baseUrl . '?notice=' . ($result['recorded'] ? 'recorded' : 'duplicate')
                    . '&date=' . rawurlencode($eventTime->format('Y-m-d'))
                );
            }

            if ($operation === 'save_schedule' || $operation === 'disable_schedule') {
                if ($user['role_code'] !== 'operator') {
                    http_response_code(403);
                    throw new RuntimeException('Hanya Operator/TU yang dapat mengubah jadwal kepulangan.');
                }
                $day = $_POST['hari'] ?? null;
                if (!is_string($day) || !in_array($day, $weekdays, true)) {
                    throw new RuntimeException('Hari jadwal tidak valid.');
                }

                if ($operation === 'save_schedule') {
                    $timeValue = $_POST['jam_pulang'] ?? null;
                    if (!is_string($timeValue) || preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $timeValue) !== 1) {
                        throw new RuntimeException('Jam kepulangan tidak valid.');
                    }
                    $saveSchedule = $pdo->prepare(
                        'INSERT INTO jadwal_kepulangan_sekolah (hari, jam_pulang, is_aktif, id_pengubah) '
                        . 'VALUES (:weekday, :departure_time, 1, :user_id) '
                        . 'ON DUPLICATE KEY UPDATE jam_pulang = VALUES(jam_pulang), is_aktif = 1, '
                        . 'id_pengubah = VALUES(id_pengubah), updated_at = CURRENT_TIMESTAMP'
                    );
                    $saveSchedule->execute([
                        'weekday' => $day,
                        'departure_time' => $timeValue . ':00',
                        'user_id' => (int) $user['id_user'],
                    ]);
                    redirect($baseUrl . '?notice=schedule-saved');
                }

                $disableSchedule = $pdo->prepare(
                    'UPDATE jadwal_kepulangan_sekolah SET is_aktif = 0, id_pengubah = :user_id, '
                    . 'updated_at = CURRENT_TIMESTAMP WHERE hari = :weekday'
                );
                $disableSchedule->execute([
                    'user_id' => (int) $user['id_user'],
                    'weekday' => $day,
                ]);
                redirect($baseUrl . '?notice=schedule-disabled');
            }

            throw new RuntimeException('Operasi pencatatan tidak valid.');
        } catch (RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Departure attendance form database error: ' . $exception->getMessage());
            http_response_code(500);
            $errorMessage = 'Data kepulangan tidak dapat disimpan karena terjadi kesalahan database.';
        }
    }
}

$notice = $_GET['notice'] ?? '';
if ($notice === 'recorded') {
    $noticeMessage = 'Kepulangan berhasil dicatat.';
} elseif ($notice === 'duplicate') {
    $noticeMessage = 'Siswa sudah memiliki catatan kepulangan untuk tanggal tersebut. Catatan lama tidak diubah.';
} elseif ($notice === 'schedule-saved') {
    $noticeMessage = 'Jadwal kepulangan resmi berhasil disimpan.';
} elseif ($notice === 'schedule-disabled') {
    $noticeMessage = 'Jadwal kepulangan resmi dinonaktifkan. Sistem kembali menggunakan jadwal pelajaran per kelas jika tersedia.';
}

$reportDate = isset($_GET['date']) && is_string($_GET['date']) ? $_GET['date'] : $today;
if (!departure_page_date_is_valid($reportDate, $jakarta)) {
    $reportDate = $today;
    $errorMessage = $errorMessage ?? 'Tanggal filter tidak valid.';
}
$statusFilter = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : '';
if (!in_array($statusFilter, ['', 'Normal', 'Lebih Awal'], true)) {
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
    . 'WHERE r.kode_role = \'siswa\' AND EXISTS ('
    . 'SELECT 1 FROM presensi_kedatangan AS a WHERE a.id_siswa = s.id_siswa) '
    . 'ORDER BY k.tingkat, k.nama_kelas, s.nama_lengkap'
)->fetchAll();

$departureTotalsQuery = $pdo->prepare(
    'SELECT COUNT(DISTINCT id_siswa) AS total, '
    . "COUNT(DISTINCT CASE WHEN jenis_pulang = 'Normal' THEN id_siswa END) AS normal, "
    . "COUNT(DISTINCT CASE WHEN jenis_pulang = 'Lebih Awal' THEN id_siswa END) AS early "
    . 'FROM presensi_kepulangan WHERE tanggal = :attendance_date'
);
$departureTotalsQuery->execute(['attendance_date' => $reportDate]);
$departureTotals = $departureTotalsQuery->fetch() ?: ['total' => 0, 'normal' => 0, 'early' => 0];
$arrivalTotalQuery = $pdo->prepare(
    'SELECT COUNT(DISTINCT id_siswa) FROM presensi_kedatangan WHERE tanggal = :attendance_date'
);
$arrivalTotalQuery->execute(['attendance_date' => $reportDate]);
$arrivalTotal = (int) $arrivalTotalQuery->fetchColumn();

$missingCountQuery = $pdo->prepare(
    'SELECT COUNT(DISTINCT a.id_siswa) FROM presensi_kedatangan AS a '
    . 'LEFT JOIN presensi_kepulangan AS d ON d.id_siswa = a.id_siswa AND d.tanggal = a.tanggal '
    . 'WHERE a.tanggal = :attendance_date AND d.id_kepulangan IS NULL'
);
$missingCountQuery->execute(['attendance_date' => $reportDate]);
$missingCount = (int) $missingCountQuery->fetchColumn();

$searchPattern = '%' . $search . '%';
$departureRowsQuery = $pdo->prepare(
    'SELECT s.id_siswa, s.nisn, s.nama_lengkap, k.nama_kelas, d.tanggal, '
    . "TIME_FORMAT(d.waktu_kejadian, '%H:%i:%s') AS waktu_kejadian, "
    . "DATE_FORMAT(d.waktu_input, '%Y-%m-%d %H:%i:%s') AS waktu_input, d.jenis_pulang, "
    . 'd.sumber_input, p.nama_lengkap AS pencatat, ka.status AS status_pengajuan '
    . 'FROM presensi_kepulangan AS d INNER JOIN siswa AS s ON s.id_siswa = d.id_siswa '
    . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_siswa = s.id_siswa '
    . 'AND (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= d.tanggal) '
    . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= d.tanggal) '
    . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
    . 'LEFT JOIN pegawai AS p ON p.id_pegawai = d.id_pencatat '
    . 'LEFT JOIN kepulangan_awal AS ka ON ka.id_kepulangan = d.id_kepulangan '
    . 'WHERE d.tanggal = :attendance_date AND (:status_empty = \'\' OR d.jenis_pulang = :status_filter) '
    . 'AND (:search_empty = \'\' OR s.nama_lengkap LIKE :name_search OR k.nama_kelas LIKE :class_search) '
    . 'ORDER BY d.waktu_kejadian, s.nama_lengkap'
);
$departureRowsQuery->execute([
    'attendance_date' => $reportDate,
    'status_empty' => $statusFilter,
    'status_filter' => $statusFilter,
    'search_empty' => $search,
    'name_search' => $searchPattern,
    'class_search' => $searchPattern,
]);
$departureRows = $departureRowsQuery->fetchAll();

$missingRowsQuery = $pdo->prepare(
    'SELECT s.id_siswa, s.nisn, s.nama_lengkap, k.nama_kelas, '
    . "TIME_FORMAT(a.waktu_kejadian, '%H:%i:%s') AS waktu_kedatangan "
    . 'FROM presensi_kedatangan AS a INNER JOIN siswa AS s ON s.id_siswa = a.id_siswa '
    . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_siswa = s.id_siswa '
    . 'AND (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= a.tanggal) '
    . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= a.tanggal) '
    . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
    . 'LEFT JOIN presensi_kepulangan AS d ON d.id_siswa = a.id_siswa AND d.tanggal = a.tanggal '
    . 'WHERE a.tanggal = :attendance_date AND d.id_kepulangan IS NULL '
    . 'AND (:search_empty = \'\' OR s.nama_lengkap LIKE :name_search OR k.nama_kelas LIKE :class_search) '
    . 'ORDER BY k.tingkat, k.nama_kelas, s.nama_lengkap'
);
$missingRowsQuery->execute([
    'attendance_date' => $reportDate,
    'search_empty' => $search,
    'name_search' => $searchPattern,
    'class_search' => $searchPattern,
]);
$missingRows = $missingRowsQuery->fetchAll();

$earlyRequestsQuery = $pdo->prepare(
    'SELECT s.nama_lengkap, k.nama_kelas, ka.alasan, ka.status, '
    . "TIME_FORMAT(ka.perkiraan_waktu_pulang, '%H:%i') AS perkiraan_waktu_pulang, "
    . "DATE_FORMAT(ka.waktu_pengajuan, '%d/%m/%Y %H:%i') AS waktu_pengajuan, "
    . "DATE_FORMAT(ka.waktu_persetujuan, '%d/%m/%Y %H:%i') AS waktu_persetujuan, "
    . 'ka.catatan_persetujuan, approver.nama_lengkap AS nama_penyetuju, '
    . "TIME_FORMAT(departure.waktu_kejadian, '%H:%i:%s') AS waktu_aktual "
    . 'FROM kepulangan_awal AS ka INNER JOIN siswa AS s ON s.id_siswa = ka.id_siswa '
    . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_siswa = s.id_siswa '
    . 'AND (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= ka.tanggal) '
    . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= ka.tanggal) '
    . 'LEFT JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
    . 'LEFT JOIN pegawai AS approver ON approver.id_pegawai = ka.id_penyetuju '
    . 'LEFT JOIN presensi_kepulangan AS departure ON departure.id_kepulangan = ka.id_kepulangan '
    . 'WHERE ka.tanggal = :request_date ORDER BY ka.waktu_pengajuan DESC'
);
$earlyRequestsQuery->execute(['request_date' => $reportDate]);
$earlyRequests = $earlyRequestsQuery->fetchAll();

$scheduleSettings = $pdo->query(
    "SELECT hari, TIME_FORMAT(jam_pulang, '%H:%i') AS jam_pulang, is_aktif, "
    . "DATE_FORMAT(updated_at, '%d/%m/%Y %H:%i') AS diperbarui "
    . 'FROM jadwal_kepulangan_sekolah '
    . "ORDER BY FIELD(hari, 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu')"
)->fetchAll();
$dateLabel = DateTimeImmutable::createFromFormat('!Y-m-d', $reportDate, $jakarta)->format('d/m/Y');
$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Presensi Kepulangan Siswa | SMPN 1 Barat</title>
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
            <nav class="dashboard-navigation" aria-label="Navigasi presensi kepulangan">
                <a class="dashboard-nav-link" href="<?= escape_html($homeUrl) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Dashboard</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kedatangan</span></a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kepulangan</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/kepulangan-awal.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Kepulangan Awal</span></a>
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
                <div class="dashboard-heading"><h1>Presensi Kepulangan Siswa</h1><p class="operator-current-date"><?= escape_html($now->format('d/m/Y H:i')) ?> WIB</p></div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><strong><?= escape_html($user['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <div class="management-overview">
                    <article class="management-overview-card"><span>Sudah tercatat pulang · <?= escape_html($dateLabel) ?></span><strong><?= (int) $departureTotals['total'] ?></strong></article>
                    <article class="management-overview-card"><span>Belum tercatat pulang · <?= escape_html($dateLabel) ?></span><strong><?= $missingCount ?></strong></article>
                    <article class="management-overview-card"><span>Sudah datang · <?= escape_html($dateLabel) ?></span><strong><?= $arrivalTotal ?></strong></article>
                    <article class="management-overview-card"><span>Kepulangan lebih awal · <?= escape_html($dateLabel) ?></span><strong><?= (int) $departureTotals['early'] ?></strong></article>
                </div>
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>
                <div class="management-alert info">
                    Jam kepulangan resmi yang diatur Operator/TU menjadi acuan utama. Jika belum diatur, sistem memakai jam selesai pelajaran terakhir pada jadwal kelas siswa. Kepulangan sebelum jam acuan hanya dapat dicatat dengan pengajuan kepulangan awal berstatus Disetujui. Pencatatan juga mensyaratkan presensi kedatangan pada tanggal yang sama.
                </div>

                <div class="arrival-entry-grid">
                    <section class="management-card" id="pemindaian">
                        <div class="management-card-heading"><div><h2>Pindai QR dengan kamera</h2><p>Arahkan kamera ke QR Code siswa. Token diverifikasi oleh server sebelum kepulangan disimpan.</p></div></div>
                        <div class="arrival-scanner" data-scan-endpoint="<?= escape_html($baseUrl) ?>" data-csrf="<?= escape_html(csrf_token()) ?>">
                            <video class="arrival-camera" id="arrival-camera" playsinline muted aria-label="Tampilan kamera pemindai QR"></video>
                            <div class="arrival-scanner-actions">
                                <button class="management-button primary" type="button" id="start-scanner">Mulai kamera</button>
                                <button class="management-button" type="button" id="stop-scanner" disabled>Hentikan kamera</button>
                            </div>
                            <p class="arrival-scan-message" id="camera-message" aria-live="polite">Jika pemindaian kamera tidak tersedia, gunakan input token manual atau pencatatan manual.</p>
                            <div class="arrival-scan-result" id="scan-result" aria-live="polite"></div>
                        </div>
                    </section>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Input token QR manual</h2><p>Alternatif saat kamera tidak tersedia. Sumber catatan akan ditandai Manual.</p></div></div>
                        <form class="management-form" id="manual-token-form" action="<?= escape_html($baseUrl) ?>" method="post">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                            <input type="hidden" name="operation" value="scan_token">
                            <input type="hidden" name="source" value="Manual">
                            <div class="management-form-field"><label for="departure-token">Token QR 64 karakter</label><input id="departure-token" name="token" type="text" inputmode="latin" minlength="64" maxlength="64" pattern="[A-Fa-f0-9]{64}" autocomplete="off" spellcheck="false" required></div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit">Verifikasi dan catat</button></div>
                        </form>
                    </section>
                </div>

                <div class="arrival-entry-grid">
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Pencatatan manual</h2><p>Waktu kejadian memakai waktu server. Siswa harus sudah memiliki presensi kedatangan hari ini.</p></div></div>
                        <form class="management-form" method="post" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="manual_departure">
                            <div class="management-form-field"><label for="manual-student">Siswa</label><select id="manual-student" name="id_siswa" required><option value="">Pilih siswa</option><?php foreach ($studentOptions as $student): ?><option value="<?= (int) $student['id_siswa'] ?>"<?= ($formValues['id_siswa'] ?? '') === (string) $student['id_siswa'] ? ' selected' : '' ?>><?= escape_html($student['nama_lengkap'] . ' · ' . $student['nama_kelas'] . ' · NISN ' . $student['nisn']) ?></option><?php endforeach; ?></select></div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit"<?= $studentOptions === [] ? ' disabled' : '' ?>>Catat kepulangan sekarang</button></div>
                        </form>
                        <?php if ($studentOptions === []): ?><p class="management-empty">Tidak ada siswa aktif untuk dicatat.</p><?php endif; ?>
                    </section>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Pemulihan catatan offline</h2><p>Waktu kejadian yang dimasukkan terpisah dari waktu input sistem. Kepulangan awal tetap memerlukan persetujuan yang berlaku pada tanggal kejadian.</p></div></div>
                        <form class="management-form" method="post" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="recover_departure">
                            <div class="management-form-field"><label for="recovery-student">Siswa</label><select id="recovery-student" name="id_siswa" required><option value="">Pilih siswa</option><?php foreach ($recoveryStudentOptions as $student): ?><option value="<?= (int) $student['id_siswa'] ?>"<?= ($formValues['id_siswa'] ?? '') === (string) $student['id_siswa'] ? ' selected' : '' ?>><?= escape_html($student['nama_lengkap'] . ' · ' . $student['nama_kelas'] . ' · NISN ' . $student['nisn'] . ' · ' . $student['status_siswa'] . ((int) $student['is_active'] === 1 ? '' : ' (akun nonaktif)')) ?></option><?php endforeach; ?></select></div>
                            <div class="management-form-field"><label for="recovery-time">Waktu kejadian sebenarnya</label><input id="recovery-time" name="waktu_kejadian" type="datetime-local" max="<?= escape_html($now->format('Y-m-d\TH:i')) ?>" value="<?= escape_html($formValues['waktu_kejadian'] ?? '') ?>" required></div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit"<?= $recoveryStudentOptions === [] ? ' disabled' : '' ?>>Simpan pemulihan</button></div>
                        </form>
                    </section>
                </div>

                <?php if ($user['role_code'] === 'operator'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Konfigurasi jam pulang sekolah</h2><p>Konfigurasi ini mengesampingkan jadwal pelajaran per kelas. Sistem tidak menetapkan jam resmi secara otomatis.</p></div></div>
                        <form class="management-filter-form management-spaced" method="post" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="save_schedule">
                            <div class="management-filter-field"><label for="departure-day">Hari</label><select id="departure-day" name="hari" required><?php foreach ($weekdays as $day): ?><option value="<?= escape_html($day) ?>"<?= ($formValues['hari'] ?? '') === $day ? ' selected' : '' ?>><?= escape_html($day) ?></option><?php endforeach; ?></select></div>
                            <div class="management-filter-field"><label for="departure-time">Jam pulang resmi</label><input id="departure-time" name="jam_pulang" type="time" value="<?= escape_html($formValues['jam_pulang'] ?? '') ?>" required></div>
                            <button class="management-button primary" type="submit">Simpan konfigurasi</button>
                        </form>
                        <div class="management-table-wrap"><table class="management-table">
                            <thead><tr><th>Hari</th><th>Jam acuan</th><th>Status</th><th>Diperbarui</th><th>Aksi</th></tr></thead>
                            <tbody>
                            <?php if ($scheduleSettings === []): ?><tr><td class="management-empty" colspan="5">Belum ada konfigurasi Operator/TU. Jadwal pelajaran per kelas akan digunakan jika tersedia.</td></tr>
                            <?php else: foreach ($scheduleSettings as $schedule): ?>
                                <tr>
                                    <td><?= escape_html($schedule['hari']) ?></td>
                                    <td><?= escape_html($schedule['jam_pulang']) ?> WIB</td>
                                    <td><span class="management-status<?= (int) $schedule['is_aktif'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $schedule['is_aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                                    <td><?= escape_html($schedule['diperbarui']) ?></td>
                                    <td>
                                        <?php if ((int) $schedule['is_aktif'] === 1): ?>
                                            <form method="post" action="<?= escape_html($baseUrl) ?>">
                                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="disable_schedule"><input type="hidden" name="hari" value="<?= escape_html($schedule['hari']) ?>">
                                                <button class="management-button small" type="submit">Nonaktifkan</button>
                                            </form>
                                        <?php else: ?>Jadwal kelas menjadi acuan<?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table></div>
                    </section>
                <?php endif; ?>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Pengajuan kepulangan awal · <?= escape_html($dateLabel) ?></h2><p>Permintaan berstatus Menunggu atau Ditolak tidak dapat digunakan untuk mencatat kepulangan lebih awal.</p></div><a class="management-button small" href="<?= escape_html(app_url('pages/kepulangan-awal.php')) ?>">Kelola semua pengajuan</a></div>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Waktu pengajuan</th><th>Siswa / kelas</th><th>Perkiraan</th><th>Alasan</th><th>Status / keputusan</th><th>Kepulangan aktual</th></tr></thead>
                        <tbody>
                        <?php if ($earlyRequests === []): ?><tr><td class="management-empty" colspan="6">Tidak ada pengajuan kepulangan awal pada tanggal ini.</td></tr>
                        <?php else: foreach ($earlyRequests as $request): ?>
                            <tr>
                                <td><?= escape_html($request['waktu_pengajuan']) ?> WIB</td>
                                <td><strong><?= escape_html($request['nama_lengkap']) ?></strong><small><?= escape_html($request['nama_kelas'] ?? '—') ?></small></td>
                                <td><?= escape_html($request['perkiraan_waktu_pulang'] ?? '—') ?></td>
                                <td><?= escape_html($request['alasan']) ?></td>
                                <td><span class="management-status<?= $request['status'] === 'Disetujui' ? ' active' : ($request['status'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($request['status']) ?></span><?php if (is_string($request['nama_penyetuju'])): ?><small><?= escape_html($request['nama_penyetuju'] . ' · ' . ($request['waktu_persetujuan'] ?? '')) ?> WIB</small><?php endif; ?><?php if (is_string($request['catatan_persetujuan']) && $request['catatan_persetujuan'] !== ''): ?><small><?= escape_html($request['catatan_persetujuan']) ?></small><?php endif; ?></td>
                                <td><?php if (is_string($request['waktu_aktual'])): ?><?= escape_html($request['waktu_aktual']) ?> WIB<?php else: ?>Belum tercatat<?php endif; ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Riwayat kepulangan</h2><p>Daftar untuk <?= escape_html($dateLabel) ?>. Catatan yang sudah tersimpan tidak ditimpa.</p></div></div>
                    <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                        <div class="management-filter-field"><label for="departure-date-filter">Tanggal</label><input id="departure-date-filter" type="date" name="date" value="<?= escape_html($reportDate) ?>" required></div>
                        <div class="management-filter-field"><label for="departure-status-filter">Status</label><select id="departure-status-filter" name="status"><option value="">Semua status</option><option value="Normal"<?= $statusFilter === 'Normal' ? ' selected' : '' ?>>Normal</option><option value="Lebih Awal"<?= $statusFilter === 'Lebih Awal' ? ' selected' : '' ?>>Lebih Awal</option></select></div>
                        <div class="management-filter-field search-field"><label for="departure-search">Nama atau kelas</label><input id="departure-search" name="q" value="<?= escape_html($search) ?>" placeholder="Cari nama atau kelas"></div>
                        <button class="management-button" type="submit">Tampilkan</button>
                    </form>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Siswa</th><th>Kelas</th><th>Waktu kejadian</th><th>Waktu input</th><th>Status</th><th>Sumber</th><th>Persetujuan</th><th>Dicatat oleh</th></tr></thead>
                        <tbody>
                        <?php if ($departureRows === []): ?><tr><td class="management-empty" colspan="8">Belum ada catatan kepulangan yang cocok dengan filter.</td></tr>
                        <?php else: foreach ($departureRows as $departure): ?>
                            <tr>
                                <td><strong><?= escape_html($departure['nama_lengkap']) ?></strong><small><?= escape_html('NISN ' . $departure['nisn']) ?></small></td>
                                <td><?= escape_html($departure['nama_kelas']) ?></td>
                                <td><?= escape_html($departure['waktu_kejadian']) ?> WIB</td>
                                <td><?= escape_html($departure['waktu_input']) ?> WIB</td>
                                <td><span class="management-status<?= $departure['jenis_pulang'] === 'Normal' ? ' active' : ' early' ?>"><?= escape_html($departure['jenis_pulang']) ?></span></td>
                                <td><?= escape_html($departure['sumber_input']) ?></td>
                                <td><?= escape_html($departure['status_pengajuan'] ?? '—') ?></td>
                                <td><?= escape_html($departure['pencatat'] ?? 'Tidak terhubung') ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Sudah datang, belum tercatat pulang</h2><p><?= $missingCount ?> siswa dengan presensi kedatangan belum memiliki catatan pulang pada <?= escape_html($dateLabel) ?>. Siswa tanpa catatan kedatangan tidak dihitung sebagai menunggu kepulangan.</p></div></div>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Siswa</th><th>Kelas</th><th>Waktu kedatangan</th></tr></thead>
                        <tbody>
                        <?php if ($missingRows === []): ?><tr><td class="management-empty" colspan="3">Tidak ada siswa yang menunggu pencatatan kepulangan untuk tanggal ini.</td></tr>
                        <?php else: foreach ($missingRows as $student): ?>
                            <tr><td><strong><?= escape_html($student['nama_lengkap']) ?></strong><small><?= escape_html('NISN ' . $student['nisn']) ?></small></td><td><?= escape_html($student['nama_kelas']) ?></td><td><?= escape_html($student['waktu_kedatangan']) ?> WIB</td></tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>
            </section>
        </main>
    </div>
</body>
</html>
