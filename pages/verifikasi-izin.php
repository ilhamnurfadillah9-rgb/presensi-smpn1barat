<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/student_leave_requests.php';
require_once dirname(__DIR__) . '/app/leave_verification.php';

$user = require_authentication();
if (!leave_verification_role_allowed($user['role_code'])) {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki kewenangan untuk memverifikasi pengajuan.</p>';
    echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
$employeeId = leave_verification_current_employee($pdo, (int) $user['id_user'], $user['role_code']);
if ($employeeId === null) {
    http_response_code(403);
    exit('Akun petugas tidak terhubung dengan data pegawai aktif.');
}

$baseUrl = app_url('pages/verifikasi-izin.php');
$errorMessage = null;
$noticeMessage = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } else {
        $requestIdValue = $_POST['id_pengajuan'] ?? null;
        $decision = $_POST['keputusan'] ?? null;
        $note = $_POST['catatan_verifikasi'] ?? '';
        if (!is_string($requestIdValue) || !ctype_digit($requestIdValue) || (int) $requestIdValue < 1
            || !is_string($decision) || !is_string($note)) {
            http_response_code(400);
            $errorMessage = 'Data verifikasi tidak valid.';
        } else {
            try {
                $result = leave_verification_process(
                    $pdo,
                    (int) $requestIdValue,
                    $decision,
                    $note,
                    (int) $user['id_user'],
                    $user['role_code'],
                    $employeeId
                );
                $noticeCode = $decision === 'Disetujui' ? 'approved' : 'rejected';
                $query = ['notice' => $noticeCode];
                if ($decision === 'Disetujui') {
                    $query['updated'] = (string) $result['attendance_updated'];
                }
                redirect($baseUrl . '?' . http_build_query($query));
            } catch (RuntimeException $exception) {
                http_response_code(409);
                $errorMessage = $exception->getMessage();
            } catch (PDOException $exception) {
                error_log('Leave verification database error: ' . $exception->getMessage());
                http_response_code(500);
                $errorMessage = 'Verifikasi tidak dapat disimpan karena terjadi kesalahan database.';
            }
        }
    }
}

if (($_GET['notice'] ?? '') === 'approved') {
    $updatedValue = $_GET['updated'] ?? null;
    $updatedCount = is_string($updatedValue) && ctype_digit($updatedValue) ? (int) $updatedValue : 0;
    $noticeMessage = 'Pengajuan disetujui. '
        . $updatedCount . ' catatan presensi kelas yang sudah ada diperbarui; catatan kedatangan tidak diubah.';
} elseif (($_GET['notice'] ?? '') === 'rejected') {
    $noticeMessage = 'Pengajuan ditolak. Status presensi tidak diubah.';
}

$classes = leave_verification_classes($pdo, $user['role_code'], $employeeId);
$classIds = [];
foreach ($classes as $class) {
    $classIds[(int) $class['id_kelas']] = true;
}

$filters = ['tanggal' => '', 'id_kelas' => '', 'jenis' => '', 'status' => ''];
foreach (['tanggal', 'id_kelas', 'jenis', 'status'] as $filterKey) {
    if (isset($_GET[$filterKey]) && !is_string($_GET[$filterKey])) {
        http_response_code(400);
        $errorMessage = 'Nilai filter tidak valid.';
        continue;
    }
    $filters[$filterKey] = is_string($_GET[$filterKey] ?? null) ? trim($_GET[$filterKey]) : '';
}

if ($filters['tanggal'] !== '') {
    $filterDate = DateTimeImmutable::createFromFormat('!Y-m-d', $filters['tanggal']);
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
    $errorMessage = 'Kelas filter tidak tersedia untuk kewenangan akun ini.';
    $filters['id_kelas'] = '';
}
if ($filters['jenis'] !== '' && !in_array($filters['jenis'], ['Izin', 'Sakit'], true)) {
    http_response_code(400);
    $errorMessage = 'Jenis pengajuan pada filter tidak valid.';
    $filters['jenis'] = '';
}
if ($filters['status'] !== ''
    && !in_array($filters['status'], ['Menunggu', 'Disetujui', 'Ditolak'], true)) {
    http_response_code(400);
    $errorMessage = 'Status pada filter tidak valid.';
    $filters['status'] = '';
}

