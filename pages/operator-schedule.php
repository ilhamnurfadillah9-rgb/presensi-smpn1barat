<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';

$operator = require_role('operator');
$pdo = database_connection();

function operator_schedule_post_text(string $key, string $label, int $maxLength): string
{
    $value = $_POST[$key] ?? null;
    if (!is_string($value)) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    $value = trim($value);
    if ($value === '' || preg_match('/\p{C}/u', $value) === 1
        || preg_match('/\A.{1,' . $maxLength . '}\z/us', $value) !== 1) {
        throw new RuntimeException($label . ($value === '' ? ' wajib diisi.' : ' melebihi batas atau berisi karakter tidak valid.'));
    }

    return $value;
}

function operator_schedule_post_id(string $key, string $label): int
{
    $value = $_POST[$key] ?? null;
    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    return (int) $value;
}

function operator_schedule_redirect(string $tab, string $notice, array $parameters = []): never
{
    $query = array_merge(['tab' => $tab, 'notice' => $notice], $parameters);
    redirect(app_url('pages/operator-schedule.php') . '?' . http_build_query($query));
}

function operator_schedule_time(string $key, string $label): string
{
    $value = $_POST[$key] ?? null;
    if (!is_string($value) || preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/', $value) !== 1) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    return strlen($value) === 5 ? $value . ':00' : $value;
}

$tab = $_GET['tab'] ?? 'schedules';
if (!is_string($tab) || !in_array($tab, ['subjects', 'schedules'], true)) {
    $tab = 'schedules';
}

$action = $_GET['action'] ?? '';
if (!is_string($action) || !in_array($action, ['create', 'edit', 'view'], true)) {
    $action = '';
}

$errorMessage = null;
$formValues = [];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba kembali.';
    } else {
        $operation = $_POST['operation'] ?? null;
        try {
            if ($operation === 'create_subject' || $operation === 'update_subject') {
                $code = strtoupper(operator_schedule_post_text('kode_mapel', 'Kode mata pelajaran', 15));
                $name = operator_schedule_post_text('nama_mapel', 'Nama mata pelajaran', 80);
                if (preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,14}\z/', $code) !== 1) {
                    throw new RuntimeException('Kode mata pelajaran hanya boleh berisi huruf, angka, titik, garis bawah, atau tanda hubung.');
                }

                $subjectId = $operation === 'update_subject'
                    ? operator_schedule_post_id('id_mapel', 'Mata pelajaran')
                    : null;
                $duplicate = $pdo->prepare(
                    'SELECT id_mapel FROM mata_pelajaran WHERE kode_mapel = :code '
                    . 'AND (:exclude_null IS NULL OR id_mapel <> :exclude_id) LIMIT 1'
                );
                $duplicate->execute([
                    'code' => $code,
                    'exclude_null' => $subjectId,
                    'exclude_id' => $subjectId,
                ]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new RuntimeException('Kode mata pelajaran sudah digunakan.');
                }

                if ($subjectId === null) {
                    $save = $pdo->prepare('INSERT INTO mata_pelajaran (kode_mapel, nama_mapel) VALUES (:code, :name)');
                    $save->execute(['code' => $code, 'name' => $name]);
                    operator_schedule_redirect('subjects', 'subject-created');
                }

                $save = $pdo->prepare('UPDATE mata_pelajaran SET kode_mapel = :code, nama_mapel = :name WHERE id_mapel = :id');
                $save->execute(['code' => $code, 'name' => $name, 'id' => $subjectId]);
                if ($save->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT 1 FROM mata_pelajaran WHERE id_mapel = :id');
                    $exists->execute(['id' => $subjectId]);
                    if ($exists->fetchColumn() === false) {
                        throw new RuntimeException('Mata pelajaran tidak ditemukan.');
                    }
                }
                operator_schedule_redirect('subjects', 'subject-updated');
            }

            if ($operation === 'create_schedule' || $operation === 'update_schedule') {
                $classId = operator_schedule_post_id('id_kelas', 'Kelas');
                $subjectId = operator_schedule_post_id('id_mapel', 'Mata pelajaran');
                $teacherId = operator_schedule_post_id('id_guru', 'Guru pengampu');
                $day = $_POST['hari'] ?? null;
                $days = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
                if (!is_string($day) || !in_array($day, $days, true)) {
                    throw new RuntimeException('Hari jadwal tidak valid.');
                }
                $start = operator_schedule_time('jam_mulai', 'Jam mulai');
                $end = operator_schedule_time('jam_selesai', 'Jam selesai');
                if ($end <= $start) {
                    throw new RuntimeException('Jam selesai harus lebih besar daripada jam mulai.');
                }

                $scheduleId = $operation === 'update_schedule'
                    ? operator_schedule_post_id('id_jadwal', 'Jadwal')
                    : null;

                $pdo->beginTransaction();
                try {
                    $scheduleYearId = null;
                    if ($scheduleId !== null) {
                        $existing = $pdo->prepare(
                            'SELECT jp.id_jadwal, k.id_tahun_ajaran FROM jadwal_pelajaran AS jp '
                            . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
                            . 'WHERE jp.id_jadwal = :id FOR UPDATE'
                        );
                        $existing->execute(['id' => $scheduleId]);
                        $existingSchedule = $existing->fetch();
                        if (!is_array($existingSchedule)) {
                            throw new RuntimeException('Jadwal tidak ditemukan.');
                        }
                        $scheduleYearId = (int) $existingSchedule['id_tahun_ajaran'];
                    } else {
                        $activeYears = $pdo->query('SELECT id_tahun_ajaran FROM tahun_ajaran WHERE is_aktif = 1 FOR UPDATE')->fetchAll();
                        if (count($activeYears) !== 1) {
                            throw new RuntimeException('Jadwal baru hanya dapat dibuat saat tepat satu tahun ajaran aktif.');
                        }
                        $scheduleYearId = (int) $activeYears[0]['id_tahun_ajaran'];
                    }

                    $targetClass = $pdo->prepare(
                        'SELECT k.id_kelas, k.id_tahun_ajaran, ta.is_aktif FROM kelas AS k '
                        . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
                        . 'WHERE k.id_kelas = :id FOR UPDATE'
                    );
                    $targetClass->execute(['id' => $classId]);
                    $classRecord = $targetClass->fetch();
                    if (!is_array($classRecord) || (int) $classRecord['id_tahun_ajaran'] !== $scheduleYearId) {
                        throw new RuntimeException('Kelas harus berada pada tahun ajaran yang sama dengan jadwal.');
                    }
                    if ($scheduleId === null && (int) $classRecord['is_aktif'] !== 1) {
                        throw new RuntimeException('Jadwal baru hanya dapat ditambahkan ke kelas pada tahun ajaran aktif.');
                    }

                    $teacher = $pdo->prepare(
                        'SELECT p.id_pegawai FROM pegawai AS p '
                        . 'INNER JOIN users AS u ON u.id_user = p.id_user '
                        . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
                        . 'WHERE p.id_pegawai = :id AND u.is_active = 1 AND r.kode_role = :role FOR UPDATE'
                    );
                    $teacher->execute(['id' => $teacherId, 'role' => 'guru_mapel']);
                    if ($teacher->fetchColumn() === false) {
                        throw new RuntimeException('Guru pengampu harus merupakan akun aktif dengan role Guru Mata Pelajaran.');
                    }

                    $subject = $pdo->prepare('SELECT 1 FROM mata_pelajaran WHERE id_mapel = :id');
                    $subject->execute(['id' => $subjectId]);
                    if ($subject->fetchColumn() === false) {
                        throw new RuntimeException('Mata pelajaran tidak ditemukan.');
                    }

                    $conflicts = $pdo->prepare(
                        'SELECT jp.id_jadwal, jp.id_kelas, jp.id_guru FROM jadwal_pelajaran AS jp '
                        . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
                        . 'WHERE k.id_tahun_ajaran = :year_id AND jp.hari = :day '
                        . 'AND (jp.id_kelas = :class_id OR jp.id_guru = :teacher_id) '
                        . 'AND jp.jam_mulai < :end_time AND jp.jam_selesai > :start_time '
                        . 'AND (:exclude_null IS NULL OR jp.id_jadwal <> :exclude_id)'
                    );
                    $conflicts->execute([
                        'year_id' => $scheduleYearId,
                        'day' => $day,
                        'class_id' => $classId,
                        'teacher_id' => $teacherId,
                        'end_time' => $end,
                        'start_time' => $start,
                        'exclude_null' => $scheduleId,
                        'exclude_id' => $scheduleId,
                    ]);
                    $classConflict = false;
                    $teacherConflict = false;
                    foreach ($conflicts->fetchAll() as $conflict) {
                        $classConflict = $classConflict || (int) $conflict['id_kelas'] === $classId;
                        $teacherConflict = $teacherConflict || (int) $conflict['id_guru'] === $teacherId;
                    }
                    if ($classConflict || $teacherConflict) {
                        $reasons = [];
                        if ($classConflict) {
                            $reasons[] = 'kelas sudah memiliki jadwal';
                        }
                        if ($teacherConflict) {
                            $reasons[] = 'guru sedang mengajar di jadwal lain';
                        }
                        throw new RuntimeException('Benturan jadwal: ' . implode(' dan ', $reasons) . ' pada waktu tersebut.');
                    }

                    if ($scheduleId === null) {
                        $save = $pdo->prepare(
                            'INSERT INTO jadwal_pelajaran (id_kelas, id_mapel, id_guru, hari, jam_mulai, jam_selesai) '
                            . 'VALUES (:class_id, :subject_id, :teacher_id, :day, :start_time, :end_time)'
                        );
                        $save->execute([
                            'class_id' => $classId,
                            'subject_id' => $subjectId,
                            'teacher_id' => $teacherId,
                            'day' => $day,
                            'start_time' => $start,
                            'end_time' => $end,
                        ]);
                    } else {
                        $save = $pdo->prepare(
                            'UPDATE jadwal_pelajaran SET id_kelas = :class_id, id_mapel = :subject_id, id_guru = :teacher_id, '
                            . 'hari = :day, jam_mulai = :start_time, jam_selesai = :end_time WHERE id_jadwal = :id'
                        );
                        $save->execute([
                            'class_id' => $classId,
                            'subject_id' => $subjectId,
                            'teacher_id' => $teacherId,
                            'day' => $day,
                            'start_time' => $start,
                            'end_time' => $end,
                            'id' => $scheduleId,
                        ]);
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                operator_schedule_redirect(
                    'schedules',
                    $scheduleId === null ? 'schedule-created' : 'schedule-updated',
                    ['year' => $scheduleYearId]
                );
            }

            throw new RuntimeException('Operasi tidak dikenal.');
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $exception->getCode() === '23000') {
                $errorMessage = 'Data bertentangan dengan kode mata pelajaran atau relasi yang sudah tersedia.';
            } else {
                error_log('Operator schedule management database error: ' . $exception->getMessage());
                http_response_code(500);
                $errorMessage = 'Perubahan tidak dapat disimpan karena terjadi kesalahan database.';
            }
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errorMessage = $exception->getMessage();
        }

        foreach (['kode_mapel', 'nama_mapel', 'id_kelas', 'id_mapel', 'id_guru', 'hari', 'jam_mulai', 'jam_selesai'] as $field) {
            if (isset($_POST[$field]) && is_string($_POST[$field])) {
                $formValues[$field] = $_POST[$field];
            }
        }
    }
}

