<?php

declare(strict_types=1);

require_once __DIR__ . '/app/auth.php';
require_once __DIR__ . '/app/database.php';

if (is_authenticated()) {
    $user = current_user();
    redirect(role_home_url($user['role_code']) ?? app_url('login.php'));
}

$errorMessage = null;
$username = '';
$successMessage = isset($_GET['logged_out']) ? 'Anda berhasil keluar dari sistem.' : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedUsername = $_POST['username'] ?? null;
    $submittedPassword = $_POST['password'] ?? null;

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $errorMessage = 'Sesi formulir tidak valid. Muat ulang halaman, lalu coba lagi.';
    } elseif (!is_string($submittedUsername) || !is_string($submittedPassword)) {
        http_response_code(400);
        $errorMessage = 'Masukkan username dan password yang valid.';
    } else {
        $username = trim($submittedUsername);

        if (
            preg_match('/\A[^\p{C}]{1,50}\z/u', $username) !== 1
            || $submittedPassword === ''
            || strlen($submittedPassword) > 1024
        ) {
            $errorMessage = 'Username atau password tidak valid.';
        } else {
            try {
                $statement = database_connection()->prepare(
                    'SELECT u.id_user, u.id_role, u.username, u.password_hash, u.is_active, '
                    . 'r.kode_role, r.nama_role '
                    . 'FROM users AS u '
                    . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
                    . 'WHERE u.username = :username '
                    . 'LIMIT 1'
                );
                $statement->execute(['username' => $username]);
                $account = $statement->fetch();

                if (
                    !is_array($account)
                    || !password_verify($submittedPassword, (string) $account['password_hash'])
                    || (int) $account['is_active'] !== 1
                ) {
                    $errorMessage = 'Username atau password salah, atau akun tidak aktif.';
                } else {
                    $destination = role_home_url((string) $account['kode_role']);

                    if ($destination === null) {
                        $errorMessage = 'Role akun belum memiliki halaman tujuan.';
                    } else {
                        $update = database_connection()->prepare(
                            'UPDATE users SET last_login = NOW() WHERE id_user = :id_user'
                        );
                        $update->execute(['id_user' => (int) $account['id_user']]);

                        session_regenerate_id(true);
                        $_SESSION['auth_user'] = [
                            'id_user' => (int) $account['id_user'],
                            'username' => (string) $account['username'],
                            'id_role' => (int) $account['id_role'],
                            'role_code' => (string) $account['kode_role'],
                            'role_name' => (string) $account['nama_role'],
                        ];
                        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                        redirect($destination);
                    }
                }
            } catch (PDOException | RuntimeException $exception) {
                error_log('Login database/configuration error: ' . $exception->getMessage());
                http_response_code(503);
                $errorMessage = 'Layanan login sementara tidak tersedia. Periksa konfigurasi database, lalu coba lagi.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1769d2">
    <title>Login | SMPN 1 Barat</title>
    <link rel="stylesheet" href="<?= escape_html(asset_url('assets/css/app.css')) ?>">
    <script src="<?= escape_html(asset_url('assets/js/login.js')) ?>" defer></script>
</head>
<body class="login-page">
    <main class="login-layout">
        <section class="school-panel" aria-label="Informasi SMPN 1 Barat">
            <header class="school-brand">
                <img
                    class="brand-logo"
                    src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>"
                    alt="Logo SMPN 1 Barat"
                    width="48"
                    height="61"
                >
                <div>
                    <strong>SMPN 1 BARAT</strong>
                    <span>Sistem Informasi Presensi</span>
                </div>
            </header>

            <div class="school-copy">
                <p class="eyebrow">SISTEM PRESENSI DIGITAL</p>
                <h1>Presensi Lebih Mudah,<br>Data Lebih Terintegrasi.</h1>
                <p>Platform presensi sekolah yang membantu pengelolaan kehadiran dengan lebih praktis dan tertata.</p>
            </div>

            <div class="school-illustration">
                <img
                    src="<?= escape_html(app_url('assets/images/login-presensi-smpn1-barat.png')) ?>"
                    alt="Siswa SMPN 1 Barat menggunakan perangkat presensi digital di lingkungan sekolah"
                    width="1344"
                    height="756"
                >
            </div>

            <p class="panel-caption">Mendukung lingkungan belajar yang tertib dan terorganisasi.</p>
        </section>

        <section class="form-panel">
            <div class="login-card">
                <div class="card-heading">
                    <p class="eyebrow">SMPN 1 BARAT</p>
                    <h2>Selamat Datang!</h2>
                    <p>Silakan masuk menggunakan akun yang telah terdaftar.</p>
                </div>

                <?php if ($successMessage !== null): ?>
                    <div class="alert alert-success" role="status"><?= escape_html($successMessage) ?></div>
                <?php endif; ?>

                <?php if ($errorMessage !== null): ?>
                    <div class="alert alert-error" role="alert"><?= escape_html($errorMessage) ?></div>
                <?php endif; ?>

                <form action="<?= escape_html(app_url('login.php')) ?>" method="post" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">

                    <div class="form-field">
                        <label for="username">Username</label>
                        <input
                            id="username"
                            name="username"
                            type="text"
                            value="<?= escape_html($username) ?>"
                            placeholder="Masukkan username"
                            maxlength="50"
                            autocomplete="username"
                            required
                            autofocus
                        >
                    </div>

                    <div class="form-field">
                        <label for="password">Password</label>
                        <div class="password-control">
                            <input
                                id="password"
                                name="password"
                                type="password"
                                placeholder="Masukkan password"
                                autocomplete="current-password"
                                required
                            >
                            <button class="password-toggle" type="button" aria-label="Tampilkan password" aria-pressed="false">
                                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/>
                                    <circle cx="12" cy="12" r="2.6"/>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="login-options">
                        <label class="remember-option">
                            <input type="checkbox" name="remember_me" value="1">
                            <span>Ingat saya</span>
                        </label>
                        <span class="recovery-hint">Lupa password? Hubungi administrator.</span>
                    </div>

                    <button class="submit-button" type="submit">Masuk</button>
                </form>

                <div class="login-note">
                    <span class="note-icon" aria-hidden="true">i</span>
                    <p>Gunakan username dan password yang diberikan oleh administrator sekolah.</p>
                </div>
            </div>
            <footer class="form-footer">Sistem Informasi Presensi Siswa SMPN 1 Barat</footer>
        </section>
    </main>
</body>
</html>
