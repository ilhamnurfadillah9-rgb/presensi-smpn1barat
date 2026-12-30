<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/class_attendance.php';

$user = require_authentication();
if ($user['role_code'] !== 'guru_mapel') {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki akses ke presensi kelas.</p>';
    echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
$jakarta = new DateTimeZone('Asia/Jakarta');
$now = new DateTimeImmutable('now', $jakarta);
$today = $now->format('Y-m-d');
$todayLabel = $now->format('d/m/Y');
$weekday = class_attendance_day_name($now);
$baseUrl = app_url('pages/presensi-kelas.php');
$allowedStatuses = ['Hadir', 'Izin', 'Sakit', 'Alpa'];
$errorMessage = null;
$noticeMessage = null;
$formValues = [];

function class_attendance_page_id(mixed $value, string $label): int
{
    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    return (int) $value;
}

function class_attendance_page_date(string $value, DateTimeZone $timezone): ?DateTimeImmutable
{
    if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $errors = DateTimeImmutable::getLastErrors();
    if ($date === false
        || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value) {
        return null;
    }

    return $date;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    foreach (['id_jadwal', 'tanggal', 'alasan_koreksi'] as $field) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) {
            $formValues[$field] = $_POST[$field];
        }
    }

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } else {
        try {
            if (($_POST['operation'] ?? null) !== 'save_attendance') {
                throw new RuntimeException('Operasi presensi tidak valid.');
            }

            $scheduleId = class_attendance_page_id($_POST['id_jadwal'] ?? null, 'Jadwal');
            $attendanceDateValue = $_POST['tanggal'] ?? null;
            if (!is_string($attendanceDateValue)) {
                throw new RuntimeException('Tanggal presensi tidak valid.');
            }
            $attendanceDate = class_attendance_page_date($attendanceDateValue, $jakarta);
            if ($attendanceDate === null || $attendanceDateValue > $today) {
                throw new RuntimeException('Tanggal presensi harus valid dan tidak boleh berada di masa depan.');
            }

            $schedule = class_attendance_schedule($pdo, (int) $user['id_user'], $scheduleId);
            if ($schedule === null) {
                http_response_code(404);
                throw new RuntimeException('Jadwal tidak ditemukan, bukan penugasan Anda, atau bukan bagian dari tahun ajaran aktif.');
            }
            if (class_attendance_day_name($attendanceDate) !== $schedule['hari']) {
                throw new RuntimeException('Tanggal yang dipilih tidak sesuai dengan hari jadwal pelajaran.');
            }

            $postedStatuses = $_POST['status_siswa'] ?? null;
            if (!is_array($postedStatuses)) {
                throw new RuntimeException('Status presensi siswa tidak ditemukan.');
            }

            $singleStudentId = null;
            if (isset($_POST['simpan_siswa'])) {
                $singleStudentId = class_attendance_page_id($_POST['simpan_siswa'], 'Siswa');
                $status = $postedStatuses[$singleStudentId] ?? null;
                $postedStatuses = [$singleStudentId => $status];
            }

            $reason = isset($_POST['alasan_koreksi']) && is_string($_POST['alasan_koreksi'])
                ? trim($_POST['alasan_koreksi'])
                : '';
            $result = class_attendance_save(
                $pdo,
                $schedule,
                $attendanceDateValue,
                $postedStatuses,
                $singleStudentId,
                $reason,
                (int) $user['id_user'],
                new DateTimeImmutable('now', $jakarta)
            );
            redirect(
                $baseUrl . '?schedule_id=' . $scheduleId
                . '&date=' . rawurlencode($attendanceDateValue)
                . '&notice=saved#class-attendance'
            );
        } catch (RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Class attendance save error: ' . $exception->getMessage());
            http_response_code(500);
            $errorMessage = 'Presensi tidak dapat disimpan karena terjadi kesalahan database.';
        }
    }
}

if (($_GET['notice'] ?? '') === 'saved') {
    $noticeMessage = 'Perubahan presensi berhasil disimpan.';
}

$schedules = class_attendance_schedules($pdo, (int) $user['id_user']);
$todaySchedules = array_values(array_filter(
    $schedules,
    static fn (array $schedule): bool => $schedule['hari'] === $weekday
));
$nextSchedule = null;
$currentTime = $now->format('H:i');
foreach ($todaySchedules as $schedule) {
    if ($schedule['jam_mulai'] > $currentTime) {
        $nextSchedule = $schedule;
        break;
    }
}

