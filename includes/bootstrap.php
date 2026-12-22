<?php
/**
 * bootstrap.php — dimuat oleh semua endpoint API dan halaman.
 * Berisi: koneksi database, sesi login, proteksi CSRF, dan fungsi bantu umum.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/backup.php';
require_once __DIR__ . '/migrate.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/image.php';
require_once __DIR__ . '/ratelimit.php';
require_once __DIR__ . '/akun.php';
require_once __DIR__ . '/tanggal.php';
require_once __DIR__ . '/dokumen.php';
require_once __DIR__ . '/icons.php';

date_default_timezone_set(APP_TIMEZONE);

/* ------------------------------------------------------------------ */
/* Header keamanan                                                      */
/* ------------------------------------------------------------------ */

/**
 * Kirim header keamanan HTTP.
 *  $kind = 'page' : halaman HTML aplikasi (skrip hanya dari server ini; tidak ada skrip inline)
 *  $kind = 'api'  : respons JSON / unduhan (tidak boleh dirender sebagai halaman sama sekali)
 */
function sendSecurityHeaders(string $kind = 'page'): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    if ($kind === 'api') {
        $csp = "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'";
    } else {
        // style 'unsafe-inline' diperlukan karena antarmuka memakai atribut style="..." pada HTML yang dibuat skrip.
        // Skrip tetap ketat: hanya berkas .js dari server ini (tanpa skrip inline maupun eval).
        $csp = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; "
             . "connect-src 'self'; font-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";
    }
    header('Content-Security-Policy: ' . $csp);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
}

/* ------------------------------------------------------------------ */
/* Database                                                             */
/* ------------------------------------------------------------------ */

/** Buat koneksi PDO baru. $selectDb=false dipakai installer sebelum database ada. */
function connectDb(bool $selectDb = true): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';'
         . ($selectDb ? 'dbname=' . DB_NAME . ';' : '')
         . 'charset=utf8mb4';

    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}

/** Koneksi tunggal untuk satu request. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = connectDb(true);
        ensureSchema($pdo); // migrasi otomatis & aman (hanya menambah) jika skema masih versi lama
    }
    return $pdo;
}

/** Pesan galat jika migrasi otomatis gagal (null = tidak ada masalah). */
function migrationError(): ?string
{
    return isset($GLOBALS['fg_migration_error']) ? (string) $GLOBALS['fg_migration_error'] : null;
}

/** True jika aplikasi belum siap: database/tabel belum ada atau belum ada akun admin. */
function needsInstall(): bool
{
    try {
        $count = (int) db()->query('SELECT COUNT(*) FROM pengguna')->fetchColumn();
        db()->query('SELECT 1 FROM orang LIMIT 1');
        db()->query('SELECT 1 FROM pernikahan LIMIT 1');
        return $count === 0;
    } catch (Throwable $e) {
        return true;
    }
}

/* ------------------------------------------------------------------ */
/* Sesi, login, CSRF                                                    */
/* ------------------------------------------------------------------ */

function startSession(): void
{
    if (defined('FG_SELFTEST')) { // pengujian CLI: sesi disimulasikan lewat $_SESSION biasa
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('familiagraph');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * Pengguna yang sedang masuk, atau null.
 * Sesi diperiksa ulang ke database: akun yang sudah dihapus, atau sesi dari sebelum kata sandi diganti
 * (sesi_versi berbeda), otomatis dianggap keluar.
 */
function currentUser(): ?array
{
    startSession();
    if (!isset($_SESSION['uid'])) {
        return null;
    }
    $uid = (int) $_SESSION['uid'];
    $sv  = (int) ($_SESSION['sv'] ?? 0);

    // Satu pemeriksaan per request (tidak di-cache saat selftest, karena satu proses mensimulasikan banyak request)
    static $cache = [];
    $key = $uid . ':' . $sv;
    if (!defined('FG_SELFTEST') && isset($cache[$key])) {
        return $cache[$key] ?: null;
    }

    try {
        $pdo = db();
        $st  = $pdo->prepare(dbHasColumn($pdo, 'pengguna', 'pengelola')
            ? 'SELECT username, sesi_versi, pengelola FROM pengguna WHERE id = ?'
            : 'SELECT username, sesi_versi, 1 AS pengelola FROM pengguna WHERE id = ?');
        $st->execute([$uid]);
        $row = $st->fetch();
    } catch (Throwable $e) {
        // Mis. migrasi belum berhasil (kolom belum ada): jangan mengunci admin keluar, pakai data sesi.
        error_log('[FamiliaGraph] Sesi tidak dapat diperiksa: ' . $e->getMessage());
        return ['id' => $uid, 'username' => (string) ($_SESSION['uname'] ?? '')];
    }

    if (!$row || (int) $row['sesi_versi'] !== $sv) {
        unset($_SESSION['uid'], $_SESSION['uname'], $_SESSION['sv'], $_SESSION['csrf']);
        $cache[$key] = false;
        return null;
    }
    $_SESSION['uname'] = $row['username'];
    return $cache[$key] = ['id' => $uid, 'username' => (string) $row['username'], 'pengelola' => (int) $row['pengelola'] === 1];
}

/** Simpan pengguna ke sesi (setelah login atau setelah sesi_versi miliknya dinaikkan). */
function sessionLogin(array $user): void
{
    $_SESSION['uid']   = (int) $user['id'];
    $_SESSION['uname'] = (string) $user['username'];
    $_SESSION['sv']    = (int) ($user['sesi_versi'] ?? 0);
}

function isLoggedIn(): bool
{
    return currentUser() !== null;
}

function csrfToken(): string
{
    startSession();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verifyCsrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!hash_equals(csrfToken(), (string) $sent)) {
        fail('Sesi Anda sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.', 419, ['code' => 'csrf']);
    }
}

function requirePost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        fail('Metode permintaan tidak diizinkan', 405);
    }
}