$years = $pdo->query(
    'SELECT ta.id_tahun_ajaran, ta.nama_tahun, ta.semester, ta.is_aktif '
    . 'FROM tahun_ajaran AS ta ORDER BY ta.nama_tahun DESC, FIELD(ta.semester, \'Ganjil\', \'Genap\')'
)->fetchAll();
$yearById = [];
$activeYearId = null;
foreach ($years as $year) {
    $yearId = (int) $year['id_tahun_ajaran'];
    $yearById[$yearId] = $year;
    if ((int) $year['is_aktif'] === 1) {
        $activeYearId = $yearId;
    }
}

$scheduleId = isset($_GET['id']) && is_string($_GET['id']) && ctype_digit($_GET['id'])
    ? (int) $_GET['id']
    : null;
$selectedSchedule = null;
$selectedYearId = isset($_GET['year']) && is_string($_GET['year']) && ctype_digit($_GET['year'])
    ? (int) $_GET['year']
    : (int) ($activeYearId ?? ($years[0]['id_tahun_ajaran'] ?? 0));
if ($tab === 'schedules' && in_array($action, ['edit', 'view'], true) && $scheduleId !== null) {
    $scheduleDetail = $pdo->prepare(
        'SELECT jp.id_jadwal, jp.id_kelas, jp.id_mapel, jp.id_guru, jp.hari, jp.jam_mulai, jp.jam_selesai, '
        . 'k.id_tahun_ajaran, k.nama_kelas, ta.nama_tahun, ta.semester, m.kode_mapel, m.nama_mapel, p.nama_lengkap AS guru, '
        . 'COUNT(pc.id_presensi_kelas) AS jumlah_presensi '
        . 'FROM jadwal_pelajaran AS jp INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
        . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'INNER JOIN mata_pelajaran AS m ON m.id_mapel = jp.id_mapel '
        . 'INNER JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
        . 'LEFT JOIN presensi_kelas AS pc ON pc.id_jadwal = jp.id_jadwal '
        . 'WHERE jp.id_jadwal = :id GROUP BY jp.id_jadwal, jp.id_kelas, jp.id_mapel, jp.id_guru, jp.hari, '
        . 'jp.jam_mulai, jp.jam_selesai, k.id_tahun_ajaran, k.nama_kelas, ta.nama_tahun, ta.semester, '
        . 'm.kode_mapel, m.nama_mapel, p.nama_lengkap'
    );
    $scheduleDetail->execute(['id' => $scheduleId]);
    $selectedSchedule = $scheduleDetail->fetch() ?: null;
    if ($selectedSchedule !== null) {
        $selectedYearId = (int) $selectedSchedule['id_tahun_ajaran'];
    } else {
        http_response_code(404);
        $errorMessage = 'Jadwal tidak ditemukan.';
        $action = '';
    }
} elseif ($tab === 'schedules' && in_array($action, ['edit', 'view'], true)) {
    http_response_code(404);
    $errorMessage = 'Jadwal tidak ditemukan.';
    $action = '';
}
if (!isset($yearById[$selectedYearId])) {
    $selectedYearId = (int) ($activeYearId ?? ($years[0]['id_tahun_ajaran'] ?? 0));
}
if ($tab === 'schedules' && $action === 'create' && $activeYearId !== null) {
    $selectedYearId = $activeYearId;
}

