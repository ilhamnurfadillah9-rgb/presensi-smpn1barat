<?php

declare(strict_types=1);

function attendance_history_role_allowed(string $roleCode): bool
{
    return in_array(
        $roleCode,
        ['siswa', 'operator', 'wali_kelas', 'guru_bk', 'guru_mapel', 'guru_piket'],
        true
    );
}

function attendance_history_context(PDO $pdo, array $user): array
{
    if (!attendance_history_role_allowed($user['role_code'])) {
        throw new RuntimeException('Role ini tidak memiliki akses ke riwayat presensi.');
    }

    $query = $pdo->prepare(
        'SELECT r.kode_role, u.is_active, s.id_siswa, p.id_pegawai '
        . 'FROM users AS u INNER JOIN roles AS r ON r.id_role = u.id_role '
        . 'LEFT JOIN siswa AS s ON s.id_user = u.id_user '
        . 'LEFT JOIN pegawai AS p ON p.id_user = u.id_user '
        . 'WHERE u.id_user = :user_id LIMIT 1'
    );
    $query->execute(['user_id' => (int) $user['id_user']]);
    $account = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($account)
        || (int) $account['is_active'] !== 1
        || $account['kode_role'] !== $user['role_code']) {
        throw new RuntimeException('Akun tidak aktif atau role sesi sudah berubah.');
    }

    $context = [
        'role_code' => (string) $account['kode_role'],
        'student_id' => $account['id_siswa'] === null ? null : (int) $account['id_siswa'],
        'employee_id' => $account['id_pegawai'] === null ? null : (int) $account['id_pegawai'],
    ];
    if ($context['role_code'] === 'siswa' && $context['student_id'] === null) {
        throw new RuntimeException('Data siswa belum terhubung dengan akun ini.');
    }
    if (in_array($context['role_code'], ['wali_kelas', 'guru_mapel', 'guru_piket'], true)
        && $context['employee_id'] === null) {
        throw new RuntimeException('Data pegawai belum terhubung dengan akun ini.');
    }

    return $context;
}

