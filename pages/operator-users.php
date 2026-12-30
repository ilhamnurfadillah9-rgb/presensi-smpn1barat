<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/qr_tokens.php';

$user = require_role('operator');
$pdo = database_connection();

function operator_users_post_text(string $key, string $label, int $maxLength, bool $required = true): string
{
    $value = $_POST[$key] ?? null;

    if (!is_string($value)) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    $value = trim($value);

    if ($required && $value === '') {
        throw new RuntimeException($label . ' wajib diisi.');
    }

    if (
        preg_match('/\p{C}/u', $value) === 1
        || preg_match('/\A.{0,' . $maxLength . '}\z/us', $value) !== 1
    ) {
        throw new RuntimeException($label . ' melebihi batas panjang atau berisi karakter yang tidak valid.');
    }

    return $value;
}

function operator_users_post_id(string $key, string $label): int
{
    $value = $_POST[$key] ?? null;

    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
        throw new RuntimeException($label . ' tidak valid.');
    }

    return (int) $value;
}

function operator_users_password(string $key, string $label): string
{
    $value = $_POST[$key] ?? null;

    if (!is_string($value) || strlen($value) < 12 || strlen($value) > 1024) {
        throw new RuntimeException($label . ' harus berisi 12 sampai 1024 byte.');
    }

    return $value;
}

function operator_users_form_value(array $values, string $key, mixed $default = ''): string
{
    $value = $values[$key] ?? $default;

    return is_scalar($value) ? (string) $value : '';
}

function operator_users_redirect(string $tab, string $notice): never
{
    redirect(app_url('pages/operator-users.php') . '?tab=' . rawurlencode($tab) . '&notice=' . rawurlencode($notice));
}

$allowedRoleCodes = [
    'operator',
    'guru_mapel',
    'guru_piket',
    'wali_kelas',
    'guru_bk',
    'waka_kesiswaan',
    'kepala_sekolah',
    'siswa',
];
$roles = $pdo->query('SELECT id_role, kode_role, nama_role FROM roles ORDER BY id_role')->fetchAll();
$roleById = [];
$roleByCode = [];

foreach ($roles as $role) {
    if (in_array($role['kode_role'], $allowedRoleCodes, true)) {
        $roleById[(int) $role['id_role']] = $role;
        $roleByCode[$role['kode_role']] = $role;
    }
}

$classes = $pdo->query(
    'SELECT k.id_kelas, k.nama_kelas, k.tingkat, t.nama_tahun, t.semester, t.is_aktif '
    . 'FROM kelas AS k INNER JOIN tahun_ajaran AS t ON t.id_tahun_ajaran = k.id_tahun_ajaran '
    . 'WHERE t.is_aktif = 1 '
    . 'ORDER BY t.is_aktif DESC, t.nama_tahun DESC, k.tingkat, k.nama_kelas'
)->fetchAll();
$classIds = array_map(static fn(array $class): int => (int) $class['id_kelas'], $classes);

$tab = $_GET['tab'] ?? 'accounts';
if (!is_string($tab) || !in_array($tab, ['accounts', 'staff', 'students'], true)) {
    $tab = 'accounts';
}