$subjectId = isset($_GET['id']) && is_string($_GET['id']) && ctype_digit($_GET['id'])
    ? (int) $_GET['id']
    : null;
$selectedSubject = null;
if ($tab === 'subjects' && in_array($action, ['edit', 'view'], true) && $subjectId !== null) {
    $subjectQuery = $pdo->prepare(
        'SELECT m.id_mapel, m.kode_mapel, m.nama_mapel, COUNT(DISTINCT jp.id_jadwal) AS jumlah_jadwal, '
        . 'GROUP_CONCAT(DISTINCT p.nama_lengkap ORDER BY p.nama_lengkap SEPARATOR \', \') AS guru_pengampu '
        . 'FROM mata_pelajaran AS m LEFT JOIN jadwal_pelajaran AS jp ON jp.id_mapel = m.id_mapel '
        . 'LEFT JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
        . 'WHERE m.id_mapel = :id GROUP BY m.id_mapel, m.kode_mapel, m.nama_mapel'
    );
    $subjectQuery->execute(['id' => $subjectId]);
    $selectedSubject = $subjectQuery->fetch() ?: null;
    if ($selectedSubject === null) {
        http_response_code(404);
        $errorMessage = 'Mata pelajaran tidak ditemukan.';
        $action = '';
    }
} elseif ($tab === 'subjects' && in_array($action, ['edit', 'view'], true)) {
    http_response_code(404);
    $errorMessage = 'Mata pelajaran tidak ditemukan.';
    $action = '';
}

