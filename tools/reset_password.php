<?php
/**
 * Reset / buat akun admin dari terminal.
 * Pemakaian:  php tools/reset_password.php <username> <kata_sandi_baru>
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Skrip ini hanya dapat dijalankan dari terminal.');
}
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/schema.php';

$username = $argv[1] ?? '';
$password = $argv[2] ?? '';
if ($username === '' || $password === '') {
    fwrite(STDERR, "Pemakaian: php tools/reset_password.php <username> <kata_sandi_baru>\n");
    exit(1);
}
$problem = usernameProblem($username) ?? passwordProblem($password, $username);
if ($problem !== null) {
    fwrite(STDERR, $problem . "\n");
    exit(1);
}

try {
    $pdo = db();
    installSchema($pdo);
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $cek = $pdo->prepare('SELECT id FROM pengguna WHERE username = ?');
    $cek->execute([$username]);
    if ($cek->fetch()) {
        // sesi_versi dinaikkan: sesi yang masih terbuka dengan sandi lama otomatis keluar
        $pdo->prepare('UPDATE pengguna SET password_hash = ?, sesi_versi = sesi_versi + 1 WHERE username = ?')->execute([$hash, $username]);
        loginRecordSuccess($pdo, $username); // buka kunci login bila akun sedang terkunci
        echo "Kata sandi untuk '$username' berhasil diubah. Sesi lama akun ini otomatis keluar.\n";
    } else {
        $pdo->prepare('INSERT INTO pengguna (username, password_hash) VALUES (?, ?)')->execute([$username, $hash]);
        echo "Akun '$username' berhasil dibuat.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
