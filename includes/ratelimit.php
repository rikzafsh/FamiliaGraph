<?php
/**
 * ratelimit.php — Pembatasan percobaan login yang disimpan di DATABASE (tabel login_gagal).
 *
 * Versi sebelumnya menyimpan hitungan di sesi PHP. Penyerang cukup tidak mengirim cookie sesi agar setiap
 * percobaan mendapat sesi baru, sehingga batasnya tidak pernah berlaku. Kini hitungan disimpan per:
 *   - nama pengguna (mencegah menebak sandi satu akun dari banyak alamat), dan
 *   - alamat IP (mencegah satu alamat mencoba banyak akun).
 * Kunci disimpan sebagai hash, jadi tabel tidak berisi nama pengguna yang salah ketik atau alamat IP mentah.
 *
 * Setelah batas tercapai, masa tunggu berlipat ganda (1, 2, 4, 8 menit, ...) hingga maksimal 15 menit.
 * Login yang berhasil menghapus hitungan untuk nama pengguna dan alamat IP tersebut.
 */

const FG_LOGIN_MAX_USER   = 5;     // gagal berturut-turut per nama pengguna sebelum dikunci
const FG_LOGIN_MAX_IP     = 20;    // gagal per alamat IP sebelum dikunci
const FG_LOGIN_LOCK_BASE  = 60;    // detik, masa tunggu pertama
const FG_LOGIN_LOCK_MAX   = 900;   // detik, masa tunggu terpanjang
const FG_LOGIN_RESET_AFTER = 3600; // detik tanpa kegagalan sebelum hitungan mulai dari nol

/**
 * Alamat IP klien. Sengaja hanya REMOTE_ADDR: header seperti X-Forwarded-For dapat dipalsukan oleh siapa pun.
 * (Di balik reverse proxy, semua pengguna tampak dari satu IP; batas per nama pengguna tetap berlaku.)
 */
function loginClientIp(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli');
}

/** Kunci-kunci pembatasan untuk satu percobaan login. */
function loginLimitKeys(string $username): array
{
    $user = function_exists('mb_strtolower') ? mb_strtolower($username, 'UTF-8') : strtolower($username);
    return [
        ['u:' . hash('sha256', $user), FG_LOGIN_MAX_USER],
        ['i:' . hash('sha256', loginClientIp()), FG_LOGIN_MAX_IP],
    ];
}

/** Detik tersisa sampai boleh mencoba lagi (0 = boleh sekarang). */
function loginLockedFor(PDO $pdo, string $username): int
{
    $now  = time();
    $wait = 0;
    try {
        $st = $pdo->prepare('SELECT kunci_sampai FROM login_gagal WHERE kunci = ?');
        foreach (loginLimitKeys($username) as $k) {
            $st->execute([$k[0]]);
            $until = (int) $st->fetchColumn();
            $wait  = max($wait, $until - $now);
        }
    } catch (Throwable $e) {
        error_log('[FamiliaGraph] Pembatasan login tidak dapat diperiksa: ' . $e->getMessage());
    }
    return max(0, $wait);
}

/** Catat satu kegagalan login; pasang masa tunggu bila batas tercapai. */
function loginRecordFailure(PDO $pdo, string $username): void
{
    $now = time();
    try {
        // Catatan: dalam ON DUPLICATE KEY UPDATE, ekspresi "gagal" membaca nilai "terakhir" yang lama
        // karena kolom diperbarui berurutan dari kiri ke kanan.
        $up = $pdo->prepare(
            'INSERT INTO login_gagal (kunci, gagal, terakhir, kunci_sampai) VALUES (?, 1, ?, 0)
             ON DUPLICATE KEY UPDATE gagal = IF(terakhir < ?, 1, gagal + 1), terakhir = VALUES(terakhir)'
        );
        $get  = $pdo->prepare('SELECT gagal FROM login_gagal WHERE kunci = ?');
        $lock = $pdo->prepare('UPDATE login_gagal SET kunci_sampai = ? WHERE kunci = ?');
        foreach (loginLimitKeys($username) as $k) {
            $up->execute([$k[0], $now, $now - FG_LOGIN_RESET_AFTER]);
            $get->execute([$k[0]]);
            $gagal = (int) $get->fetchColumn();
            if ($gagal >= $k[1]) {
                $step = min(10, $gagal - $k[1]);
                $lock->execute([$now + min(FG_LOGIN_LOCK_MAX, FG_LOGIN_LOCK_BASE * (2 ** $step)), $k[0]]);
            }
        }
        // Bersihkan catatan lama sesekali agar tabel tetap kecil
        if (random_int(1, 20) === 1) {
            $pdo->prepare('DELETE FROM login_gagal WHERE terakhir < ? AND kunci_sampai < ?')
                ->execute([$now - 86400, $now]);
        }
    } catch (Throwable $e) {
        error_log('[FamiliaGraph] Kegagalan login tidak dapat dicatat: ' . $e->getMessage());
    }
}

/** Login berhasil: hapus hitungan untuk nama pengguna dan alamat IP ini. */
function loginRecordSuccess(PDO $pdo, string $username): void
{
    try {
        $del = $pdo->prepare('DELETE FROM login_gagal WHERE kunci = ?');
        foreach (loginLimitKeys($username) as $k) {
            $del->execute([$k[0]]);
        }
    } catch (Throwable $e) {
        error_log('[FamiliaGraph] Hitungan login tidak dapat dihapus: ' . $e->getMessage());
    }
}