$scheduleFormAction = $tab === 'schedules' ? $action : '';
$subjectFormAction = $tab === 'subjects' ? $action : '';
$classes = [];
$teachers = $pdo->query(
    'SELECT p.id_pegawai, p.nama_lengkap, p.nip, p.jabatan FROM pegawai AS p '
    . 'INNER JOIN users AS u ON u.id_user = p.id_user '
    . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
    . 'WHERE u.is_active = 1 AND r.kode_role = \'guru_mapel\' ORDER BY p.nama_lengkap'
)->fetchAll();
if ($tab === 'schedules') {
    $classOptions = $pdo->prepare(
        'SELECT k.id_kelas, k.nama_kelas, k.tingkat, k.id_tahun_ajaran '
        . 'FROM kelas AS k WHERE k.id_tahun_ajaran = :year_id ORDER BY k.tingkat, k.nama_kelas'
    );
    $classOptions->execute(['year_id' => $selectedYearId]);
    $classes = $classOptions->fetchAll();
}

$subjectSearch = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$subjectQuery = $pdo->prepare(
    'SELECT m.id_mapel, m.kode_mapel, m.nama_mapel, COUNT(DISTINCT jp.id_jadwal) AS jumlah_jadwal, '
    . 'GROUP_CONCAT(DISTINCT p.nama_lengkap ORDER BY p.nama_lengkap SEPARATOR \', \') AS guru_pengampu '
    . 'FROM mata_pelajaran AS m LEFT JOIN jadwal_pelajaran AS jp ON jp.id_mapel = m.id_mapel '
    . 'LEFT JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
    . 'WHERE (:search_empty = \'\' OR m.kode_mapel LIKE :code_search OR m.nama_mapel LIKE :name_search) '
    . 'GROUP BY m.id_mapel, m.kode_mapel, m.nama_mapel ORDER BY m.nama_mapel'
);
$searchPattern = '%' . $subjectSearch . '%';
$subjectQuery->execute([
    'search_empty' => $subjectSearch,
    'code_search' => $searchPattern,
    'name_search' => $searchPattern,
]);
$subjects = $subjectQuery->fetchAll();

$scheduleFilterClass = isset($_GET['class']) && is_string($_GET['class']) && ctype_digit($_GET['class'])
    ? (int) $_GET['class']
    : 0;
