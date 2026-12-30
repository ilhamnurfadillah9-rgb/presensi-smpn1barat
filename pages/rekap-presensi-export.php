<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/database.php';
require_once dirname(__DIR__) . '/app/attendance_reports.php';
require_once dirname(__DIR__) . '/app/report_export.php';

$user = require_authentication();
if (!attendance_report_role_allowed($user['role_code'])) {
    http_response_code(403);
    exit('Akun ini tidak memiliki kewenangan mengekspor laporan presensi.');
}

$format = isset($_GET['format']) && is_string($_GET['format']) ? strtolower(trim($_GET['format'])) : '';
if (!in_array($format, ['xlsx', 'pdf'], true)) {
    http_response_code(400);
    exit('Format ekspor tidak valid. Pilih xlsx atau pdf.');
}

$pdo = database_connection();
try {
    $context = attendance_report_context($pdo, $user);
    $schoolYears = attendance_report_school_years($pdo);
    $allowedClasses = attendance_report_classes($pdo, $context, 0);
    $filters = attendance_report_parse_filters($_GET, $context, $schoolYears, $allowedClasses);
    if ($filters['errors'] !== []) {
        http_response_code(400);
        exit(implode(' ', $filters['errors']));
    }

    $summary = attendance_report_summary($pdo, $context, $filters);
    $classRows = attendance_report_class_breakdown($pdo, $context, $filters);
    $studentRows = attendance_report_student_breakdown($pdo, $context, $filters);
    $detailResult = attendance_report_detail_records($pdo, $context, $filters, 1, 50, true);
} catch (RuntimeException $exception) {
    http_response_code(403);
    exit($exception->getMessage());
} catch (PDOException $exception) {
    error_log('Report export database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Laporan belum dapat diekspor karena terjadi kesalahan database.');
}

$selectedYearLabel = 'Semua Tahun Ajaran';
foreach ($schoolYears as $y) {
    if ((int) $y['id_tahun_ajaran'] === $filters['id_tahun_ajaran']) {
        $selectedYearLabel = $y['nama_tahun'] . ' (' . $y['semester'] . ')';
        break;
    }
}
$selectedClassLabel = 'Semua Kelas (sesuai kewenangan)';
foreach ($allowedClasses as $c) {
    if ((int) $c['id_kelas'] === $filters['id_kelas']) {
        $selectedClassLabel = (string) $c['nama_kelas'];
        break;
    }
}
$selectedStudentLabel = 'Semua Siswa';
if ($filters['id_siswa'] > 0) {
    $st = attendance_report_find_student($pdo, $context, $filters['id_siswa']);
    if ($st === null) {
        http_response_code(403);
        exit('Siswa tidak ditemukan atau di luar kewenangan akun ini.');
    }
    $selectedStudentLabel = (string) $st['nama_lengkap'] . ' (' . (string) $st['nama_kelas'] . ')';
}

$periodLabel = (string) $filters['period']['label'];
$dateStamp = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Ymd_His');
$fileSlug = 'laporan_presensi_' . $filters['period']['mode'] . '_' . $dateStamp;

