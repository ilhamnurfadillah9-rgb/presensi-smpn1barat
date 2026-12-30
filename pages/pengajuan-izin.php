<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/student_leave_requests.php';

$user = require_authentication();
if ($user['role_code'] !== 'siswa') {
    http_response_code(403);
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Akses ditolak</title>';
    echo '<p>Akun ini tidak memiliki akses ke pengajuan izin dan sakit.</p>';
    echo '<p><a href="' . escape_html(role_home_url($user['role_code']) ?? app_url('login.php')) . '">Kembali</a></p></html>';
    exit;
}

$pdo = database_connection();
$baseUrl = app_url('pages/pengajuan-izin.php');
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
$student = $studentQuery->fetch(PDO::FETCH_ASSOC);
$errorMessage = null;
$noticeMessage = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } elseif (!is_array($student)) {
        http_response_code(403);
        $errorMessage = 'Data siswa tidak terhubung dengan akun ini.';
    } else {
        try {
            $kind = $_POST['jenis_pengajuan'] ?? null;
            $startDate = $_POST['tanggal_mulai'] ?? null;
            $endDate = $_POST['tanggal_selesai'] ?? null;
            $reason = $_POST['alasan'] ?? null;
            if (!is_string($kind) || !is_string($startDate) || !is_string($endDate) || !is_string($reason)) {
                throw new RuntimeException('Lengkapi jenis, tanggal, dan alasan pengajuan.');
            }

            $upload = $_FILES['bukti_file'] ?? null;
            if ($upload !== null && !is_array($upload)) {
                throw new RuntimeException('Berkas pendukung tidak valid.');
            }
            student_leave_create(
                $pdo,
                (int) $user['id_user'],
                $kind,
                $startDate,
                $endDate,
                $reason,
                $upload
            );
            redirect($baseUrl . '?notice=submitted');
        } catch (RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log('Student leave request database error: ' . $exception->getMessage());
            http_response_code(500);
            $errorMessage = 'Pengajuan tidak dapat disimpan karena terjadi kesalahan database.';
        }
    }
}

if (($_GET['notice'] ?? '') === 'submitted') {
    $noticeMessage = 'Pengajuan berhasil dikirim dan menunggu verifikasi petugas.';
}

$detail = null;
$verifications = [];
if (is_array($student) && isset($_GET['detail']) && is_string($_GET['detail'])) {
    if (ctype_digit($_GET['detail']) && (int) $_GET['detail'] > 0) {
        $detailQuery = $pdo->prepare(
            'SELECT id_pengajuan, jenis_pengajuan, '
            . "DATE_FORMAT(tanggal_mulai, '%d/%m/%Y') AS tanggal_mulai, "
            . "DATE_FORMAT(tanggal_selesai, '%d/%m/%Y') AS tanggal_selesai, "
            . 'alasan, bukti_file, status_pengajuan, '
            . "DATE_FORMAT(waktu_pengajuan, '%d/%m/%Y %H:%i') AS waktu_pengajuan "
            . 'FROM pengajuan_izin WHERE id_pengajuan = :request_id AND id_siswa = :student_id LIMIT 1'
        );
        $detailQuery->execute([
            'request_id' => (int) $_GET['detail'],
            'student_id' => (int) $student['id_siswa'],
        ]);
        $detail = $detailQuery->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($detail === null) {
            http_response_code(404);
            $errorMessage = 'Detail pengajuan tidak ditemukan.';
        } else {
            $verificationQuery = $pdo->prepare(
                'SELECT v.keputusan, v.catatan_verifikasi, '
                . "DATE_FORMAT(v.waktu_verifikasi, '%d/%m/%Y %H:%i') AS waktu_verifikasi, "
                . 'p.nama_lengkap AS verifikator '
                . 'FROM verifikasi_izin AS v INNER JOIN pegawai AS p ON p.id_pegawai = v.id_verifikator '
                . 'WHERE v.id_pengajuan = :request_id ORDER BY v.waktu_verifikasi DESC, v.id_verifikasi DESC'
            );
            $verificationQuery->execute(['request_id' => (int) $detail['id_pengajuan']]);
            $verifications = $verificationQuery->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        http_response_code(404);
        $errorMessage = 'Detail pengajuan tidak ditemukan.';
    }
}

if (is_array($student) && isset($_GET['download']) && is_string($_GET['download'])) {
    if (!ctype_digit($_GET['download']) || (int) $_GET['download'] < 1) {
        http_response_code(404);
        exit('Berkas tidak ditemukan.');
    }

    $fileQuery = $pdo->prepare(
        'SELECT bukti_file FROM pengajuan_izin '
        . 'WHERE id_pengajuan = :request_id AND id_siswa = :student_id LIMIT 1'
    );
    $fileQuery->execute([
        'request_id' => (int) $_GET['download'],
        'student_id' => (int) $student['id_siswa'],
    ]);
    $storedPath = $fileQuery->fetchColumn();
    $filePath = is_string($storedPath) ? student_leave_proof_absolute_path($storedPath) : null;
    if ($filePath === null) {
        http_response_code(404);
        exit('Berkas lampiran tidak ditemukan atau sudah tidak tersedia di penyimpanan server.');
    }

    $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
    $fileTypes = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
    ];
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="bukti-pengajuan.' . $extension . '"');
    header('Content-Length: ' . (string) filesize($filePath));
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox');
    readfile($filePath);
    exit;
}