$action = $_GET['action'] ?? '';
if (!is_string($action) || !in_array($action, ['create', 'edit', 'view', 'reset-password'], true)) {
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

            if ($operation === 'create_account') {
                $username = operator_users_post_text('username', 'Username', 50);

                if (preg_match('/\A[^\p{C}]{1,50}\z/u', $username) !== 1) {
                    throw new RuntimeException('Username harus berisi 1-50 karakter yang valid.');
                }

                $password = operator_users_password('password', 'Password');
                $confirmPassword = $_POST['confirm_password'] ?? null;
                if (!is_string($confirmPassword) || !hash_equals($password, $confirmPassword)) {
                    throw new RuntimeException('Konfirmasi password tidak cocok.');
                }

                $roleId = operator_users_post_id('id_role', 'Role');
                $role = $roleById[$roleId] ?? null;
                if ($role === null) {
                    throw new RuntimeException('Pilih role yang tersedia pada sistem.');
                }

                $pdo->beginTransaction();
                try {
                    $insertUser = $pdo->prepare(
                        'INSERT INTO users (id_role, username, password_hash, is_active) '
                        . 'VALUES (:id_role, :username, :password_hash, 1)'
                    );
                    $insertUser->execute([
                        'id_role' => $roleId,
                        'username' => $username,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    ]);
                    $userId = (int) $pdo->lastInsertId();

                    if ($role['kode_role'] === 'siswa') {
                        $nisn = operator_users_post_text('nisn', 'NISN', 15);
                        $nis = operator_users_post_text('nis', 'NIS', 15, false);
                        $name = operator_users_post_text('student_name', 'Nama siswa', 100);
                        $classId = operator_users_post_id('id_kelas', 'Kelas');
                        $gender = operator_users_post_text('jenis_kelamin', 'Jenis kelamin', 1);
                        $studentStatus = operator_users_post_text('status_siswa', 'Status siswa', 10);

                        if (!in_array($classId, $classIds, true)) {
                            throw new RuntimeException('Pilih kelas yang tersedia.');
                        }
                        if (!in_array($gender, ['L', 'P'], true)) {
                            throw new RuntimeException('Jenis kelamin harus L atau P.');
                        }
                        if (!in_array($studentStatus, ['Aktif', 'Lulus', 'Pindah', 'Nonaktif'], true)) {
                            throw new RuntimeException('Pilih status siswa yang tersedia.');
                        }

                        $activeClass = $pdo->prepare(
                            'SELECT k.id_kelas FROM kelas AS k '
                            . 'INNER JOIN tahun_ajaran AS t ON t.id_tahun_ajaran = k.id_tahun_ajaran '
                            . 'WHERE k.id_kelas = :class_id AND t.is_aktif = 1 FOR UPDATE'
                        );
                        $activeClass->execute(['class_id' => $classId]);
                        if ($activeClass->fetchColumn() === false) {
                            throw new RuntimeException('Kelas harus berada pada tahun ajaran aktif.');
                        }

                        $insertStudent = $pdo->prepare(
                            'INSERT INTO siswa (id_user, id_kelas, nisn, nis, nama_lengkap, jenis_kelamin, status_siswa) '
                            . 'VALUES (:id_user, :id_kelas, :nisn, :nis, :nama_lengkap, :jenis_kelamin, :status_siswa)'
                        );
                        $insertStudent->execute([
                            'id_user' => $userId,
                            'id_kelas' => $classId,
                            'nisn' => $nisn,
                            'nis' => $nis === '' ? null : $nis,
                            'nama_lengkap' => $name,
                            'jenis_kelamin' => $gender,
                            'status_siswa' => $studentStatus,
                        ]);
                        $studentId = (int) $pdo->lastInsertId();
                        qr_token_insert($pdo, $studentId);
                        $insertHistory = $pdo->prepare(
                            'INSERT INTO riwayat_kelas_siswa '
                            . '(id_siswa, id_kelas, tanggal_mulai, tanggal_selesai, id_operator) '
                            . 'VALUES (:student_id, :class_id, CURRENT_DATE, NULL, :operator_id)'
                        );
                        $insertHistory->execute([
                            'student_id' => $studentId,
                            'class_id' => $classId,
                            'operator_id' => (int) $user['id_user'],
                        ]);
                    } else {
                        $nip = operator_users_post_text('nip', 'NIP', 20, false);
                        $name = operator_users_post_text('staff_name', 'Nama pegawai', 100);
                        $phone = operator_users_post_text('no_hp', 'Nomor HP', 20, false);
                        $position = operator_users_post_text('jabatan', 'Jabatan', 50);

                        $insertStaff = $pdo->prepare(
                            'INSERT INTO pegawai (id_user, nip, nama_lengkap, no_hp, jabatan) '
                            . 'VALUES (:id_user, :nip, :nama_lengkap, :no_hp, :jabatan)'
                        );
                        $insertStaff->execute([
                            'id_user' => $userId,
                            'nip' => $nip === '' ? null : $nip,
                            'nama_lengkap' => $name,
                            'no_hp' => $phone === '' ? null : $phone,
                            'jabatan' => $position,
                        ]);
                    }

                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                operator_users_redirect('accounts', 'account-created');
            }

            if ($operation === 'update_account') {
                $userId = operator_users_post_id('id_user', 'Akun');
                $username = operator_users_post_text('username', 'Username', 50);
                if (preg_match('/\A[^\p{C}]{1,50}\z/u', $username) !== 1) {
                    throw new RuntimeException('Username harus berisi 1-50 karakter yang valid.');
                }

                $roleId = operator_users_post_id('id_role', 'Role');
                $newRole = $roleById[$roleId] ?? null;
                if ($newRole === null) {
                    throw new RuntimeException('Pilih role yang tersedia pada sistem.');
                }

                $accountQuery = $pdo->prepare(
                    'SELECT u.id_user, u.id_role, r.kode_role, p.id_pegawai, s.id_siswa '
                    . 'FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
                    . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
                    . 'LEFT JOIN siswa AS s ON s.id_user = u.id_user '
                    . 'WHERE u.id_user = :id_user LIMIT 1'
                );
                $accountQuery->execute(['id_user' => $userId]);
                $account = $accountQuery->fetch();
                if (!is_array($account)) {
                    throw new RuntimeException('Akun tidak ditemukan.');
                }

                $hasStaff = $account['id_pegawai'] !== null;
                $hasStudent = $account['id_siswa'] !== null;
                if ($hasStaff && $hasStudent) {
                    throw new RuntimeException('Akun ini terhubung ke pegawai dan siswa sekaligus. Perbaiki keterkaitan sebelum mengubah role.');
                }

                $currentKind = $hasStudent || (!$hasStaff && $account['kode_role'] === 'siswa') ? 'student' : 'staff';
                $newKind = $newRole['kode_role'] === 'siswa' ? 'student' : 'staff';
                if ($currentKind !== $newKind) {
                    throw new RuntimeException('Role tidak dapat dipindahkan antara akun pegawai dan akun siswa. Gunakan akun dengan jenis identitas yang sesuai.');
                }

                $updateAccount = $pdo->prepare(
                    'UPDATE users SET username = :username, id_role = :id_role WHERE id_user = :id_user'
                );
                $updateAccount->execute([
                    'username' => $username,
                    'id_role' => $roleId,
                    'id_user' => $userId,
                ]);

                operator_users_redirect('accounts', 'account-updated');
            }

            if ($operation === 'reset_password') {
                $userId = operator_users_post_id('id_user', 'Akun');
                $password = operator_users_password('new_password', 'Password baru');
                $confirmPassword = $_POST['confirm_password'] ?? null;
                if (!is_string($confirmPassword) || !hash_equals($password, $confirmPassword)) {
                    throw new RuntimeException('Konfirmasi password tidak cocok.');
                }

                $updatePassword = $pdo->prepare(
                    'UPDATE users SET password_hash = :password_hash WHERE id_user = :id_user'
                );
                $updatePassword->execute([
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'id_user' => $userId,
                ]);

                if ($updatePassword->rowCount() !== 1) {
                    throw new RuntimeException('Akun tidak ditemukan atau password tidak berubah.');
                }

                operator_users_redirect('accounts', 'password-reset');
            }

            if ($operation === 'toggle_account') {
                $userId = operator_users_post_id('id_user', 'Akun');
                $targetQuery = $pdo->prepare(
                    'SELECT u.id_user, u.id_role, u.is_active, r.kode_role '
                    . 'FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
                    . 'WHERE u.id_user = :id_user LIMIT 1'
                );
                $targetQuery->execute(['id_user' => $userId]);
                $target = $targetQuery->fetch();
                if (!is_array($target)) {
                    throw new RuntimeException('Akun tidak ditemukan.');
                }

                $wasActive = (int) $target['is_active'] === 1;
                if ($wasActive && $userId === (int) $user['id_user']) {
                    throw new RuntimeException('Akun Operator yang sedang digunakan tidak dapat dinonaktifkan.');
                }

                if ($wasActive && $target['kode_role'] === 'operator') {
                    $activeOperatorCount = $pdo->prepare(
                        'SELECT COUNT(*) FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
                        . 'WHERE r.kode_role = :role_code AND u.is_active = 1'
                    );
                    $activeOperatorCount->execute(['role_code' => 'operator']);
                    if ((int) $activeOperatorCount->fetchColumn() <= 1) {
                        throw new RuntimeException('Operator aktif terakhir tidak dapat dinonaktifkan.');
                    }
                }

                $toggleAccount = $pdo->prepare('UPDATE users SET is_active = :is_active WHERE id_user = :id_user');
                $toggleAccount->execute([
                    'is_active' => $wasActive ? 0 : 1,
                    'id_user' => $userId,
                ]);

                operator_users_redirect('accounts', $wasActive ? 'account-disabled' : 'account-enabled');
            }

            if ($operation === 'create_employee') {
                $userId = operator_users_post_id('employee_user_id', 'Akun pegawai');
                $nip = operator_users_post_text('nip', 'NIP', 20, false);
                $name = operator_users_post_text('nama_lengkap', 'Nama pegawai', 100);
                $phone = operator_users_post_text('no_hp', 'Nomor HP', 20, false);
                $position = operator_users_post_text('jabatan', 'Jabatan', 50);

                $eligibleAccount = $pdo->prepare(
                    'SELECT u.id_user FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
                    . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
                    . 'LEFT JOIN siswa AS s ON s.id_user = u.id_user '
                    . 'WHERE u.id_user = :id_user AND r.kode_role <> :student_role '
                    . 'AND p.id_pegawai IS NULL AND s.id_siswa IS NULL LIMIT 1'
                );
                $eligibleAccount->execute(['id_user' => $userId, 'student_role' => 'siswa']);
                if ($eligibleAccount->fetchColumn() === false) {
                    throw new RuntimeException('Pilih akun pegawai yang belum terhubung dengan data identitas lain.');
                }

                $insertStaff = $pdo->prepare(
                    'INSERT INTO pegawai (id_user, nip, nama_lengkap, no_hp, jabatan) '
                    . 'VALUES (:id_user, :nip, :nama_lengkap, :no_hp, :jabatan)'
                );
                $insertStaff->execute([
                    'id_user' => $userId,
                    'nip' => $nip === '' ? null : $nip,
                    'nama_lengkap' => $name,
                    'no_hp' => $phone === '' ? null : $phone,
                    'jabatan' => $position,
                ]);

                operator_users_redirect('staff', 'employee-created');
            }

            if ($operation === 'update_employee') {
                $employeeId = operator_users_post_id('id_pegawai', 'Data pegawai');
                $nip = operator_users_post_text('nip', 'NIP', 20, false);
                $name = operator_users_post_text('nama_lengkap', 'Nama pegawai', 100);
                $phone = operator_users_post_text('no_hp', 'Nomor HP', 20, false);
                $position = operator_users_post_text('jabatan', 'Jabatan', 50);

                $updateStaff = $pdo->prepare(
                    'UPDATE pegawai SET nip = :nip, nama_lengkap = :nama_lengkap, no_hp = :no_hp, jabatan = :jabatan '
                    . 'WHERE id_pegawai = :id_pegawai'
                );
                $updateStaff->execute([
                    'nip' => $nip === '' ? null : $nip,
                    'nama_lengkap' => $name,
                    'no_hp' => $phone === '' ? null : $phone,
                    'jabatan' => $position,
                    'id_pegawai' => $employeeId,
                ]);
                if ($updateStaff->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT 1 FROM pegawai WHERE id_pegawai = :id_pegawai');
                    $exists->execute(['id_pegawai' => $employeeId]);
                    if ($exists->fetchColumn() === false) {
                        throw new RuntimeException('Data pegawai tidak ditemukan.');
                    }
                }

                operator_users_redirect('staff', 'employee-updated');
            }

            if ($operation === 'create_student') {
                $userId = operator_users_post_id('student_user_id', 'Akun siswa');
                $classId = operator_users_post_id('id_kelas', 'Kelas');
                $nisn = operator_users_post_text('nisn', 'NISN', 15);
                $nis = operator_users_post_text('nis', 'NIS', 15, false);
                $name = operator_users_post_text('nama_lengkap', 'Nama siswa', 100);
                $gender = operator_users_post_text('jenis_kelamin', 'Jenis kelamin', 1);
                $studentStatus = operator_users_post_text('status_siswa', 'Status siswa', 10);

                if (!in_array($classId, $classIds, true)) {
                    throw new RuntimeException('Pilih kelas yang tersedia.');
                }
                if (!in_array($gender, ['L', 'P'], true)) {
                    throw new RuntimeException('Jenis kelamin harus L atau P.');
                }
                if (!in_array($studentStatus, ['Aktif', 'Lulus', 'Pindah', 'Nonaktif'], true)) {
                    throw new RuntimeException('Pilih status siswa yang tersedia.');
                }

                $pdo->beginTransaction();
                try {
                    $activeClass = $pdo->prepare(
                        'SELECT k.id_kelas FROM kelas AS k '
                        . 'INNER JOIN tahun_ajaran AS t ON t.id_tahun_ajaran = k.id_tahun_ajaran '
                        . 'WHERE k.id_kelas = :class_id AND t.is_aktif = 1 FOR UPDATE'
                    );
                    $activeClass->execute(['class_id' => $classId]);
                    if ($activeClass->fetchColumn() === false) {
                        throw new RuntimeException('Kelas harus berada pada tahun ajaran aktif.');
                    }

                    $eligibleAccount = $pdo->prepare(
                        'SELECT u.id_user FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
                        . 'WHERE u.id_user = :id_user AND r.kode_role = :student_role AND u.is_active = 1 '
                        . 'AND NOT EXISTS (SELECT 1 FROM pegawai AS p WHERE p.id_user = u.id_user) '
                        . 'AND NOT EXISTS (SELECT 1 FROM siswa AS s WHERE s.id_user = u.id_user) '
                        . 'LIMIT 1 FOR UPDATE'
                    );
                    $eligibleAccount->execute(['id_user' => $userId, 'student_role' => 'siswa']);
                    if ($eligibleAccount->fetchColumn() === false) {
                        throw new RuntimeException('Pilih akun siswa aktif yang belum terhubung dengan data identitas lain.');
                    }

                    $insertStudent = $pdo->prepare(
                        'INSERT INTO siswa (id_user, id_kelas, nisn, nis, nama_lengkap, jenis_kelamin, status_siswa) '
                        . 'VALUES (:id_user, :id_kelas, :nisn, :nis, :nama_lengkap, :jenis_kelamin, :status_siswa)'
                    );
                    $insertStudent->execute([
                        'id_user' => $userId,
                        'id_kelas' => $classId,
                        'nisn' => $nisn,
                        'nis' => $nis === '' ? null : $nis,
                        'nama_lengkap' => $name,
                        'jenis_kelamin' => $gender,
                        'status_siswa' => $studentStatus,
                    ]);
                    $studentId = (int) $pdo->lastInsertId();
                    $insertHistory = $pdo->prepare(
                        'INSERT INTO riwayat_kelas_siswa '
                        . '(id_siswa, id_kelas, tanggal_mulai, tanggal_selesai, id_operator) '
                        . 'VALUES (:student_id, :class_id, CURRENT_DATE, NULL, :operator_id)'
                    );
                    $insertHistory->execute([
                        'student_id' => $studentId,
                        'class_id' => $classId,
                        'operator_id' => (int) $user['id_user'],
                    ]);

                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                operator_users_redirect('students', 'student-created');
            }

            if ($operation === 'update_student') {
                $studentId = operator_users_post_id('id_siswa', 'Data siswa');
                $nisn = operator_users_post_text('nisn', 'NISN', 15);
                $nis = operator_users_post_text('nis', 'NIS', 15, false);
                $name = operator_users_post_text('nama_lengkap', 'Nama siswa', 100);
                $gender = operator_users_post_text('jenis_kelamin', 'Jenis kelamin', 1);
                $studentStatus = operator_users_post_text('status_siswa', 'Status siswa', 10);

                if (!in_array($gender, ['L', 'P'], true)) {
                    throw new RuntimeException('Jenis kelamin harus L atau P.');
                }
                if (!in_array($studentStatus, ['Aktif', 'Lulus', 'Pindah', 'Nonaktif'], true)) {
                    throw new RuntimeException('Pilih status siswa yang tersedia.');
                }

                $updateStudent = $pdo->prepare(
                    'UPDATE siswa SET nisn = :nisn, nis = :nis, '
                    . 'nama_lengkap = :nama_lengkap, jenis_kelamin = :jenis_kelamin, status_siswa = :status_siswa '
                    . 'WHERE id_siswa = :id_siswa'
                );
                $updateStudent->execute([
                    'nisn' => $nisn,
                    'nis' => $nis === '' ? null : $nis,
                    'nama_lengkap' => $name,
                    'jenis_kelamin' => $gender,
                    'status_siswa' => $studentStatus,
                    'id_siswa' => $studentId,
                ]);
                if ($updateStudent->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT 1 FROM siswa WHERE id_siswa = :id_siswa');
                    $exists->execute(['id_siswa' => $studentId]);
                    if ($exists->fetchColumn() === false) {
                        throw new RuntimeException('Data siswa tidak ditemukan.');
                    }
                }

                operator_users_redirect('students', 'student-updated');
            }

            throw new RuntimeException('Operasi tidak dikenal.');
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ((string) $exception->getCode() === '23000') {
                $errorMessage = 'Username, NIP, NISN, atau NIS sudah digunakan. Periksa kembali data yang dimasukkan.';
            } else {
                error_log('Operator user management database error: ' . $exception->getMessage());
                http_response_code(500);
                $errorMessage = 'Perubahan tidak dapat disimpan karena terjadi kesalahan database. Data tidak dihapus.';
            }
        } catch (RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        }
    }
}

