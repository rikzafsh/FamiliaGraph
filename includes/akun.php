<?php
/**
 * akun.php — Aturan nama pengguna & kata sandi, dipakai oleh install.php, api/pengguna.php, dan tools/reset_password.php.
 */

const FG_PASSWORD_MIN = 8;
const FG_PASSWORD_MAX = 72; // bcrypt hanya memakai 72 byte pertama; sisanya diam-diam diabaikan

/** Pesan galat untuk nama pengguna yang tidak sah, atau null bila sah. */
function usernameProblem(string $username): ?string
{
    if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
        return 'Nama pengguna 3–50 karakter: huruf, angka, titik, garis bawah, atau strip.';
    }
    return null;
}

/** Pesan galat untuk kata sandi yang tidak layak, atau null bila layak. */
function passwordProblem(string $password, string $username = ''): ?string
{
    if (strlen($password) < FG_PASSWORD_MIN) {
        return 'Kata sandi minimal ' . FG_PASSWORD_MIN . ' karakter.';
    }
    if (strlen($password) > FG_PASSWORD_MAX) {
        return 'Kata sandi maksimal ' . FG_PASSWORD_MAX . ' byte (kira-kira ' . FG_PASSWORD_MAX . ' huruf biasa).';
    }
    if ($username !== '' && strcasecmp($password, $username) === 0) {
        return 'Kata sandi tidak boleh sama dengan nama pengguna.';
    }
    if (preg_match('/^(.)\1+$/', $password)) {
        return 'Kata sandi tidak boleh berisi satu karakter yang diulang-ulang.';
    }
    $lemah = ['12345678', '123456789', '1234567890', 'password', 'password1', 'qwertyuiop', 'qwerty123', 'katasandi', 'admin123', 'iloveyou', 'bismillah'];
    if (in_array(strtolower($password), $lemah, true)) {
        return 'Kata sandi ini terlalu mudah ditebak. Pilih yang lain.';
    }
    return null;
}

/**
 * Pastikan $password adalah kata sandi pengguna yang sedang masuk.
 * Kegagalan dihitung oleh pembatas login yang sama, sehingga sesi yang terbuka tidak bisa dipakai menebak sandi.
 */
function verifySelfPassword(PDO $pdo, string $password, string $label = 'Kata sandi Anda'): array
{
    $me  = currentUser();
    $row = null;
    if ($me) {
        $st = $pdo->prepare('SELECT id, username, password_hash, sesi_versi FROM pengguna WHERE id = ?');
        $st->execute([$me['id']]);
        $row = $st->fetch() ?: null;
    }
    if (!$row) {
        fail('Silakan masuk terlebih dahulu.', 401, ['code' => 'auth']);
    }
    $wait = loginLockedFor($pdo, $row['username']);
    if ($wait > 0) {
        fail('Terlalu banyak percobaan gagal. Coba lagi dalam ' . max(1, (int) ceil($wait / 60)) . ' menit.', 429, ['retry_after' => $wait]);
    }
    if ($password === '' || !password_verify($password, $row['password_hash'])) {
        loginRecordFailure($pdo, $row['username']);
        if (!defined('FG_SELFTEST')) {
            usleep(400000);
        }
        fail($label . ' salah.', 403, ['field' => 'sandi_saya']);
    }
    return $row;
}