function requireLogin(): void
{
    if (!isLoggedIn()) {
        fail('Silakan masuk terlebih dahulu.', 401, ['code' => 'auth']);
    }
}

/**
 * Boleh membaca data? Sejak fitur dokumen, data keluarga hanya untuk pengguna yang sudah masuk
 * (PUBLIC_READ tidak lagi berlaku). Endpoint data memakai requireDocRead() di includes/dokumen.php.
 */
function requireRead(): void
{
    requireLogin();
}

/** Hanya pengelola akun (menambah/mengatur ulang/menghapus akun lain, cadangan seluruh database). */
function requirePengelola(): void
{
    requireLogin();
    if (empty(currentUser()['pengelola'])) {
        fail('Hanya pengelola akun yang dapat melakukan ini.', 403, ['code' => 'pengelola']);
    }
}

/** Semua operasi tulis: wajib POST + login + token CSRF valid. */
function requireWrite(): void
{
    requirePost();
    requireLogin();
    verifyCsrf();
}

/** Dipanggil di awal setiap endpoint API. */
function apiBoot(): void
{
    set_exception_handler(function (Throwable $e) {
        error_log('[FamiliaGraph] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        $msg = DEBUG
            ? $e->getMessage()
            : 'Terjadi kesalahan pada server. Pastikan database berjalan, lalu coba lagi.';
        jsonResponse(['success' => false, 'message' => $msg], 500);
    });
    sendSecurityHeaders('api');
    startSession();
}

/* ------------------------------------------------------------------ */
/* Fungsi bantu data                                                    */
/* ------------------------------------------------------------------ */

function textLen(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

/** Ubah baris database menjadi tipe data yang rapi untuk JSON. */
function normalizeOrang(array $r): array
{
    foreach (['id', 'id_ayah', 'id_ibu', 'tahun_lahir', 'tahun_wafat', 'anak_ke', 'bulan_lahir', 'hari_lahir', 'bulan_wafat', 'hari_wafat', 'id_dokumen'] as $k) {
        $r[$k] = (!isset($r[$k]) || $r[$k] === '') ? null : (int) $r[$k];
    }
    $r['tempat_lahir'] = isset($r['tempat_lahir']) && $r['tempat_lahir'] !== '' ? $r['tempat_lahir'] : null;
    $r['tempat_wafat'] = isset($r['tempat_wafat']) && $r['tempat_wafat'] !== '' ? $r['tempat_wafat'] : null;
    $r['lahir_kira']   = ((int) ($r['lahir_kira'] ?? 0)) === 1;
    $r['wafat_kira']   = ((int) ($r['wafat_kira'] ?? 0)) === 1;
    $r['hubungan_ayah'] = $r['hubungan_ayah'] ?? 'kandung';
    $r['hubungan_ibu']  = $r['hubungan_ibu'] ?? 'kandung';
    $r['masih_hidup'] = ((int) ($r['masih_hidup'] ?? 1)) === 1;
    $r['foto_url']    = !empty($r['foto']) ? UPLOAD_URL . $r['foto'] : null;
    return $r;
}

function normalizePernikahan(array $r): array
{
    foreach (['id', 'id_suami', 'id_istri', 'tahun_menikah', 'tahun_cerai', 'id_dokumen'] as $k) {
        $r[$k] = (!isset($r[$k]) || $r[$k] === '') ? null : (int) $r[$k];
    }
    $r['status'] = $r['status'] ?? 'menikah';
    return $r;
}

/**
 * Sembunyikan data pribadi bila pengunjung belum login: alamat, catatan, dan — untuk orang yang masih hidup —
 * tanggal & bulan lahir (tanggal lahir lengkap sering dipakai sebagai data verifikasi identitas). Tahun tetap tampil.
 */
function applyPrivacy(array $orang): array
{
    if (!isLoggedIn() && HIDE_PRIVATE_FOR_VISITORS) {
        $orang['alamat']  = null;
        $orang['catatan'] = null;
        if (!empty($orang['masih_hidup'])) {
            $orang['hari_lahir']  = null;
            $orang['bulan_lahir'] = null;
        }
    }
    return $orang;
}

/** Hapus file foto dengan aman (hanya di dalam folder uploads). */
function safeUnlink(?string $filename): void
{
    if (!$filename) {
        return;
    }
    $path = UPLOAD_DIR . basename($filename);
    if (is_file($path)) {
        @unlink($path);
    }
}

/** Kumpulan id semua keturunan (anak, cucu, dst.) dari seseorang. */
function descendantIds(array $people, int $id): array
{
    $children = [];
    foreach ($people as $pid => $p) {
        if (!empty($p['id_ayah'])) {
            $children[(int) $p['id_ayah']][] = (int) $pid;
        }
        if (!empty($p['id_ibu'])) {
            $children[(int) $p['id_ibu']][] = (int) $pid;
        }
    }
    $seen  = [];
    $queue = [$id];
    while ($queue) {
        $cur = array_shift($queue);
        foreach ($children[$cur] ?? [] as $c) {
            if (!isset($seen[$c])) {
                $seen[$c] = true;
                $queue[]  = $c;
            }
        }
    }
    return array_keys($seen);
}