$actionId = null;
if (isset($_GET['id']) && is_string($_GET['id']) && ctype_digit($_GET['id']) && (int) $_GET['id'] > 0) {
    $actionId = (int) $_GET['id'];
}

$selectedAccount = null;
$selectedEmployee = null;
$selectedStudent = null;

if ($action !== 'create' && $action !== '' && $actionId === null) {
    http_response_code(400);
    $errorMessage = 'Identitas data yang diminta tidak valid.';
    $action = '';
}

if ($actionId !== null && $tab === 'accounts' && in_array($action, ['edit', 'view', 'reset-password'], true)) {
    $statement = $pdo->prepare(
        'SELECT u.id_user, u.id_role, u.username, u.is_active, u.last_login, u.created_at, '
        . 'r.kode_role, r.nama_role, p.id_pegawai, p.nama_lengkap AS nama_pegawai, p.nip, '
        . 's.id_siswa, s.nama_lengkap AS nama_siswa, s.nisn, s.nis, k.nama_kelas '
        . 'FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'LEFT JOIN siswa AS s ON s.id_user = u.id_user '
        . 'LEFT JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . 'WHERE u.id_user = :id_user LIMIT 1'
    );
    $statement->execute(['id_user' => $actionId]);
    $selectedAccount = $statement->fetch() ?: null;
}

if ($actionId !== null && $tab === 'staff' && in_array($action, ['edit', 'view'], true)) {
    $statement = $pdo->prepare(
        'SELECT p.id_pegawai, p.id_user, p.nip, p.nama_lengkap, p.no_hp, p.jabatan, '
        . 'u.username, u.is_active, r.nama_role, r.kode_role '
        . 'FROM pegawai AS p INNER JOIN users AS u ON u.id_user = p.id_user '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role WHERE p.id_pegawai = :id LIMIT 1'
    );
    $statement->execute(['id' => $actionId]);
    $selectedEmployee = $statement->fetch() ?: null;
}

if ($actionId !== null && $tab === 'students' && in_array($action, ['edit', 'view'], true)) {
    $statement = $pdo->prepare(
        'SELECT s.id_siswa, s.id_user, s.id_kelas, s.nisn, s.nis, s.nama_lengkap, s.jenis_kelamin, s.status_siswa, '
        . 'u.username, u.is_active, k.nama_kelas, k.tingkat, t.nama_tahun, t.semester '
        . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
        . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . 'INNER JOIN tahun_ajaran AS t ON t.id_tahun_ajaran = k.id_tahun_ajaran '
        . 'WHERE s.id_siswa = :id LIMIT 1'
    );
    $statement->execute(['id' => $actionId]);
    $selectedStudent = $statement->fetch() ?: null;
}

if (
    ($actionId !== null && $tab === 'accounts' && in_array($action, ['edit', 'view', 'reset-password'], true) && $selectedAccount === null)
    || ($actionId !== null && $tab === 'staff' && in_array($action, ['edit', 'view'], true) && $selectedEmployee === null)
    || ($actionId !== null && $tab === 'students' && in_array($action, ['edit', 'view'], true) && $selectedStudent === null)
) {
    http_response_code(404);
    $errorMessage = 'Data yang diminta tidak ditemukan.';
    $action = '';
}

$noticeMessages = [
    'account-created' => 'Akun dan data identitas berhasil ditambahkan dalam satu transaksi.',
    'account-updated' => 'Informasi akun berhasil diperbarui.',
    'password-reset' => 'Password berhasil direset.',
    'account-disabled' => 'Akun dinonaktifkan. Identitas dan riwayat presensi tetap disimpan.',
    'account-enabled' => 'Akun berhasil diaktifkan.',
    'employee-created' => 'Data pegawai berhasil ditambahkan dan dihubungkan dengan akun.',
    'employee-updated' => 'Data pegawai berhasil diperbarui.',
    'student-created' => 'Data siswa berhasil ditambahkan dan dihubungkan dengan akun.',
    'student-updated' => 'Data siswa berhasil diperbarui.',
];
$noticeKey = $_GET['notice'] ?? '';
$noticeMessage = is_string($noticeKey) ? ($noticeMessages[$noticeKey] ?? null) : null;

$counts = [
    'accounts' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    'staff' => (int) $pdo->query('SELECT COUNT(*) FROM pegawai')->fetchColumn(),
    'students' => (int) $pdo->query('SELECT COUNT(*) FROM siswa')->fetchColumn(),
];

$search = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$roleFilter = isset($_GET['role']) && is_string($_GET['role']) ? $_GET['role'] : '';
$statusFilter = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : '';

$accountRows = [];
$employeeRows = [];
$studentRows = [];
$availableStaffAccounts = [];
$availableStudentAccounts = [];

if ($tab === 'accounts' && $action === '') {
    $where = [];
    $parameters = [];
    if ($search !== '') {
        $where[] = '(u.username LIKE :username_search OR r.nama_role LIKE :role_search '
            . 'OR COALESCE(p.nama_lengkap, s.nama_lengkap) LIKE :identity_search)';
        $like = '%' . $search . '%';
        $parameters['username_search'] = $like;
        $parameters['role_search'] = $like;
        $parameters['identity_search'] = $like;
    }
    if (isset($roleByCode[$roleFilter])) {
        $where[] = 'r.kode_role = :role_filter';
        $parameters['role_filter'] = $roleFilter;
    }
    if ($statusFilter === 'active' || $statusFilter === 'inactive') {
        $where[] = 'u.is_active = :status_filter';
        $parameters['status_filter'] = $statusFilter === 'active' ? 1 : 0;
    }

    $sql = 'SELECT u.id_user, u.username, u.is_active, u.last_login, u.created_at, r.kode_role, r.nama_role, '
        . 'p.id_pegawai, p.nama_lengkap AS nama_pegawai, p.nip, s.id_siswa, s.nama_lengkap AS nama_siswa, s.nisn, k.nama_kelas '
        . 'FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'LEFT JOIN siswa AS s ON s.id_user = u.id_user '
        . 'LEFT JOIN kelas AS k ON k.id_kelas = s.id_kelas';
    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY r.id_role, u.username';
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    $accountRows = $statement->fetchAll();
}