$classOptions = [];
$subjectOptions = [];
foreach ($schedules as $schedule) {
    $classOptions[(int) $schedule['id_kelas']] = (string) $schedule['nama_kelas'];
    $subjectOptions[(int) $schedule['id_mapel']] = (string) $schedule['nama_mapel'];
}

$historyDate = isset($_GET['date']) && is_string($_GET['date'])
    ? $_GET['date']
    : (string) ($formValues['tanggal'] ?? $today);
$historyDateValue = class_attendance_page_date($historyDate, $jakarta);
if ($historyDateValue === null || $historyDate > $today) {
    $historyDate = $today;
    $errorMessage = $errorMessage ?? 'Tanggal riwayat tidak valid.';
}

$classFilter = isset($_GET['id_kelas']) && is_string($_GET['id_kelas']) && ctype_digit($_GET['id_kelas'])
    ? (int) $_GET['id_kelas']
    : 0;
if ($classFilter !== 0 && !isset($classOptions[$classFilter])) {
    $classFilter = 0;
}
$subjectFilter = isset($_GET['id_mapel']) && is_string($_GET['id_mapel']) && ctype_digit($_GET['id_mapel'])
    ? (int) $_GET['id_mapel']
    : 0;
if ($subjectFilter !== 0 && !isset($subjectOptions[$subjectFilter])) {
    $subjectFilter = 0;
}

$historySummaryQuery = $pdo->prepare(
    'SELECT COUNT(*) AS total, '
    . "SUM(pc.status = 'Hadir') AS hadir, SUM(pc.status = 'Izin') AS izin, "
    . "SUM(pc.status = 'Sakit') AS sakit, SUM(pc.status = 'Alpa') AS alpa "
    . 'FROM presensi_kelas AS pc '
    . 'INNER JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
    . 'INNER JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
    . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
    . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran AND ta.is_aktif = 1 '
    . 'WHERE p.id_user = :user_id AND pc.tanggal = :attendance_date '
    . 'AND (:class_filter_empty = 1 OR jp.id_kelas = :class_filter_id) '
    . 'AND (:subject_filter_empty = 1 OR jp.id_mapel = :subject_filter_id)'
);
$historySummaryQuery->execute([
    'user_id' => (int) $user['id_user'],
    'attendance_date' => $historyDate,
    'class_filter_empty' => $classFilter === 0 ? 1 : 0,
    'class_filter_id' => $classFilter,
    'subject_filter_empty' => $subjectFilter === 0 ? 1 : 0,
    'subject_filter_id' => $subjectFilter,
]);
$historySummary = $historySummaryQuery->fetch() ?: ['total' => 0, 'hadir' => 0, 'izin' => 0, 'sakit' => 0, 'alpa' => 0];

$historyRowsQuery = $pdo->prepare(
    'SELECT pc.id_presensi_kelas, pc.id_jadwal, pc.tanggal, s.nama_lengkap, s.nisn, s.nis, '
    . 'k.nama_kelas, mp.nama_mapel, jp.hari, '
    . "TIME_FORMAT(jp.jam_mulai, '%H:%i') AS jam_mulai, "
    . "TIME_FORMAT(jp.jam_selesai, '%H:%i') AS jam_selesai, pc.status, "
    . "DATE_FORMAT(pc.waktu_input, '%d/%m/%Y %H:%i') AS waktu_input "
    . 'FROM presensi_kelas AS pc '
    . 'INNER JOIN siswa AS s ON s.id_siswa = pc.id_siswa '
    . 'INNER JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
    . 'INNER JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
    . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
    . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran AND ta.is_aktif = 1 '
    . 'INNER JOIN mata_pelajaran AS mp ON mp.id_mapel = jp.id_mapel '
    . 'WHERE p.id_user = :user_id AND pc.tanggal = :attendance_date '
    . 'AND (:class_filter_empty = 1 OR jp.id_kelas = :class_filter_id) '
    . 'AND (:subject_filter_empty = 1 OR jp.id_mapel = :subject_filter_id) '
    . 'ORDER BY jp.hari, jp.jam_mulai, k.nama_kelas, mp.nama_mapel, s.nama_lengkap'
);
$historyRowsQuery->execute([
    'user_id' => (int) $user['id_user'],
    'attendance_date' => $historyDate,
    'class_filter_empty' => $classFilter === 0 ? 1 : 0,
    'class_filter_id' => $classFilter,
    'subject_filter_empty' => $subjectFilter === 0 ? 1 : 0,
    'subject_filter_id' => $subjectFilter,
]);
$historyRows = $historyRowsQuery->fetchAll();

