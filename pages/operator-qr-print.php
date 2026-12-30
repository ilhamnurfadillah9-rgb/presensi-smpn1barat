<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';

$operator = require_role('operator');
$pdo = database_connection();

$studentId = isset($_GET['student_id']) && is_string($_GET['student_id']) && ctype_digit($_GET['student_id'])
    ? (int) $_GET['student_id']
    : 0;
$classId = isset($_GET['class_id']) && is_string($_GET['class_id']) && ctype_digit($_GET['class_id'])
    ? (int) $_GET['class_id']
    : 0;
if (($studentId > 0) === ($classId > 0)) {
    http_response_code(400);
    exit('Pilih satu siswa atau satu kelas untuk mencetak QR Code.');
}

$pageTitle = 'Cetak QR Code Siswa';
$classLabel = null;
$students = [];
$missingCount = 0;

$baseQuery =
    'SELECT s.id_siswa, s.nisn, s.nis, s.nama_lengkap, k.nama_kelas, ta.nama_tahun, ta.semester, '
    . 'qt.token_kode FROM siswa AS s '
    . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
    . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
    . 'INNER JOIN qr_tokens AS qt ON qt.id_siswa = s.id_siswa AND qt.is_aktif = 1 ';

if ($studentId > 0) {
    $query = $pdo->prepare($baseQuery . 'WHERE s.id_siswa = :id LIMIT 1');
    $query->execute(['id' => $studentId]);
    $student = $query->fetch();
    if (!is_array($student)) {
        http_response_code(404);
        exit('QR aktif untuk siswa tersebut tidak ditemukan.');
    }
    $students = [$student];
    $pageTitle = 'Cetak QR Code · ' . $student['nama_lengkap'];
} else {
    $classQuery = $pdo->prepare(
        'SELECT k.id_kelas, k.nama_kelas, ta.nama_tahun, ta.semester '
        . 'FROM kelas AS k INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'WHERE k.id_kelas = :id LIMIT 1'
    );
    $classQuery->execute(['id' => $classId]);
    $class = $classQuery->fetch();
    if (!is_array($class)) {
        http_response_code(404);
        exit('Kelas tidak ditemukan.');
    }
    $classLabel = $class['nama_kelas'] . ' · ' . $class['nama_tahun'] . ' ' . $class['semester'];
    $pageTitle .= ' · ' . $classLabel;

    $query = $pdo->prepare(
        $baseQuery . 'WHERE s.id_kelas = :class_id ORDER BY s.nama_lengkap'
    );
    $query->execute(['class_id' => $classId]);
    $students = $query->fetchAll();

    $missing = $pdo->prepare(
        'SELECT COUNT(*) FROM siswa AS s LEFT JOIN qr_tokens AS qt ON qt.id_siswa = s.id_siswa AND qt.is_aktif = 1 '
        . 'WHERE s.id_kelas = :class_id AND qt.id_qr IS NULL'
    );
    $missing->execute(['class_id' => $classId]);
    $missingCount = (int) $missing->fetchColumn();
}

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= escape_html($pageTitle) ?></title>
    <link rel="stylesheet" href="<?= escape_html(asset_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(asset_url('assets/js/qrcode-generator.js')) ?>" defer></script>
    <script src="<?= escape_html(asset_url('assets/js/qr-codes.js')) ?>" defer></script>
</head>
<body class="qr-print-page">
    <header class="qr-print-toolbar">
        <div><strong><?= escape_html($pageTitle) ?></strong><span>Token QR tidak menyimpan data pribadi siswa.</span></div>
        <button class="management-button primary" type="button" data-print-qr>Cetak</button>
    </header>
    <?php if ($missingCount > 0): ?>
        <p class="qr-print-notice"><?= $missingCount ?> siswa di kelas ini belum memiliki QR aktif dan tidak disertakan. Buat QR dari menu Pengelolaan QR Code terlebih dahulu.</p>
    <?php endif; ?>
    <?php if ($students === []): ?>
        <p class="qr-print-notice">Tidak ada QR aktif yang dapat dicetak.</p>
    <?php else: ?>
        <main class="qr-print-grid">
            <?php foreach ($students as $student): ?>
                <article class="qr-print-card">
                    <div class="qr-code qr-print-code" data-qr-value="<?= escape_html($student['token_kode']) ?>" role="img" aria-label="QR Code untuk <?= escape_html($student['nama_lengkap']) ?>"></div>
                    <div class="qr-print-identity">
                        <strong><?= escape_html($student['nama_lengkap']) ?></strong>
                        <span><?= escape_html($student['nama_kelas']) ?></span>
                        <small><?= escape_html('NISN ' . $student['nisn'] . ($student['nis'] !== null ? ' · NIS ' . $student['nis'] : '')) ?></small>
                        <?php if ($classLabel !== null): ?><small><?= escape_html($classLabel) ?></small><?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </main>
    <?php endif; ?>
</body>
</html>
