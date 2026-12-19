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