if ($format === 'xlsx') {
    $summarySheetRows = [
        ['style' => 1, 'cells' => ['LAPORAN REKAPITULASI PRESENSI SMPN 1 BARAT']],
        ['cells' => ['Periode', $periodLabel]],
        ['cells' => ['Tahun Ajaran', $selectedYearLabel]],
        ['cells' => ['Kelas', $selectedClassLabel]],
        ['cells' => ['Siswa', $selectedStudentLabel]],
        ['cells' => ['Filter Jenis', $filters['jenis'] !== '' ? $filters['jenis'] : 'Semua sesuai kewenangan']],
        ['cells' => ['Filter Status', $filters['status'] !== '' ? $filters['status'] : 'Semua status']],
        ['cells' => ['Dicetak oleh', $context['display_name'] . ' (' . $context['role_name'] . ')']],
        ['cells' => ['']],
    ];
    if ($context['can_gate']) {
        $summarySheetRows[] = ['style' => 3, 'cells' => ['REKAP PRESENSI KEDATANGAN (GERBANG)']];
        $summarySheetRows[] = ['style' => 2, 'cells' => ['Hadir Tepat Waktu', 'Terlambat', 'Total Tercatat', 'Total Menit Terlambat', '% Kehadiran', '% Tepat Waktu']];
        $summarySheetRows[] = ['cells' => [
            $summary['arrival']['hadir'],
            $summary['arrival']['terlambat'],
            $summary['arrival']['total'],
            $summary['arrival']['menit_terlambat'],
            attendance_report_format_percent($summary['arrival']['persen_hadir']),
            attendance_report_format_percent($summary['arrival']['persen_tepat_waktu']),
        ]];
        $summarySheetRows[] = ['cells' => ['']];
        $summarySheetRows[] = ['style' => 3, 'cells' => ['REKAP PRESENSI KEPULANGAN (GERBANG)']];
        $summarySheetRows[] = ['style' => 2, 'cells' => ['Pulang Normal', 'Pulang Lebih Awal', 'Total Tercatat']];
        $summarySheetRows[] = ['cells' => [
            $summary['departure']['normal'],
            $summary['departure']['lebih_awal'],
            $summary['departure']['total'],
        ]];
        $summarySheetRows[] = ['cells' => ['']];
    }
    if ($context['can_class']) {
        $summarySheetRows[] = ['style' => 3, 'cells' => ['REKAP PRESENSI KELAS']];
        $summarySheetRows[] = ['style' => 2, 'cells' => ['Hadir', 'Izin', 'Sakit', 'Alpa', 'Total Tercatat', '% Kehadiran']];
        $summarySheetRows[] = ['cells' => [
            $summary['class']['hadir'],
            $summary['class']['izin'],
            $summary['class']['sakit'],
            $summary['class']['alpa'],
            $summary['class']['total'],
            attendance_report_format_percent($summary['class']['persen_hadir']),
        ]];
        $summarySheetRows[] = ['cells' => ['']];
    }
    $summarySheetRows[] = ['cells' => ['Catatan:', 'Presensi gerbang (kedatangan/kepulangan) dan presensi kelas dihitung terpisah agar tidak terjadi penghitungan ganda. Hari libur/tanpa jadwal/data belum tercatat tidak dihitung sebagai Alpa.']];

    $sheets = [
        [
            'title' => 'Ringkasan',
            'widths' => [28, 18, 18, 22, 16, 16],
            'rows' => $summarySheetRows,
        ],
    ];

    $classSheetHeaders = ['Kelas'];
    $classWidths = [16];
    if ($context['can_gate']) {
        array_push($classSheetHeaders, 'Datang Hadir', 'Datang Terlambat', 'Total Datang', '% Tepat Waktu', 'Pulang Normal', 'Pulang Awal');
        array_push($classWidths, 14, 16, 14, 15, 14, 14);
    }
    if ($context['can_class']) {
        array_push($classSheetHeaders, 'Kelas Hadir', 'Kelas Izin', 'Kelas Sakit', 'Kelas Alpa', 'Total Kelas', '% Kelas Hadir');
        array_push($classWidths, 13, 12, 12, 12, 13, 15);
    }
    $classSheetRows = [['style' => 2, 'cells' => $classSheetHeaders]];
    foreach ($classRows as $r) {
        $cells = [$r['nama_kelas']];
        if ($context['can_gate']) {
            array_push(
                $cells,
                $r['arrival_hadir'],
                $r['arrival_terlambat'],
                $r['arrival_total'],
                attendance_report_format_percent($r['arrival_ontime_percent']),
                $r['departure_normal'],
                $r['departure_awal']
            );
        }
        if ($context['can_class']) {
            array_push(
                $cells,
                $r['class_hadir'],
                $r['class_izin'],
                $r['class_sakit'],
                $r['class_alpa'],
                $r['class_total'],
                attendance_report_format_percent($r['class_percent'])
            );
        }
        $classSheetRows[] = ['cells' => $cells];
    }
    $sheets[] = ['title' => 'Per Kelas', 'widths' => $classWidths, 'rows' => $classSheetRows];

    $studentHeaders = ['Nama Siswa', 'NIS', 'Kelas'];
    $studentWidths = [28, 14, 12];
    if ($context['can_gate']) {
        array_push($studentHeaders, 'Datang Hadir', 'Terlambat', 'Pulang Normal', 'Pulang Awal');
        array_push($studentWidths, 13, 11, 13, 12);
    }
    if ($context['can_class']) {
        array_push($studentHeaders, 'Kelas Hadir', 'Izin', 'Sakit', 'Alpa', '% Hadir Kelas');
        array_push($studentWidths, 12, 10, 10, 10, 14);
    }
    $studentSheetRows = [['style' => 2, 'cells' => $studentHeaders]];
    foreach ($studentRows as $r) {
        $cells = [$r['nama_lengkap'], $r['nis'], $r['nama_kelas']];
        if ($context['can_gate']) {
            array_push($cells, $r['arrival_hadir'], $r['arrival_terlambat'], $r['departure_normal'], $r['departure_awal']);
        }
        if ($context['can_class']) {
            array_push($cells, $r['class_hadir'], $r['class_izin'], $r['class_sakit'], $r['class_alpa'], attendance_report_format_percent($r['class_percent']));
        }
        $studentSheetRows[] = ['cells' => $cells];
    }
    $sheets[] = ['title' => 'Per Siswa', 'widths' => $studentWidths, 'rows' => $studentSheetRows];

    $detailSheetRows = [
        ['style' => 2, 'cells' => ['Tanggal', 'Jenis', 'Waktu (WIB)', 'Nama Siswa', 'NIS', 'Kelas', 'Mata Pelajaran', 'Status', 'Keterangan', 'Sumber']],
    ];
    foreach ($detailResult['rows'] as $r) {
        $detailSheetRows[] = ['cells' => [
            (string) $r['tanggal'],
            (string) $r['jenis'],
            (string) $r['waktu'],
            (string) $r['nama_lengkap'],
            (string) ($r['nis'] ?? ''),
            (string) ($r['nama_kelas'] ?? ''),
            (string) ($r['mata_pelajaran'] ?? '—'),
            (string) $r['status'],
            (string) ($r['keterangan'] ?? ''),
            (string) ($r['sumber_input'] ?? ''),
        ]];
    }
    $sheets[] = [
        'title' => 'Detail Catatan',
        'widths' => [13, 13, 12, 26, 13, 11, 20, 13, 30, 14],
        'rows' => $detailSheetRows,
    ];

    try {
        $bytes = report_export_build_xlsx($sheets);
    } catch (RuntimeException $exception) {
        http_response_code(500);
        exit($exception->getMessage());
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $fileSlug . '.xlsx"');
    header('Content-Length: ' . strlen($bytes));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $bytes;
    exit;
}

