<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/qr_tokens.php';

$operator = require_role('operator');
$pdo = database_connection();

function operator_qr_post_id(string $key, string $label, bool $allowEmpty = false): ?int
{
    $value = $_POST[$key] ?? null;
    if ($allowEmpty && ($value === null || $value === '0' || $value === '')) {
        return null;
    }
    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    return (int) $value;
}

function operator_qr_redirect(string $notice, array $parameters = []): never
{
    $query = array_merge(['notice' => $notice], $parameters);
    redirect(app_url('pages/operator-qr.php') . '?' . http_build_query($query));
}

$errorMessage = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } else {
        try {
            $operation = $_POST['operation'] ?? null;
            if (!is_string($operation) || !in_array($operation, ['issue', 'rotate', 'generate_missing'], true)) {
                throw new RuntimeException('Operasi QR Code tidak valid.');
            }

            if ($operation === 'generate_missing') {
                $classId = operator_qr_post_id('id_kelas', 'Kelas', true);
                if ($classId !== null) {
                    $classExists = $pdo->prepare('SELECT 1 FROM kelas WHERE id_kelas = :id');
                    $classExists->execute(['id' => $classId]);
                    if ($classExists->fetchColumn() === false) {
                        throw new RuntimeException('Kelas tidak ditemukan.');
                    }
                }

                $pdo->beginTransaction();
                try {
                    $studentSql = 'SELECT s.id_siswa FROM siswa AS s';
                    $studentParameters = [];
                    if ($classId !== null) {
                        $studentSql .= ' WHERE s.id_kelas = :class_id';
                        $studentParameters['class_id'] = $classId;
                    }
                    $studentSql .= ' ORDER BY s.id_siswa FOR UPDATE';
                    $studentQuery = $pdo->prepare($studentSql);
                    $studentQuery->execute($studentParameters);

                    $tokenQuery = $pdo->prepare('SELECT id_qr, is_aktif FROM qr_tokens WHERE id_siswa = :student_id FOR UPDATE');
                    $activateToken = $pdo->prepare(
                        'UPDATE qr_tokens SET token_kode = :token, is_aktif = 1 WHERE id_qr = :id'
                    );
                    foreach ($studentQuery->fetchAll(PDO::FETCH_COLUMN) as $studentId) {
                        $tokenQuery->execute(['student_id' => (int) $studentId]);
                        $existing = $tokenQuery->fetch();
                        if (is_array($existing) && (int) $existing['is_aktif'] === 1) {
                            continue;
                        }

                        if (is_array($existing)) {
                            $activateToken->execute([
                                'token' => qr_token_generate_value(),
                                'id' => (int) $existing['id_qr'],
                            ]);
                        } else {
                            qr_token_insert($pdo, (int) $studentId);
                        }
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                operator_qr_redirect('missing-generated');
            }

            $studentId = operator_qr_post_id('id_siswa', 'Siswa');
            $pdo->beginTransaction();
            try {
                $studentQuery = $pdo->prepare('SELECT id_siswa FROM siswa WHERE id_siswa = :id FOR UPDATE');
                $studentQuery->execute(['id' => $studentId]);
                if ($studentQuery->fetchColumn() === false) {
                    throw new RuntimeException('Data siswa tidak ditemukan.');
                }

                $existingQuery = $pdo->prepare(
                    'SELECT id_qr, is_aktif FROM qr_tokens WHERE id_siswa = :student_id FOR UPDATE'
                );
                $existingQuery->execute(['student_id' => $studentId]);
                $existing = $existingQuery->fetch();
                if ($operation === 'issue' && is_array($existing) && (int) $existing['is_aktif'] === 1) {
                    throw new RuntimeException('Siswa sudah memiliki QR aktif. Gunakan Perbarui QR untuk mengganti token.');
                }

                if (is_array($existing)) {
                    $update = $pdo->prepare(
                        'UPDATE qr_tokens SET token_kode = :token, is_aktif = 1 WHERE id_qr = :id'
                    );
                    $update->execute([
                        'token' => qr_token_generate_value(),
                        'id' => (int) $existing['id_qr'],
                    ]);
                } else {
                    qr_token_insert($pdo, $studentId);
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }

            operator_qr_redirect($operation === 'issue' ? 'issued' : 'rotated', ['view' => $studentId]);
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $exception->getCode() === '23000') {
                $errorMessage = 'QR Code tidak dapat disimpan karena token atau relasi bertentangan dengan data yang ada.';
            } else {
                error_log('Operator QR management database error: ' . $exception->getMessage());
                http_response_code(500);
                $errorMessage = 'QR Code tidak dapat diperbarui karena terjadi kesalahan database.';
            }
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMessage = $exception->getMessage();
        }
    }
}

$search = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$classFilter = isset($_GET['class']) && is_string($_GET['class']) && ctype_digit($_GET['class'])
    ? (int) $_GET['class']
    : 0;
$classes = $pdo->query(
    'SELECT k.id_kelas, k.nama_kelas, k.tingkat, ta.nama_tahun, ta.semester '
    . 'FROM kelas AS k INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
    . 'ORDER BY ta.nama_tahun DESC, k.tingkat, k.nama_kelas'
)->fetchAll();
$classIds = array_map(static fn(array $class): int => (int) $class['id_kelas'], $classes);
if ($classFilter !== 0 && !in_array($classFilter, $classIds, true)) {
    $classFilter = 0;
}

$studentsQuery = $pdo->prepare(
    'SELECT s.id_siswa, s.nis, s.nisn, s.nama_lengkap, s.status_siswa, u.username, u.is_active AS akun_aktif, '
    . 'k.id_kelas, k.nama_kelas, ta.nama_tahun, ta.semester, qt.id_qr, qt.is_aktif AS qr_aktif, qt.created_at AS qr_dibuat '
    . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
    . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
    . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
    . 'LEFT JOIN qr_tokens AS qt ON qt.id_siswa = s.id_siswa '
    . 'WHERE (:class_empty = 0 OR s.id_kelas = :class_id) '
    . 'AND (:search_empty = \'\' OR s.nama_lengkap LIKE :name_search OR s.nis LIKE :nis_search '
    . 'OR s.nisn LIKE :nisn_search OR k.nama_kelas LIKE :class_search) '
    . 'ORDER BY k.tingkat, k.nama_kelas, s.nama_lengkap'
);
$searchPattern = '%' . $search . '%';
$studentsQuery->execute([
    'class_empty' => $classFilter,
    'class_id' => $classFilter,
    'search_empty' => $search,
    'name_search' => $searchPattern,
    'nis_search' => $searchPattern,
    'nisn_search' => $searchPattern,
    'class_search' => $searchPattern,
]);
$students = $studentsQuery->fetchAll();

$selectedStudentId = isset($_GET['view']) && is_string($_GET['view']) && ctype_digit($_GET['view'])
    ? (int) $_GET['view']
    : 0;
$selectedStudent = null;
if ($selectedStudentId > 0) {
    $studentDetail = $pdo->prepare(
        'SELECT s.id_siswa, s.nis, s.nisn, s.nama_lengkap, s.status_siswa, k.nama_kelas, '
        . 'ta.nama_tahun, ta.semester, qt.token_kode, qt.is_aktif '
        . 'FROM siswa AS s INNER JOIN qr_tokens AS qt ON qt.id_siswa = s.id_siswa '
        . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'WHERE s.id_siswa = :id AND qt.is_aktif = 1 LIMIT 1'
    );
    $studentDetail->execute(['id' => $selectedStudentId]);
    $selectedStudent = $studentDetail->fetch() ?: null;
    if ($selectedStudent === null) {
        http_response_code(404);
        $errorMessage = 'QR aktif untuk siswa tersebut tidak ditemukan.';
    }
}

$totals = $pdo->query(
    'SELECT COUNT(DISTINCT s.id_siswa) AS total, '
    . 'COUNT(DISTINCT CASE WHEN qt.is_aktif = 1 THEN s.id_siswa END) AS active, '
    . 'COUNT(DISTINCT CASE WHEN qt.id_qr IS NULL OR qt.is_aktif = 0 THEN s.id_siswa END) AS missing '
    . 'FROM siswa AS s LEFT JOIN qr_tokens AS qt ON qt.id_siswa = s.id_siswa'
)->fetch() ?: ['total' => 0, 'active' => 0, 'missing' => 0];
$notices = [
    'issued' => 'QR Code berhasil dibuat dan diaktifkan.',
    'rotated' => 'QR Code berhasil diperbarui. Token sebelumnya tidak lagi aktif.',
    'missing-generated' => 'Pembuatan QR untuk siswa yang belum memiliki QR aktif selesai.',
];
$notice = $_GET['notice'] ?? '';
$noticeMessage = is_string($notice) ? ($notices[$notice] ?? null) : null;
$baseUrl = app_url('pages/operator-qr.php');
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Pengelolaan QR Code Siswa | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
    <script src="<?= escape_html(app_url('assets/js/operator-users.js')) ?>" defer></script>
    <script src="<?= escape_html(app_url('assets/js/qrcode-generator.js')) ?>" defer></script>
    <script src="<?= escape_html(app_url('assets/js/qr-codes.js')) ?>" defer></script>
</head>
<body class="dashboard-page">
    <div class="dashboard-shell operator-dashboard-shell" id="dashboard-shell">
        <aside class="dashboard-sidebar" id="dashboard-sidebar">
            <a class="dashboard-brand" href="<?= escape_html(role_home_url('operator') ?? app_url('login.php')) ?>">
                <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="44" height="56">
                <span><strong>SMPN 1 BARAT</strong><small>Portal Presensi</small></span>
            </a>
            <button class="dashboard-sidebar-collapse" type="button" aria-label="Ciutkan navigasi" aria-expanded="true"><span aria-hidden="true">‹</span></button>
            <div class="sidebar-section-label">MENU UTAMA</div>
            <nav class="dashboard-navigation" aria-label="Navigasi Operator">
                <a class="dashboard-nav-link" href="<?= escape_html(role_home_url('operator') ?? app_url('login.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Dashboard</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-users.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Manajemen Pengguna</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-classes.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Manajemen Kelas</span></a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>QR Code Siswa</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kedatangan</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kepulangan</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-schedule.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Mata Pelajaran &amp; Jadwal</span></a>
            </nav>
            <div class="dashboard-sidebar-bottom">
                <div class="dashboard-account"><span class="account-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($operator['username'], 0, 1))) ?></span><span class="account-copy"><strong><?= escape_html($operator['username']) ?></strong><small><?= escape_html($operator['role_name']) ?></small></span></div>
                <form action="<?= escape_html(app_url('logout.php')) ?>" method="post"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><button class="sidebar-logout" type="submit"><span aria-hidden="true">↗</span>Keluar dari akun</button></form>
            </div>
        </aside>
        <main class="dashboard-main">
            <header class="dashboard-topbar">
                <button class="dashboard-menu-toggle" type="button" aria-label="Buka navigasi" aria-expanded="false" aria-controls="dashboard-sidebar"><span></span><span></span><span></span></button>
                <div class="dashboard-heading"><h1>Pengelolaan QR Code Siswa</h1><p class="operator-current-date">Buat, tampilkan, perbarui, dan cetak QR untuk identifikasi presensi siswa.</p></div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($operator['username'], 0, 1))) ?></span><strong><?= escape_html($operator['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <div class="management-overview">
                    <article class="management-overview-card"><span>Jumlah siswa</span><strong><?= (int) $totals['total'] ?></strong></article>
                    <article class="management-overview-card"><span>QR aktif</span><strong><?= (int) $totals['active'] ?></strong></article>
                    <article class="management-overview-card"><span>Belum aktif</span><strong><?= (int) $totals['missing'] ?></strong></article>
                </div>
                <div class="management-alert info">QR berisi token acak 256-bit saja, bukan NIS, NISN, nama, atau data pribadi. Memperbarui QR mengganti token lama.</div>
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Buat QR untuk siswa yang belum memiliki QR aktif</h2><p>Bisa dijalankan untuk seluruh siswa atau dibatasi pada satu kelas.</p></div></div>
                    <form class="management-filter-form" method="post" action="<?= escape_html($baseUrl) ?>" data-confirm="Buat QR untuk semua siswa yang belum memiliki QR aktif pada cakupan pilihan ini?">
                        <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                        <input type="hidden" name="operation" value="generate_missing">
                        <div class="management-filter-field"><label for="generate-class">Kelas</label><select id="generate-class" name="id_kelas"><option value="0">Semua kelas</option><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"><?= escape_html($class['nama_kelas'] . ' · ' . $class['nama_tahun'] . ' ' . $class['semester']) ?></option><?php endforeach; ?></select></div>
                        <button class="management-button primary" type="submit">Buat QR yang belum aktif</button>
                    </form>
                </section>

                <?php if (is_array($selectedStudent)): ?>
                    <section class="management-card qr-detail-card">
                        <div class="management-card-heading"><div><h2>QR Code siswa</h2><p><?= escape_html($selectedStudent['nama_lengkap'] . ' · ' . $selectedStudent['nama_kelas']) ?></p></div><a class="management-action-link" href="<?= escape_html($baseUrl) ?>">Tutup detail</a></div>
                        <div class="qr-detail-layout">
                            <div class="qr-code qr-admin-code" data-qr-value="<?= escape_html($selectedStudent['token_kode']) ?>" role="img" aria-label="QR Code untuk <?= escape_html($selectedStudent['nama_lengkap']) ?>"></div>
                            <dl class="management-detail-grid qr-student-details">
                                <div class="management-detail-item"><dt>Nama</dt><dd><?= escape_html($selectedStudent['nama_lengkap']) ?></dd></div>
                                <div class="management-detail-item"><dt>Kelas</dt><dd><?= escape_html($selectedStudent['nama_kelas'] . ' · ' . $selectedStudent['nama_tahun'] . ' ' . $selectedStudent['semester']) ?></dd></div>
                                <div class="management-detail-item"><dt>Status QR</dt><dd><span class="management-status active">Aktif</span></dd></div>
                                <div class="management-detail-item"><dt>Identitas pada QR</dt><dd>Token acak saja; tidak berisi data pribadi.</dd></div>
                            </dl>
                            <div class="management-form-actions qr-detail-actions">
                                <a class="management-button" href="<?= escape_html(app_url('pages/operator-qr-print.php?student_id=' . (int) $selectedStudent['id_siswa'])) ?>">Cetak QR</a>
                                <form method="post" action="<?= escape_html($baseUrl) ?>" data-confirm="Perbarui QR ini? Token lama akan langsung tidak berlaku.">
                                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="rotate"><input type="hidden" name="id_siswa" value="<?= (int) $selectedStudent['id_siswa'] ?>">
                                    <button class="management-button primary" type="submit">Perbarui QR</button>
                                </form>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="management-card">
                    <div class="management-card-heading"><div><h2>Daftar QR siswa</h2><p>Cari berdasarkan nama, NIS, NISN, atau nama kelas.</p></div><?php if ($classFilter > 0): ?><a class="management-button" href="<?= escape_html(app_url('pages/operator-qr-print.php?class_id=' . $classFilter)) ?>">Cetak QR satu kelas</a><?php endif; ?></div>
                    <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                        <div class="management-filter-field search-field"><label for="qr-search">Pencarian</label><input id="qr-search" name="q" type="search" value="<?= escape_html($search) ?>" placeholder="Nama, NIS, NISN, atau kelas"></div>
                        <div class="management-filter-field"><label for="qr-class-filter">Kelas</label><select id="qr-class-filter" name="class"><option value="0">Semua kelas</option><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"<?= (int) $class['id_kelas'] === $classFilter ? ' selected' : '' ?>><?= escape_html($class['nama_kelas'] . ' · ' . $class['nama_tahun']) ?></option><?php endforeach; ?></select></div>
                        <button class="management-button" type="submit">Cari</button>
                    </form>
                    <div class="management-table-wrap"><table class="management-table">
                        <thead><tr><th>Siswa</th><th>Kelas</th><th>Status QR</th><th>Status akun</th><th>Tindakan</th></tr></thead>
                        <tbody>
                        <?php if ($students === []): ?><tr><td class="management-empty" colspan="5">Tidak ada siswa yang cocok dengan pencarian.</td></tr>
                        <?php else: foreach ($students as $student): ?>
                            <?php $qrActive = isset($student['id_qr']) && (int) $student['qr_aktif'] === 1; ?>
                            <tr>
                                <td><strong><?= escape_html($student['nama_lengkap']) ?></strong><small><?= escape_html('NISN ' . $student['nisn'] . ($student['nis'] !== null ? ' · NIS ' . $student['nis'] : '')) ?></small></td>
                                <td><?= escape_html($student['nama_kelas']) ?><small><?= escape_html($student['nama_tahun'] . ' · ' . $student['semester']) ?></small></td>
                                <td><span class="management-status<?= $qrActive ? ' active' : ' inactive' ?>"><?= $qrActive ? 'Aktif' : (isset($student['id_qr']) ? 'Nonaktif' : 'Belum dibuat') ?></span></td>
                                <td><span class="management-status<?= (int) $student['akun_aktif'] === 1 && $student['status_siswa'] === 'Aktif' ? ' active' : ' inactive' ?>"><?= (int) $student['akun_aktif'] === 1 ? escape_html($student['status_siswa']) : 'Akun nonaktif' ?></span></td>
                                <td><div class="management-actions">
                                    <?php if ($qrActive): ?>
                                        <a class="management-action-link" href="<?= escape_html($baseUrl . '?view=' . (int) $student['id_siswa']) ?>">Lihat</a>
                                        <a class="management-action-link" href="<?= escape_html(app_url('pages/operator-qr-print.php?student_id=' . (int) $student['id_siswa'])) ?>">Cetak</a>
                                        <form method="post" action="<?= escape_html($baseUrl) ?>" data-confirm="Perbarui QR untuk <?= escape_html($student['nama_lengkap']) ?>? Token lama tidak lagi berlaku.">
                                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="rotate"><input type="hidden" name="id_siswa" value="<?= (int) $student['id_siswa'] ?>">
                                            <button class="management-action-link" type="submit">Perbarui</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" action="<?= escape_html($baseUrl) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="issue"><input type="hidden" name="id_siswa" value="<?= (int) $student['id_siswa'] ?>">
                                            <button class="management-action-link" type="submit"><?= isset($student['id_qr']) ? 'Aktifkan QR baru' : 'Buat QR' ?></button>
                                        </form>
                                    <?php endif; ?>
                                </div></td>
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