if ($tab === 'staff' && $action === '') {
    $where = [];
    $parameters = [];
    if ($search !== '') {
        $where[] = '(p.nama_lengkap LIKE :name_search OR p.nip LIKE :nip_search '
            . 'OR p.jabatan LIKE :position_search OR u.username LIKE :username_search)';
        $like = '%' . $search . '%';
        $parameters['name_search'] = $like;
        $parameters['nip_search'] = $like;
        $parameters['position_search'] = $like;
        $parameters['username_search'] = $like;
    }
    if (isset($roleByCode[$roleFilter]) && $roleFilter !== 'siswa') {
        $where[] = 'r.kode_role = :role_filter';
        $parameters['role_filter'] = $roleFilter;
    }

    $sql = 'SELECT p.id_pegawai, p.nip, p.nama_lengkap, p.no_hp, p.jabatan, '
        . 'u.id_user, u.username, u.is_active, r.kode_role, r.nama_role '
        . 'FROM pegawai AS p INNER JOIN users AS u ON u.id_user = p.id_user '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role';
    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY p.nama_lengkap, p.id_pegawai';
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    $employeeRows = $statement->fetchAll();
}

if ($tab === 'students' && $action === '') {
    $where = [];
    $parameters = [];
    if ($search !== '') {
        $where[] = '(s.nama_lengkap LIKE :name_search OR s.nisn LIKE :nisn_search '
            . 'OR COALESCE(s.nis, \'\') LIKE :nis_search OR u.username LIKE :username_search OR k.nama_kelas LIKE :class_search)';
        $like = '%' . $search . '%';
        $parameters['name_search'] = $like;
        $parameters['nisn_search'] = $like;
        $parameters['nis_search'] = $like;
        $parameters['username_search'] = $like;
        $parameters['class_search'] = $like;
    }
    if (in_array($statusFilter, ['Aktif', 'Lulus', 'Pindah', 'Nonaktif'], true)) {
        $where[] = 's.status_siswa = :student_status';
        $parameters['student_status'] = $statusFilter;
    }

    $sql = 'SELECT s.id_siswa, s.nisn, s.nis, s.nama_lengkap, s.jenis_kelamin, s.status_siswa, '
        . 'u.id_user, u.username, u.is_active, k.nama_kelas, k.tingkat, t.nama_tahun '
        . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
        . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
        . 'INNER JOIN tahun_ajaran AS t ON t.id_tahun_ajaran = k.id_tahun_ajaran';
    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY s.status_siswa, k.tingkat, k.nama_kelas, s.nama_lengkap';
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    $studentRows = $statement->fetchAll();
}

if ($tab === 'staff' && $action === 'create') {
    $availableStaffAccounts = $pdo->query(
        'SELECT u.id_user, u.username, r.nama_role FROM users AS u '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'LEFT JOIN siswa AS s ON s.id_user = u.id_user '
        . 'WHERE r.kode_role <> \'siswa\' AND p.id_pegawai IS NULL AND s.id_siswa IS NULL '
        . 'ORDER BY r.id_role, u.username'
    )->fetchAll();
}

if ($tab === 'students' && $action === 'create') {
    $availableStudentAccounts = $pdo->query(
        'SELECT u.id_user, u.username, r.nama_role FROM users AS u '
        . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'LEFT JOIN siswa AS s ON s.id_user = u.id_user '
        . 'WHERE r.kode_role = \'siswa\' AND p.id_pegawai IS NULL AND s.id_siswa IS NULL '
        . 'ORDER BY u.username'
    )->fetchAll();
}

