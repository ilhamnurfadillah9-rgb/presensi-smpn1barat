<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/early_departure_requests.php';

$user = require_authentication();
$studentMode = $user['role_code'] === 'siswa';
$staffMode = in_array($user['role_code'], ['operator', 'guru_piket'], true);
if (!$studentMode && !$staffMode) {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki akses ke pengajuan kepulangan awal.</p>';
    echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
$jakarta = new DateTimeZone('Asia/Jakarta');
$now = new DateTimeImmutable('now', $jakarta);
$today = $now->format('Y-m-d');
$baseUrl = app_url('pages/kepulangan-awal.php');
$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');
$student = null;
$studentId = null;
$employeeId = null;

if ($studentMode) {
    $studentQuery = $pdo->prepare(
        'SELECT s.id_siswa, s.nama_lengkap, s.nisn, s.status_siswa, u.is_active, k.nama_kelas '
        . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'LEFT JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . 'WHERE s.id_user = :user_id AND r.kode_role = :student_role LIMIT 1'
    );
    $studentQuery->execute([
        'user_id' => (int) $user['id_user'],
        'student_role' => 'siswa',
    ]);
    $student = $studentQuery->fetch(PDO::FETCH_ASSOC) ?: null;
    $studentId = is_array($student) ? (int) $student['id_siswa'] : null;
} else {
    $employeeQuery = $pdo->prepare(
        'SELECT p.id_pegawai FROM users AS u '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'INNER JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'WHERE u.id_user = :user_id AND u.is_active = 1 AND r.kode_role = :role_code LIMIT 1'
    );
    $employeeQuery->execute([
        'user_id' => (int) $user['id_user'],
        'role_code' => $user['role_code'],
    ]);
    $employeeValue = $employeeQuery->fetchColumn();
    $employeeId = $employeeValue === false ? null : (int) $employeeValue;
    if ($employeeId === null) {
        http_response_code(403);
        exit('Akun petugas tidak terhubung dengan data pegawai aktif.');
    }
}

$errorMessage = null;
$noticeMessage = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } else {
        try {
            $operation = $_POST['operation'] ?? null;
            if ($studentMode && $operation === 'submit_request') {
                $requestDate = $_POST['tanggal'] ?? null;
                $estimatedTime = $_POST['perkiraan_waktu_pulang'] ?? null;
                $reason = $_POST['alasan'] ?? null;
                if (!is_string($requestDate) || !is_string($estimatedTime) || !is_string($reason)) {
                    throw new RuntimeException('Lengkapi tanggal, perkiraan waktu pulang, dan alasan.');
                }
                early_departure_create(
                    $pdo,
                    (int) $user['id_user'],
                    $requestDate,
                    $estimatedTime,
                    $reason,
                    $now
                );
                redirect($baseUrl . '?notice=submitted');
            }

            if ($staffMode && $operation === 'decide_request') {
                $requestIdValue = $_POST['id_pulang_awal'] ?? null;
                $decision = $_POST['keputusan'] ?? null;
                $note = $_POST['catatan_persetujuan'] ?? '';
                if (!is_string($requestIdValue) || !ctype_digit($requestIdValue) || (int) $requestIdValue < 1
                    || !is_string($decision) || !is_string($note) || $employeeId === null) {
                    throw new RuntimeException('Data keputusan kepulangan awal tidak valid.');
                }
                early_departure_decide(
                    $pdo,
                    (int) $requestIdValue,
                    $decision,
                    $note,
                    (int) $user['id_user'],
                    $user['role_code'],
                    $employeeId,
                    $now
                );
                redirect(
                    $baseUrl . '?' . http_build_query([
                        'notice' => $decision === 'Disetujui' ? 'approved' : 'rejected',
                        'detail' => (int) $requestIdValue,
                    ])
                );
            }

            throw new RuntimeException('Operasi pengajuan kepulangan awal tidak valid.');
        } catch (RuntimeException $exception) {
            http_response_code(409);
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Early departure request database error: ' . $exception->getMessage());
            http_response_code(500);
            $errorMessage = 'Pengajuan kepulangan awal tidak dapat disimpan karena terjadi kesalahan database.';
        }
    }
}