function attendance_history_subjects(PDO $pdo, array $context): array
{
    $roleCode = $context['role_code'];
    if ($roleCode === 'guru_piket') {
        return [];
    }

    $sql = 'SELECT DISTINCT mp.id_mapel, mp.nama_mapel '
        . 'FROM mata_pelajaran AS mp INNER JOIN jadwal_pelajaran AS jp ON jp.id_mapel = mp.id_mapel ';
    $parameters = [];
    if ($roleCode === 'siswa') {
        $sql .= 'INNER JOIN presensi_kelas AS pc ON pc.id_jadwal = jp.id_jadwal '
            . 'WHERE pc.id_siswa = :student_id ';
        $parameters['student_id'] = $context['student_id'];
    } elseif ($roleCode === 'guru_mapel') {
        $sql .= 'WHERE jp.id_guru = :employee_id ';
        $parameters['employee_id'] = $context['employee_id'];
    } elseif ($roleCode === 'wali_kelas') {
        $sql .= 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
            . 'WHERE k.id_wali_kelas = :employee_id ';
        $parameters['employee_id'] = $context['employee_id'];
    }
    $sql .= 'ORDER BY mp.nama_mapel';

    $query = $pdo->prepare($sql);
    $query->execute($parameters);

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function attendance_history_union(array $context, string $fromDate, string $toDate): array
{
    $roleCode = $context['role_code'];
    $queries = [];
    $parameters = [];

    if ($roleCode !== 'guru_mapel') {
        $arrivalScope = '';
        $departureScope = '';
        if ($roleCode === 'siswa') {
            $arrivalScope = 'AND a.id_siswa = :arrival_student';
            $departureScope = 'AND d.id_siswa = :departure_student';
            $parameters['arrival_student'] = $context['student_id'];
            $parameters['departure_student'] = $context['student_id'];
        } elseif ($roleCode === 'wali_kelas') {
            $arrivalScope = 'AND k.id_wali_kelas = :arrival_homeroom';
            $departureScope = 'AND k.id_wali_kelas = :departure_homeroom';
            $parameters['arrival_homeroom'] = $context['employee_id'];
            $parameters['departure_homeroom'] = $context['employee_id'];
        }

        $queries[] =
            'SELECT a.id_kedatangan AS id_record, a.id_siswa, a.tanggal, '
            . '\'Kedatangan\' AS jenis, a.status, '
            . "TIME_FORMAT(a.waktu_kejadian, '%H:%i:%s') AS waktu, "
            . 'NULL AS mata_pelajaran, '
            . "CASE WHEN a.status = 'Terlambat' THEN CONCAT('Terlambat ', a.menit_terlambat, ' menit') ELSE NULL END AS keterangan, "
            . 'a.sumber_input, COALESCE(h.id_kelas, s.id_kelas) AS id_kelas, '
            . 'NULL AS id_mapel '
            . 'FROM presensi_kedatangan AS a INNER JOIN siswa AS s ON s.id_siswa = a.id_siswa '
            . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_riwayat = ('
            . 'SELECT history.id_riwayat FROM riwayat_kelas_siswa AS history '
            . 'WHERE history.id_siswa = s.id_siswa '
            . 'AND (history.tanggal_mulai IS NULL OR history.tanggal_mulai <= a.tanggal) '
            . 'AND (history.tanggal_selesai IS NULL OR history.tanggal_selesai >= a.tanggal) '
            . "ORDER BY COALESCE(history.tanggal_mulai, '1000-01-01') DESC, history.id_riwayat DESC LIMIT 1) "
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE a.tanggal BETWEEN :arrival_from AND :arrival_to ' . $arrivalScope;
        $parameters['arrival_from'] = $fromDate;
        $parameters['arrival_to'] = $toDate;

        $queries[] =
            'SELECT d.id_kepulangan AS id_record, d.id_siswa, d.tanggal, '
            . '\'Kepulangan\' AS jenis, d.jenis_pulang AS status, '
            . "TIME_FORMAT(d.waktu_kejadian, '%H:%i:%s') AS waktu, "
            . 'NULL AS mata_pelajaran, '
            . 'CASE WHEN ka.id_pulang_awal IS NOT NULL '
            . "THEN CONCAT('Persetujuan kepulangan awal: ', ka.alasan) ELSE NULL END AS keterangan, "
            . 'd.sumber_input, COALESCE(h.id_kelas, s.id_kelas) AS id_kelas, '
            . 'NULL AS id_mapel '
            . 'FROM presensi_kepulangan AS d INNER JOIN siswa AS s ON s.id_siswa = d.id_siswa '
            . 'LEFT JOIN kepulangan_awal AS ka ON ka.id_kepulangan = d.id_kepulangan '
            . 'LEFT JOIN riwayat_kelas_siswa AS h ON h.id_riwayat = ('
            . 'SELECT history.id_riwayat FROM riwayat_kelas_siswa AS history '
            . 'WHERE history.id_siswa = s.id_siswa '
            . 'AND (history.tanggal_mulai IS NULL OR history.tanggal_mulai <= d.tanggal) '
            . 'AND (history.tanggal_selesai IS NULL OR history.tanggal_selesai >= d.tanggal) '
            . "ORDER BY COALESCE(history.tanggal_mulai, '1000-01-01') DESC, history.id_riwayat DESC LIMIT 1) "
            . 'INNER JOIN kelas AS k ON k.id_kelas = COALESCE(h.id_kelas, s.id_kelas) '
            . 'WHERE d.tanggal BETWEEN :departure_from AND :departure_to ' . $departureScope;
        $parameters['departure_from'] = $fromDate;
        $parameters['departure_to'] = $toDate;
    }

    if ($roleCode !== 'guru_piket') {
        $classScope = '';
        if ($roleCode === 'siswa') {
            $classScope = 'AND pc.id_siswa = :class_student';
            $parameters['class_student'] = $context['student_id'];
        } elseif ($roleCode === 'wali_kelas') {
            $classScope = 'AND k.id_wali_kelas = :class_homeroom';
            $parameters['class_homeroom'] = $context['employee_id'];
        } elseif ($roleCode === 'guru_mapel') {
            $classScope = 'AND jp.id_guru = :class_teacher';
            $parameters['class_teacher'] = $context['employee_id'];
        }

        $queries[] =
            'SELECT pc.id_presensi_kelas AS id_record, pc.id_siswa, pc.tanggal, '
            . '\'Kelas\' AS jenis, pc.status, '
            . "TIME_FORMAT(jp.jam_mulai, '%H:%i') AS waktu, "
            . 'mp.nama_mapel AS mata_pelajaran, '
            . "CASE WHEN pc.status IN ('Izin', 'Sakit') THEN COALESCE(("
            . "SELECT CONCAT('Pengajuan disetujui: ', leave_request.alasan, "
            . "CASE WHEN verification.waktu_verifikasi IS NULL THEN '' ELSE CONCAT(' · Diverifikasi ', "
            . "DATE_FORMAT(verification.waktu_verifikasi, '%d/%m/%Y %H:%i')) END, "
            . "CASE WHEN verification.catatan_verifikasi IS NULL OR verification.catatan_verifikasi = '' "
            . "THEN '' ELSE CONCAT(' · Catatan petugas: ', verification.catatan_verifikasi) END) "
            . 'FROM pengajuan_izin AS leave_request '
            . 'LEFT JOIN verifikasi_izin AS verification ON verification.id_pengajuan = leave_request.id_pengajuan '
            . 'WHERE leave_request.id_siswa = pc.id_siswa AND leave_request.jenis_pengajuan = pc.status '
            . "AND leave_request.status_pengajuan = 'Disetujui' "
            . 'AND leave_request.tanggal_mulai <= pc.tanggal AND leave_request.tanggal_selesai >= pc.tanggal '
            . 'ORDER BY leave_request.waktu_pengajuan DESC, leave_request.id_pengajuan DESC LIMIT 1'
            . "), CONCAT('Dicatat ', DATE_FORMAT(pc.waktu_input, '%H:%i'), ' · ', pc.sumber_input)) "
            . "ELSE CONCAT('Dicatat ', DATE_FORMAT(pc.waktu_input, '%H:%i'), ' · ', pc.sumber_input) END AS keterangan, "
            . 'pc.sumber_input, jp.id_kelas, jp.id_mapel '
            . 'FROM presensi_kelas AS pc '
            . 'INNER JOIN jadwal_pelajaran AS jp ON jp.id_jadwal = pc.id_jadwal '
            . 'INNER JOIN mata_pelajaran AS mp ON mp.id_mapel = jp.id_mapel '
            . 'INNER JOIN kelas AS k ON k.id_kelas = jp.id_kelas '
            . 'WHERE pc.tanggal BETWEEN :class_from AND :class_to ' . $classScope;
        $parameters['class_from'] = $fromDate;
        $parameters['class_to'] = $toDate;
    }

    if ($queries === []) {
        throw new RuntimeException('Tidak ada jenis riwayat presensi yang tersedia untuk role ini.');
    }

    return ['sql' => implode(' UNION ALL ', $queries), 'parameters' => $parameters];
}

function attendance_history_query(
    PDO $pdo,
    array $context,
    array $filters
): array {
    $union = attendance_history_union(
        $context,
        $filters['tanggal_mulai'],
        $filters['tanggal_selesai']
    );
    $conditions = [];
    $filterParameters = [];
    if ($filters['jenis'] !== '') {
        $conditions[] = 'history.jenis = :filter_type';
        $filterParameters['filter_type'] = $filters['jenis'];
    }
    if ($filters['id_mapel'] !== '') {
        $conditions[] = 'history.id_mapel = :filter_subject';
        $filterParameters['filter_subject'] = (int) $filters['id_mapel'];
    }
    if ($filters['q'] !== '') {
        $conditions[] = '(student.nama_lengkap LIKE :search_name '
            . 'OR student.nisn LIKE :search_nisn OR class_record.nama_kelas LIKE :search_class)';
        $searchPattern = '%' . $filters['q'] . '%';
        $filterParameters['search_name'] = $searchPattern;
        $filterParameters['search_nisn'] = $searchPattern;
        $filterParameters['search_class'] = $searchPattern;
    }
    $whereWithoutStatus = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions) . ' ';

    $commonFrom = 'FROM (' . $union['sql'] . ') AS history '
        . 'INNER JOIN siswa AS student ON student.id_siswa = history.id_siswa '
        . 'LEFT JOIN kelas AS class_record ON class_record.id_kelas = history.id_kelas ';
    $summaryQuery = $pdo->prepare(
        'SELECT history.jenis, history.status, COUNT(*) AS jumlah '
        . $commonFrom . $whereWithoutStatus
        . 'GROUP BY history.jenis, history.status'
    );
    $summaryQuery->execute(array_merge($union['parameters'], $filterParameters));
    $summaryRows = $summaryQuery->fetchAll(PDO::FETCH_ASSOC);

    $statusWhere = '';
    $rowsParameters = array_merge($union['parameters'], $filterParameters);
    if ($filters['status'] !== '') {
        $statusWhere = $whereWithoutStatus === ''
            ? 'WHERE history.status = :filter_status '
            : 'AND history.status = :filter_status ';
        $rowsParameters['filter_status'] = $filters['status'];
    }
    $rowsQuery = $pdo->prepare(
        'SELECT history.id_record, history.id_siswa, history.tanggal, history.jenis, history.status, '
        . 'history.waktu, history.mata_pelajaran, history.keterangan, history.sumber_input, '
        . 'student.nama_lengkap, student.nisn, class_record.nama_kelas '
        . $commonFrom . $whereWithoutStatus . $statusWhere
        . 'ORDER BY history.tanggal DESC, history.waktu DESC, student.nama_lengkap, history.id_record DESC'
    );
    $rowsQuery->execute($rowsParameters);

    return [
        'rows' => $rowsQuery->fetchAll(PDO::FETCH_ASSOC),
        'summary_rows' => $summaryRows,
    ];
}
