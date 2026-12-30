<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';

$operator = require_role('operator');
$pdo = database_connection();

function operator_classes_post_text(string $key, string $label, int $maxLength, bool $required = true): string
{
    $value = $_POST[$key] ?? null;

    if (!is_string($value)) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    $value = trim($value);

    if (($required && $value === '') || preg_match('/\p{C}/u', $value) === 1
        || preg_match('/\A.{0,' . $maxLength . '}\z/us', $value) !== 1) {
        throw new RuntimeException($label . ($value === '' ? ' wajib diisi.' : ' melebihi batas atau berisi karakter tidak valid.'));
    }

    return $value;
}

function operator_classes_post_id(string $key, string $label): int
{
    $value = $_POST[$key] ?? null;

    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    return (int) $value;
}

function operator_classes_redirect(string $tab, string $notice, array $parameters = []): never
{
    $query = array_merge(['tab' => $tab, 'notice' => $notice], $parameters);
    redirect(app_url('pages/operator-classes.php') . '?' . http_build_query($query));
}

function operator_classes_year_name(string $value): string
{
    if (preg_match('/\A([0-9]{4})\/([0-9]{4})\z/', $value, $matches) !== 1
        || (int) $matches[2] !== (int) $matches[1] + 1) {
        throw new RuntimeException('Tahun ajaran harus menggunakan format YYYY/YYYY yang berurutan, misalnya 2026/2027.');
    }

    return $value;
}

function operator_classes_level(string $value): int
{
    if (!in_array($value, ['7', '8', '9'], true)) {
        throw new RuntimeException('Tingkat kelas harus VII, VIII, atau IX.');
    }

    return (int) $value;
}

function operator_classes_name(string $value, int $level): string
{
    $prefixes = [7 => 'VII', 8 => 'VIII', 9 => 'IX'];
    $prefix = $prefixes[$level];

    if (preg_match('/\A' . $prefix . '-[A-Za-z0-9][A-Za-z0-9-]{0,14}\z/', $value) !== 1) {
        throw new RuntimeException('Nama kelas harus diawali ' . $prefix . '-, misalnya ' . $prefix . '-A.');
    }

    return $value;
}

function operator_classes_optional_id(string $key, string $label): ?int
{
    $value = $_POST[$key] ?? null;

    if ($value === '' || $value === null) {
        return null;
    }

    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    return (int) $value;
}

$tab = $_GET['tab'] ?? 'classes';
if (!is_string($tab) || !in_array($tab, ['years', 'classes', 'students'], true)) {
    $tab = 'classes';
}

$action = $_GET['action'] ?? '';
if (!is_string($action) || !in_array($action, ['create', 'edit', 'view'], true)) {
    $action = '';
}