$baseUrl = app_url('pages/operator-users.php');
$tabUrl = static fn(string $target): string => $baseUrl . '?tab=' . rawurlencode($target);
$formatDateTime = static function (mixed $value): string {
    if (!is_string($value) || $value === '') {
        return 'Belum pernah masuk';
    }

    $timestamp = strtotime($value);
    return $timestamp === false ? $value : date('d/m/Y H:i', $timestamp);
};

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#153f7a">
    <title>Manajemen Pengguna | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(app_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(app_url('assets/js/dashboard.js')) ?>" defer></script>
    <script src="<?= escape_html(app_url('assets/js/operator-users.js')) ?>" defer></script>
</head>
<body class="dashboard-page">
    <div class="dashboard-shell operator-dashboard-shell" id="dashboard-shell">
        <aside class="dashboard-sidebar" id="dashboard-sidebar">
            <a class="dashboard-brand" href="<?= escape_html(role_home_url('operator') ?? app_url('login.php')) ?>">
                <img src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>" alt="" width="44" height="56">
                <span>
                    <strong>SMPN 1 BARAT</strong>
                    <small>Portal Presensi</small>
                </span>
            </a>
            <button class="dashboard-sidebar-collapse" type="button" aria-label="Ciutkan navigasi" aria-expanded="true">
                <span aria-hidden="true">‹</span>
            </button>
            <div class="sidebar-section-label">MENU UTAMA</div>
            <nav class="dashboard-navigation" aria-label="Navigasi Operator">
                <a class="dashboard-nav-link" href="<?= escape_html(role_home_url('operator') ?? app_url('login.php')) ?>" title="Dashboard">
                    <span class="nav-marker" aria-hidden="true"></span>
                    <span>Dashboard</span>
                </a>
                <a class="dashboard-nav-link active" href="<?= escape_html($baseUrl) ?>" title="Manajemen Pengguna" aria-current="page">
                    <span class="nav-marker" aria-hidden="true"></span>
                    <span>Manajemen Pengguna</span>
                </a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-classes.php')) ?>">
                    <span class="nav-marker" aria-hidden="true"></span>
                    <span>Manajemen Kelas</span>
                </a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-qr.php')) ?>">
                    <span class="nav-marker" aria-hidden="true"></span>
                    <span>QR Code Siswa</span>
                </a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kedatangan.php')) ?>">
                    <span class="nav-marker" aria-hidden="true"></span>
                    <span>Presensi Kedatangan</span>
                </a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/presensi-kepulangan.php')) ?>">
                    <span class="nav-marker" aria-hidden="true"></span>
                    <span>Presensi Kepulangan</span>
                </a>
                <a class="dashboard-nav-link" href="<?= escape_html(app_url('pages/operator-schedule.php')) ?>">
                    <span class="nav-marker" aria-hidden="true"></span>
                    <span>Mata Pelajaran &amp; Jadwal</span>
                </a>
            </nav>
            <div class="dashboard-sidebar-bottom">
                <div class="dashboard-account">
                    <span class="account-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span>
                    <span class="account-copy">
                        <strong><?= escape_html($user['username']) ?></strong>
                        <small><?= escape_html($user['role_name']) ?></small>
                    </span>
                </div>
                <form action="<?= escape_html(app_url('logout.php')) ?>" method="post">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                    <button class="sidebar-logout" type="submit"><span aria-hidden="true">↗</span>Keluar dari akun</button>
                </form>
            </div>
        </aside>

        <main class="dashboard-main">
            <header class="dashboard-topbar">
                <button class="dashboard-menu-toggle" type="button" aria-label="Buka navigasi" aria-expanded="false" aria-controls="dashboard-sidebar">
                    <span></span><span></span><span></span>
                </button>
                <div class="dashboard-heading">
                    <h1>Manajemen Pengguna</h1>
                    <p class="operator-current-date">Kelola akun, data pegawai, dan data siswa.</p>
                </div>
                <div class="operator-user-label">
                    <span class="operator-user-avatar" aria-hidden="true"><?= escape_html(strtoupper(substr($user['username'], 0, 1))) ?></span>
                    <strong><?= escape_html($user['role_name']) ?></strong>
                </div>
            </header>

            <section class="dashboard-content operator-management-content">
                <div class="management-overview" aria-label="Jumlah data">
                    <article class="management-overview-card"><span>Seluruh akun</span><strong><?= $counts['accounts'] ?></strong></article>
                    <article class="management-overview-card"><span>Data pegawai</span><strong><?= $counts['staff'] ?></strong></article>
                    <article class="management-overview-card"><span>Data siswa</span><strong><?= $counts['students'] ?></strong></article>
                </div>

                <?php if ($noticeMessage !== null): ?>
                    <div class="management-alert success" role="status"><?= escape_html($noticeMessage) ?></div>
                <?php endif; ?>
                <?php if ($errorMessage !== null): ?>
                    <div class="management-alert error" role="alert"><?= escape_html($errorMessage) ?></div>
                <?php endif; ?>

                <nav class="management-tabs" aria-label="Bagian manajemen pengguna">
                    <a class="management-tab<?= $tab === 'accounts' ? ' active' : '' ?>" href="<?= escape_html($tabUrl('accounts')) ?>"<?= $tab === 'accounts' ? ' aria-current="page"' : '' ?>>Data Akun</a>
                    <a class="management-tab<?= $tab === 'staff' ? ' active' : '' ?>" href="<?= escape_html($tabUrl('staff')) ?>"<?= $tab === 'staff' ? ' aria-current="page"' : '' ?>>Data Pegawai</a>
                    <a class="management-tab<?= $tab === 'students' ? ' active' : '' ?>" href="<?= escape_html($tabUrl('students')) ?>"<?= $tab === 'students' ? ' aria-current="page"' : '' ?>>Data Siswa</a>
                </nav>

                <?php if ($tab === 'accounts' && $action === 'create'): ?>
                    <?php
                    $defaultRoleId = (string) ($roleByCode['operator']['id_role'] ?? '');
                    $selectedRoleId = operator_users_form_value($formValues, 'id_role', $defaultRoleId);
                    $selectedRole = $roleById[(int) $selectedRoleId] ?? ($roleByCode['operator'] ?? null);
                    $selectedKind = $selectedRole !== null && $selectedRole['kode_role'] === 'siswa' ? 'student' : 'staff';
                    ?>
                    <section class="management-card">
                        <div class="management-card-heading">
                            <div><h2>Tambah akun dan identitas</h2><p>Akun pegawai atau siswa beserta data identitasnya akan disimpan dalam satu transaksi.</p></div>
                        </div>
                        <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=accounts&action=create') ?>">
                            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                            <input type="hidden" name="operation" value="create_account">
                            <div class="management-form-grid">
                                <div class="management-form-field">
                                    <label for="account-username">Username</label>
                                    <input id="account-username" name="username" maxlength="50" autocomplete="username" required value="<?= escape_html(operator_users_form_value($formValues, 'username')) ?>">
                                </div>
                                <div class="management-form-field">
                                    <label for="account-role">Role</label>
                                    <select id="account-role" name="id_role" required>
                                        <?php foreach ($roles as $role): ?>
                                            <?php if (isset($roleById[(int) $role['id_role']])): ?>
                                                <option value="<?= (int) $role['id_role'] ?>" data-account-kind="<?= $role['kode_role'] === 'siswa' ? 'student' : 'staff' ?>"<?= (string) $role['id_role'] === $selectedRoleId ? ' selected' : '' ?>><?= escape_html($role['nama_role']) ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="management-form-field">
                                    <label for="account-password">Password awal</label>
                                    <input id="account-password" name="password" type="password" minlength="12" maxlength="1024" autocomplete="new-password" required>
                                    <span class="field-hint">Gunakan sedikitnya 12 karakter.</span>
                                </div>
                                <div class="management-form-field">
                                    <label for="account-password-confirm">Konfirmasi password</label>
                                    <input id="account-password-confirm" name="confirm_password" type="password" minlength="12" maxlength="1024" autocomplete="new-password" required>
                                </div>
                            </div>

                            <fieldset class="management-form-section" data-role-fields="staff"<?= $selectedKind !== 'staff' ? ' hidden disabled' : '' ?>>
                                <legend class="field-hint">Data pegawai</legend>
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="staff-name">Nama lengkap</label><input id="staff-name" name="staff_name" maxlength="100" value="<?= escape_html(operator_users_form_value($formValues, 'staff_name')) ?>"></div>
                                    <div class="management-form-field"><label for="staff-position">Jabatan</label><input id="staff-position" name="jabatan" maxlength="50" value="<?= escape_html(operator_users_form_value($formValues, 'jabatan')) ?>"></div>
                                    <div class="management-form-field"><label for="staff-nip">NIP (opsional)</label><input id="staff-nip" name="nip" maxlength="20" value="<?= escape_html(operator_users_form_value($formValues, 'nip')) ?>"></div>
                                    <div class="management-form-field"><label for="staff-phone">Nomor HP (opsional)</label><input id="staff-phone" name="no_hp" maxlength="20" value="<?= escape_html(operator_users_form_value($formValues, 'no_hp')) ?>"></div>
                                </div>
                            </fieldset>

                            <fieldset class="management-form-section" data-role-fields="student"<?= $selectedKind !== 'student' ? ' hidden disabled' : '' ?>>
                                <legend class="field-hint">Data siswa</legend>
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="student-name">Nama lengkap</label><input id="student-name" name="student_name" maxlength="100" value="<?= escape_html(operator_users_form_value($formValues, 'student_name')) ?>"></div>
                                    <div class="management-form-field"><label for="student-nisn">NISN</label><input id="student-nisn" name="nisn" maxlength="15" value="<?= escape_html(operator_users_form_value($formValues, 'nisn')) ?>"></div>
                                    <div class="management-form-field"><label for="student-nis">NIS (opsional)</label><input id="student-nis" name="nis" maxlength="15" value="<?= escape_html(operator_users_form_value($formValues, 'nis')) ?>"></div>
                                    <div class="management-form-field">
                                        <label for="student-class">Kelas</label>
                                        <select id="student-class" name="id_kelas">
                                            <option value="">Pilih kelas</option>
                                            <?php foreach ($classes as $class): ?>
                                                <option value="<?= (int) $class['id_kelas'] ?>"<?= operator_users_form_value($formValues, 'id_kelas') === (string) $class['id_kelas'] ? ' selected' : '' ?>><?= escape_html($class['nama_kelas'] . ' - Tingkat ' . $class['tingkat'] . ' (' . $class['nama_tahun'] . ' ' . $class['semester'] . ')') ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="management-form-field">
                                        <label for="student-gender">Jenis kelamin</label>
                                        <select id="student-gender" name="jenis_kelamin">
                                            <option value="">Pilih jenis kelamin</option>
                                            <option value="L"<?= operator_users_form_value($formValues, 'jenis_kelamin') === 'L' ? ' selected' : '' ?>>Laki-laki</option>
                                            <option value="P"<?= operator_users_form_value($formValues, 'jenis_kelamin') === 'P' ? ' selected' : '' ?>>Perempuan</option>
                                        </select>
                                    </div>
                                    <div class="management-form-field">
                                        <label for="student-status">Status siswa</label>
                                        <select id="student-status" name="status_siswa">
                                            <?php foreach (['Aktif', 'Lulus', 'Pindah', 'Nonaktif'] as $studentStatus): ?>
                                                <option value="<?= escape_html($studentStatus) ?>"<?= operator_users_form_value($formValues, 'status_siswa', 'Aktif') === $studentStatus ? ' selected' : '' ?>><?= escape_html($studentStatus) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            </fieldset>

                            <div class="management-form-actions">
                                <button class="management-button primary" type="submit">Simpan akun</button>
                                <a class="management-action-link" href="<?= escape_html($tabUrl('accounts')) ?>">Batal</a>
                            </div>
                        </form>
                    </section>

                <?php elseif ($tab === 'accounts' && in_array($action, ['edit', 'view', 'reset-password'], true) && is_array($selectedAccount)): ?>
                    <section class="management-card">
                        <div class="management-card-heading">
                            <div>
                                <h2><?= $action === 'view' ? 'Detail akun' : ($action === 'reset-password' ? 'Reset password' : 'Ubah akun') ?></h2>
                                <p><?= escape_html($selectedAccount['username']) ?> · <?= escape_html($selectedAccount['nama_role']) ?></p>
                            </div>
                            <a class="management-action-link" href="<?= escape_html($tabUrl('accounts')) ?>">Kembali ke data akun</a>
                        </div>

                        <?php if ($action === 'view'): ?>
                            <?php
                            $identityName = $selectedAccount['nama_pegawai'] ?? $selectedAccount['nama_siswa'] ?? null;
                            $identityType = $selectedAccount['id_pegawai'] !== null ? 'Pegawai' : ($selectedAccount['id_siswa'] !== null ? 'Siswa' : 'Belum terhubung');
                            ?>
                            <dl class="management-detail-grid">
                                <div class="management-detail-item"><dt>Username</dt><dd><?= escape_html($selectedAccount['username']) ?></dd></div>
                                <div class="management-detail-item"><dt>Role</dt><dd><?= escape_html($selectedAccount['nama_role']) ?></dd></div>
                                <div class="management-detail-item"><dt>Status akun</dt><dd><span class="management-status<?= (int) $selectedAccount['is_active'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $selectedAccount['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></dd></div>
                                <div class="management-detail-item"><dt>Keterkaitan identitas</dt><dd><?= escape_html($identityType . ($identityName ? ' - ' . $identityName : '')) ?></dd></div>
                                <?php if ($selectedAccount['nip'] !== null): ?><div class="management-detail-item"><dt>NIP</dt><dd><?= escape_html($selectedAccount['nip']) ?></dd></div><?php endif; ?>
                                <?php if ($selectedAccount['nisn'] !== null): ?><div class="management-detail-item"><dt>NISN</dt><dd><?= escape_html($selectedAccount['nisn']) ?></dd></div><?php endif; ?>
                                <?php if ($selectedAccount['nama_kelas'] !== null): ?><div class="management-detail-item"><dt>Kelas</dt><dd><?= escape_html($selectedAccount['nama_kelas']) ?></dd></div><?php endif; ?>
                                <div class="management-detail-item"><dt>Dibuat</dt><dd><?= escape_html($formatDateTime($selectedAccount['created_at'])) ?></dd></div>
                                <div class="management-detail-item"><dt>Terakhir masuk</dt><dd><?= escape_html($formatDateTime($selectedAccount['last_login'])) ?></dd></div>
                            </dl>
                            <div class="management-form-actions">
                                <a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=accounts&action=edit&id=' . (int) $selectedAccount['id_user']) ?>">Ubah akun</a>
                                <a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=accounts&action=reset-password&id=' . (int) $selectedAccount['id_user']) ?>">Reset password</a>
                            </div>
                        <?php elseif ($action === 'reset-password'): ?>
                            <div class="management-alert info">Password baru akan disimpan sebagai hash. Password saat ini dan hash-nya tidak ditampilkan.</div>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=accounts&action=reset-password&id=' . (int) $selectedAccount['id_user']) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                <input type="hidden" name="operation" value="reset_password">
                                <input type="hidden" name="id_user" value="<?= (int) $selectedAccount['id_user'] ?>">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="new-password">Password baru</label><input id="new-password" name="new_password" type="password" minlength="12" maxlength="1024" autocomplete="new-password" required><span class="field-hint">Gunakan sedikitnya 12 karakter.</span></div>
                                    <div class="management-form-field"><label for="confirm-password">Konfirmasi password baru</label><input id="confirm-password" name="confirm_password" type="password" minlength="12" maxlength="1024" autocomplete="new-password" required></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan password baru</button><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=accounts&action=view&id=' . (int) $selectedAccount['id_user']) ?>">Batal</a></div>
                            </form>
                        <?php else: ?>
                            <?php
                            $accountKind = $selectedAccount['id_siswa'] !== null || ($selectedAccount['id_pegawai'] === null && $selectedAccount['kode_role'] === 'siswa')
                                ? 'student'
                                : 'staff';
                            $accountRoles = array_filter($roles, static fn(array $role): bool =>
                                isset($roleById[(int) $role['id_role']])
                                && (($role['kode_role'] === 'siswa') === ($accountKind === 'student'))
                            );
                            ?>
                            <?php if ($selectedAccount['id_pegawai'] === null && $selectedAccount['id_siswa'] === null): ?>
                                <div class="management-alert info">Akun ini belum terhubung ke identitas. Hubungkan melalui bagian Data Pegawai atau Data Siswa sebelum mengubah jenis role.</div>
                            <?php endif; ?>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=accounts&action=edit&id=' . (int) $selectedAccount['id_user']) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                                <input type="hidden" name="operation" value="update_account">
                                <input type="hidden" name="id_user" value="<?= (int) $selectedAccount['id_user'] ?>">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="edit-username">Username</label><input id="edit-username" name="username" maxlength="50" required value="<?= escape_html(operator_users_form_value($formValues, 'username', $selectedAccount['username'])) ?>"></div>
                                    <div class="management-form-field">
                                        <label for="edit-role">Role</label>
                                        <select id="edit-role" name="id_role" required>
                                            <?php foreach ($accountRoles as $role): ?>
                                                <option value="<?= (int) $role['id_role'] ?>"<?= (int) $role['id_role'] === (int) operator_users_form_value($formValues, 'id_role', (string) $selectedAccount['id_role']) ? ' selected' : '' ?>><?= escape_html($role['nama_role']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <span class="field-hint">Perubahan role tetap dalam jenis identitas akun saat ini.</span>
                                    </div>
                                    <div class="management-form-field"><label>Status akun</label><input value="<?= (int) $selectedAccount['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?>" readonly></div>
                                    <div class="management-form-field"><label>Identitas terhubung</label><input value="<?= escape_html($selectedAccount['nama_pegawai'] ?? $selectedAccount['nama_siswa'] ?? 'Belum terhubung') ?>" readonly></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan perubahan</button><a class="management-action-link" href="<?= escape_html($tabUrl('accounts')) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>

                <?php elseif ($tab === 'staff' && $action === 'create'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Tambah data pegawai</h2><p>Data pegawai harus terhubung ke satu akun ber-role pegawai yang belum memiliki identitas.</p></div><a class="management-action-link" href="<?= escape_html($tabUrl('staff')) ?>">Kembali</a></div>
                        <?php if ($availableStaffAccounts === []): ?>
                            <div class="management-alert info">Tidak ada akun pegawai yang belum terhubung. Buat akun beserta identitasnya melalui Data Akun.</div>
                            <a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=accounts&action=create') ?>">Tambah akun pegawai</a>
                        <?php else: ?>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=staff&action=create') ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="create_employee">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="employee-user">Akun pegawai</label><select id="employee-user" name="employee_user_id" required><option value="">Pilih akun</option><?php foreach ($availableStaffAccounts as $account): ?><option value="<?= (int) $account['id_user'] ?>"<?= operator_users_form_value($formValues, 'employee_user_id') === (string) $account['id_user'] ? ' selected' : '' ?>><?= escape_html($account['username'] . ' - ' . $account['nama_role']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="employee-name">Nama lengkap</label><input id="employee-name" name="nama_lengkap" maxlength="100" required value="<?= escape_html(operator_users_form_value($formValues, 'nama_lengkap')) ?>"></div>
                                    <div class="management-form-field"><label for="employee-nip">NIP (opsional)</label><input id="employee-nip" name="nip" maxlength="20" value="<?= escape_html(operator_users_form_value($formValues, 'nip')) ?>"></div>
                                    <div class="management-form-field"><label for="employee-position">Jabatan</label><input id="employee-position" name="jabatan" maxlength="50" required value="<?= escape_html(operator_users_form_value($formValues, 'jabatan')) ?>"></div>
                                    <div class="management-form-field"><label for="employee-phone">Nomor HP (opsional)</label><input id="employee-phone" name="no_hp" maxlength="20" value="<?= escape_html(operator_users_form_value($formValues, 'no_hp')) ?>"></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan pegawai</button><a class="management-action-link" href="<?= escape_html($tabUrl('staff')) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>

                <?php elseif ($tab === 'staff' && in_array($action, ['edit', 'view'], true) && is_array($selectedEmployee)): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2><?= $action === 'view' ? 'Detail pegawai' : 'Ubah data pegawai' ?></h2><p><?= escape_html($selectedEmployee['nama_lengkap']) ?></p></div><a class="management-action-link" href="<?= escape_html($tabUrl('staff')) ?>">Kembali ke data pegawai</a></div>
                        <?php if ($action === 'view'): ?>
                            <dl class="management-detail-grid">
                                <div class="management-detail-item"><dt>Nama</dt><dd><?= escape_html($selectedEmployee['nama_lengkap']) ?></dd></div>
                                <div class="management-detail-item"><dt>NIP</dt><dd><?= escape_html($selectedEmployee['nip'] ?? 'Tidak tersedia') ?></dd></div>
                                <div class="management-detail-item"><dt>Jabatan</dt><dd><?= escape_html($selectedEmployee['jabatan']) ?></dd></div>
                                <div class="management-detail-item"><dt>Nomor HP</dt><dd><?= escape_html($selectedEmployee['no_hp'] ?? 'Tidak tersedia') ?></dd></div>
                                <div class="management-detail-item"><dt>Akun</dt><dd><?= escape_html($selectedEmployee['username']) ?> · <?= escape_html($selectedEmployee['nama_role']) ?></dd></div>
                                <div class="management-detail-item"><dt>Status akun</dt><dd><span class="management-status<?= (int) $selectedEmployee['is_active'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $selectedEmployee['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></dd></div>
                            </dl>
                            <div class="management-form-actions"><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=staff&action=edit&id=' . (int) $selectedEmployee['id_pegawai']) ?>">Ubah data</a></div>
                        <?php else: ?>
                            <div class="management-alert info">Akun yang terhubung: <?= escape_html($selectedEmployee['username']) ?>. Relasi akun dipertahankan agar riwayat tetap mengacu pada identitas yang sama.</div>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=staff&action=edit&id=' . (int) $selectedEmployee['id_pegawai']) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="update_employee"><input type="hidden" name="id_pegawai" value="<?= (int) $selectedEmployee['id_pegawai'] ?>">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="edit-employee-name">Nama lengkap</label><input id="edit-employee-name" name="nama_lengkap" maxlength="100" required value="<?= escape_html(operator_users_form_value($formValues, 'nama_lengkap', $selectedEmployee['nama_lengkap'])) ?>"></div>
                                    <div class="management-form-field"><label for="edit-employee-nip">NIP (opsional)</label><input id="edit-employee-nip" name="nip" maxlength="20" value="<?= escape_html(operator_users_form_value($formValues, 'nip', $selectedEmployee['nip'] ?? '')) ?>"></div>
                                    <div class="management-form-field"><label for="edit-employee-position">Jabatan</label><input id="edit-employee-position" name="jabatan" maxlength="50" required value="<?= escape_html(operator_users_form_value($formValues, 'jabatan', $selectedEmployee['jabatan'])) ?>"></div>
                                    <div class="management-form-field"><label for="edit-employee-phone">Nomor HP (opsional)</label><input id="edit-employee-phone" name="no_hp" maxlength="20" value="<?= escape_html(operator_users_form_value($formValues, 'no_hp', $selectedEmployee['no_hp'] ?? '')) ?>"></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan perubahan</button><a class="management-action-link" href="<?= escape_html($tabUrl('staff')) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>

                <?php elseif ($tab === 'students' && $action === 'create'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Tambah data siswa</h2><p>Data siswa harus terhubung ke satu akun ber-role siswa yang belum memiliki identitas.</p></div><a class="management-action-link" href="<?= escape_html($tabUrl('students')) ?>">Kembali</a></div>
                        <?php if ($availableStudentAccounts === []): ?>
                            <div class="management-alert info">Tidak ada akun siswa yang belum terhubung. Buat akun siswa beserta identitasnya melalui Data Akun.</div>
                            <a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=accounts&action=create') ?>">Tambah akun siswa</a>
                        <?php else: ?>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=students&action=create') ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="create_student">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="student-user">Akun siswa</label><select id="student-user" name="student_user_id" required><option value="">Pilih akun</option><?php foreach ($availableStudentAccounts as $account): ?><option value="<?= (int) $account['id_user'] ?>"<?= operator_users_form_value($formValues, 'student_user_id') === (string) $account['id_user'] ? ' selected' : '' ?>><?= escape_html($account['username']) ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="student-full-name">Nama lengkap</label><input id="student-full-name" name="nama_lengkap" maxlength="100" required value="<?= escape_html(operator_users_form_value($formValues, 'nama_lengkap')) ?>"></div>
                                    <div class="management-form-field"><label for="student-nisn">NISN</label><input id="student-nisn" name="nisn" maxlength="15" required value="<?= escape_html(operator_users_form_value($formValues, 'nisn')) ?>"></div>
                                    <div class="management-form-field"><label for="student-nis">NIS (opsional)</label><input id="student-nis" name="nis" maxlength="15" value="<?= escape_html(operator_users_form_value($formValues, 'nis')) ?>"></div>
                                    <div class="management-form-field"><label for="student-class">Kelas</label><select id="student-class" name="id_kelas" required><option value="">Pilih kelas</option><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id_kelas'] ?>"<?= operator_users_form_value($formValues, 'id_kelas') === (string) $class['id_kelas'] ? ' selected' : '' ?>><?= escape_html($class['nama_kelas'] . ' - Tingkat ' . $class['tingkat'] . ' (' . $class['nama_tahun'] . ' ' . $class['semester'] . ')') ?></option><?php endforeach; ?></select></div>
                                    <div class="management-form-field"><label for="student-gender">Jenis kelamin</label><select id="student-gender" name="jenis_kelamin" required><option value="">Pilih jenis kelamin</option><option value="L"<?= operator_users_form_value($formValues, 'jenis_kelamin') === 'L' ? ' selected' : '' ?>>Laki-laki</option><option value="P"<?= operator_users_form_value($formValues, 'jenis_kelamin') === 'P' ? ' selected' : '' ?>>Perempuan</option></select></div>
                                    <div class="management-form-field"><label for="student-status">Status siswa</label><select id="student-status" name="status_siswa"><?php foreach (['Aktif', 'Lulus', 'Pindah', 'Nonaktif'] as $studentStatus): ?><option value="<?= escape_html($studentStatus) ?>"<?= operator_users_form_value($formValues, 'status_siswa', 'Aktif') === $studentStatus ? ' selected' : '' ?>><?= escape_html($studentStatus) ?></option><?php endforeach; ?></select></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan siswa</button><a class="management-action-link" href="<?= escape_html($tabUrl('students')) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>

                <?php elseif ($tab === 'students' && in_array($action, ['edit', 'view'], true) && is_array($selectedStudent)): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2><?= $action === 'view' ? 'Detail siswa' : 'Ubah data siswa' ?></h2><p><?= escape_html($selectedStudent['nama_lengkap']) ?></p></div><a class="management-action-link" href="<?= escape_html($tabUrl('students')) ?>">Kembali ke data siswa</a></div>
                        <?php if ($action === 'view'): ?>
                            <dl class="management-detail-grid">
                                <div class="management-detail-item"><dt>Nama</dt><dd><?= escape_html($selectedStudent['nama_lengkap']) ?></dd></div>
                                <div class="management-detail-item"><dt>Username akun</dt><dd><?= escape_html($selectedStudent['username']) ?></dd></div>
                                <div class="management-detail-item"><dt>NISN</dt><dd><?= escape_html($selectedStudent['nisn']) ?></dd></div>
                                <div class="management-detail-item"><dt>NIS</dt><dd><?= escape_html($selectedStudent['nis'] ?? 'Tidak tersedia') ?></dd></div>
                                <div class="management-detail-item"><dt>Kelas</dt><dd><?= escape_html($selectedStudent['nama_kelas'] . ' - Tingkat ' . $selectedStudent['tingkat']) ?></dd></div>
                                <div class="management-detail-item"><dt>Tahun ajaran</dt><dd><?= escape_html($selectedStudent['nama_tahun'] . ' ' . $selectedStudent['semester']) ?></dd></div>
                                <div class="management-detail-item"><dt>Jenis kelamin</dt><dd><?= $selectedStudent['jenis_kelamin'] === 'L' ? 'Laki-laki' : 'Perempuan' ?></dd></div>
                                <div class="management-detail-item"><dt>Status siswa</dt><dd><?= escape_html($selectedStudent['status_siswa']) ?></dd></div>
                                <div class="management-detail-item"><dt>Status akun</dt><dd><span class="management-status<?= (int) $selectedStudent['is_active'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $selectedStudent['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></dd></div>
                            </dl>
                            <div class="management-form-actions"><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=students&action=edit&id=' . (int) $selectedStudent['id_siswa']) ?>">Ubah data</a></div>
                        <?php else: ?>
                            <div class="management-alert info">Akun yang terhubung: <?= escape_html($selectedStudent['username']) ?>. Relasi akun dipertahankan agar data presensi tetap merujuk ke identitas yang sama.</div>
                            <form class="management-form" method="post" action="<?= escape_html($baseUrl . '?tab=students&action=edit&id=' . (int) $selectedStudent['id_siswa']) ?>">
                                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="update_student"><input type="hidden" name="id_siswa" value="<?= (int) $selectedStudent['id_siswa'] ?>">
                                <div class="management-form-grid">
                                    <div class="management-form-field"><label for="edit-student-name">Nama lengkap</label><input id="edit-student-name" name="nama_lengkap" maxlength="100" required value="<?= escape_html(operator_users_form_value($formValues, 'nama_lengkap', $selectedStudent['nama_lengkap'])) ?>"></div>
                                    <div class="management-form-field"><label for="edit-student-nisn">NISN</label><input id="edit-student-nisn" name="nisn" maxlength="15" required value="<?= escape_html(operator_users_form_value($formValues, 'nisn', $selectedStudent['nisn'])) ?>"></div>
                                    <div class="management-form-field"><label for="edit-student-nis">NIS (opsional)</label><input id="edit-student-nis" name="nis" maxlength="15" value="<?= escape_html(operator_users_form_value($formValues, 'nis', $selectedStudent['nis'] ?? '')) ?>"></div>
                                    <div class="management-form-field"><label for="edit-student-class">Kelas dan tahun ajaran</label><input id="edit-student-class" value="<?= escape_html($selectedStudent['nama_kelas'] . ' - Tingkat ' . $selectedStudent['tingkat'] . ' (' . $selectedStudent['nama_tahun'] . ' ' . $selectedStudent['semester'] . ')') ?>" readonly><span class="field-hint">Untuk memindahkan kelas, gunakan Manajemen Kelas agar riwayat penempatan dan presensi tetap terjaga.</span></div>
                                    <div class="management-form-field"><label for="edit-student-gender">Jenis kelamin</label><select id="edit-student-gender" name="jenis_kelamin" required><option value="L"<?= operator_users_form_value($formValues, 'jenis_kelamin', $selectedStudent['jenis_kelamin']) === 'L' ? ' selected' : '' ?>>Laki-laki</option><option value="P"<?= operator_users_form_value($formValues, 'jenis_kelamin', $selectedStudent['jenis_kelamin']) === 'P' ? ' selected' : '' ?>>Perempuan</option></select></div>
                                    <div class="management-form-field"><label for="edit-student-status">Status siswa</label><select id="edit-student-status" name="status_siswa" required><?php foreach (['Aktif', 'Lulus', 'Pindah', 'Nonaktif'] as $studentStatus): ?><option value="<?= escape_html($studentStatus) ?>"<?= operator_users_form_value($formValues, 'status_siswa', $selectedStudent['status_siswa']) === $studentStatus ? ' selected' : '' ?>><?= escape_html($studentStatus) ?></option><?php endforeach; ?></select></div>
                                </div>
                                <div class="management-form-actions"><button class="management-button primary" type="submit">Simpan perubahan</button><a class="management-action-link" href="<?= escape_html($tabUrl('students')) ?>">Batal</a></div>
                            </form>
                        <?php endif; ?>
                    </section>

                <?php elseif ($tab === 'accounts'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Data akun</h2><p>Kelola akses, role, status, dan keterkaitan identitas.</p></div><a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=accounts&action=create') ?>">Tambah akun</a></div>
                        <div class="management-toolbar">
                            <form class="management-filter-form" method="get" action="<?= escape_html($baseUrl) ?>">
                                <input type="hidden" name="tab" value="accounts">
                                <div class="management-filter-field search-field"><label for="account-search">Cari nama atau username</label><input id="account-search" name="q" value="<?= escape_html($search) ?>" placeholder="Nama, username, atau role"></div>
                                <div class="management-filter-field"><label for="account-role-filter">Role</label><select id="account-role-filter" name="role"><option value="">Semua role</option><?php foreach ($roles as $role): ?><?php if (isset($roleById[(int) $role['id_role']])): ?><option value="<?= escape_html($role['kode_role']) ?>"<?= $roleFilter === $role['kode_role'] ? ' selected' : '' ?>><?= escape_html($role['nama_role']) ?></option><?php endif; ?><?php endforeach; ?></select></div>
                                <div class="management-filter-field"><label for="account-status-filter">Status akun</label><select id="account-status-filter" name="status"><option value="">Semua status</option><option value="active"<?= $statusFilter === 'active' ? ' selected' : '' ?>>Aktif</option><option value="inactive"<?= $statusFilter === 'inactive' ? ' selected' : '' ?>>Nonaktif</option></select></div>
                                <button class="management-button" type="submit">Cari</button>
                            </form>
                        </div>
                        <div class="management-table-wrap">
                            <table class="management-table">
                                <thead><tr><th>Akun</th><th>Role</th><th>Identitas terhubung</th><th>Status</th><th>Terakhir masuk</th><th>Tindakan</th></tr></thead>
                                <tbody>
                                <?php if ($accountRows === []): ?>
                                    <tr><td class="management-empty" colspan="6">Tidak ada akun yang cocok dengan pencarian.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($accountRows as $account): ?>
                                        <?php
                                        $identityName = $account['nama_pegawai'] ?? $account['nama_siswa'] ?? null;
                                        $identityDetail = $account['id_pegawai'] !== null
                                            ? 'Pegawai' . ($account['nip'] ? ' · NIP ' . $account['nip'] : '')
                                            : ($account['id_siswa'] !== null ? 'Siswa' . ($account['nisn'] ? ' · NISN ' . $account['nisn'] : '') : 'Belum terhubung');
                                        if ($account['id_pegawai'] !== null && $account['id_siswa'] !== null) {
                                            $identityName = 'Keterkaitan ganda';
                                            $identityDetail = 'Perlu diperiksa';
                                        }
                                        ?>
                                        <tr>
                                            <td><strong><?= escape_html($account['username']) ?></strong><small>ID <?= (int) $account['id_user'] ?></small></td>
                                            <td><?= escape_html($account['nama_role']) ?></td>
                                            <td><strong><?= escape_html($identityName ?? 'Belum terhubung') ?></strong><small><?= escape_html($identityDetail) ?></small></td>
                                            <td><span class="management-status<?= (int) $account['is_active'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $account['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                                            <td><?= escape_html($formatDateTime($account['last_login'])) ?></td>
                                            <td><div class="management-actions">
                                                <a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=accounts&action=view&id=' . (int) $account['id_user']) ?>">Detail</a>
                                                <a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=accounts&action=edit&id=' . (int) $account['id_user']) ?>">Ubah</a>
                                                <a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=accounts&action=reset-password&id=' . (int) $account['id_user']) ?>">Reset sandi</a>
                                                <form method="post" action="<?= escape_html($baseUrl . '?tab=accounts') ?>" data-confirm="<?= (int) $account['is_active'] === 1 ? 'Nonaktifkan akun ini? Identitas dan riwayat presensi tidak akan dihapus.' : 'Aktifkan akun ini?' ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="operation" value="toggle_account"><input type="hidden" name="id_user" value="<?= (int) $account['id_user'] ?>">
                                                    <button class="management-button<?= (int) $account['is_active'] === 1 ? ' danger' : '' ?>" type="submit"><?= (int) $account['is_active'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                                                </form>
                                            </div></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>

                <?php elseif ($tab === 'staff'): ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Data pegawai</h2><p>Setiap data pegawai terhubung ke satu akun pegawai.</p></div><a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=staff&action=create') ?>">Tambah pegawai</a></div>
                        <div class="management-toolbar">
                            <form class="management-filter-form" method="get" action="<?= escape_html($baseUrl) ?>">
                                <input type="hidden" name="tab" value="staff">
                                <div class="management-filter-field search-field"><label for="staff-search">Cari pegawai</label><input id="staff-search" name="q" value="<?= escape_html($search) ?>" placeholder="Nama, NIP, jabatan, atau username"></div>
                                <div class="management-filter-field"><label for="staff-role-filter">Role akun</label><select id="staff-role-filter" name="role"><option value="">Semua role pegawai</option><?php foreach ($roles as $role): ?><?php if ($role['kode_role'] !== 'siswa' && isset($roleById[(int) $role['id_role']])): ?><option value="<?= escape_html($role['kode_role']) ?>"<?= $roleFilter === $role['kode_role'] ? ' selected' : '' ?>><?= escape_html($role['nama_role']) ?></option><?php endif; ?><?php endforeach; ?></select></div>
                                <button class="management-button" type="submit">Cari</button>
                            </form>
                        </div>
                        <div class="management-table-wrap">
                            <table class="management-table">
                                <thead><tr><th>Nama dan NIP</th><th>Jabatan</th><th>Akun terhubung</th><th>Role</th><th>Status akun</th><th>Tindakan</th></tr></thead>
                                <tbody>
                                <?php if ($employeeRows === []): ?>
                                    <tr><td class="management-empty" colspan="6">Belum ada data pegawai yang cocok.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($employeeRows as $employee): ?>
                                        <tr>
                                            <td><strong><?= escape_html($employee['nama_lengkap']) ?></strong><small><?= escape_html($employee['nip'] ?? 'NIP tidak tersedia') ?></small></td>
                                            <td><?= escape_html($employee['jabatan']) ?></td>
                                            <td><?= escape_html($employee['username']) ?></td>
                                            <td><?= escape_html($employee['nama_role']) ?></td>
                                            <td><span class="management-status<?= (int) $employee['is_active'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $employee['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                                            <td><div class="management-actions"><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=staff&action=view&id=' . (int) $employee['id_pegawai']) ?>">Detail</a><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=staff&action=edit&id=' . (int) $employee['id_pegawai']) ?>">Ubah</a></div></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>

                <?php else: ?>
                    <section class="management-card">
                        <div class="management-card-heading"><div><h2>Data siswa</h2><p>Identitas siswa dan akun ditampilkan bersama agar keterkaitannya jelas.</p></div><a class="management-button primary" href="<?= escape_html($baseUrl . '?tab=students&action=create') ?>">Tambah siswa</a></div>
                        <div class="management-toolbar">
                            <form class="management-filter-form" method="get" action="<?= escape_html($baseUrl) ?>">
                                <input type="hidden" name="tab" value="students">
                                <div class="management-filter-field search-field"><label for="student-search">Cari siswa</label><input id="student-search" name="q" value="<?= escape_html($search) ?>" placeholder="Nama, NISN, NIS, kelas, atau username"></div>
                                <div class="management-filter-field"><label for="student-status-filter">Status siswa</label><select id="student-status-filter" name="status"><option value="">Semua status</option><?php foreach (['Aktif', 'Lulus', 'Pindah', 'Nonaktif'] as $studentStatus): ?><option value="<?= escape_html($studentStatus) ?>"<?= $statusFilter === $studentStatus ? ' selected' : '' ?>><?= escape_html($studentStatus) ?></option><?php endforeach; ?></select></div>
                                <button class="management-button" type="submit">Cari</button>
                            </form>
                        </div>
                        <div class="management-table-wrap">
                            <table class="management-table">
                                <thead><tr><th>Nama dan nomor induk</th><th>Kelas</th><th>Akun terhubung</th><th>Status siswa</th><th>Status akun</th><th>Tindakan</th></tr></thead>
                                <tbody>
                                <?php if ($studentRows === []): ?>
                                    <tr><td class="management-empty" colspan="6">Belum ada data siswa yang cocok.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($studentRows as $student): ?>
                                        <tr>
                                            <td><strong><?= escape_html($student['nama_lengkap']) ?></strong><small>NISN <?= escape_html($student['nisn']) ?><?= $student['nis'] !== null ? ' · NIS ' . escape_html($student['nis']) : '' ?></small></td>
                                            <td><?= escape_html($student['nama_kelas'] . ' · Tingkat ' . $student['tingkat']) ?><small><?= escape_html($student['nama_tahun']) ?></small></td>
                                            <td><?= escape_html($student['username']) ?></td>
                                            <td><span class="management-status<?= $student['status_siswa'] === 'Aktif' ? ' active' : ' inactive' ?>"><?= escape_html($student['status_siswa']) ?></span></td>
                                            <td><span class="management-status<?= (int) $student['is_active'] === 1 ? ' active' : ' inactive' ?>"><?= (int) $student['is_active'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                                            <td><div class="management-actions"><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=students&action=view&id=' . (int) $student['id_siswa']) ?>">Detail</a><a class="management-action-link" href="<?= escape_html($baseUrl . '?tab=students&action=edit&id=' . (int) $student['id_siswa']) ?>">Ubah</a></div></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endif; ?>
            </section>
        </main>
    </div>
</body>
</html>