// PDF Export
$sections = [];
if ($context['can_gate']) {
    $sections[] = [
        'heading' => 'Ringkasan Presensi Gerbang (Kedatangan & Kepulangan)',
        'columns' => [
            ['label' => 'Datang Hadir', 'width' => 15],
            ['label' => 'Terlambat', 'width' => 13],
            ['label' => 'Total Datang', 'width' => 14],
            ['label' => '% Kehadiran', 'width' => 14],
            ['label' => '% Tepat Waktu', 'width' => 14],
            ['label' => 'Pulang Normal', 'width' => 15],
            ['label' => 'Pulang Awal', 'width' => 15],
        ],
        'rows' => [[
            (string) $summary['arrival']['hadir'],
            (string) $summary['arrival']['terlambat'],
            (string) $summary['arrival']['total'],
            attendance_report_format_percent($summary['arrival']['persen_hadir']),
            attendance_report_format_percent($summary['arrival']['persen_tepat_waktu']),
            (string) $summary['departure']['normal'],
            (string) $summary['departure']['lebih_awal'],
        ]],
    ];
}
if ($context['can_class']) {
    $sections[] = [
        'heading' => 'Ringkasan Presensi Kelas (Terpisah dari Gerbang)',
        'columns' => [
            ['label' => 'Hadir', 'width' => 16],
            ['label' => 'Izin', 'width' => 16],
            ['label' => 'Sakit', 'width' => 16],
            ['label' => 'Alpa', 'width' => 16],
            ['label' => 'Total Catatan', 'width' => 18],
            ['label' => '% Kehadiran', 'width' => 18],
        ],
        'rows' => [[
            (string) $summary['class']['hadir'],
            (string) $summary['class']['izin'],
            (string) $summary['class']['sakit'],
            (string) $summary['class']['alpa'],
            (string) $summary['class']['total'],
            attendance_report_format_percent($summary['class']['persen_hadir']),
        ]],
    ];
}

