<?php

declare(strict_types=1);

require_once __DIR__ . '/app/auth.php';

$user = current_user();

if ($user !== null) {
    redirect(role_home_url($user['role_code']) ?? app_url('login.php'));
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#1769d2">
    <meta name="description" content="Portal Sistem Informasi Presensi Siswa SMPN 1 Barat.">
    <title>SMPN 1 Barat | Portal Presensi</title>
    <link rel="stylesheet" href="<?= escape_html(asset_url('assets/css/app.css')) ?>">
</head>
<body class="landing-page">
    <header class="landing-header">
        <a class="landing-brand" href="<?= escape_html(app_url('index.php')) ?>" aria-label="SMPN 1 Barat - Beranda">
            <img
                src="<?= escape_html(app_url('assets/images/logo-smpn1-barat.png')) ?>"
                alt=""
                width="42"
                height="54"
            >
            <span>
                <strong>SMPN 1 BARAT</strong>
                <small>Portal Presensi Digital</small>
            </span>
        </a>
        <nav class="landing-nav" aria-label="Navigasi utama">
            <a class="landing-nav-about" href="#tentang">Tentang Sistem</a>
            <a class="landing-nav-login" href="<?= escape_html(app_url('login.php')) ?>">Masuk</a>
        </nav>
    </header>

    <main>
        <section class="landing-hero">
            <div class="landing-hero-copy">
                <p class="landing-eyebrow"><span></span> SISTEM INFORMASI SMPN 1 BARAT</p>
                <h1>Presensi sekolah,<br><em>lebih mudah dan tertata.</em></h1>
                <p class="landing-lead">
                    Satu portal untuk mengakses sistem presensi SMPN 1 Barat. Masuk dengan akun sekolah
                    dan gunakan layanan sesuai peran Anda.
                </p>
                <a class="landing-cta" href="<?= escape_html(app_url('login.php')) ?>">
                    Masuk ke Sistem
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M5 12h14M13 6l6 6-6 6"/>
                    </svg>
                </a>
                <p class="landing-audience">Untuk guru, tenaga kependidikan, dan siswa</p>
            </div>

            <figure class="landing-hero-image">
                <img
                    src="<?= escape_html(app_url('assets/images/landing-gerbang-sekolah.png')) ?>"
                    alt="Ilustrasi gerbang SMPN 1 Barat dan perangkat presensi digital"
                    width="1344"
                    height="756"
                    fetchpriority="high"
                >
                <figcaption>
                    <span class="landing-caption-icon" aria-hidden="true">
                        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M4 20V9l8-5 8 5v11M2 20h20M9 20v-6h6v6M8 10h.01M16 10h.01"/>
                        </svg>
                    </span>
                    <span>
                        <small>SELAMAT DATANG DI</small>
                        <strong>SMPN 1 Barat</strong>
                    </span>
                </figcaption>
            </figure>
        </section>

        <section class="landing-about" id="tentang">
            <figure class="landing-about-image">
                <img
                    src="<?= escape_html(app_url('assets/images/landing-presensi-kedatangan.png')) ?>"
                    alt="Ilustrasi siswa SMPN 1 Barat melakukan presensi saat tiba di sekolah"
                    width="1344"
                    height="756"
                    loading="lazy"
                >
            </figure>
            <div class="landing-about-copy">
                <p class="landing-eyebrow"><span></span> PORTAL WARGA SEKOLAH</p>
                <h2>Satu akses untuk memulai aktivitas presensi.</h2>
                <p>
                    Halaman ini menjadi pintu masuk sistem presensi digital SMPN 1 Barat.
                    Setelah masuk, pengguna diarahkan ke halaman sesuai role akunnya.
                </p>
                <a class="landing-text-link" href="<?= escape_html(app_url('login.php')) ?>">
                    Lanjut ke halaman login
                    <span aria-hidden="true">&rarr;</span>
                </a>
            </div>
        </section>
    </main>

    <footer class="landing-footer">
        <span>&copy; <?= date('Y') ?> SMPN 1 Barat</span>
        <span>Sistem Informasi Presensi Siswa</span>
    </footer>
</body>
</html>
