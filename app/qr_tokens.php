<?php

declare(strict_types=1);

function qr_token_generate_value(): string
{
    return bin2hex(random_bytes(32));
}

function qr_token_insert(PDO $pdo, int $studentId): string
{
    if ($studentId < 1) {
        throw new RuntimeException('Identitas siswa untuk QR Code tidak valid.');
    }

    $token = qr_token_generate_value();
    $insert = $pdo->prepare(
        'INSERT INTO qr_tokens (id_siswa, token_kode, is_aktif) VALUES (:student_id, :token, 1)'
    );
    $insert->execute(['student_id' => $studentId, 'token' => $token]);

    return $token;
}