$notice = $_GET['notice'] ?? '';
if ($notice === 'submitted') {
    $noticeMessage = 'Pengajuan kepulangan awal berhasil dikirim dan menunggu persetujuan petugas.';
} elseif ($notice === 'approved') {
    $noticeMessage = 'Pengajuan kepulangan awal disetujui. Waktu kepulangan aktual akan tercatat saat siswa benar-benar meninggalkan sekolah.';
} elseif ($notice === 'rejected') {
    $noticeMessage = 'Pengajuan kepulangan awal ditolak.';
}

$requests = [];
$detail = null;
$classes = [];
$filters = ['tanggal' => '', 'id_kelas' => '', 'status' => ''];
if ($studentMode && $studentId !== null) {
    $studentRequestsQuery = $pdo->prepare(
        'SELECT ka.id_pulang_awal, ka.tanggal, '
        . "TIME_FORMAT(ka.perkiraan_waktu_pulang, '%H:%i') AS perkiraan_waktu_pulang, "
        . 'ka.alasan, ka.status, '
        . "DATE_FORMAT(ka.waktu_pengajuan, '%d/%m/%Y %H:%i') AS waktu_pengajuan, "
        . "DATE_FORMAT(ka.waktu_persetujuan, '%d/%m/%Y %H:%i') AS waktu_persetujuan, "
        . 'ka.catatan_persetujuan, approver.nama_lengkap AS nama_penyetuju, '
        . "TIME_FORMAT(departure.waktu_kejadian, '%H:%i:%s') AS waktu_aktual, departure.jenis_pulang "
        . 'FROM kepulangan_awal AS ka '
        . 'LEFT JOIN pegawai AS approver ON approver.id_pegawai = ka.id_penyetuju '
        . 'LEFT JOIN presensi_kepulangan AS departure ON departure.id_kepulangan = ka.id_kepulangan '
        . 'WHERE ka.id_siswa = :student_id '
        . 'ORDER BY ka.tanggal DESC, ka.waktu_pengajuan DESC, ka.id_pulang_awal DESC'
    );
    $studentRequestsQuery->execute(['student_id' => $studentId]);
    $requests = $studentRequestsQuery->fetchAll(PDO::FETCH_ASSOC);
} elseif ($staffMode) {
    $classes = $pdo->query(
        'SELECT id_kelas, nama_kelas FROM kelas ORDER BY tingkat, nama_kelas'
    )->fetchAll(PDO::FETCH_ASSOC);
    $classIds = [];
    foreach ($classes as $class) {
        $classIds[(int) $class['id_kelas']] = true;
    }

    foreach (['tanggal', 'id_kelas', 'status'] as $filterKey) {
        if (isset($_GET[$filterKey]) && !is_string($_GET[$filterKey])) {
            http_response_code(400);
            $errorMessage = 'Nilai filter tidak valid.';
            continue;
        }
        $filters[$filterKey] = is_string($_GET[$filterKey] ?? null) ? trim($_GET[$filterKey]) : '';
    }
    if ($filters['tanggal'] !== '') {
        $filterDate = DateTimeImmutable::createFromFormat('!Y-m-d', $filters['tanggal'], $jakarta);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if ($filterDate === false
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $filterDate->format('Y-m-d') !== $filters['tanggal']) {
            http_response_code(400);
            $errorMessage = 'Tanggal filter tidak valid.';
            $filters['tanggal'] = '';
        }
    }
    if ($filters['id_kelas'] !== ''
        && (!ctype_digit($filters['id_kelas']) || !isset($classIds[(int) $filters['id_kelas']]))) {
        http_response_code(400);
        $errorMessage = 'Kelas filter tidak tersedia.';
        $filters['id_kelas'] = '';
    }
    if ($filters['status'] !== ''
        && !in_array($filters['status'], ['Menunggu', 'Disetujui', 'Ditolak'], true)) {
        http_response_code(400);
        $errorMessage = 'Status filter tidak valid.';
        $filters['status'] = '';
    }

    $conditions = [];
    $parameters = [];
    if ($filters['tanggal'] !== '') {
        $conditions[] = 'ka.tanggal = :filter_date';
        $parameters['filter_date'] = $filters['tanggal'];
    }
    if ($filters['id_kelas'] !== '') {
        $conditions[] = 'COALESCE(('
            . 'SELECT history.id_kelas FROM riwayat_kelas_siswa AS history '
            . 'WHERE history.id_siswa = s.id_siswa '
            . 'AND (history.tanggal_mulai IS NULL OR history.tanggal_mulai <= ka.tanggal) '
            . 'AND (history.tanggal_selesai IS NULL OR history.tanggal_selesai >= ka.tanggal) '
            . "ORDER BY COALESCE(history.tanggal_mulai, '1000-01-01') DESC, history.id_riwayat DESC LIMIT 1"
            . '), s.id_kelas) = :filter_class';
        $parameters['filter_class'] = (int) $filters['id_kelas'];
    }
    if ($filters['status'] !== '') {
        $conditions[] = 'ka.status = :filter_status';
        $parameters['filter_status'] = $filters['status'];
    }

    $requestSelect =
        'SELECT ka.id_pulang_awal, ka.id_siswa, ka.tanggal, '
        . "TIME_FORMAT(ka.perkiraan_waktu_pulang, '%H:%i') AS perkiraan_waktu_pulang, "
        . 'ka.alasan, ka.status, '
        . 'ka.id_kepulangan, '
        . "DATE_FORMAT(ka.waktu_pengajuan, '%d/%m/%Y %H:%i') AS waktu_pengajuan, "
        . "DATE_FORMAT(ka.waktu_persetujuan, '%d/%m/%Y %H:%i') AS waktu_persetujuan, "
        . 'ka.catatan_persetujuan, s.nama_lengkap, s.nisn, '
        . 'COALESCE(history_class.nama_kelas, current_class.nama_kelas, \'Kelas belum terhubung\') AS nama_kelas, '
        . 'approver.nama_lengkap AS nama_penyetuju, '
        . "TIME_FORMAT(departure.waktu_kejadian, '%H:%i:%s') AS waktu_aktual, departure.jenis_pulang "
        . 'FROM kepulangan_awal AS ka INNER JOIN siswa AS s ON s.id_siswa = ka.id_siswa '
        . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_riwayat = ('
        . 'SELECT history.id_riwayat FROM riwayat_kelas_siswa AS history '
        . 'WHERE history.id_siswa = s.id_siswa '
        . 'AND (history.tanggal_mulai IS NULL OR history.tanggal_mulai <= ka.tanggal) '
        . 'AND (history.tanggal_selesai IS NULL OR history.tanggal_selesai >= ka.tanggal) '
        . "ORDER BY COALESCE(history.tanggal_mulai, '1000-01-01') DESC, history.id_riwayat DESC LIMIT 1) "
        . 'LEFT JOIN kelas AS history_class ON history_class.id_kelas = h.id_kelas '
        . 'LEFT JOIN kelas AS current_class ON current_class.id_kelas = s.id_kelas '
        . 'LEFT JOIN pegawai AS approver ON approver.id_pegawai = ka.id_penyetuju '
        . 'LEFT JOIN presensi_kepulangan AS departure ON departure.id_kepulangan = ka.id_kepulangan ';

    $listSql = $requestSelect;
    if ($conditions !== []) {
        $listSql .= 'WHERE ' . implode(' AND ', $conditions) . ' ';
    }
    $listSql .= "ORDER BY CASE WHEN ka.status = 'Menunggu' THEN 0 ELSE 1 END, "
        . 'ka.tanggal DESC, ka.waktu_pengajuan DESC, ka.id_pulang_awal DESC';
    $listQuery = $pdo->prepare($listSql);
    $listQuery->execute($parameters);
    $requests = $listQuery->fetchAll(PDO::FETCH_ASSOC);

    if (isset($_GET['detail'])) {
        $detailValue = $_GET['detail'];
        if (!is_string($detailValue) || !ctype_digit($detailValue) || (int) $detailValue < 1) {
            http_response_code(404);
            $errorMessage = 'Pengajuan kepulangan awal tidak ditemukan.';
        } else {
            $detailQuery = $pdo->prepare($requestSelect . 'WHERE ka.id_pulang_awal = :request_id LIMIT 1');
            $detailQuery->execute(['request_id' => (int) $detailValue]);
            $detail = $detailQuery->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($detail === null) {
                http_response_code(404);
                $errorMessage = 'Pengajuan kepulangan awal tidak ditemukan.';
            }
        }
    }
}

$studentCanSubmit = $studentMode && is_array($student)
    && $student['status_siswa'] === 'Aktif'
    && (int) $student['is_active'] === 1;
$statusCounts = ['Menunggu' => 0, 'Disetujui' => 0, 'Ditolak' => 0];
foreach ($requests as $request) {
    $statusCounts[$request['status']] = ($statusCounts[$request['status']] ?? 0) + 1;
}
$homeLabel = $studentMode ? 'Pengajuan Kepulangan Awal' : 'Pengelolaan Kepulangan Awal';
$filterQuery = array_filter($filters, static fn (string $value): bool => $value !== '');
$homeUrlForRole = role_home_url($user['role_code']) ?? app_url('login.php');

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title><?= escape_html($homeLabel) ?> | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
</head>
<body class="dashboard-page">
    <div class="dashboard-shell<?= $user['role_code'] === 'operator' ? ' operator-dashboard-shell' : '' ?>" id="dashboard-shell">
        <aside class="dashboard-sidebar" id="dashboard-sidebar">
            <a class="dashboard-brand" href="<?= escape_html($homeUrlForRole) ?>">
                <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="44" height="56">
                <span><strong>SMPN 1 BARAT</strong><small>Portal Presensi</small></span>
            </a>
            <div class="sidebar-section-label">MENU UTAMA</div>
            <nav class="dashboard-navigation" aria-label="Navigasi kepulangan awal">
                <a class="dashboard-nav-link" href="<?= escape_html($homeUrlForRole) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Dashboard</span></a>
                <?php if ($studentMode): ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/pengajuan-izin.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Pengajuan Izin dan Sakit</span></a>
                <?php else: ?>
                    <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kepulangan</span></a>
                    <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Kepulangan Awal</span></a>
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
                    <h1><?= escape_html($homeLabel) ?></h1>
                    <p class="operator-current-date"><?= $studentMode && is_array($student) ? escape_html($student['nama_lengkap'] . ' · ' . ($student['nama_kelas'] ?? 'Kelas belum terhubung')) : escape_html($user['role_name']) ?></p>
                </div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><strong><?= escape_html($user['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>

                <?php if ($studentMode): ?>
                    <?php if (!$studentCanSubmit): ?><div class="management-alert info" role="status">Akun atau data siswa tidak aktif. Anda tetap dapat melihat riwayat, tetapi tidak dapat mengirim pengajuan baru.</div><?php endif; ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Buat pengajuan</h2><p>Perkiraan waktu tidak menggantikan waktu kepulangan aktual yang akan dicatat petugas.</p></div></div>
                        <?php if ($studentCanSubmit): ?>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                <input type="hidden" name="operation" value="submit_request">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="early-date">Tanggal kepulangan</label><input id="early-date" name="tanggal" type="date" min="<?= escape_html($today) ?>" value="<?= escape_html(is_string($_POST['tanggal'] ?? null) ? $_POST['tanggal'] : $today) ?>" required></div>
                                    <div class="management-form-field"><label for="early-estimated-time">Perkiraan waktu pulang</label><input id="early-estimated-time" name="perkiraan_waktu_pulang" type="time" value="<?= escape_html(is_string($_POST['perkiraan_waktu_pulang'] ?? null) ? $_POST['perkiraan_waktu_pulang'] : '') ?>" required></div>
                                    <div class="management-form-field full-width"><label for="early-reason">Alasan kepulangan awal</label><textarea id="early-reason" name="alasan" rows="4" maxlength="2000" required><?= escape_html(is_string($_POST['alasan'] ?? null) ? $_POST['alasan'] : '') ?></textarea></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Kirim pengajuan</button></div>
                            </form>
                        <?php endif; ?>
                    </section>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Riwayat pengajuan</h2><p>Riwayat ini hanya menampilkan pengajuan milik akun siswa yang sedang login.</p></div></div>
                        <div class="management-table-wrap"><table class="management-table">
                            <thead><tr><th>Tanggal dan perkiraan</th><th>Alasan</th><th>Status dan keputusan</th><th>Kepulangan aktual</th><th>Waktu pengajuan</th></tr></thead>
                            <tbody>
                            <?php if ($requests === []): ?><tr><td class="management-empty" colspan="5">Belum ada pengajuan kepulangan awal.</td></tr>
                            <?php else: foreach ($requests as $request): ?>
                                <tr>
                                    <td><strong><?= escape_html($request['tanggal']) ?></strong><small>Perkiraan <?= escape_html($request['perkiraan_waktu_pulang'] ?? 'tidak tersedia (pengajuan lama)') ?></small></td>
                                    <td><?= escape_html($request['alasan']) ?></td>
                                    <td><span class="management-status<?= $request['status'] === 'Disetujui' ? ' active' : ($request['status'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($request['status']) ?></span><?php if (is_string($request['nama_penyetuju'])): ?><small><?= escape_html($request['nama_penyetuju'] . ' · ' . ($request['waktu_persetujuan'] ?? '')) ?></small><?php endif; ?><?php if (is_string($request['catatan_persetujuan']) && $request['catatan_persetujuan'] !== ''): ?><small><?= escape_html($request['catatan_persetujuan']) ?></small><?php endif; ?></td>
                                    <td><?php if (is_string($request['waktu_aktual'])): ?><strong><?= escape_html($request['waktu_aktual']) ?> WIB</strong><small><?= escape_html($request['jenis_pulang'] ?? 'Lebih Awal') ?></small><?php else: ?>Belum tercatat<?php endif; ?></td>
                                    <td><?= escape_html($request['waktu_pengajuan']) ?> WIB</td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table></div>
                    </section>
                <?php else: ?>
                    <div class="management-overview">
                        <?php foreach ($statusCounts as $status => $count): ?>
                            <article class="management-overview-card"><span><?= escape_html($status) ?></span><strong><?= $count ?></strong></article>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($detail !== null): ?>
                        <section class="management-card">
                            <div class="management-card-heading"><div><h2>Detail pengajuan #<?= (int) $detail['id_pulang_awal'] ?></h2><p><?= escape_html($detail['nama_lengkap'] . ' · ' . $detail['nama_kelas'] . ' · NISN ' . $detail['nisn']) ?></p></div><a class="management-button small" href="<?= escape_html($baseUrl . ($filterQuery === [] ? '' : '?' . http_build_query($filterQuery))) ?>">Kembali ke daftar</a></div>
                            <dl class="management-detail-grid">
                                <div class="management-detail-item"><dt>Status</dt><dd><span class="management-status<?= $detail['status'] === 'Disetujui' ? ' active' : ($detail['status'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($detail['status']) ?></span></dd></div>
                                <div class="management-detail-item"><dt>Tanggal</dt><dd><?= escape_html($detail['tanggal']) ?></dd></div>
                                <div class="management-detail-item"><dt>Perkiraan pulang</dt><dd><?= escape_html($detail['perkiraan_waktu_pulang'] ?? 'Tidak tersedia untuk pengajuan lama') ?></dd></div>
                                <div class="management-detail-item"><dt>Waktu pengajuan</dt><dd><?= escape_html($detail['waktu_pengajuan']) ?> WIB</dd></div>
                                <div class="management-detail-item"><dt>Alasan siswa</dt><dd><?= nl2br(escape_html($detail['alasan'])) ?></dd></div>
                                <div class="management-detail-item"><dt>Petugas dan waktu keputusan</dt><dd><?= escape_html(($detail['nama_penyetuju'] ?? 'Belum diproses') . (is_string($detail['waktu_persetujuan']) ? ' · ' . $detail['waktu_persetujuan'] . ' WIB' : '')) ?></dd></div>
                                <?php if (is_string($detail['catatan_persetujuan']) && $detail['catatan_persetujuan'] !== ''): ?><div class="management-detail-item"><dt>Catatan keputusan</dt><dd><?= escape_html($detail['catatan_persetujuan']) ?></dd></div><?php endif; ?>
                                <div class="management-detail-item"><dt>Kepulangan aktual</dt><dd><?php if (is_string($detail['waktu_aktual'])): ?><?= escape_html($detail['waktu_aktual']) ?> WIB · <?= escape_html($detail['jenis_pulang'] ?? '') ?><?php else: ?>Belum tercatat<?php endif; ?></dd></div>
                            </dl>
                            <?php if ($detail['status'] === 'Menunggu'): ?>
                                <form class="management-form management-spaced" method="post" action="<?= escape_html($baseUrl . '?' . http_build_query(array_merge(['detail' => (int) $detail['id_pulang_awal']], $filterQuery))) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                    <input type="hidden" name="operation" value="decide_request">
                                    <input type="hidden" name="id_pulang_awal" value="<?= (int) $detail['id_pulang_awal'] ?>">
                                    <div class="management-form-field"><label for="decision-note">Catatan keputusan atau alasan penolakan</label><textarea id="decision-note" name="catatan_persetujuan" rows="3" maxlength="255" placeholder="Wajib diisi jika pengajuan ditolak"></textarea></div>
                                    <div class="management-form-actions">
                                        <button class="management-button primary" type="submit" name="keputusan" value="Disetujui">Setujui</button>
                                        <button class="management-button danger" type="submit" name="keputusan" value="Ditolak">Tolak</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Daftar pengajuan kepulangan awal</h2><p>Pengajuan Menunggu ditampilkan lebih dahulu; kepulangan aktual hanya muncul setelah petugas mencatat keberangkatan.</p></div></div>
                        <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                            <div class="management-filter-field"><label for="early-filter-date">Tanggal</label><input id="early-filter-date" type="date" name="tanggal" value="<?= escape_html($filters['tanggal']) ?>"></div>
                            <div class="management-filter-field"><label for="early-filter-class">Kelas</label><select id="early-filter-class" name="id_kelas"><option value="">Semua kelas</option><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"<?= (string) $class['id_kelas'] === $filters['id_kelas'] ? ' selected' : '' ?>><?= escape_html($class['nama_kelas']) ?></option><?php endforeach; ?></select></div>
                            <div class="management-filter-field"><label for="early-filter-status">Status</label><select id="early-filter-status" name="status"><option value="">Semua status</option><?php foreach (['Menunggu', 'Disetujui', 'Ditolak'] as $status): ?><option value="<?= escape_html($status) ?>"<?= $filters['status'] === $status ? ' selected' : '' ?>><?= escape_html($status) ?></option><?php endforeach; ?></select></div>
                            <button class="management-button primary" type="submit">Terapkan filter</button><a class="management-button" href="<?= escape_html($baseUrl) ?>">Reset</a>
                        </form>
                        <div class="management-table-wrap"><table class="management-table">
                            <thead><tr><th>Siswa dan kelas</th><th>Tanggal / perkiraan</th><th>Alasan</th><th>Status dan petugas</th><th>Waktu pengajuan</th><th>Kepulangan aktual</th><th>Tindakan</th></tr></thead>
                            <tbody>
                            <?php if ($requests === []): ?><tr><td class="management-empty" colspan="7">Tidak ada pengajuan yang sesuai dengan filter.</td></tr>
                            <?php else: foreach ($requests as $request): ?>
                                <tr>
                                    <td><strong><?= escape_html($request['nama_lengkap']) ?></strong><small><?= escape_html($request['nama_kelas'] . ' · NISN ' . $request['nisn']) ?></small></td>
                                    <td><strong><?= escape_html($request['tanggal']) ?></strong><small>Perkiraan <?= escape_html($request['perkiraan_waktu_pulang'] ?? '—') ?></small></td>
                                    <td><?= escape_html($request['alasan']) ?></td>
                                    <td><span class="management-status<?= $request['status'] === 'Disetujui' ? ' active' : ($request['status'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($request['status']) ?></span><?php if (is_string($request['nama_penyetuju'])): ?><small><?= escape_html($request['nama_penyetuju'] . ' · ' . ($request['waktu_persetujuan'] ?? '')) ?> WIB</small><?php endif; ?><?php if (is_string($request['catatan_persetujuan']) && $request['catatan_persetujuan'] !== ''): ?><small><?= escape_html($request['catatan_persetujuan']) ?></small><?php endif; ?></td>
                                    <td><?= escape_html($request['waktu_pengajuan']) ?> WIB</td>
                                    <td><?php if (is_string($request['waktu_aktual'])): ?><?= escape_html($request['waktu_aktual']) ?> WIB · <?= escape_html($request['jenis_pulang'] ?? '') ?><?php else: ?>Belum tercatat<?php endif; ?></td>
                                    <td><a class="management-button small" href="<?= escape_html($baseUrl . '?' . http_build_query(array_merge(['detail' => (int) $request['id_pulang_awal']], $filterQuery))) ?>"><?= $request['status'] === 'Menunggu' ? 'Tinjau' : 'Riwayat' ?></a></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table></div>
                    </section>
                <?php endif; ?>
            </section>
        </main>
    </div>
</body>
</html>
