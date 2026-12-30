<?php

declare(strict_types=1);

function arrival_attendance_status(DateTimeImmutable $occurredAt): array
{
    if ($occurredAt->format('H:i:s') <= '07:00:00') {
        return ['status' => 'Hadir', 'menit_terlambat' => 0];
    }

    $cutoff = $occurredAt->setTime(7, 0, 0);
    $secondsLate = $occurredAt->getTimestamp() - $cutoff->getTimestamp();
    $minutesLate = (int) ceil($secondsLate / 60);

    return ['status' => 'Terlambat', 'menit_terlambat' => max(0, $minutesLate)];
}

function arrival_attendance_existing(PDO $pdo, int $studentId, string $date): ?array
{
    $query = $pdo->prepare(
        'SELECT id_kedatangan, status, menit_terlambat, '
        . "DATE_FORMAT(tanggal, '%Y-%m-%d') AS tanggal, TIME_FORMAT(waktu_kejadian, '%H:%i:%s') AS waktu_kejadian, sumber_input, "
        . "DATE_FORMAT(waktu_input, '%Y-%m-%d %H:%i:%s') AS waktu_input "
        . 'FROM presensi_kedatangan WHERE id_siswa = :student_id AND tanggal = :attendance_date LIMIT 1'
    );
    $query->execute(['student_id' => $studentId, 'attendance_date' => $date]);
    $record = $query->fetch(PDO::FETCH_ASSOC);

    return $record === false ? null : $record;
}

function arrival_attendance_record(
    PDO $pdo,
    ?int $studentId,
    ?string $token,
    string $source,
    DateTimeImmutable $occurredAt,
    ?int $recorderId,
    DateTimeImmutable $inputAt
): array {
    if (!in_array($source, ['QR', 'Manual', 'Manual_Recovery'], true)) {
        throw new RuntimeException('Sumber presensi tidak valid.');
    }
    $usesToken = $source === 'QR' || ($source === 'Manual' && $token !== null);
    if ($usesToken && ($studentId !== null || !is_string($token)
        || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1)) {
        throw new RuntimeException('Token QR tidak valid.');
    }
    if (!$usesToken && ($studentId === null || $studentId < 1 || $token !== null)) {
        throw new RuntimeException('Siswa untuk pencatatan manual tidak valid.');
    }

    $pdo->beginTransaction();
    try {
        if ($usesToken) {
            $identityQuery = $pdo->prepare(
                'SELECT s.id_siswa, s.nama_lengkap, s.nisn, k.nama_kelas '
                . 'FROM qr_tokens AS qt INNER JOIN siswa AS s ON s.id_siswa = qt.id_siswa '
                . 'INNER JOIN users AS u ON u.id_user = s.id_user '
                . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
                . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
                . 'WHERE qt.token_kode = :token AND qt.is_aktif = 1 AND s.status_siswa = :student_status '
                . 'AND u.is_active = 1 AND r.kode_role = :student_role FOR UPDATE'
            );
            $identityQuery->execute([
                'token' => $token,
                'student_status' => 'Aktif',
                'student_role' => 'siswa',
            ]);
        } else {
            $activeConditions = $source === 'Manual_Recovery'
                ? ''
                : 'AND s.status_siswa = :student_status AND u.is_active = 1 ';
            $studentParameters = [
                'student_id' => $studentId,
                'student_role' => 'siswa',
            ];
            if ($source !== 'Manual_Recovery') {
                $studentParameters['student_status'] = 'Aktif';
            }
            $identityQuery = $pdo->prepare(
                'SELECT s.id_siswa, s.nama_lengkap, s.nisn, k.nama_kelas '
                . 'FROM siswa AS s INNER JOIN users AS u ON u.id_user = s.id_user '
                . 'INNER JOIN roles AS r ON r.id_role = u.id_role '
                . 'INNER JOIN kelas AS k ON k.id_kelas = s.id_kelas '
                . 'WHERE s.id_siswa = :student_id AND r.kode_role = :student_role '
                . $activeConditions
                . 'FOR UPDATE'
            );
            $identityQuery->execute($studentParameters);
        }

        $student = $identityQuery->fetch(PDO::FETCH_ASSOC);
        if ($student === false) {
            throw new RuntimeException(
                $source === 'QR'
                    ? 'QR tidak valid, tidak aktif, atau bukan milik akun siswa aktif.'
                    : 'Siswa tidak ditemukan atau akun/status siswa tidak aktif.'
            );
        }

        $studentId = (int) $student['id_siswa'];
        $attendanceDate = $occurredAt->format('Y-m-d');
        $existing = arrival_attendance_existing($pdo, $studentId, $attendanceDate);
        if ($existing !== null) {
            $pdo->rollBack();

            return [
                'recorded' => false,
                'student' => $student,
                'attendance' => $existing,
            ];
        }

        $status = arrival_attendance_status($occurredAt);
        $insert = $pdo->prepare(
            'INSERT INTO presensi_kedatangan '
            . '(id_siswa, id_pencatat, tanggal, waktu_kejadian, status, menit_terlambat, sumber_input, waktu_input) '
            . 'VALUES (:student_id, :recorder_id, :attendance_date, :event_time, :status, :minutes_late, :source, :input_time)'
        );
        try {
            $insert->execute([
                'student_id' => $studentId,
                'recorder_id' => $recorderId,
                'attendance_date' => $attendanceDate,
                'event_time' => $occurredAt->format('H:i:s'),
                'status' => $status['status'],
                'minutes_late' => $status['menit_terlambat'],
                'source' => $source,
                'input_time' => $inputAt->format('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }

            $pdo->rollBack();
            $existing = arrival_attendance_existing($pdo, $studentId, $attendanceDate);
            if ($existing === null) {
                throw $exception;
            }

            return [
                'recorded' => false,
                'student' => $student,
                'attendance' => $existing,
            ];
        }

        $pdo->commit();

        return [
            'recorded' => true,
            'student' => $student,
            'attendance' => [
                'status' => $status['status'],
                'menit_terlambat' => $status['menit_terlambat'],
                'tanggal' => $attendanceDate,
                'waktu_kejadian' => $occurredAt->format('H:i:s'),
                'waktu_input' => $inputAt->format('Y-m-d H:i:s'),
                'sumber_input' => $source,
            ],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
