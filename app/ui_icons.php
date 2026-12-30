<?php

declare(strict_types=1);

/**
 * Unified Lucide-style outline SVG icon helper matching the Figma design system.
 * Single icon library for the entire SMPN 1 Barat attendance application.
 */
function ui_icon(string $name, string $class = 'ui-icon'): string
{
    $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'home' => '<path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/>',
        'user-check' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m16 11 2 2 4-4"/>',
        'classes' => '<path d="M3 21h18"/><path d="M5 21V7l7-4 7 4v14"/><path d="M9 21v-6h6v6"/><path d="M9 10h.01M15 10h.01"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'qr' => '<rect x="3" y="3" width="6" height="6" rx="1"/><rect x="15" y="3" width="6" height="6" rx="1"/><rect x="3" y="15" width="6" height="6" rx="1"/><path d="M15 15h2v2h-2zM19 15h2v2h-2zM15 19h2v2h-2zM19 19h2v2h-2zM11 3v4M11 11h2M11 17v4M3 11h4"/>',
        'file-text' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/>',
        'file-down' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M12 18v-6M9 15l3 3 3-3"/>',
        'clipboard-check' => '<rect x="9" y="2" width="6" height="4" rx="1"/><path d="M9 4H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-3"/><path d="m9 14 2 2 4-4"/>',
        'chart' => '<path d="M3 3v18h18"/><path d="M7 14v4M12 10v8M17 6v12"/>',
        'bar-chart' => '<path d="M3 3v18h18"/><path d="M8 17v-5M13 17V9M18 17v-3"/>',
        'history' => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
        'edit' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
        'list' => '<path d="M4 6h16M4 12h16M4 18h10"/>',
        'list-full' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'log-in' => '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><path d="m10 17 5-5-5-5M15 12H3"/>',
        'log-out' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5M21 12H9"/>',
        'alert' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4M12 17h.01"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'chevron-left' => '<path d="m15 18-6-6 6-6"/>',
        'chevron-right' => '<path d="m9 18 6-6-6-6"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5M12 15V3"/>',
        'printer' => '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="m9 12 2 2 4-4"/>',
    ];

    $inner = $paths[$name] ?? $paths['dashboard'];
    $safeClass = htmlspecialchars($class, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $size = str_contains($class, 'ui-icon-sm') ? 14 : 16;

    return '<svg class="' . $safeClass . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $inner . '</svg>';
}

function ui_nav_icon_for_href(string $href, string $panelId = ''): string
{
    if ($panelId !== '') {
        return match ($panelId) {
            'tren' => 'chart',
            'perhatian' => 'alert',
            'aktivitas', 'riwayat' => 'history',
            'jadwal', 'kelas' => 'calendar',
            'presensi-kelas', 'status-kelas' => 'clipboard-check',
            'berikutnya', 'kedatangan', 'kepulangan' => 'clock',
            'pulang-awal', 'pengajuan' => 'file-text',
            'pemantauan', 'keterlambatan' => 'bar-chart',
            default => 'list',
        };
    }

    return match (true) {
        str_contains($href, 'operator-users') => 'users',
        str_contains($href, 'operator-classes') => 'classes',
        str_contains($href, 'operator-qr') => 'qr',
        str_contains($href, 'operator-schedule') => 'calendar',
        str_contains($href, 'operator-koreksi-presensi') => 'edit',
        str_contains($href, 'riwayat-koreksi-presensi') => 'list',
        str_contains($href, 'rekap-presensi') => 'bar-chart',
        str_contains($href, 'riwayat-presensi') => 'history',
        str_contains($href, 'presensi-kedatangan') => 'log-in',
        str_contains($href, 'presensi-kepulangan') => 'log-out',
        str_contains($href, 'presensi-kelas') => 'clipboard-check',
        str_contains($href, 'kepulangan-awal') => 'clock',
        str_contains($href, 'verifikasi-izin') => 'user-check',
        str_contains($href, 'pengajuan-izin') => 'file-text',
        str_contains($href, '#qr-siswa') => 'qr',
        default => 'dashboard',
    };
}