$selectedScheduleId = 0;
$selectedScheduleRaw = $_GET['schedule_id'] ?? $formValues['id_jadwal'] ?? null;
if (is_string($selectedScheduleRaw) && ctype_digit($selectedScheduleRaw)) {
    $selectedScheduleId = (int) $selectedScheduleRaw;
}
$selectedDate = isset($_GET['date']) && is_string($_GET['date'])
    ? $_GET['date']
    : (string) ($formValues['tanggal'] ?? $today);
$selectedDateObject = class_attendance_page_date($selectedDate, $jakarta);
if ($selectedDateObject === null || $selectedDate > $today) {
    $selectedDate = $today;
    $selectedDateObject = $now;
}

$selectedSchedule = null;
$roster = [];
$leaveRequests = [];
if ($selectedScheduleId > 0) {
    $selectedSchedule = class_attendance_schedule($pdo, (int) $user['id_user'], $selectedScheduleId);
    if ($selectedSchedule === null) {
        http_response_code(404);
        $errorMessage = $errorMessage ?? 'Jadwal presensi tidak ditemukan atau bukan penugasan Anda pada tahun ajaran aktif.';
    } elseif (class_attendance_day_name($selectedDateObject) !== $selectedSchedule['hari']) {
        $errorMessage = $errorMessage ?? 'Tanggal yang dipilih tidak sesuai dengan hari jadwal pelajaran.';
        $selectedSchedule = null;
    } else {
        $roster = class_attendance_roster(
            $pdo,
            (int) $selectedSchedule['id_kelas'],
            (int) $selectedSchedule['id_jadwal'],
            $selectedDate
        );
        $leaveRequestsQuery = $pdo->prepare(
            'SELECT s.id_siswa, s.nama_lengkap, pi.jenis_pengajuan, pi.alasan, pi.status_pengajuan, '
            . "DATE_FORMAT(pi.tanggal_mulai, '%d/%m/%Y') AS tanggal_mulai, "
            . "DATE_FORMAT(pi.tanggal_selesai, '%d/%m/%Y') AS tanggal_selesai "
            . 'FROM pengajuan_izin AS pi INNER JOIN siswa AS s ON s.id_siswa = pi.id_siswa '
            . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_riwayat = ('
            . 'SELECT history.id_riwayat FROM riwayat_kelas_siswa AS history '
            . 'WHERE history.id_siswa = s.id_siswa '
            . 'AND (history.tanggal_mulai IS NULL OR history.tanggal_mulai <= :history_date_start) '
            . 'AND (history.tanggal_selesai IS NULL OR history.tanggal_selesai >= :history_date_end) '
            . "ORDER BY COALESCE(history.tanggal_mulai, '1000-01-01') DESC, history.id_riwayat DESC LIMIT 1) "
            . 'WHERE COALESCE(h.id_kelas, s.id_kelas) = :class_id '
            . 'AND pi.tanggal_mulai <= :request_date_end AND pi.tanggal_selesai >= :request_date_start '
            . 'ORDER BY pi.waktu_pengajuan DESC'
        );
        $leaveRequestsQuery->execute([
            'history_date_start' => $selectedDate,
            'history_date_end' => $selectedDate,
            'class_id' => (int) $selectedSchedule['id_kelas'],
            'request_date_end' => $selectedDate,
            'request_date_start' => $selectedDate,
        ]);
        $leaveRequests = $leaveRequestsQuery->fetchAll();
    }
}

$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Presensi Kelas | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
</head>
<body class="dashboard-page">
    <div class="dashboard-shell" id="dashboard-shell">
        <aside class="dashboard-sidebar" id="dashboard-sidebar">
            <a class="dashboard-brand" href="<?= escape_html($homeUrl) ?>">
                <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="44" height="56">
                <span><strong>SMPN 1 BARAT</strong><small>Portal Presensi</small></span>
            </a>
            <div class="sidebar-section-label">MENU UTAMA</div>
            <nav class="dashboard-navigation" aria-label="Navigasi guru mata pelajaran">
                <a class="dashboard-nav-link" href="<?= escape_html($homeUrl) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Dashboard</span></a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kelas</span></a>
            </nav>
            <div class="dashboard-sidebar-bottom">
                <div class="dashboard-account"><span class="account-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><span class="account-copy"><strong><?= escape_html($user['username']) ?></strong><small><?= escape_html($user['role_name']) ?></small></span></div>
                <form action="<?= escape_html(app_url('logout.php')) ?>" method="post"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><button class="sidebar-logout" type="submit"><span aria-hidden="true">↗</span>Keluar dari akun</button></form>
            </div>
        </aside>
        <main class="dashboard-main">
            <header class="dashboard-topbar">
                <button class="dashboard-menu-toggle" type="button" aria-label="Buka navigasi" aria-expanded="false" aria-controls="dashboard-sidebar"><span></span><span></span><span></span></button>
                <div class="dashboard-heading"><h1>Presensi Kelas</h1><p class="operator-current-date"><?= escape_html($weekday . ', ' . $todayLabel) ?> WIB · tahun ajaran aktif</p></div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><strong><?= escape_html($user['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <div class="management-overview">
                    <article class="management-overview-card"><span>Jadwal Hari Ini</span><strong><?= count($todaySchedules) ?></strong></article>
                    <article class="management-overview-card"><span>Jadwal Berikutnya</span><strong><?= $nextSchedule === null ? '—' : escape_html($nextSchedule['jam_mulai']) ?></strong></article>
                    <article class="management-overview-card"><span>Catatan pada filter</span><strong><?= (int) $historySummary['total'] ?></strong></article>
                </div>
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Jadwal mengajar hari ini</h2><p>Hanya jadwal yang ditugaskan kepada akun Anda pada tahun ajaran aktif.</p></div></div>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Jam</th><th>Kelas</th><th>Mata pelajaran</th><th>Aksi</th></tr></thead>
                        <tbody>
                        <?php if ($todaySchedules === []): ?><tr><td class="management-empty" colspan="4">Tidak ada jadwal mengajar hari ini.</td></tr>
                        <?php else: foreach ($todaySchedules as $schedule): ?>
                            <tr>
                                <td><?= escape_html($schedule['jam_mulai'] . '–' . $schedule['jam_selesai']) ?></td>
                                <td><?= escape_html($schedule['nama_kelas']) ?></td>
                                <td><?= escape_html($schedule['nama_mapel']) ?></td>
                                <td><a class="management-button small" href="<?= escape_html($baseUrl . '?schedule_id=' . (int) $schedule['id_jadwal'] . '&date=' . rawurlencode($today) . '#class-attendance') ?>">Buka presensi</a></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                    <div class="management-card-heading management-spaced"><div><h3>Pembelajaran berikutnya</h3>
                        <?php if ($nextSchedule === null): ?><p>Tidak ada jadwal mendatang hari ini.</p>
                        <?php else: ?><p><?= escape_html($nextSchedule['jam_mulai'] . '–' . $nextSchedule['jam_selesai'] . ' · ' . $nextSchedule['nama_kelas'] . ' · ' . $nextSchedule['nama_mapel']) ?></p><?php endif; ?>
                    </div></div>
                </section>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Semua jadwal mengajar aktif</h2><p>Jadwal mingguan yang terhubung dengan akun Anda. Presensi dapat dibuka untuk jadwal pada hari berjalan.</p></div></div>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Hari</th><th>Jam</th><th>Kelas</th><th>Mata pelajaran</th><th>Tahun ajaran</th><th>Aksi</th></tr></thead>
                        <tbody>
                        <?php if ($schedules === []): ?><tr><td class="management-empty" colspan="6">Belum ada jadwal mengajar aktif yang ditugaskan kepada akun Anda.</td></tr>
                        <?php else: foreach ($schedules as $schedule): ?>
                            <tr>
                                <td><?= escape_html($schedule['hari']) ?></td>
                                <td><?= escape_html($schedule['jam_mulai'] . '–' . $schedule['jam_selesai']) ?></td>
                                <td><?= escape_html($schedule['nama_kelas']) ?></td>
                                <td><?= escape_html($schedule['nama_mapel']) ?></td>
                                <td><?= escape_html($schedule['nama_tahun'] . ' / ' . $schedule['semester']) ?></td>
                                <td><?= $schedule['hari'] === $weekday ? '<a class="management-button small" href="' . escape_html($baseUrl . '?schedule_id=' . (int) $schedule['id_jadwal'] . '&date=' . rawurlencode($today) . '#class-attendance') . '">Buka presensi</a>' : '—' ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>

                <?php if ($selectedSchedule !== null): ?>
                    <section class="management-card" id="class-attendance">
                        <div class="management-card-heading"><div><h2><?= escape_html($selectedSchedule['nama_kelas'] . ' · ' . $selectedSchedule['nama_mapel']) ?></h2><p><?= escape_html($selectedSchedule['hari'] . ', ' . $selectedDateObject->format('d/m/Y') . ' · ' . $selectedSchedule['jam_mulai'] . '–' . $selectedSchedule['jam_selesai']) ?> · <?= escape_html($selectedSchedule['nama_tahun'] . ' / ' . $selectedSchedule['semester']) ?></p></div></div>
                        <?php if ($roster === []): ?><p class="management-empty">Tidak ada siswa aktif yang terdaftar pada kelas untuk tanggal ini.</p>
                        <?php else: ?>
                            <form method="post" action="<?= escape_html($baseUrl . '?schedule_id=' . (int) $selectedSchedule['id_jadwal'] . '&date=' . rawurlencode($selectedDate) . '#class-attendance') ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                <input type="hidden" name="operation" value="save_attendance">
                                <input type="hidden" name="id_jadwal" value="<?= (int) $selectedSchedule['id_jadwal'] ?>">
                                <input type="hidden" name="tanggal" value="<?= escape_html($selectedDate) ?>">
                                <div class="management-table-wrap"><table class="management-table">
                                    <thead><tr><th>Siswa</th><th>NIS / NISN</th><th>Status presensi</th><th>Catatan tersimpan</th><th>Aksi</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($roster as $student): ?>
                                        <tr>
                                            <td><strong><?= escape_html($student['nama_lengkap']) ?></strong></td>
                                            <td><?= escape_html(($student['nis'] ?? '—') . ' / ' . $student['nisn']) ?></td>
                                            <td>
                                                <select name="status_siswa[<?= (int) $student['id_siswa'] ?>]" aria-label="<?= escape_html('Status ' . $student['nama_lengkap']) ?>">
                                                    <option value="">Pilih status</option>
                                                    <?php foreach ($allowedStatuses as $status): ?>
                                                        <option value="<?= escape_html($status) ?>"<?= $student['status_presensi'] === $status ? ' selected' : '' ?>><?= escape_html($status) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td><?= $student['status_presensi'] === null ? 'Belum disimpan' : '<span class="management-status active">' . escape_html($student['status_presensi']) . '</span>' ?></td>
                                            <td><button class="management-button small" type="submit" name="simpan_siswa" value="<?= (int) $student['id_siswa'] ?>">Simpan siswa</button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table></div>
                                <div class="management-form">
                                    <div class="management-form-field"><label for="correction-reason">Alasan koreksi</label><textarea id="correction-reason" name="alasan_koreksi" rows="2" maxlength="255" placeholder="Wajib diisi jika mengubah status yang sudah tersimpan"></textarea></div>
                                    <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan seluruh siswa</button></div>
                                </div>
                            </form>
                            <p class="management-empty">Status Izin/Sakit tidak diisi otomatis dari pengajuan. Pengajuan dan hasil verifikasinya tetap tercatat terpisah. Skema presensi kelas tidak memiliki kolom keterangan; alasan perubahan disimpan sebagai log koreksi.</p>
                        <?php endif; ?>
                    </section>

                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Pengajuan izin dan sakit</h2><p>Informasi pengajuan untuk siswa kelas ini pada tanggal yang dipilih. Status presensi tidak diubah otomatis.</p></div></div>
                        <div class="management-table-wrap"><table class="management-table">
                            <thead><tr><th>Siswa</th><th>Jenis</th><th>Rentang tanggal</th><th>Alasan</th><th>Status verifikasi</th></tr></thead>
                            <tbody>
                            <?php if ($leaveRequests === []): ?><tr><td class="management-empty" colspan="5">Tidak ada pengajuan izin atau sakit untuk tanggal ini.</td></tr>
                            <?php else: foreach ($leaveRequests as $request): ?>
                                <tr><td><?= escape_html($request['nama_lengkap']) ?></td><td><?= escape_html($request['jenis_pengajuan']) ?></td><td><?= escape_html($request['tanggal_mulai'] . '–' . $request['tanggal_selesai']) ?></td><td><?= escape_html($request['alasan']) ?></td><td><span class="management-status<?= $request['status_pengajuan'] === 'Disetujui' ? ' active' : ($request['status_pengajuan'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($request['status_pengajuan']) ?></span></td></tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table></div>
                    </section>
                <?php endif; ?>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Riwayat presensi kelas</h2><p>Data dan rekap dibatasi pada jadwal mengajar Anda di tahun ajaran aktif.</p></div></div>
                    <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                        <div class="management-filter-field"><label for="history-date">Tanggal</label><input id="history-date" type="date" name="date" value="<?= escape_html($historyDate) ?>" max="<?= escape_html($today) ?>" required></div>
                        <div class="management-filter-field"><label for="history-class">Kelas</label><select id="history-class" name="id_kelas"><option value="0">Semua kelas</option><?php foreach ($classOptions as $id => $name): ?><option value="<?= (int) $id ?>"<?= $classFilter === (int) $id ? ' selected' : '' ?>><?= escape_html($name) ?></option><?php endforeach; ?></select></div>
                        <div class="management-filter-field"><label for="history-subject">Mata pelajaran</label><select id="history-subject" name="id_mapel"><option value="0">Semua mata pelajaran</option><?php foreach ($subjectOptions as $id => $name): ?><option value="<?= (int) $id ?>"<?= $subjectFilter === (int) $id ? ' selected' : '' ?>><?= escape_html($name) ?></option><?php endforeach; ?></select></div>
                        <button class="management-button" type="submit">Tampilkan riwayat</button>
                    </form>
                    <div class="management-overview management-spaced">
                        <article class="management-overview-card"><span>Hadir</span><strong><?= (int) ($historySummary['hadir'] ?? 0) ?></strong></article>
                        <article class="management-overview-card"><span>Izin</span><strong><?= (int) ($historySummary['izin'] ?? 0) ?></strong></article>
                        <article class="management-overview-card"><span>Sakit</span><strong><?= (int) ($historySummary['sakit'] ?? 0) ?></strong></article>
                        <article class="management-overview-card"><span>Alpa</span><strong><?= (int) ($historySummary['alpa'] ?? 0) ?></strong></article>
                    </div>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Waktu</th><th>Kelas</th><th>Mata pelajaran</th><th>Siswa</th><th>NIS / NISN</th><th>Status</th><th>Dicatat pada</th><th>Aksi</th></tr></thead>
                        <tbody>
                        <?php if ($historyRows === []): ?><tr><td class="management-empty" colspan="8">Belum ada riwayat presensi yang cocok dengan filter.</td></tr>
                        <?php else: foreach ($historyRows as $record): ?>
                            <tr><td><?= escape_html($record['hari'] . ' · ' . $record['jam_mulai'] . '–' . $record['jam_selesai']) ?></td><td><?= escape_html($record['nama_kelas']) ?></td><td><?= escape_html($record['nama_mapel']) ?></td><td><?= escape_html($record['nama_lengkap']) ?></td><td><?= escape_html(($record['nis'] ?? '—') . ' / ' . $record['nisn']) ?></td><td><span class="management-status<?= $record['status'] === 'Hadir' ? ' active' : ($record['status'] === 'Alpa' ? ' inactive' : ' pending') ?>"><?= escape_html($record['status']) ?></span></td><td><?= escape_html($record['waktu_input']) ?> WIB</td><td><a class="management-button small" href="<?= escape_html($baseUrl . '?schedule_id=' . (int) $record['id_jadwal'] . '&date=' . rawurlencode((string) $record['tanggal']) . '#class-attendance') ?>">Koreksi</a></td></tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table></div>
                </section>
            </section>
        </main>
    </div>
</body>
</html>