$requests = [];
if (is_array($student)) {
    $requestsQuery = $pdo->prepare(
        'SELECT id_pengajuan, jenis_pengajuan, '
        . "DATE_FORMAT(tanggal_mulai, '%d/%m/%Y') AS tanggal_mulai, "
        . "DATE_FORMAT(tanggal_selesai, '%d/%m/%Y') AS tanggal_selesai, "
        . 'alasan, bukti_file, status_pengajuan, '
        . "DATE_FORMAT(waktu_pengajuan, '%d/%m/%Y %H:%i') AS waktu_pengajuan "
        . 'FROM pengajuan_izin WHERE id_siswa = :student_id '
        . 'ORDER BY waktu_pengajuan DESC, id_pengajuan DESC'
    );
    $requestsQuery->execute(['student_id' => (int) $student['id_siswa']]);
    $requests = $requestsQuery->fetchAll(PDO::FETCH_ASSOC);
}

$homeUrl = role_home_url('siswa') ?? app_url('login.php');
$studentCanSubmit = is_array($student)
    && $student['status_siswa'] === 'Aktif'
    && (int) $student['is_active'] === 1;
$uploadAllowed = student_leave_upload_allowed();
$uploadNotice = student_leave_upload_notice();

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Pengajuan Izin dan Sakit | SMPN 1 Barat</title>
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
            <nav class="dashboard-navigation" aria-label="Navigasi siswa">
                <a class="dashboard-nav-link" href="<?= escape_html($homeUrl) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Dashboard</span></a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Pengajuan Izin dan Sakit</span></a>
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
                    <h1>Pengajuan Izin dan Sakit</h1>
                    <p class="operator-current-date"><?= is_array($student) ? escape_html($student['nama_lengkap'] . ' · ' . ($student['nama_kelas'] ?? 'Kelas belum terhubung')) : 'Data siswa belum terhubung' ?></p>
                </div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span><strong><?= escape_html($user['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>

                <?php if ($detail !== null): ?>
                    <section class="management-card">
                        <div class="management-card-heading">
                            <div><h2>Detail pengajuan #<?= (int) $detail['id_pengajuan'] ?></h2><p><?= escape_html($detail['jenis_pengajuan'] . ' · ' . $detail['tanggal_mulai'] . '–' . $detail['tanggal_selesai']) ?></p></div>
                            <a class="management-button small" href="<?= escape_html($baseUrl) ?>">Kembali ke riwayat</a>
                        </div>
                        <dl class="management-detail-grid">
                            <div class="management-detail-item"><dt>Status</dt><dd><span class="management-status<?= $detail['status_pengajuan'] === 'Disetujui' ? ' active' : ($detail['status_pengajuan'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($detail['status_pengajuan']) ?></span></dd></div>
                            <div class="management-detail-item"><dt>Waktu pengajuan</dt><dd><?= escape_html($detail['waktu_pengajuan']) ?> WIB</dd></div>
                            <div class="management-detail-item"><dt>Alasan</dt><dd><?= nl2br(escape_html($detail['alasan'])) ?></dd></div>
                            <div class="management-detail-item"><dt>Berkas pendukung</dt><dd><?php if (is_string($detail['bukti_file']) && $detail['bukti_file'] !== ''): ?><?php if (student_leave_proof_is_available($detail['bukti_file'])): ?><a class="management-button small" href="<?= escape_html($baseUrl . '?download=' . (int) $detail['id_pengajuan']) ?>">Unduh berkas</a><?php else: ?><span class="management-status inactive">Berkas tidak tersedia di server</span><?php endif; ?><?php else: ?>Tidak ada berkas dilampirkan<?php endif; ?></dd></div>
                        </dl>
                        <div class="management-table-wrap management-spaced"><table class="management-table">
                            <thead><tr><th>Waktu verifikasi</th><th>Petugas</th><th>Keputusan</th><th>Catatan</th></tr></thead>
                            <tbody>
                            <?php if ($verifications === []): ?><tr><td class="management-empty" colspan="4">Belum ada proses verifikasi.</td></tr>
                            <?php else: foreach ($verifications as $verification): ?>
                                <tr><td><?= escape_html($verification['waktu_verifikasi']) ?> WIB</td><td><?= escape_html($verification['verifikator']) ?></td><td><?= escape_html($verification['keputusan']) ?></td><td><?= escape_html($verification['catatan_verifikasi'] ?? '—') ?></td></tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table></div>
                        <?php if ($detail['status_pengajuan'] === 'Menunggu'): ?><p class="management-empty">Pengajuan menunggu verifikasi dan tidak dapat diubah. Skema status saat ini tidak menyediakan status pembatalan; hubungi petugas jika pengajuan perlu dibatalkan.</p><?php endif; ?>
                    </section>
                <?php endif; ?>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Buat pengajuan</h2><p>Pengajuan hanya dibuat untuk akun siswa yang sedang login dan akan berstatus Menunggu verifikasi.</p></div></div>
                    <?php if (!$studentCanSubmit): ?>
                        <p class="management-empty">Data siswa atau akun tidak aktif. Pengajuan baru tidak dapat dibuat.</p>
                    <?php else: ?>
                        <form class="management-form" action="<?= escape_html($baseUrl) ?>" method="post" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                            <div class="management-form-field"><label for="request-kind">Jenis pengajuan</label><select id="request-kind" name="jenis_pengajuan" required><option value="">Pilih jenis</option><option value="Izin"<?= ($_POST['jenis_pengajuan'] ?? '') === 'Izin' ? ' selected' : '' ?>>Izin</option><option value="Sakit"<?= ($_POST['jenis_pengajuan'] ?? '') === 'Sakit' ? ' selected' : '' ?>>Sakit</option></select></div>
                            <div class="management-form-field"><label for="request-start">Tanggal mulai</label><input id="request-start" name="tanggal_mulai" type="date" value="<?= escape_html(is_string($_POST['tanggal_mulai'] ?? null) ? $_POST['tanggal_mulai'] : '') ?>" required></div>
                            <div class="management-form-field"><label for="request-end">Tanggal selesai</label><input id="request-end" name="tanggal_selesai" type="date" value="<?= escape_html(is_string($_POST['tanggal_selesai'] ?? null) ? $_POST['tanggal_selesai'] : '') ?>" required></div>
                            <div class="management-form-field"><label for="request-reason">Alasan atau keterangan</label><textarea id="request-reason" name="alasan" rows="4" maxlength="2000" required><?= escape_html(is_string($_POST['alasan'] ?? null) ? $_POST['alasan'] : '') ?></textarea></div>
                            <div class="management-form-field"><label for="request-proof">Berkas pendukung (opsional)</label><input id="request-proof" name="bukti_file" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"<?= $uploadAllowed ? '' : ' disabled' ?>><small><?= escape_html($uploadNotice ?? 'PDF, JPG/JPEG, atau PNG; maksimal 5 MB. Berkas disimpan di luar document root.') ?></small></div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit">Kirim pengajuan</button></div>
                        </form>
                    <?php endif; ?>
                </section>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Riwayat pengajuan</h2><p>Hanya pengajuan yang terhubung dengan akun siswa ini.</p></div></div>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Jenis</th><th>Tanggal</th><th>Alasan</th><th>Waktu pengajuan</th><th>Status</th><th>Berkas</th><th>Detail</th></tr></thead>
                        <tbody>
                        <?php if ($requests === []): ?><tr><td class="management-empty" colspan="7">Belum ada pengajuan izin atau sakit.</td></tr>
                        <?php else: foreach ($requests as $request): ?>
                            <tr>
                                <td><?= escape_html($request['jenis_pengajuan']) ?></td>
                                <td><?= escape_html($request['tanggal_mulai'] . '–' . $request['tanggal_selesai']) ?></td>
                                <td><?= escape_html($request['alasan']) ?></td>
                                <td><?= escape_html($request['waktu_pengajuan']) ?> WIB</td>
                                <td><span class="management-status<?= $request['status_pengajuan'] === 'Disetujui' ? ' active' : ($request['status_pengajuan'] === 'Menunggu' ? ' pending' : ' inactive') ?>"><?= escape_html($request['status_pengajuan']) ?></span></td>
                                <td><?php if (is_string($request['bukti_file']) && $request['bukti_file'] !== ''): ?><?php if (student_leave_proof_is_available($request['bukti_file'])): ?><a href="<?= escape_html($baseUrl . '?download=' . (int) $request['id_pengajuan']) ?>">Unduh</a><?php else: ?><span class="management-status inactive">Tidak tersedia</span><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                                <td><a class="management-button small" href="<?= escape_html($baseUrl . '?detail=' . (int) $request['id_pengajuan']) ?>">Lihat detail</a></td>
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
