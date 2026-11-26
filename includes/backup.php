<?php
/**
 * backup.php — Cadangan data dalam format JSON yang sama dengan hasil ekspor (api/export.php).
 * Dipakai oleh: migrasi database (cadangan otomatis), impor (cadangan sebelum mengganti data),
 * dan tombol "Buat cadangan" di aplikasi.
 */

// Folder cadangan. Nilai bawaan agar config.php lama (yang belum memiliki BACKUP_DIR) tetap berfungsi tanpa diubah.
if (!defined('BACKUP_DIR')) {
    define('BACKUP_DIR', dirname(__DIR__) . '/backups/');
}

/** Seluruh data (tanpa penyaringan privasi) dalam bentuk array siap di-JSON-kan. */
function buildBackupData(PDO $pdo): array
{
    $orang = [];
    foreach ($pdo->query('SELECT * FROM orang ORDER BY id ASC') as $row) {
        $orang[] = normalizeOrang($row);
    }
    $pernikahan = [];
    foreach ($pdo->query('SELECT * FROM pernikahan ORDER BY id ASC') as $row) {
        $pernikahan[] = normalizePernikahan($row);
    }
    return [
        'aplikasi'      => APP_NAME,
        'versi_skema'   => defined('FG_SCHEMA_VERSION') ? FG_SCHEMA_VERSION : 1,
        'diekspor_pada' => date('c'),
        'orang'         => $orang,
        'pernikahan'    => $pernikahan,
    ];
}

function backupDirPath(): string
{
    return rtrim(BACKUP_DIR, '/\\') . DIRECTORY_SEPARATOR;
}

/** Nama berkas cadangan yang sah (mencegah akses ke path lain). */
function backupFileValid(string $name): bool
{
    return (bool) preg_match('/^[a-z0-9]+(-[a-z0-9]+)*\.json$/', $name);
}

/** Folder cadangan tidak boleh diakses lewat web. */
function backupGuardDir(string $dir): void
{
    $ht = $dir . '.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    if (!is_file($dir . 'index.html')) {
        @file_put_contents($dir . 'index.html', '');
    }
}

/** Tulis cadangan; mengembalikan nama berkas. Melempar RuntimeException jika gagal. */
function writeBackupFile(PDO $pdo, string $prefix): string
{
    $dir = backupDirPath();
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('Folder cadangan tidak dapat ditulis: ' . $dir);
    }
    backupGuardDir($dir);

    $prefix = preg_replace('/[^a-z0-9-]/', '', strtolower($prefix));
    $name   = ($prefix !== '' ? $prefix : 'cadangan') . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.json';
    $json   = json_encode(buildBackupData($pdo), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false || file_put_contents($dir . $name, $json) === false) {
        throw new RuntimeException('Gagal menulis berkas cadangan.');
    }
    return $name;
}

/** Daftar berkas cadangan (terbaru di atas). */
function listBackupFiles(): array
{
    $dir = backupDirPath();
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    foreach (scandir($dir) as $f) {
        if (backupFileValid($f) && is_file($dir . $f)) {
            $out[] = ['name' => $f, 'size' => (int) filesize($dir . $f), 'waktu' => date('c', (int) filemtime($dir . $f))];
        }
    }
    usort($out, function ($a, $b) {
        return strcmp($b['waktu'], $a['waktu']) ?: strcmp($b['name'], $a['name']);
    });
    return $out;
}