if ($scheduleFilterClass !== 0 && !in_array($scheduleFilterClass, array_map(
    static fn(array $class): int => (int) $class['id_kelas'],
    $classes
), true)) {
    $scheduleFilterClass = 0;
}
$scheduleFilterDay = isset($_GET['day']) && is_string($_GET['day']) ? $_GET['day'] : '';
if (!in_array($scheduleFilterDay, ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'], true)) {
    $scheduleFilterDay = '';
}
$scheduleFilterSubject = isset($_GET['subject']) && is_string($_GET['subject']) && ctype_digit($_GET['subject'])
    ? (int) $_GET['subject']
    : 0;
$subjectExists = $pdo->prepare('SELECT 1 FROM mata_pelajaran WHERE id_mapel = :id');
$subjectExists->execute(['id' => $scheduleFilterSubject]);
if ($scheduleFilterSubject !== 0 && $subjectExists->fetchColumn() === false) {
    $scheduleFilterSubject = 0;
}
$scheduleQuery = $pdo->prepare(
    'SELECT jp.id_jadwal, jp.id_kelas, jp.id_mapel, jp.id_guru, jp.hari, jp.jam_mulai, jp.jam_selesai, '
    . 'k.nama_kelas, k.tingkat, ta.nama_tahun, ta.semester, m.kode_mapel, m.nama_mapel, p.nama_lengkap AS guru, '
    . 'COUNT(pc.id_presensi_kelas) AS jumlah_presensi '
    . 'FROM jadwal_pelajaran AS jp INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
    . 'INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
    . 'INNER JOIN mata_pelajaran AS m ON m.id_mapel = jp.id_mapel '
    . 'INNER JOIN pegawai AS p ON p.id_pegawai = jp.id_guru '
    . 'LEFT JOIN presensi_kelas AS pc ON pc.id_jadwal = jp.id_jadwal '
    . 'WHERE k.id_tahun_ajaran = :year_id AND (:class_empty = 0 OR jp.id_kelas = :class_id) '
    . 'AND (:day_empty = \'\' OR jp.hari = :day) AND (:subject_empty = 0 OR jp.id_mapel = :subject_id) '
    . 'GROUP BY jp.id_jadwal, jp.id_kelas, jp.id_mapel, jp.id_guru, jp.hari, jp.jam_mulai, jp.jam_selesai, '
    . 'k.nama_kelas, k.tingkat, ta.nama_tahun, ta.semester, m.kode_mapel, m.nama_mapel, p.nama_lengkap '
    . 'ORDER BY FIELD(jp.hari, \'Senin\', \'Selasa\', \'Rabu\', \'Kamis\', \'Jumat\', \'Sabtu\'), jp.jam_mulai, k.tingkat, k.nama_kelas'
);
$scheduleQuery->execute([
    'year_id' => $selectedYearId,
    'class_empty' => $scheduleFilterClass,
    'class_id' => $scheduleFilterClass,
    'day_empty' => $scheduleFilterDay,
    'day' => $scheduleFilterDay,
    'subject_empty' => $scheduleFilterSubject,
    'subject_id' => $scheduleFilterSubject,
]);
$schedules = $scheduleQuery->fetchAll();

$subjectCount = (int) $pdo->query('SELECT COUNT(*) FROM mata_pelajaran')->fetchColumn();
$scheduleCount = (int) $pdo->query('SELECT COUNT(*) FROM jadwal_pelajaran')->fetchColumn();
$linkedScheduleCount = (int) $pdo->query('SELECT COUNT(DISTINCT id_jadwal) FROM presensi_kelas')->fetchColumn();
$noticeMessages = [
    'subject-created' => 'Mata pelajaran berhasil ditambahkan.',
    'subject-updated' => 'Informasi mata pelajaran berhasil diperbarui.',
    'schedule-created' => 'Jadwal pelajaran berhasil ditambahkan.',
    'schedule-updated' => 'Jadwal pelajaran berhasil diperbarui. ID jadwal dan keterkaitan presensinya tetap dipertahankan.',
];
$noticeKey = $_GET['notice'] ?? '';
$noticeMessage = is_string($noticeKey) ? ($noticeMessages[$noticeKey] ?? null) : null;
$baseUrl = app_url('pages/operator-schedule.php');
$tabUrl = static fn(string $target): string => $baseUrl . '?tab=' . rawurlencode($target);
$timeValue = static fn(string $value): string => substr($value, 0, 5);

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Manajemen Mata Pelajaran dan Jadwal | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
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
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-qr.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>QR Code Siswa</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kedatangan</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kepulangan</span></a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Mata Pelajaran &amp; Jadwal</span></a>
            </nav>
            <div class="dashboard-sidebar-bottom">
                <div class="dashboard-account">
                    <span class="account-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($operator['username'], 0, 1))) ?></span>
                    <span class="account-copy"><strong><?= escape_html($operator['username']) ?></strong><small><?= escape_html($operator['role_name']) ?></small></span>
                </div>
                <form action="<?= escape_html(app_url('logout.php')) ?>" method="post"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><button class="sidebar-logout" type="submit"><span aria-hidden="true">↗</span>Keluar dari akun</button></form>
            </div>
        </aside>
        <main class="dashboard-main">
            <header class="dashboard-topbar">
                <button class="dashboard-menu-toggle" type="button" aria-label="Buka navigasi" aria-expanded="false" aria-controls="dashboard-sidebar"><span></span><span></span><span></span></button>
                <div class="dashboard-heading"><h1>Manajemen Mata Pelajaran dan Jadwal</h1><p class="operator-current-date">Kelola mata pelajaran dan jadwal belajar berdasarkan penugasan yang tersedia.</p></div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($operator['username'], 0, 1))) ?></span><strong><?= escape_html($operator['role_name']) ?></strong></div>
            </header>
            <section class="dashboard-content operator-management-content">
                <div class="management-overview">
                    <article class="management-overview-card"><span>Mata pelajaran</span><strong><?= $subjectCount ?></strong></article>
                    <article class="management-overview-card"><span>Seluruh jadwal</span><strong><?= $scheduleCount ?></strong></article>
                    <article class="management-overview-card"><span>Jadwal terkait presensi</span><strong><?= $linkedScheduleCount ?></strong></article>
                </div>
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>
                <nav class="management-tabs" aria-label="Bagian manajemen mata pelajaran dan jadwal">
                    <a class="management-tab<?= $tab === 'subjects' ? ' active' : '' ?>" href="<?= escape_html($tabUrl('subjects')) ?>"<?= $tab === 'subjects' ? ' aria-current="page"' : '' ?>>Mata Pelajaran</a>
                    <a class="management-tab<?= $tab === 'schedules' ? ' active' : '' ?>" href="<?= escape_html($tabUrl('schedules')) ?>"<?= $tab === 'schedules' ? ' aria-current="page"' : '' ?>>Jadwal Pelajaran</a>
                </nav>

                <?php if ($tab === 'subjects' && $subjectFormAction === 'create'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Tambah mata pelajaran</h2><p>Kode mata pelajaran harus unik.</p></div><a class="management-action-link" href="<?= escape_html($tabUrl('subjects')) ?>">Kembali ke daftar</a></div>
                        <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=subjects&action=create') ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="create_subject">
                            <div class="management-form-grid">
                                <div class="management-form-field"><label for="subject-code">Kode mata pelajaran</label><input id="subject-code" name="kode_mapel" maxlength="15" required value="<?= escape_html($formValues['kode_mapel'] ?? '') ?>" autocomplete="off"></div>
                                <div class="management-form-field"><label for="subject-name">Nama mata pelajaran</label><input id="subject-name" name="nama_mapel" maxlength="80" required value="<?= escape_html($formValues['nama_mapel'] ?? '') ?>"></div>
                            </div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan mata pelajaran</button><a class="management-action-link" href="<?= escape_html($tabUrl('subjects')) ?>">Batal</a></div>
                        </form>
                    </section>
                <?php elseif ($tab === 'subjects' && in_array($subjectFormAction, ['edit', 'view'], true) && is_array($selectedSubject)): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2><?= $subjectFormAction === 'view' ? 'Detail mata pelajaran' : 'Ubah mata pelajaran' ?></h2><p><?= escape_html($selectedSubject['kode_mapel'] . ' · ' . $selectedSubject['nama_mapel']) ?></p></div><a class="management-action-link" href="<?= escape_html($tabUrl('subjects')) ?>">Kembali ke daftar</a></div>
                        <?php if ($subjectFormAction === 'view'): ?>
                            <dl class="management-detail-grid">
                                <div class="management-detail-item"><dt>Kode</dt><dd><?= escape_html($selectedSubject['kode_mapel']) ?></dd></div>
                                <div class="management-detail-item"><dt>Nama</dt><dd><?= escape_html($selectedSubject['nama_mapel']) ?></dd></div>
                                <div class="management-detail-item"><dt>Jumlah jadwal</dt><dd><?= (int) $selectedSubject['jumlah_jadwal'] ?></dd></div>
                                <div class="management-detail-item"><dt>Guru yang mengampu pada jadwal tersedia</dt><dd><?= escape_html($selectedSubject['guru_pengampu'] ?: 'Belum ada jadwal pengampu') ?></dd></div>
                            </dl>
                        <?php else: ?>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=subjects&action=edit&id=' . (int) $selectedSubject['id_mapel']) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="update_subject"><input type="hidden" name="id_mapel" value="<?= (int) $selectedSubject['id_mapel'] ?>">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="edit-subject-code">Kode mata pelajaran</label><input id="edit-subject-code" name="kode_mapel" maxlength="15" required value="<?= escape_html($formValues['kode_mapel'] ?? $selectedSubject['kode_mapel']) ?>"></div>
                                    <div class="management-form-field"><label for="edit-subject-name">Nama mata pelajaran</label><input id="edit-subject-name" name="nama_mapel" maxlength="80" required value="<?= escape_html($formValues['nama_mapel'] ?? $selectedSubject['nama_mapel']) ?>"></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan perubahan</button><a class="management-action-link" href="<?= escape_html($tabUrl('subjects')) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>
                <?php elseif ($tab === 'subjects'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Daftar mata pelajaran</h2><p>Guru pengampu diambil dari jadwal yang sudah tersimpan.</p></div><a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=subjects&action=create') ?>">Tambah mata pelajaran</a></div>
                        <div class="management-toolbar">
                            <form class="management-filter-form" method="get" action="<?= escape_html($baseUrl) ?>">
                                <input type="hidden" name="tab" value="subjects">
                                <div class="management-filter-field search-field"><label for="subject-search">Cari mata pelajaran</label><input id="subject-search" name="q" type="search" value="<?= escape_html($subjectSearch) ?>" placeholder="Kode atau nama"></div>
                                <button class="management-button" type="submit">Cari</button>
                            </form>
                        </div>
                        <div class="management-table-wrap"><table class="management-table">
                            <thead><tr><th>Kode</th><th>Mata pelajaran</th><th>Guru pengampu</th><th>Jumlah jadwal</th><th>Tindakan</th></tr></thead>
                            <tbody>
                            <?php if ($subjects === []): ?><tr><td class="management-empty" colspan="5"><?= $subjectSearch === '' ? 'Belum ada mata pelajaran.' : 'Tidak ada mata pelajaran yang cocok dengan pencarian.' ?></td></tr>
                            <?php else: foreach ($subjects as $subject): ?>
                                <tr><td><strong><?= escape_html($subject['kode_mapel']) ?></strong></td><td><?= escape_html($subject['nama_mapel']) ?></td><td><?= escape_html($subject['guru_pengampu'] ?: 'Belum ada jadwal') ?></td><td><?= (int) $subject['jumlah_jadwal'] ?></td><td><div class="management-actions"><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=subjects&action=view&id=' . (int) $subject['id_mapel']) ?>">Detail</a><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=subjects&action=edit&id=' . (int) $subject['id_mapel']) ?>">Ubah</a></div></td></tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table></div>
                        <div class="management-alert info">Mata pelajaran tidak dihapus dari halaman ini agar relasi jadwal dan riwayat tetap aman.</div>
                    </section>

                <?php elseif ($tab === 'schedules' && $scheduleFormAction === 'create'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Tambah jadwal pelajaran</h2><p>Jadwal baru menggunakan kelas pada tahun ajaran aktif<?= isset($yearById[$activeYearId ?? 0]) ? ' (' . escape_html($yearById[$activeYearId]['nama_tahun'] . ' · ' . $yearById[$activeYearId]['semester']) . ')' : '' ?>.</p></div><a class="management-action-link" href="<?= escape_html($tabUrl('schedules')) ?>">Kembali ke daftar</a></div>
                        <?php if ($activeYearId === null || $classes === []): ?>
                            <div class="management-alert info">Belum ada tahun ajaran aktif atau kelas pada periode aktif. Atur tahun ajaran dan kelas terlebih dahulu.</div>
                        <?php else: ?>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=schedules&action=create&year=' . $selectedYearId) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="create_schedule">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="schedule-class">Kelas</label><select id="schedule-class" name="id_kelas" required><option value="">Pilih kelas</option><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"<?= ($formValues['id_kelas'] ?? '') === (string) $class['id_kelas'] ? ' selected' : '' ?>><?= escape_html($class['nama_kelas']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="schedule-subject">Mata pelajaran</label><select id="schedule-subject" name="id_mapel" required><option value="">Pilih mata pelajaran</option><?php foreach ($subjects as $subject): ?><option value="<?= (int) $subject['id_mapel'] ?>"<?= ($formValues['id_mapel'] ?? '') === (string) $subject['id_mapel'] ? ' selected' : '' ?>><?= escape_html($subject['kode_mapel'] . ' · ' . $subject['nama_mapel']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="schedule-teacher">Guru pengampu</label><select id="schedule-teacher" name="id_guru" required><option value="">Pilih guru</option><?php foreach ($teachers as $teacher): ?><option value="<?= (int) $teacher['id_pegawai'] ?>"<?= ($formValues['id_guru'] ?? '') === (string) $teacher['id_pegawai'] ? ' selected' : '' ?>><?= escape_html($teacher['nama_lengkap']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="schedule-day">Hari</label><select id="schedule-day" name="hari" required><option value="">Pilih hari</option><?php foreach (['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'] as $day): ?><option value="<?= escape_html($day) ?>"<?= ($formValues['hari'] ?? '') === $day ? ' selected' : '' ?>><?= escape_html($day) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="schedule-start">Jam mulai</label><input id="schedule-start" name="jam_mulai" type="time" required value="<?= escape_html($formValues['jam_mulai'] ?? '') ?>"></div>
                                    <div class="management-form-field"><label for="schedule-end">Jam selesai</label><input id="schedule-end" name="jam_selesai" type="time" required value="<?= escape_html($formValues['jam_selesai'] ?? '') ?>"></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan jadwal</button><a class="management-action-link" href="<?= escape_html($tabUrl('schedules')) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>
                <?php elseif ($tab === 'schedules' && in_array($scheduleFormAction, ['edit', 'view'], true) && is_array($selectedSchedule)): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2><?= $scheduleFormAction === 'view' ? 'Detail jadwal' : 'Ubah jadwal' ?></h2><p><?= escape_html($selectedSchedule['nama_kelas'] . ' · ' . $selectedSchedule['nama_mapel'] . ' · ' . $selectedSchedule['hari']) ?></p></div><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=schedules&year=' . $selectedYearId) ?>">Kembali ke daftar</a></div>
                        <?php if ($scheduleFormAction === 'view'): ?>
                            <dl class="management-detail-grid">
                                <div class="management-detail-item"><dt>Tahun ajaran</dt><dd><?= escape_html($selectedSchedule['nama_tahun'] . ' · ' . $selectedSchedule['semester']) ?></dd></div>
                                <div class="management-detail-item"><dt>Kelas</dt><dd><?= escape_html($selectedSchedule['nama_kelas']) ?></dd></div>
                                <div class="management-detail-item"><dt>Mata pelajaran</dt><dd><?= escape_html($selectedSchedule['kode_mapel'] . ' · ' . $selectedSchedule['nama_mapel']) ?></dd></div>
                                <div class="management-detail-item"><dt>Guru pengampu</dt><dd><?= escape_html($selectedSchedule['guru']) ?></dd></div>
                                <div class="management-detail-item"><dt>Hari dan waktu</dt><dd><?= escape_html($selectedSchedule['hari'] . ', ' . $timeValue($selectedSchedule['jam_mulai']) . '–' . $timeValue($selectedSchedule['jam_selesai'])) ?></dd></div>
                                <div class="management-detail-item"><dt>Catatan presensi terkait</dt><dd><?= (int) $selectedSchedule['jumlah_presensi'] ?></dd></div>
                            </dl>
                        <?php elseif ($classes !== []): ?>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=schedules&action=edit&id=' . (int) $selectedSchedule['id_jadwal'] . '&year=' . $selectedYearId) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="update_schedule"><input type="hidden" name="id_jadwal" value="<?= (int) $selectedSchedule['id_jadwal'] ?>">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="edit-schedule-class">Kelas</label><select id="edit-schedule-class" name="id_kelas" required><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"<?= (int) ($formValues['id_kelas'] ?? $selectedSchedule['id_kelas']) === (int) $class['id_kelas'] ? ' selected' : '' ?>><?= escape_html($class['nama_kelas']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="edit-schedule-subject">Mata pelajaran</label><select id="edit-schedule-subject" name="id_mapel" required><?php foreach ($subjects as $subject): ?><option value="<?= (int) $subject['id_mapel'] ?>"<?= (int) ($formValues['id_mapel'] ?? $selectedSchedule['id_mapel']) === (int) $subject['id_mapel'] ? ' selected' : '' ?>><?= escape_html($subject['kode_mapel'] . ' · ' . $subject['nama_mapel']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="edit-schedule-teacher">Guru pengampu</label><select id="edit-schedule-teacher" name="id_guru" required><?php foreach ($teachers as $teacher): ?><option value="<?= (int) $teacher['id_pegawai'] ?>"<?= (int) ($formValues['id_guru'] ?? $selectedSchedule['id_guru']) === (int) $teacher['id_pegawai'] ? ' selected' : '' ?>><?= escape_html($teacher['nama_lengkap']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="edit-schedule-day">Hari</label><select id="edit-schedule-day" name="hari" required><?php foreach (['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'] as $day): ?><option value="<?= escape_html($day) ?>"<?= ($formValues['hari'] ?? $selectedSchedule['hari']) === $day ? ' selected' : '' ?>><?= escape_html($day) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="edit-schedule-start">Jam mulai</label><input id="edit-schedule-start" name="jam_mulai" type="time" required value="<?= escape_html($formValues['jam_mulai'] ?? $timeValue($selectedSchedule['jam_mulai'])) ?>"></div>
                                    <div class="management-form-field"><label for="edit-schedule-end">Jam selesai</label><input id="edit-schedule-end" name="jam_selesai" type="time" required value="<?= escape_html($formValues['jam_selesai'] ?? $timeValue($selectedSchedule['jam_selesai'])) ?>"></div>
                                </div>
                                <?php if ((int) $selectedSchedule['jumlah_presensi'] > 0): ?><div class="management-alert info">Jadwal ini terkait dengan <?= (int) $selectedSchedule['jumlah_presensi'] ?> catatan presensi. Perubahan mempertahankan ID jadwal dan relasi tersebut.</div><?php endif; ?>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan perubahan</button><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=schedules&year=' . $selectedYearId) ?>">Batal</a></div>
                            </form>
                        <?php else: ?><div class="management-alert info">Tidak ada kelas di tahun ajaran ini, sehingga jadwal tidak dapat diubah ke kelas lain.</div><?php endif; ?>
                    </section>
                <?php else: ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Jadwal pelajaran</h2><p>Data jadwal ditampilkan menurut tahun ajaran yang terhubung dengan kelas.</p></div><?php if ($activeYearId !== null): ?><a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=schedules&action=create&year=' . $activeYearId) ?>">Tambah jadwal</a><?php endif; ?></div>
                        <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="tab" value="schedules">
                            <div class="management-filter-field"><label for="schedule-year-filter">Tahun ajaran</label><select id="schedule-year-filter" name="year"><?php foreach ($years as $year): ?><option value="<?= (int) $year['id_tahun_ajaran'] ?>"<?= (int) $year['id_tahun_ajaran'] === $selectedYearId ? ' selected' : '' ?>><?= escape_html($year['nama_tahun'] . ' · ' . $year['semester'] . ((int) $year['is_aktif'] === 1 ? ' (Aktif)' : '')) ?></option><?php endforeach; ?></select></div>
                            <div class="management-filter-field"><label for="schedule-class-filter">Kelas</label><select id="schedule-class-filter" name="class"><option value="0">Semua kelas</option><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"<?= $scheduleFilterClass === (int) $class['id_kelas'] ? ' selected' : '' ?>><?= escape_html($class['nama_kelas']) ?></option><?php endforeach; ?></select></div>
                            <div class="management-filter-field"><label for="schedule-day-filter">Hari</label><select id="schedule-day-filter" name="day"><option value="">Semua hari</option><?php foreach (['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'] as $day): ?><option value="<?= escape_html($day) ?>"<?= $scheduleFilterDay === $day ? ' selected' : '' ?>><?= escape_html($day) ?></option><?php endforeach; ?></select></div>
                            <div class="management-filter-field"><label for="schedule-subject-filter">Mata pelajaran</label><select id="schedule-subject-filter" name="subject"><option value="0">Semua mata pelajaran</option><?php foreach ($subjects as $subject): ?><option value="<?= (int) $subject['id_mapel'] ?>"<?= $scheduleFilterSubject === (int) $subject['id_mapel'] ? ' selected' : '' ?>><?= escape_html($subject['kode_mapel'] . ' · ' . $subject['nama_mapel']) ?></option><?php endforeach; ?></select></div>
                            <button class="management-button" type="submit">Tampilkan</button>
                        </form>
                        <div class="management-table-wrap"><table class="management-table">
                            <thead><tr><th>Hari / waktu</th><th>Kelas</th><th>Mata pelajaran</th><th>Guru pengampu</th><th>Presensi terkait</th><th>Tindakan</th></tr></thead>
                            <tbody>
                            <?php if ($selectedYearId === 0): ?><tr><td class="management-empty" colspan="6">Tambahkan tahun ajaran dan kelas terlebih dahulu.</td></tr>
                            <?php elseif ($schedules === []): ?><tr><td class="management-empty" colspan="6">Tidak ada jadwal yang cocok dengan filter pada tahun ajaran ini.</td></tr>
                            <?php else: foreach ($schedules as $schedule): ?>
                                <tr>
                                    <td><strong><?= escape_html($schedule['hari']) ?></strong><small><?= escape_html($timeValue($schedule['jam_mulai']) . '–' . $timeValue($schedule['jam_selesai'])) ?></small></td>
                                    <td><?= escape_html($schedule['nama_kelas']) ?></td>
                                    <td><strong><?= escape_html($schedule['nama_mapel']) ?></strong><small><?= escape_html($schedule['kode_mapel']) ?></small></td>
                                    <td><?= escape_html($schedule['guru']) ?></td>
                                    <td><?= (int) $schedule['jumlah_presensi'] ?></td>
                                    <td><div class="management-actions"><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=schedules&action=view&id=' . (int) $schedule['id_jadwal']) ?>">Detail</a><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=schedules&action=edit&id=' . (int) $schedule['id_jadwal']) ?>">Ubah</a></div></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table></div>
                        <div class="management-alert info">Jadwal tidak dihapus dari modul ini. Pengubahan mempertahankan ID jadwal sehingga catatan presensi tetap tertaut.</div>
                    </section>
                <?php endif; ?>
            </section>
        </main>
    </div>
</body>
</html>