$errorMessage = null;
$formValues = [];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $formValues = $_POST;

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } else {
        try {
            $operation = $_POST['operation'] ?? null;
            if (!is_string($operation)) {
                throw new RuntimeException('Operasi tidak valid.');
            }

            if ($operation === 'create_year' || $operation === 'update_year') {
                $isUpdate = $operation === 'update_year';
                $yearId = $isUpdate ? operator_classes_post_id('id_tahun_ajaran', 'Tahun ajaran') : null;
                $yearName = operator_classes_year_name(operator_classes_post_text('nama_tahun', 'Nama tahun ajaran', 15));
                $semester = operator_classes_post_text('semester', 'Semester', 10);
                $makeActive = ($_POST['is_aktif'] ?? null) === '1';

                if (!in_array($semester, ['Ganjil', 'Genap'], true)) {
                    throw new RuntimeException('Semester harus Ganjil atau Genap.');
                }

                $pdo->beginTransaction();
                try {
                    $pdo->query('SELECT id_tahun_ajaran FROM tahun_ajaran ORDER BY id_tahun_ajaran FOR UPDATE')->fetchAll();
                    $duplicate = $pdo->prepare(
                        'SELECT id_tahun_ajaran FROM tahun_ajaran '
                        .                         'WHERE nama_tahun = :nama_tahun AND semester = :semester '
                        . 'AND (:current_id_null IS NULL OR id_tahun_ajaran <> :current_id_value) LIMIT 1'
                    );
                    $duplicate->execute([
                        'nama_tahun' => $yearName,
                        'semester' => $semester,
                        'current_id_null' => $yearId,
                        'current_id_value' => $yearId,
                    ]);
                    if ($duplicate->fetchColumn() !== false) {
                        throw new RuntimeException('Tahun ajaran dan semester tersebut sudah terdaftar.');
                    }

                    if ($isUpdate) {
                        $lock = $pdo->prepare('SELECT is_aktif FROM tahun_ajaran WHERE id_tahun_ajaran = :id FOR UPDATE');
                        $lock->execute(['id' => $yearId]);
                        $existingActive = $lock->fetchColumn();
                        if ($existingActive === false) {
                            throw new RuntimeException('Tahun ajaran tidak ditemukan.');
                        }
                        if ((int) $existingActive === 1 && !$makeActive) {
                            throw new RuntimeException('Tahun ajaran aktif tidak dapat dinonaktifkan tanpa mengaktifkan tahun ajaran pengganti.');
                        }

                        $update = $pdo->prepare(
                            'UPDATE tahun_ajaran SET nama_tahun = :nama_tahun, semester = :semester WHERE id_tahun_ajaran = :id'
                        );
                        $update->execute([
                            'nama_tahun' => $yearName,
                            'semester' => $semester,
                            'id' => $yearId,
                        ]);
                        $targetYearId = $yearId;
                    } else {
                        $insert = $pdo->prepare(
                            'INSERT INTO tahun_ajaran (nama_tahun, semester, is_aktif) VALUES (:nama_tahun, :semester, 0)'
                        );
                        $insert->execute(['nama_tahun' => $yearName, 'semester' => $semester]);
                        $targetYearId = (int) $pdo->lastInsertId();
                    }

                    if ($makeActive) {
                        $pdo->exec('UPDATE tahun_ajaran SET is_aktif = 0');
                        $activate = $pdo->prepare(
                            'UPDATE tahun_ajaran SET is_aktif = 1 WHERE id_tahun_ajaran = :id'
                        );
                        $activate->execute(['id' => $targetYearId]);
                    }

                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                operator_classes_redirect('years', $isUpdate ? 'year-updated' : 'year-created');
            }

            if ($operation === 'activate_year') {
                $yearId = operator_classes_post_id('id_tahun_ajaran', 'Tahun ajaran');
                $pdo->beginTransaction();
                try {
                    $pdo->query('SELECT id_tahun_ajaran FROM tahun_ajaran ORDER BY id_tahun_ajaran FOR UPDATE')->fetchAll();
                    $lock = $pdo->prepare('SELECT id_tahun_ajaran FROM tahun_ajaran WHERE id_tahun_ajaran = :id FOR UPDATE');
                    $lock->execute(['id' => $yearId]);
                    if ($lock->fetchColumn() === false) {
                        throw new RuntimeException('Tahun ajaran tidak ditemukan.');
                    }

                    $pdo->exec('UPDATE tahun_ajaran SET is_aktif = 0');
                    $activate = $pdo->prepare('UPDATE tahun_ajaran SET is_aktif = 1 WHERE id_tahun_ajaran = :id');
                    $activate->execute(['id' => $yearId]);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                operator_classes_redirect('years', 'year-activated');
            }

            if ($operation === 'create_class' || $operation === 'update_class') {
                $isUpdate = $operation === 'update_class';
                $classId = $isUpdate ? operator_classes_post_id('id_kelas', 'Kelas') : null;
                $yearId = operator_classes_post_id('id_tahun_ajaran', 'Tahun ajaran');
                $level = operator_classes_level(operator_classes_post_text('tingkat', 'Tingkat', 2));
                $className = operator_classes_name(operator_classes_post_text('nama_kelas', 'Nama kelas', 20), $level);
                $homeroomId = operator_classes_optional_id('id_wali_kelas', 'Wali kelas');

                $pdo->beginTransaction();
                try {
                    $yearLock = $pdo->prepare('SELECT id_tahun_ajaran FROM tahun_ajaran WHERE id_tahun_ajaran = :id FOR UPDATE');
                    $yearLock->execute(['id' => $yearId]);
                    if ($yearLock->fetchColumn() === false) {
                        throw new RuntimeException('Tahun ajaran tidak ditemukan.');
                    }

                    if ($homeroomId !== null) {
                        $staffCheck = $pdo->prepare(
                            'SELECT p.id_pegawai FROM pegawai AS p '
                            . 'INNER JOIN users AS u ON u.id_user = p.id_user '
                            . 'WHERE p.id_pegawai = :id AND u.is_active = 1 LIMIT 1'
                        );
                        $staffCheck->execute(['id' => $homeroomId]);
                        if ($staffCheck->fetchColumn() === false) {
                            throw new RuntimeException('Wali kelas harus dipilih dari data pegawai dengan akun aktif.');
                        }
                    }

                    $duplicate = $pdo->prepare(
                        'SELECT id_kelas FROM kelas WHERE id_tahun_ajaran = :year_id '
                        .                         'AND nama_kelas = :nama_kelas '
                        . 'AND (:current_id_null IS NULL OR id_kelas <> :current_id_value) LIMIT 1'
                    );
                    $duplicate->execute([
                        'year_id' => $yearId,
                        'nama_kelas' => $className,
                        'current_id_null' => $classId,
                        'current_id_value' => $classId,
                    ]);
                    if ($duplicate->fetchColumn() !== false) {
                        throw new RuntimeException('Nama kelas tersebut sudah digunakan pada tahun ajaran ini.');
                    }

                    if ($isUpdate) {
                        $classLock = $pdo->prepare(
                            'SELECT id_kelas, id_tahun_ajaran FROM kelas WHERE id_kelas = :id FOR UPDATE'
                        );
                        $classLock->execute(['id' => $classId]);
                        $existingClass = $classLock->fetch();
                        if (!is_array($existingClass)) {
                            throw new RuntimeException('Kelas tidak ditemukan.');
                        }
                        if ((int) $existingClass['id_tahun_ajaran'] !== $yearId) {
                            $references = $pdo->prepare(
                                'SELECT (SELECT COUNT(*) FROM siswa WHERE id_kelas = :student_class) '
                                . '+ (SELECT COUNT(*) FROM riwayat_kelas_siswa WHERE id_kelas = :history_class) '
                                . '+ (SELECT COUNT(*) FROM jadwal_pelajaran WHERE id_kelas = :schedule_class)'
                            );
                            $references->execute([
                                'student_class' => $classId,
                                'history_class' => $classId,
                                'schedule_class' => $classId,
                            ]);
                            if ((int) $references->fetchColumn() > 0) {
                                throw new RuntimeException(
                                    'Tahun ajaran kelas dengan siswa, jadwal, atau riwayat tidak dapat diubah. '
                                    . 'Buat kelas baru pada tahun ajaran tujuan agar riwayat lama tetap akurat.'
                                );
                            }
                        }

                        $update = $pdo->prepare(
                            'UPDATE kelas SET id_tahun_ajaran = :year_id, id_wali_kelas = :homeroom_id, '
                            . 'nama_kelas = :nama_kelas, tingkat = :tingkat WHERE id_kelas = :id'
                        );
                        $update->execute([
                            'year_id' => $yearId,
                            'homeroom_id' => $homeroomId,
                            'nama_kelas' => $className,
                            'tingkat' => $level,
                            'id' => $classId,
                        ]);
                    } else {
                        $insert = $pdo->prepare(
                            'INSERT INTO kelas (id_tahun_ajaran, id_wali_kelas, nama_kelas, tingkat) '
                            . 'VALUES (:year_id, :homeroom_id, :nama_kelas, :tingkat)'
                        );
                        $insert->execute([
                            'year_id' => $yearId,
                            'homeroom_id' => $homeroomId,
                            'nama_kelas' => $className,
                            'tingkat' => $level,
                        ]);
                    }

                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                operator_classes_redirect('classes', $isUpdate ? 'class-updated' : 'class-created', ['year' => $yearId]);
            }

            if ($operation === 'assign_student') {
                $studentId = operator_classes_post_id('id_siswa', 'Siswa');
                $targetClassId = operator_classes_post_id('target_class_id', 'Kelas tujuan');
                $effectiveDate = operator_classes_post_text('effective_date', 'Tanggal efektif', 10);
                $today = (string) $pdo->query('SELECT CURRENT_DATE')->fetchColumn();

                if ($effectiveDate !== $today) {
                    throw new RuntimeException('Pemindahan kelas berlaku mulai hari ini. Muat ulang halaman untuk menggunakan tanggal terbaru.');
                }

                $pdo->beginTransaction();
                try {
                    $studentLock = $pdo->prepare(
                        'SELECT id_siswa, id_kelas, status_siswa FROM siswa WHERE id_siswa = :id FOR UPDATE'
                    );
                    $studentLock->execute(['id' => $studentId]);
                    $student = $studentLock->fetch();
                    if (!is_array($student) || $student['status_siswa'] !== 'Aktif') {
                        throw new RuntimeException('Siswa tidak ditemukan atau statusnya bukan Aktif.');
                    }

                    $target = $pdo->prepare(
                        'SELECT k.id_kelas, k.id_tahun_ajaran, ta.is_aktif '
                        . 'FROM kelas AS k INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
                        . 'WHERE k.id_kelas = :id FOR UPDATE'
                    );
                    $target->execute(['id' => $targetClassId]);
                    $targetClass = $target->fetch();
                    if (!is_array($targetClass) || (int) $targetClass['is_aktif'] !== 1) {
                        throw new RuntimeException('Kelas tujuan harus berada pada tahun ajaran aktif.');
                    }

                    $current = $pdo->prepare(
                        'SELECT id_riwayat, id_kelas, tanggal_mulai FROM riwayat_kelas_siswa '
                        . 'WHERE id_siswa = :student_id AND tanggal_selesai IS NULL '
                        . 'ORDER BY id_riwayat DESC LIMIT 1 FOR UPDATE'
                    );
                    $current->execute(['student_id' => $studentId]);
                    $currentEnrollment = $current->fetch();

                    if (is_array($currentEnrollment) && (int) $currentEnrollment['id_kelas'] === $targetClassId) {
                        throw new RuntimeException('Siswa sudah terdaftar di kelas tujuan.');
                    }

                    if (is_array($currentEnrollment) && $currentEnrollment['tanggal_mulai'] !== null
                        && $currentEnrollment['tanggal_mulai'] >= $today) {
                        throw new RuntimeException('Riwayat penempatan siswa sudah berubah hari ini. Pemindahan berikutnya dapat dilakukan besok.');
                    }

                    $overlap = $pdo->prepare(
                        'SELECT r.id_riwayat FROM riwayat_kelas_siswa AS r '
                        . 'INNER JOIN kelas AS k ON k.id_kelas = r.id_kelas '
                        . 'WHERE r.id_siswa = :student_id AND k.id_tahun_ajaran = :year_id '
                        . 'AND (r.tanggal_mulai IS NULL OR r.tanggal_mulai <= :today_start) '
                        . 'AND (r.tanggal_selesai IS NULL OR r.tanggal_selesai >= :today_end) '
                        . 'AND (:current_id_null IS NULL OR r.id_riwayat <> :current_id_value) LIMIT 1'
                    );
                    $overlap->execute([
                        'student_id' => $studentId,
                        'year_id' => (int) $targetClass['id_tahun_ajaran'],
                        'today_start' => $today,
                        'today_end' => $today,
                        'current_id_null' => is_array($currentEnrollment) ? (int) $currentEnrollment['id_riwayat'] : null,
                        'current_id_value' => is_array($currentEnrollment) ? (int) $currentEnrollment['id_riwayat'] : null,
                    ]);
                    if ($overlap->fetchColumn() !== false) {
                        throw new RuntimeException('Siswa sudah memiliki penempatan pada tahun ajaran ini. Periksa riwayat sebelum memindahkannya.');
                    }

                    if (is_array($currentEnrollment)) {
                        $close = $pdo->prepare(
                            'UPDATE riwayat_kelas_siswa SET tanggal_selesai = DATE_SUB(:today, INTERVAL 1 DAY) '
                            . 'WHERE id_riwayat = :id AND tanggal_selesai IS NULL'
                        );
                        $close->execute([
                            'today' => $today,
                            'id' => (int) $currentEnrollment['id_riwayat'],
                        ]);
                    }

                    $insertHistory = $pdo->prepare(
                        'INSERT INTO riwayat_kelas_siswa (id_siswa, id_kelas, tanggal_mulai, tanggal_selesai, id_operator) '
                        . 'VALUES (:student_id, :class_id, :start_date, NULL, :operator_id)'
                    );
                    $insertHistory->execute([
                        'student_id' => $studentId,
                        'class_id' => $targetClassId,
                        'start_date' => $today,
                        'operator_id' => (int) $operator['id_user'],
                    ]);

                    $updateStudent = $pdo->prepare('UPDATE siswa SET id_kelas = :class_id WHERE id_siswa = :student_id');
                    $updateStudent->execute(['class_id' => $targetClassId, 'student_id' => $studentId]);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                operator_classes_redirect('students', 'student-moved', ['year' => (int) $targetClass['id_tahun_ajaran']]);
            }

            throw new RuntimeException('Operasi tidak dikenal.');
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $exception->getCode() === '23000') {
                $errorMessage = 'Data tahun ajaran, kelas, atau penempatan siswa bertentangan dengan data yang sudah ada.';
            } else {
                error_log('Operator class management database error: ' . $exception->getMessage());
                http_response_code(500);
                $errorMessage = 'Perubahan tidak dapat disimpan karena terjadi kesalahan database.';
            }
        } catch (RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        }
    }
}

$years = $pdo->query(
    'SELECT ta.id_tahun_ajaran, ta.nama_tahun, ta.semester, ta.is_aktif, COUNT(DISTINCT k.id_kelas) AS jumlah_kelas '
    . 'FROM tahun_ajaran AS ta LEFT JOIN kelas AS k ON k.id_tahun_ajaran = ta.id_tahun_ajaran '
    . 'GROUP BY ta.id_tahun_ajaran, ta.nama_tahun, ta.semester, ta.is_aktif '
    . 'ORDER BY ta.nama_tahun DESC, FIELD(ta.semester, \'Ganjil\', \'Genap\')'
)->fetchAll();
$yearById = [];
foreach ($years as $year) {
    $yearById[(int) $year['id_tahun_ajaran']] = $year;
}

$activeYear = null;
foreach ($years as $year) {
    if ((int) $year['is_aktif'] === 1) {
        $activeYear = $year;
        break;
    }
}

$selectedYearId = isset($_GET['year']) && is_string($_GET['year']) && ctype_digit($_GET['year'])
    ? (int) $_GET['year']
    : (int) ($activeYear['id_tahun_ajaran'] ?? ($years[0]['id_tahun_ajaran'] ?? 0));
$selectedYear = $yearById[$selectedYearId] ?? null;

$classId = isset($_GET['id']) && is_string($_GET['id']) && ctype_digit($_GET['id'])
    ? (int) $_GET['id']
    : null;
$selectedClass = null;
if ($classId !== null && $tab === 'classes') {
    $classQuery = $pdo->prepare(
        'SELECT k.id_kelas, k.id_tahun_ajaran, k.id_wali_kelas, k.nama_kelas, k.tingkat, '
        . 'ta.nama_tahun, ta.semester, ta.is_aktif, p.nama_lengkap AS wali_nama '
        . 'FROM kelas AS k INNER JOIN tahun_ajaran AS ta ON ta.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'LEFT JOIN pegawai AS p ON p.id_pegawai = k.id_wali_kelas WHERE k.id_kelas = :id LIMIT 1'
    );
    $classQuery->execute(['id' => $classId]);
    $selectedClass = $classQuery->fetch() ?: null;
    if ($selectedClass !== null) {
        $selectedYearId = (int) $selectedClass['id_tahun_ajaran'];
        $selectedYear = $yearById[$selectedYearId] ?? null;
    }
}

$staff = $pdo->query(
    'SELECT p.id_pegawai, p.nama_lengkap, p.nip, p.jabatan, r.nama_role '
    . 'FROM pegawai AS p INNER JOIN users AS u ON u.id_user = p.id_user '
    . 'INNER JOIN roles AS r ON r.id_role = u.id_role WHERE u.is_active = 1 '
    . 'ORDER BY p.nama_lengkap'
)->fetchAll();

$noticeMessages = [
    'year-created' => 'Tahun ajaran berhasil ditambahkan.',
    'year-updated' => 'Informasi tahun ajaran berhasil diperbarui.',
    'year-activated' => 'Tahun ajaran aktif berhasil diganti. Tahun ajaran lain otomatis dinonaktifkan.',
    'class-created' => 'Kelas berhasil ditambahkan.',
    'class-updated' => 'Informasi kelas berhasil diperbarui.',
    'student-moved' => 'Penempatan siswa berhasil diperbarui. Riwayat kelas sebelumnya tetap tersimpan.',
];
$noticeKey = $_GET['notice'] ?? '';
$noticeMessage = is_string($noticeKey) ? ($noticeMessages[$noticeKey] ?? null) : null;

$yearAction = $tab === 'years' ? $action : '';
$classAction = $tab === 'classes' ? $action : '';
$yearActionId = $yearAction !== 'create' ? $classId : null;
$yearRecord = null;
if (in_array($yearAction, ['edit', 'view'], true) && $yearActionId !== null) {
    $yearRecord = $yearById[$yearActionId] ?? null;
    if ($yearRecord === null) {
        http_response_code(404);
        $errorMessage = 'Tahun ajaran tidak ditemukan.';
        $yearAction = '';
    }
}

if (in_array($classAction, ['edit', 'view'], true) && $selectedClass === null) {
    http_response_code(404);
    $errorMessage = 'Kelas tidak ditemukan.';
    $classAction = '';
}

$classes = [];
$classStudents = [];
$studentRows = [];
$activeStudents = [];
$targetClasses = [];
$classFilter = isset($_GET['class']) && is_string($_GET['class']) && ctype_digit($_GET['class'])
    ? (int) $_GET['class']
    : 0;
$today = (string) $pdo->query('SELECT CURRENT_DATE')->fetchColumn();

if ($tab === 'classes' && $classAction === '') {
    $query = $pdo->prepare(
        'SELECT k.id_kelas, k.id_tahun_ajaran, k.nama_kelas, k.tingkat, k.id_wali_kelas, '
        . 'p.nama_lengkap AS wali_nama, COUNT(DISTINCT CASE '
        . 'WHEN (h.tanggal_mulai IS NULL OR h.tanggal_mulai <= CURRENT_DATE) '
        . 'AND (h.tanggal_selesai IS NULL OR h.tanggal_selesai >= CURRENT_DATE) '
        . 'THEN h.id_siswa END) AS jumlah_siswa '
        . 'FROM kelas AS k LEFT JOIN pegawai AS p ON p.id_pegawai = k.id_wali_kelas '
        . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_kelas = k.id_kelas '
        . 'WHERE k.id_tahun_ajaran = :year_id '
        . 'GROUP BY k.id_kelas, k.id_tahun_ajaran, k.nama_kelas, k.tingkat, k.id_wali_kelas, p.nama_lengkap '
        . 'ORDER BY k.tingkat, k.nama_kelas'
    );
    $query->execute(['year_id' => $selectedYearId]);
    $classes = $query->fetchAll();
}

if ($tab === 'classes' && $classAction === 'view' && $selectedClass !== null) {
    $query = $pdo->prepare(
        'SELECT h.id_riwayat, h.tanggal_mulai, h.tanggal_selesai, s.id_siswa, s.nisn, s.nama_lengkap, '
        . 's.status_siswa, u.username, h.id_operator, op.username AS operator_username '
        . 'FROM riwayat_kelas_siswa AS h INNER JOIN siswa AS s ON s.id_siswa = h.id_siswa '
        . 'INNER JOIN users AS u ON u.id_user = s.id_user '
        . 'LEFT JOIN users AS op ON op.id_user = h.id_operator '
        . 'WHERE h.id_kelas = :class_id ORDER BY h.tanggal_mulai IS NOT NULL, h.tanggal_mulai DESC, s.nama_lengkap'
    );
    $query->execute(['class_id' => (int) $selectedClass['id_kelas']]);
    $classStudents = $query->fetchAll();
}

if ($tab === 'classes' && in_array($classAction, ['create', 'edit'], true)) {
    $selectedClassYear = isset($formValues['id_tahun_ajaran'])
        ? (int) $formValues['id_tahun_ajaran']
        : (int) ($selectedClass['id_tahun_ajaran'] ?? $selectedYearId);
    if (!isset($yearById[$selectedClassYear])) {
        $selectedClassYear = $selectedYearId;
    }
}

if ($tab === 'students') {
    $query = $pdo->prepare(
        'SELECT h.id_riwayat, h.id_siswa, h.id_kelas, h.tanggal_mulai, h.tanggal_selesai, '
        . 's.nisn, s.nama_lengkap, s.status_siswa, u.username, k.nama_kelas, k.tingkat, '
        . 'op.username AS operator_username '
        . 'FROM riwayat_kelas_siswa AS h INNER JOIN siswa AS s ON s.id_siswa = h.id_siswa '
        . 'INNER JOIN users AS u ON u.id_user = s.id_user '
        . 'INNER JOIN kelas AS k ON k.id_kelas = h.id_kelas '
        . 'LEFT JOIN users AS op ON op.id_user = h.id_operator '
        . 'WHERE k.id_tahun_ajaran = :year_id '
        . 'AND (:class_id = 0 OR h.id_kelas = :filter_class) '
        . 'ORDER BY h.tanggal_mulai IS NULL DESC, h.tanggal_mulai DESC, k.tingkat, k.nama_kelas, s.nama_lengkap'
    );
    $query->execute([
        'year_id' => $selectedYearId,
        'class_id' => $classFilter,
        'filter_class' => $classFilter,
    ]);
    $studentRows = $query->fetchAll();

    if ($activeYear !== null && $selectedYearId === (int) $activeYear['id_tahun_ajaran']) {
        $activeStudents = $pdo->query(
            'SELECT s.id_siswa, s.nisn, s.nama_lengkap, k.nama_kelas, h.id_riwayat '
            . 'FROM siswa AS s LEFT JOIN riwayat_kelas_siswa AS h ON h.id_siswa = s.id_siswa '
            . 'AND h.tanggal_selesai IS NULL '
            . 'LEFT JOIN kelas AS k ON k.id_kelas = h.id_kelas '
            . 'WHERE s.status_siswa = \'Aktif\' ORDER BY s.nama_lengkap'
        )->fetchAll();
        $targetQuery = $pdo->prepare(
            'SELECT id_kelas, nama_kelas, tingkat FROM kelas WHERE id_tahun_ajaran = :year_id ORDER BY tingkat, nama_kelas'
        );
        $targetQuery->execute(['year_id' => $selectedYearId]);
        $targetClasses = $targetQuery->fetchAll();
    }
}

$formatDate = static function (mixed $value): string {
    if (!is_string($value) || $value === '') {
        return 'Tanggal awal belum tercatat';
    }
    $timestamp = strtotime($value);
    return $timestamp === false ? $value : date('d/m/Y', $timestamp);
};
$baseUrl = app_url('pages/operator-classes.php');
$tabUrl = static fn(string $target): string => $baseUrl . '?tab=' . rawurlencode($target);

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Manajemen Kelas dan Tahun Ajaran | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
    <script src="<?= escape_html(app_url('assets/js/operator-users.js')) ?>" defer></script>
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
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" aria-current="page"><span class="nav-marker" aria-hidden="true"></span><span>Manajemen Kelas</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-qr.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>QR Code Siswa</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kedatangan</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Presensi Kepulangan</span></a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-schedule.php')) ?>"><span class="nav-marker" aria-hidden="true"></span><span>Mata Pelajaran &amp; Jadwal</span></a>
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
                <div class="dashboard-heading"><h1>Manajemen Kelas dan Tahun Ajaran</h1><p class="operator-current-date">Kelola periode akademik, rombongan belajar, dan riwayat penempatan siswa.</p></div>
                <div class="operator-user-label"><span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($operator['username'], 0, 1))) ?></span><strong><?= escape_html($operator['role_name']) ?></strong></div>
            </header>

            <section class="dashboard-content operator-management-content">
                <div class="management-overview">
                    <article class="management-overview-card"><span>Tahun ajaran</span><strong><?= count($years) ?></strong></article>
                    <article class="management-overview-card"><span>Kelas<?= $activeYear !== null ? ' pada periode aktif' : '' ?></span><strong><?= (int) ($activeYear['jumlah_kelas'] ?? 0) ?></strong></article>
                    <article class="management-overview-card"><span>Tahun ajaran aktif</span><strong class="management-overview-active"><?= escape_html($activeYear !== null ? $activeYear['nama_tahun'] . ' · ' . $activeYear['semester'] : 'Belum diatur') ?></strong></article>
                </div>

                <?php if ($activeYear === null): ?>
                    <div class="management-alert error" role="alert">Belum ada tahun ajaran aktif. Aktifkan satu tahun ajaran sebelum mengelola penempatan kelas siswa.</div>
                <?php endif; ?>
                <?php if ($noticeMessage !== null): ?><div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div><?php endif; ?>
                <?php if ($errorMessage !== null): ?><div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div><?php endif; ?>

                <nav class="management-tabs" aria-label="Bagian manajemen kelas">
                    <a class="management-tab<?= $tab === 'years' ? ' active' : '' ?>" href="<?= escape_html($tabUrl('years')) ?>"<?= $tab === 'years' ? ' aria-current="page"' : '' ?>>Tahun Ajaran</a>
                    <a class="management-tab<?= $tab === 'classes' ? ' active' : '' ?>" href="<?= escape_html($tabUrl('classes')) ?>"<?= $tab === 'classes' ? ' aria-current="page"' : '' ?>>Data Kelas</a>
                    <a class="management-tab<?= $tab === 'students' ? ' active' : '' ?>" href="<?= escape_html($tabUrl('students')) ?>"<?= $tab === 'students' ? ' aria-current="page"' : '' ?>>Penempatan Siswa</a>
                </nav>

                <?php if ($tab === 'years' && $yearAction === 'create'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Tambah tahun ajaran</h2><p>Aktifkan periode baru bila siap digunakan. Periode lain otomatis menjadi nonaktif.</p></div></div>
                        <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=years&action=create') ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="create_year">
                            <div class="management-form-grid">
                                <div class="management-form-field"><label for="year-name">Tahun ajaran</label><input id="year-name" name="nama_tahun" maxlength="15" placeholder="2026/2027" required value="<?= escape_html(is_string($formValues['nama_tahun'] ?? null) ? $formValues['nama_tahun'] : '') ?>"></div>
                                <div class="management-form-field"><label for="year-semester">Semester</label><select id="year-semester" name="semester" required><option value="Ganjil"<?= ($formValues['semester'] ?? 'Ganjil') === 'Ganjil' ? ' selected' : '' ?>>Ganjil</option><option value="Genap"<?= ($formValues['semester'] ?? '') === 'Genap' ? ' selected' : '' ?>>Genap</option></select></div>
                                <div class="management-form-field full-width"><label><input type="checkbox" name="is_aktif" value="1"<?= ($formValues['is_aktif'] ?? null) === '1' ? ' checked' : '' ?>> Jadikan tahun ajaran aktif</label><span class="field-hint">Sistem hanya mengizinkan satu periode aktif.</span></div>
                            </div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan tahun ajaran</button><a class="management-action-link" href="<?= escape_html($tabUrl('years')) ?>">Batal</a></div>
                        </form>
                    </section>

                <?php elseif ($tab === 'years' && in_array($yearAction, ['edit', 'view'], true) && is_array($yearRecord)): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2><?= $yearAction === 'view' ? 'Detail tahun ajaran' : 'Ubah tahun ajaran' ?></h2><p><?= escape_html($yearRecord['nama_tahun'] . ' · ' . $yearRecord['semester']) ?></p></div><a class="management-action-link" href="<?= escape_html($tabUrl('years')) ?>">Kembali ke daftar</a></div>
                        <?php if ($yearAction === 'view'): ?>
                            <dl class="management-detail-grid">
                                <div class="management-detail-item"><dt>Tahun ajaran</dt><dd><?= escape_html($yearRecord['nama_tahun']) ?></dd></div>
                                <div class="management-detail-item"><dt>Semester</dt><dd><?= escape_html($yearRecord['semester']) ?></dd></div>
                                <div class="management-detail-item"><dt>Status</dt><dd><span class="management-status<?= (int) $yearRecord['is_aktif'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $yearRecord['is_aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></dd></div>
                                <div class="management-detail-item"><dt>Jumlah kelas</dt><dd><?= (int) $yearRecord['jumlah_kelas'] ?></dd></div>
                            </dl>
                        <?php else: ?>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=years&action=edit&id=' . (int) $yearRecord['id_tahun_ajaran']) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="update_year"><input type="hidden" name="id_tahun_ajaran" value="<?= (int) $yearRecord['id_tahun_ajaran'] ?>">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="edit-year-name">Tahun ajaran</label><input id="edit-year-name" name="nama_tahun" maxlength="15" required value="<?= escape_html(is_string($formValues['nama_tahun'] ?? null) ? $formValues['nama_tahun'] : $yearRecord['nama_tahun']) ?>"></div>
                                    <div class="management-form-field"><label for="edit-year-semester">Semester</label><select id="edit-year-semester" name="semester" required><option value="Ganjil"<?= ($formValues['semester'] ?? $yearRecord['semester']) === 'Ganjil' ? ' selected' : '' ?>>Ganjil</option><option value="Genap"<?= ($formValues['semester'] ?? $yearRecord['semester']) === 'Genap' ? ' selected' : '' ?>>Genap</option></select></div>
                                    <div class="management-form-field full-width"><label><input type="checkbox" name="is_aktif" value="1"<?= (($formValues['is_aktif'] ?? null) === '1' || (!isset($formValues['is_aktif']) && (int) $yearRecord['is_aktif'] === 1)) ? ' checked' : '' ?>> Tahun ajaran aktif</label><span class="field-hint">Untuk menonaktifkan periode aktif, aktifkan periode pengganti melalui daftar tahun ajaran.</span></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan perubahan</button><a class="management-action-link" href="<?= escape_html($tabUrl('years')) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>

                <?php elseif ($tab === 'years'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Daftar tahun ajaran</h2><p>Satu tahun ajaran aktif berlaku untuk penempatan kelas siswa.</p></div><a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=years&action=create') ?>">Tambah tahun ajaran</a></div>
                        <div class="management-table-wrap">
                            <table class="management-table">
                                <thead><tr><th>Tahun ajaran</th><th>Semester</th><th>Jumlah kelas</th><th>Status</th><th>Tindakan</th></tr></thead>
                                <tbody>
                                <?php if ($years === []): ?><tr><td class="management-empty" colspan="5">Belum ada tahun ajaran. Tambahkan periode untuk mulai mengelola kelas.</td></tr>
                                <?php else: foreach ($years as $year): ?>
                                    <tr>
                                        <td><strong><?= escape_html($year['nama_tahun']) ?></strong></td>
                                        <td><?= escape_html($year['semester']) ?></td>
                                        <td><?= (int) $year['jumlah_kelas'] ?></td>
                                        <td><span class="management-status<?= (int) $year['is_aktif'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $year['is_aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                                        <td><div class="management-actions">
                                            <a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=years&action=view&id=' . (int) $year['id_tahun_ajaran']) ?>">Detail</a>
                                            <a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=years&action=edit&id=' . (int) $year['id_tahun_ajaran']) ?>">Ubah</a>
                                            <?php if ((int) $year['is_aktif'] !== 1): ?>
                                                <form method="post" action="<?= escape_html($baseUrl . '?tab=years') ?>" data-confirm="Aktifkan tahun ajaran ini? Tahun ajaran aktif saat ini akan dinonaktifkan.">
                                                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="activate_year"><input type="hidden" name="id_tahun_ajaran" value="<?= (int) $year['id_tahun_ajaran'] ?>">
                                                    <button class="management-button" type="submit">Jadikan aktif</button>
                                                </form>
                                            <?php endif; ?>
                                        </div></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>

                <?php elseif ($tab === 'classes' && $classAction === 'create'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Tambah kelas</h2><p>Pilih tahun ajaran, tingkat VII–IX, nama kelas, dan wali kelas dari data pegawai yang tersedia.</p></div></div>
                        <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=classes&action=create') ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="create_class">
                            <div class="management-form-grid">
                                <div class="management-form-field"><label for="class-year">Tahun ajaran</label><select id="class-year" name="id_tahun_ajaran" required><?php foreach ($years as $year): ?><option value="<?= (int) $year['id_tahun_ajaran'] ?>"<?= (int) ($formValues['id_tahun_ajaran'] ?? $selectedYearId) === (int) $year['id_tahun_ajaran'] ? ' selected' : '' ?>><?= escape_html($year['nama_tahun'] . ' · ' . $year['semester'] . ((int) $year['is_aktif'] === 1 ? ' (Aktif)' : '')) ?></option><?php endforeach; ?></select></div>
                                <div class="management-form-field"><label for="class-level">Tingkat</label><select id="class-level" name="tingkat" required><?php foreach ([7 => 'VII', 8 => 'VIII', 9 => 'IX'] as $level => $roman): ?><option value="<?= $level ?>"<?= (string) ($formValues['tingkat'] ?? '7') === (string) $level ? ' selected' : '' ?>><?= $roman ?></option><?php endforeach; ?></select></div>
                                <div class="management-form-field"><label for="class-name">Nama kelas</label><input id="class-name" name="nama_kelas" maxlength="20" placeholder="VII-A" required value="<?= escape_html(is_string($formValues['nama_kelas'] ?? null) ? $formValues['nama_kelas'] : '') ?>"><span class="field-hint">Nama harus sesuai tingkat yang dipilih, misalnya VII-A.</span></div>
                                <div class="management-form-field"><label for="class-homeroom">Wali kelas</label><select id="class-homeroom" name="id_wali_kelas"><option value="">Belum ditentukan</option><?php foreach ($staff as $member): ?><option value="<?= (int) $member['id_pegawai'] ?>"<?= (string) ($formValues['id_wali_kelas'] ?? '') === (string) $member['id_pegawai'] ? ' selected' : '' ?>><?= escape_html($member['nama_lengkap'] . ' · ' . $member['jabatan']) ?></option><?php endforeach; ?></select></div>
                            </div>
                            <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan kelas</button><a class="management-action-link" href="<?= escape_html($tabUrl('classes')) ?>">Batal</a></div>
                        </form>
                    </section>

                <?php elseif ($tab === 'classes' && in_array($classAction, ['edit', 'view'], true) && is_array($selectedClass)): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2><?= $classAction === 'view' ? 'Detail kelas' : 'Ubah kelas' ?></h2><p><?= escape_html($selectedClass['nama_kelas'] . ' · ' . $selectedClass['nama_tahun'] . ' · ' . $selectedClass['semester']) ?></p></div><a class="management-action-link" href="<?= escape_html($tabUrl('classes') . '&year=' . (int) $selectedClass['id_tahun_ajaran']) ?>">Kembali ke daftar kelas</a></div>
                        <?php if ($classAction === 'view'): ?>
                            <?php
                            $currentMembers = count(array_filter($classStudents, static fn(array $student): bool =>
                                ($student['tanggal_selesai'] === null)
                            ));
                            ?>
                            <dl class="management-detail-grid">
                                <div class="management-detail-item"><dt>Nama kelas</dt><dd><?= escape_html($selectedClass['nama_kelas']) ?></dd></div>
                                <div class="management-detail-item"><dt>Tingkat</dt><dd><?= ['7' => 'VII', '8' => 'VIII', '9' => 'IX'][(string) $selectedClass['tingkat']] ?? (string) $selectedClass['tingkat'] ?></dd></div>
                                <div class="management-detail-item"><dt>Tahun ajaran</dt><dd><?= escape_html($selectedClass['nama_tahun'] . ' · ' . $selectedClass['semester']) ?></dd></div>
                                <div class="management-detail-item"><dt>Wali kelas</dt><dd><?= escape_html($selectedClass['wali_nama'] ?? 'Belum ditentukan') ?></dd></div>
                                <div class="management-detail-item"><dt>Siswa saat ini</dt><dd><?= $currentMembers ?></dd></div>
                                <div class="management-detail-item"><dt>Status periode</dt><dd><?= (int) $selectedClass['is_aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></dd></div>
                            </dl>
                            <div class="management-card-heading"><div><h2>Daftar siswa dan riwayat penempatan</h2><p>Penempatan berakhir tetap ditampilkan untuk menjaga jejak kelas.</p></div></div>
                            <div class="management-table-wrap">
                                <table class="management-table"><thead><tr><th>Siswa</th><th>NISN</th><th>Username</th><th>Periode penempatan</th><th>Status siswa</th><th>Dicatat oleh</th></tr></thead><tbody>
                                    <?php if ($classStudents === []): ?><tr><td colspan="6" class="management-empty">Belum ada siswa yang ditempatkan ke kelas ini.</td></tr>
                                    <?php else: foreach ($classStudents as $student): ?>
                                        <tr><td><strong><?= escape_html($student['nama_lengkap']) ?></strong></td><td><?= escape_html($student['nisn']) ?></td><td><?= escape_html($student['username']) ?></td><td><?= escape_html($formatDate($student['tanggal_mulai']) . ' – ' . ($student['tanggal_selesai'] === null ? 'Sekarang' : $formatDate($student['tanggal_selesai']))) ?></td><td><?= escape_html($student['status_siswa']) ?></td><td><?= escape_html($student['operator_username'] ?? 'Snapshot awal') ?></td></tr>
                                    <?php endforeach; endif; ?>
                                </tbody></table>
                            </div>
                        <?php else: ?>
                            <div class="management-alert info">Kelas yang memiliki jadwal atau riwayat presensi tetap dipertahankan. Perubahan data kelas tidak menghapus riwayatnya.</div>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=classes&action=edit&id=' . (int) $selectedClass['id_kelas']) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="update_class"><input type="hidden" name="id_kelas" value="<?= (int) $selectedClass['id_kelas'] ?>">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="edit-class-year">Tahun ajaran</label><select id="edit-class-year" name="id_tahun_ajaran" required><?php foreach ($years as $year): ?><option value="<?= (int) $year['id_tahun_ajaran'] ?>"<?= (int) ($formValues['id_tahun_ajaran'] ?? $selectedClass['id_tahun_ajaran']) === (int) $year['id_tahun_ajaran'] ? ' selected' : '' ?>><?= escape_html($year['nama_tahun'] . ' · ' . $year['semester']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="edit-class-level">Tingkat</label><select id="edit-class-level" name="tingkat" required><?php foreach ([7 => 'VII', 8 => 'VIII', 9 => 'IX'] as $level => $roman): ?><option value="<?= $level ?>"<?= (int) ($formValues['tingkat'] ?? $selectedClass['tingkat']) === $level ? ' selected' : '' ?>><?= $roman ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="edit-class-name">Nama kelas</label><input id="edit-class-name" name="nama_kelas" maxlength="20" required value="<?= escape_html(is_string($formValues['nama_kelas'] ?? null) ? $formValues['nama_kelas'] : $selectedClass['nama_kelas']) ?>"></div>
                                    <div class="management-form-field"><label for="edit-class-homeroom">Wali kelas</label><select id="edit-class-homeroom" name="id_wali_kelas"><option value="">Belum ditentukan</option><?php foreach ($staff as $member): ?><option value="<?= (int) $member['id_pegawai'] ?>"<?= (string) ($formValues['id_wali_kelas'] ?? $selectedClass['id_wali_kelas']) === (string) $member['id_pegawai'] ? ' selected' : '' ?>><?= escape_html($member['nama_lengkap'] . ' · ' . $member['jabatan']) ?></option><?php endforeach; ?></select></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan perubahan</button><a class="management-action-link" href="<?= escape_html($tabUrl('classes') . '&year=' . (int) $selectedClass['id_tahun_ajaran']) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>

                <?php elseif ($tab === 'classes'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Daftar kelas</h2><p>Pilih tahun ajaran untuk melihat kelas, wali kelas, dan jumlah siswa saat ini.</p></div><a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=classes&action=create&year=' . $selectedYearId) ?>">Tambah kelas</a></div>
                        <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="tab" value="classes"><div class="management-filter-field"><label for="class-year-filter">Tahun ajaran</label><select id="class-year-filter" name="year"><?php foreach ($years as $year): ?><option value="<?= (int) $year['id_tahun_ajaran'] ?>"<?= (int) $year['id_tahun_ajaran'] === $selectedYearId ? ' selected' : '' ?>><?= escape_html($year['nama_tahun'] . ' · ' . $year['semester'] . ((int) $year['is_aktif'] === 1 ? ' (Aktif)' : '')) ?></option><?php endforeach; ?></select></div><button class="management-button" type="submit">Tampilkan</button>
                        </form>
                        <div class="management-table-wrap">
                            <table class="management-table"><thead><tr><th>Kelas</th><th>Tingkat</th><th>Wali kelas</th><th>Jumlah siswa</th><th>Tindakan</th></tr></thead><tbody>
                                <?php if ($selectedYear === null): ?><tr><td colspan="5" class="management-empty">Tambahkan tahun ajaran terlebih dahulu.</td></tr>
                                <?php elseif ($classes === []): ?><tr><td colspan="5" class="management-empty">Belum ada kelas pada <?= escape_html($selectedYear['nama_tahun'] . ' · ' . $selectedYear['semester']) ?>.</td></tr>
                                <?php else: foreach ($classes as $class): ?>
                                    <tr><td><strong><?= escape_html($class['nama_kelas']) ?></strong><small><?= escape_html($selectedYear['nama_tahun'] . ' · ' . $selectedYear['semester']) ?></small></td><td><?= ['7' => 'VII', '8' => 'VIII', '9' => 'IX'][(string) $class['tingkat']] ?? (string) $class['tingkat'] ?></td><td><?= escape_html($class['wali_nama'] ?? 'Belum ditentukan') ?></td><td><?= (int) $class['jumlah_siswa'] ?></td><td><div class="management-actions"><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=classes&action=view&id=' . (int) $class['id_kelas']) ?>">Detail</a><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=classes&action=edit&id=' . (int) $class['id_kelas']) ?>">Ubah</a></div></td></tr>
                                <?php endforeach; endif; ?>
                            </tbody></table>
                        </div>
                    </section>

                <?php else: ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Penempatan siswa</h2><p>Perpindahan berlaku mulai hari ini. Kelas sebelumnya disimpan dalam riwayat dan tetap terkait dengan presensi lama.</p></div></div>
                        <form class="management-filter-form management-spaced" method="get" action="<?= escape_html($baseUrl) ?>">
                            <input type="hidden" name="tab" value="students">
                            <div class="management-filter-field"><label for="placement-year-filter">Tahun ajaran</label><select id="placement-year-filter" name="year"><?php foreach ($years as $year): ?><option value="<?= (int) $year['id_tahun_ajaran'] ?>"<?= (int) $year['id_tahun_ajaran'] === $selectedYearId ? ' selected' : '' ?>><?= escape_html($year['nama_tahun'] . ' · ' . $year['semester'] . ((int) $year['is_aktif'] === 1 ? ' (Aktif)' : '')) ?></option><?php endforeach; ?></select></div>
                            <div class="management-filter-field"><label for="placement-class-filter">Kelas</label><select id="placement-class-filter" name="class"><option value="0">Semua kelas</option><?php foreach ($pdo->query('SELECT id_kelas,nama_kelas,tingkat FROM kelas WHERE id_tahun_ajaran = ' . (int) $selectedYearId . ' ORDER BY tingkat,nama_kelas') as $classOption): ?><option value="<?= (int) $classOption['id_kelas'] ?>"<?= $classFilter === (int) $classOption['id_kelas'] ? ' selected' : '' ?>><?= escape_html($classOption['nama_kelas']) ?></option><?php endforeach; ?></select></div>
                            <button class="management-button" type="submit">Tampilkan</button>
                        </form>

                        <?php if ($activeYear === null): ?>
                            <div class="management-alert info">Aktifkan tahun ajaran terlebih dahulu untuk menempatkan atau memindahkan siswa.</div>
                        <?php elseif ($selectedYearId === (int) $activeYear['id_tahun_ajaran'] && $targetClasses !== []): ?>
                            <form class="management-form-section" method="post" action="<?= escape_html($baseUrl . '?tab=students&year=' . $selectedYearId) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="assign_student"><input type="hidden" name="effective_date" value="<?= escape_html($today) ?>">
                                <h3>Tempatkan atau pindahkan siswa ke tahun ajaran aktif</h3>
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="placement-student">Siswa aktif</label><select id="placement-student" name="id_siswa" required><option value="">Pilih siswa</option><?php foreach ($activeStudents as $student): ?><option value="<?= (int) $student['id_siswa'] ?>"><?= escape_html($student['nama_lengkap'] . ' · ' . $student['nisn'] . ($student['nama_kelas'] !== null ? ' · saat ini ' . $student['nama_kelas'] : ' · belum ditempatkan')) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="placement-target">Kelas tujuan</label><select id="placement-target" name="target_class_id" required><option value="">Pilih kelas</option><?php foreach ($targetClasses as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"><?= escape_html($class['nama_kelas'] . ' · Tingkat ' . $class['tingkat']) ?></option><?php endforeach; ?></select></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan penempatan</button><span class="field-hint">Tanggal efektif: <?= escape_html($formatDate($today)) ?>.</span></div>
                            </form>
                        <?php elseif ($selectedYearId === (int) ($activeYear['id_tahun_ajaran'] ?? 0)): ?>
                            <div class="management-alert info">Tambahkan kelas pada tahun ajaran aktif sebelum menempatkan siswa.</div>
                        <?php else: ?>
                            <div class="management-alert info">Daftar pada periode nonaktif hanya untuk melihat riwayat. Aktifkan periode ini untuk mengelola penempatan.</div>
                        <?php endif; ?>

                        <div class="management-card-heading management-history-heading"><div><h2>Daftar dan riwayat kelas siswa</h2><p>Riwayat lama dengan tanggal awal yang belum diketahui ditandai secara khusus.</p></div></div>
                        <div class="management-table-wrap">
                            <table class="management-table"><thead><tr><th>Siswa</th><th>Kelas</th><th>Periode</th><th>Status</th><th>Dicatat oleh</th></tr></thead><tbody>
                                <?php if ($studentRows === []): ?><tr><td colspan="5" class="management-empty">Belum ada riwayat penempatan untuk filter ini.</td></tr>
                                <?php else: foreach ($studentRows as $student): ?>
                                    <?php $isCurrentPlacement = $student['tanggal_selesai'] === null; ?>
                                    <tr><td><strong><?= escape_html($student['nama_lengkap']) ?></strong><small><?= escape_html($student['nisn'] . ' · ' . $student['username']) ?></small></td><td><?= escape_html($student['nama_kelas']) ?></td><td><?= escape_html($formatDate($student['tanggal_mulai']) . ' – ' . ($isCurrentPlacement ? 'Sekarang' : $formatDate($student['tanggal_selesai']))) ?></td><td><span class="management-status<?= $isCurrentPlacement ? ' active' : ' inactive' ?>"><?= $isCurrentPlacement ? 'Penempatan aktif' : escape_html($student['status_siswa'] === 'Aktif' ? 'Riwayat' : $student['status_siswa']) ?></span></td><td><?= escape_html($student['operator_username'] ?? 'Snapshot awal') ?></td></tr>
                                <?php endforeach; endif; ?>
                            </tbody></table>
                        </div>
                    </section>
                <?php endif; ?>
            </section>
        </main>
    </div>
</body>
</html>