$detail = null;
$verifications = [];
if (isset($_GET['detail'])) {
    $detailValue = $_GET['detail'];
    if (!is_string($detailValue) || !ctype_digit($detailValue) || (int) $detailValue < 1) {
        http_response_code(404);
        $errorMessage = 'Pengajuan tidak ditemukan.';
    } else {
        $scope = leave_verification_scope_sql($user['role_code'], $employeeId);
        $detailQuery = $pdo->prepare(
            'SELECT pi.id_pengajuan, pi.id_siswa, pi.jenis_pengajuan, pi.tanggal_mulai, pi.tanggal_selesai, '
            . 'pi.alasan, pi.bukti_file, pi.status_pengajuan, pi.waktu_pengajuan, s.nama_lengkap, s.nisn, '
            . 'COALESCE((SELECT GROUP_CONCAT(DISTINCT history_class.nama_kelas '
            . 'ORDER BY history_class.nama_kelas SEPARATOR \', \') '
            . 'FROM riwayat_kelas_siswa AS h INNER JOIN kelas AS history_class ON history_class.id_kelas = h.id_kelas '
            . 'WHERE h.id_siswa = pi.id_siswa '
            . 'AND (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= pi.tanggal_selesai) '
            . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= pi.tanggal_mulai)), '
            . '\'Riwayat kelas tidak tersedia\') AS kelas_pengajuan '
            . 'FROM pengajuan_izin AS pi INNER JOIN siswa AS s ON s.id_siswa = pi.id_siswa '
            . 'WHERE pi.id_pengajuan = :request_id AND (' . $scope . ') LIMIT 1'
        );
        $detailParameters = array_merge(
            ['request_id' => (int) $detailValue],
            leave_verification_scope_parameters($user['role_code'], $employeeId)
        );
        $detailQuery->execute($detailParameters);
        $detail = $detailQuery->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($detail === null) {
            http_response_code(404);
            $errorMessage = 'Pengajuan tidak ditemukan atau bukan kewenangan Anda.';
        } else {
            $verificationQuery = $pdo->prepare(
                'SELECT v.keputusan, v.catatan_verifikasi, v.waktu_verifikasi, p.nama_lengkap AS verifikator '
                . 'FROM verifikasi_izin AS v INNER JOIN pegawai AS p ON p.id_pegawai = v.id_verifikator '
                . 'WHERE v.id_pengajuan = :request_id ORDER BY v.waktu_verifikasi DESC, v.id_verifikasi DESC'
            );
            $verificationQuery->execute(['request_id' => (int) $detail['id_pengajuan']]);
            $verifications = $verificationQuery->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

if (isset($_GET['download'])) {
    $downloadValue = $_GET['download'];
    if (!is_string($downloadValue) || !ctype_digit($downloadValue) || (int) $downloadValue < 1) {
        http_response_code(404);
        exit('Berkas tidak ditemukan.');
    }
    $scope = leave_verification_scope_sql($user['role_code'], $employeeId);
    $fileQuery = $pdo->prepare(
        'SELECT pi.bukti_file FROM pengajuan_izin AS pi '
        . 'INNER JOIN siswa AS s ON s.id_siswa = pi.id_siswa '
        . 'WHERE pi.id_pengajuan = :request_id AND (' . $scope . ') LIMIT 1'
    );
    $fileParameters = array_merge(
        ['request_id' => (int) $downloadValue],
        leave_verification_scope_parameters($user['role_code'], $employeeId)
    );
    $fileQuery->execute($fileParameters);
    $storedPath = $fileQuery->fetchColumn();
    $filePath = is_string($storedPath) ? student_leave_proof_absolute_path($storedPath) : null;
    if ($filePath === null) {
        http_response_code(404);
        exit('Berkas lampiran tidak ditemukan atau sudah tidak tersedia di penyimpanan server.');
    }

    $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="bukti-pengajuan.' . $extension . '"');
    header('Content-Length: ' . (string) filesize($filePath));
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox');
    readfile($filePath);
    exit;
}

$scope = leave_verification_scope_sql($user['role_code'], $employeeId);
$conditions = ['(' . $scope . ')'];
$parameters = leave_verification_scope_parameters($user['role_code'], $employeeId);
if ($filters['tanggal'] !== '') {
    $conditions[] = 'pi.tanggal_mulai <= :filter_date_end AND pi.tanggal_selesai >= :filter_date_start';
    $parameters['filter_date_end'] = $filters['tanggal'];
    $parameters['filter_date_start'] = $filters['tanggal'];
}
if ($filters['id_kelas'] !== '') {
    $conditions[] = 'EXISTS ('
        . 'SELECT 1 FROM riwayat_kelas_siswa AS class_history '
        . 'WHERE class_history.id_siswa = pi.id_siswa '
        . 'AND class_history.id_kelas = :filter_class_id '
        . 'AND (class_history.tanggal_mulai IS NULL OR class_history.tanggal_mulai <= pi.tanggal_selesai) '
        . 'AND (class_history.tanggal_selesai IS NULL OR class_history.tanggal_selesai >= pi.tanggal_mulai)'
        . ')';
    $parameters['filter_class_id'] = (int) $filters['id_kelas'];
}
if ($filters['jenis'] !== '') {
    $conditions[] = 'pi.jenis_pengajuan = :filter_kind';
    $parameters['filter_kind'] = $filters['jenis'];
}
if ($filters['status'] !== '') {
    $conditions[] = 'pi.status_pengajuan = :filter_status';
    $parameters['filter_status'] = $filters['status'];
}
$requestQuery = $pdo->prepare(
    'SELECT pi.id_pengajuan, pi.jenis_pengajuan, pi.tanggal_mulai, pi.tanggal_selesai, pi.alasan, '
    . 'pi.bukti_file, pi.status_pengajuan, pi.waktu_pengajuan, s.nama_lengkap, s.nisn, '
    . 'COALESCE((SELECT GROUP_CONCAT(DISTINCT history_class.nama_kelas '
    . 'ORDER BY history_class.nama_kelas SEPARATOR \', \') '
    . 'FROM riwayat_kelas_siswa AS h INNER JOIN kelas AS history_class ON history_class.id_kelas = h.id_kelas '
    . 'WHERE h.id_siswa = pi.id_siswa '
    . 'AND (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= pi.tanggal_selesai) '
    . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= pi.tanggal_mulai)), '
    . '\'Riwayat kelas tidak tersedia\') AS kelas_pengajuan, '
    . 'verifier.nama_lengkap AS nama_verifikator, verification.waktu_verifikasi '
    . 'FROM pengajuan_izin AS pi INNER JOIN siswa AS s ON s.id_siswa = pi.id_siswa '
    . 'LEFT JOIN verifikasi_izin AS verification ON verification.id_pengajuan = pi.id_pengajuan '
    . 'LEFT JOIN pegawai AS verifier ON verifier.id_pegawai = verification.id_verifikator '
    . 'WHERE ' . implode(' AND ', $conditions) . ' '
    . "ORDER BY CASE WHEN pi.status_pengajuan = 'Menunggu' THEN 0 ELSE 1 END, "
    . 'pi.waktu_pengajuan DESC, pi.id_pengajuan DESC'
);
$requestQuery->execute($parameters);
$requests = $requestQuery->fetchAll(PDO::FETCH_ASSOC);
$pendingCount = count(array_filter(
    $requests,
    static fn (array $request): bool => $request['status_pengajuan'] === 'Menunggu'
));
$processedCount = count($requests) - $pendingCount;
$homeUrl = role_home_url($user['role_code']) ?? app_url('login.php');

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Verifikasi Izin dan Sakit | SMPN 1 Barat</title>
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
            <nav class="dashboard-navigation" aria-label="Navigasi petugas">
                <a class="dashboard-nav-link" href="<?= escape_html($homeUrl) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Dashboard</span></a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Verifikasi Izin dan Sakit</span></a>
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
                    <h1>Verifikasi Izin dan Sakit</h1>
                    <p class="operator-current-date"><?= escape_html($user['role_name']) ?><?= $user['role_code'] === 'wali_kelas' ? ' · hanya kelas perwalian Anda' : ' · seluruh pengajuan siswa' ?></p>
                </div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><strong><?= escape_html($user['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>
                <div class="management-overview">
                    <article class="management-overview-card"><span>Menunggu verifikasi</span><strong><?= $pendingCount ?></strong></article>
                    <article class="management-overview-card"><span>Sudah diproses</span><strong><?= $processedCount ?></strong></article>
                </div>

                <?php if ($detail !== null): ?>
                    <section class="management-card management-spaced">
                        <div class="management-card-heading">
                            <div><h2>Detail pengajuan #<?= (int) $detail['id_pengajuan'] ?></h2><p><?= escape_html($detail['jenis_pengajuan'] . ' · ' . $detail['tanggal_mulai'] . ' sampai ' . $detail['tanggal_selesai']) ?></p></div>
                            <a class="management-button small" href="<?= escape_html($baseUrl) ?>">Kembali ke daftar</a>
                        </div>
                        <dl class="management-detail-grid">
                            <div class="management-detail-item"><dt>Siswa</dt><dd><?= escape_html($detail['nama_lengkap']) ?> · NISN <?= escape_html($detail['nisn']) ?></dd></div>
                            <div class="management-detail-item"><dt>Kelas pada periode</dt><dd><?= escape_html($detail['kelas_pengajuan']) ?></dd></div>
                            <div class="management-detail-item"><dt>Status</dt><dd><span class="management-status<?= $detail['status_pengajuan'] === 'Disetujui' ? ' active' : ($detail['status_pengajuan'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($detail['status_pengajuan']) ?></span></dd></div>
                            <div class="management-detail-item"><dt>Waktu pengajuan</dt><dd><?= escape_html($detail['waktu_pengajuan']) ?> WIB</dd></div>
                            <div class="management-detail-item"><dt>Alasan</dt><dd><?= nl2br(escape_html($detail['alasan'])) ?></dd></div>
                            <div class="management-detail-item"><dt>Dokumen pendukung</dt><dd><?php if (is_string($detail['bukti_file']) && $detail['bukti_file'] !== ''): ?><?php if (student_leave_proof_is_available($detail['bukti_file'])): ?><a class="management-button small" href="<?= escape_html($baseUrl . '?download=' . (int) $detail['id_pengajuan']) ?>">Unduh dokumen</a><?php else: ?><span class="management-status inactive">Berkas tidak tersedia di server</span><?php endif; ?><?php else: ?>Tidak ada dokumen dilampirkan<?php endif; ?></dd></div>
                        </dl>
                        <?php if ($detail['status_pengajuan'] === 'Menunggu'): ?>
                            <form class="management-form management-spaced" method="post" action="<?= escape_html($baseUrl) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                <input type="hidden" name="id_pengajuan" value="<?= (int) $detail['id_pengajuan'] ?>">
                                <div class="management-form-field"><label for="verification-note">Catatan verifikasi atau alasan penolakan</label><textarea id="verification-note" name="catatan_verifikasi" rows="3" maxlength="255" placeholder="Wajib diisi jika pengajuan ditolak"></textarea></div>
                                <div class="management-form-actions">
                                    <button class="management-button primary" type="submit" name="keputusan" value="Disetujui">Setujui</button>
                                    <button class="management-button danger" type="submit" name="keputusan" value="Ditolak">Tolak</button>
                                </div>
                            </form>
                        <?php endif; ?>
                        <?php if ($detail['status_pengajuan'] === 'Disetujui'): ?><p class="management-alert info">Persetujuan memperbarui status hanya pada catatan presensi kelas yang sudah ada di dalam periode pengajuan. Catatan kedatangan tetap disimpan apa adanya karena status tabel kedatangan hanya mendukung Hadir/Terlambat.</p><?php endif; ?>
                        <div class="management-table-wrap management-spaced"><table class="management-table">
                            <thead><tr><th>Waktu verifikasi</th><th>Petugas</th><th>Keputusan</th><th>Catatan</th></tr></thead>
                            <tbody>
                            <?php if ($verifications === []): ?><tr><td class="management-empty" colspan="4">Belum ada proses verifikasi.</td></tr>
                            <?php else: foreach ($verifications as $verification): ?>
                                <tr><td><?= escape_html($verification['waktu_verifikasi']) ?> WIB</td><td><?= escape_html($verification['verifikator']) ?></td><td><?= escape_html($verification['keputusan']) ?></td><td><?= escape_html($verification['catatan_verifikasi'] ?? '—') ?></td></tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table></div>
                    </section>
                <?php endif; ?>

                <section class="management-card<?= $detail !== null ? '' : ' management-spaced' ?>">
                    <div class="management-card-heading"><div><h2>Daftar pengajuan</h2><p>Pengajuan Menunggu ditampilkan lebih dahulu. Dokumen hanya tersedia bagi petugas yang berwenang.</p></div></div>
                    <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                        <div class="management-filter-field"><label for="filter-date">Tanggal dalam periode</label><input id="filter-date" type="date" name="tanggal" value="<?= escape_html($filters['tanggal']) ?>"></div>
                        <div class="management-filter-field"><label for="filter-class">Kelas</label><select id="filter-class" name="id_kelas"><option value="">Semua kelas</option><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"<?= (string) $class['id_kelas'] === $filters['id_kelas'] ? ' selected' : '' ?>><?= escape_html($class['nama_kelas']) ?></option><?php endforeach; ?></select></div>
                        <div class="management-filter-field"><label for="filter-kind">Jenis</label><select id="filter-kind" name="jenis"><option value="">Semua jenis</option><option value="Izin"<?= $filters['jenis'] === 'Izin' ? ' selected' : '' ?>>Izin</option><option value="Sakit"<?= $filters['jenis'] === 'Sakit' ? ' selected' : '' ?>>Sakit</option></select></div>
                        <div class="management-filter-field"><label for="filter-status">Status</label><select id="filter-status" name="status"><option value="">Semua status</option><?php foreach (['Menunggu', 'Disetujui', 'Ditolak'] as $status): ?><option value="<?= escape_html($status) ?>"<?= $filters['status'] === $status ? ' selected' : '' ?>><?= escape_html($status) ?></option><?php endforeach; ?></select></div>
                        <button class="management-button primary" type="submit">Terapkan filter</button>
                        <a class="management-button" href="<?= escape_html($baseUrl) ?>">Reset</a>
                    </form>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Siswa dan kelas</th><th>Jenis</th><th>Periode</th><th>Alasan</th><th>Dokumen</th><th>Status dan verifikasi</th><th>Tindakan</th></tr></thead>
                        <tbody>
                        <?php if ($requests === []): ?><tr><td class="management-empty" colspan="7">Tidak ada pengajuan yang cocok dengan filter dan kewenangan Anda.</td></tr>
                        <?php else: foreach ($requests as $request): ?>
                            <tr>
                                <td><strong><?= escape_html($request['nama_lengkap']) ?></strong><small><?= escape_html($request['kelas_pengajuan'] . ' · NISN ' . $request['nisn']) ?></small></td>
                                <td><?= escape_html($request['jenis_pengajuan']) ?></td>
                                <td><?= escape_html($request['tanggal_mulai'] . '–' . $request['tanggal_selesai']) ?></td>
                                <td><?= escape_html($request['alasan']) ?></td>
                                <td><?php if (is_string($request['bukti_file']) && $request['bukti_file'] !== ''): ?><?php if (student_leave_proof_is_available($request['bukti_file'])): ?><a href="<?= escape_html($baseUrl . '?download=' . (int) $request['id_pengajuan']) ?>">Unduh</a><?php else: ?><span class="management-status inactive">Tidak tersedia</span><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                                <td><span class="management-status<?= $request['status_pengajuan'] === 'Disetujui' ? ' active' : ($request['status_pengajuan'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($request['status_pengajuan']) ?></span><?php if (is_string($request['nama_verifikator'])): ?><small><?= escape_html($request['nama_verifikator'] . ' · ' . $request['waktu_verifikasi']) ?> WIB</small><?php endif; ?></td>
                                <td><a class="management-button small" href="<?= escape_html($baseUrl . '?detail=' . (int) $request['id_pengajuan']) ?>">Detail<?= $request['status_pengajuan'] === 'Menunggu' ? ' / Verifikasi' : '' ?></a></td>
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