if ($classRows !== []) {
    $cols = [['label' => 'Kelas', 'width' => 14]];
    if ($context['can_gate']) {
        $cols[] = ['label' => 'Datang Hadir', 'width' => 12];
        $cols[] = ['label' => 'Terlambat', 'width' => 11];
        $cols[] = ['label' => 'Pulang', 'width' => 10];
    }
    if ($context['can_class']) {
        $cols[] = ['label' => 'Kls Hadir', 'width' => 10];
        $cols[] = ['label' => 'Izin', 'width' => 8];
        $cols[] = ['label' => 'Sakit', 'width' => 8];
        $cols[] = ['label' => 'Alpa', 'width' => 8];
        $cols[] = ['label' => '% Kelas', 'width' => 11];
    }
    $pdfClassRows = [];
    foreach ($classRows as $r) {
        $line = [(string) $r['nama_kelas']];
        if ($context['can_gate']) {
            $line[] = (string) $r['arrival_hadir'];
            $line[] = (string) $r['arrival_terlambat'];
            $line[] = (string) $r['departure_total'];
        }
        if ($context['can_class']) {
            $line[] = (string) $r['class_hadir'];
            $line[] = (string) $r['class_izin'];
            $line[] = (string) $r['class_sakit'];
            $line[] = (string) $r['class_alpa'];
            $line[] = attendance_report_format_percent($r['class_percent']);
        }
        $pdfClassRows[] = $line;
    }
    $sections[] = [
        'heading' => 'Perbandingan Rekap Per Kelas',
        'columns' => $cols,
        'rows' => $pdfClassRows,
    ];
}

$detailPdfRows = [];
foreach (array_slice($detailResult['rows'], 0, 500) as $r) {
    $detailPdfRows[] = [
        (string) $r['tanggal'],
        (string) $r['jenis'],
        (string) substr((string) $r['waktu'], 0, 5),
        (string) $r['nama_lengkap'],
        (string) ($r['nama_kelas'] ?? '—'),
        (string) ($r['mata_pelajaran'] ?? '—'),
        (string) $r['status'],
        (string) ($r['keterangan'] ?? ''),
    ];
}
$sections[] = [
    'heading' => 'Detail Catatan Presensi (' . count($detailPdfRows) . ' dari ' . $detailResult['total'] . ' baris)',
    'columns' => [
        ['label' => 'Tanggal', 'width' => 11],
        ['label' => 'Jenis', 'width' => 11],
        ['label' => 'Waktu', 'width' => 7],
        ['label' => 'Nama Siswa', 'width' => 22],
        ['label' => 'Kelas', 'width' => 9],
        ['label' => 'Mapel', 'width' => 13],
        ['label' => 'Status', 'width' => 10],
        ['label' => 'Keterangan', 'width' => 17],
    ],
    'rows' => $detailPdfRows,
];

$pdfBytes = report_export_build_pdf([
    'title' => 'Rekapitulasi & Laporan Presensi',
    'subtitle' => 'Sistem Informasi Presensi Siswa - Periode: ' . $periodLabel,
    'meta' => [
        'Tahun Ajaran' => $selectedYearLabel,
        'Kelas' => $selectedClassLabel,
        'Siswa' => $selectedStudentLabel,
        'Oleh' => $context['display_name'] . ' (' . $context['role_name'] . ')',
    ],
    'sections' => $sections,
]);

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $fileSlug . '.pdf"');
header('Content-Length: ' . strlen($pdfBytes));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo $pdfBytes;
exit;
