<?php
/**
 * backup.php — Cadangan data dalam format JSON yang sama dengan hasil ekspor (api/export.php).
 * Dipakai oleh: migrasi database (cadangan otomatis), impor (cadangan sebelum mengganti data),
 * dan tombol "Buat cadangan" di aplikasi.
 */

// Folder cadangan. Nilai bawaan agar config.php lama (yang belum memiliki BACKUP_DIR) tetap berfungsi tanpa diubah.
// Cadangan berisi SELURUH data (termasuk alamat & catatan). Di server selain Apache, folder ini tidak terlindungi
// oleh .htaccess — sebaiknya arahkan BACKUP_DIR ke folder di LUAR document root lewat config.local.php.
if (!defined('BACKUP_DIR')) {
    define('BACKUP_DIR', dirname(__DIR__) . '/backups/');
}

/** Berkas penanda untuk menguji apakah folder cadangan bawaan dapat dibuka dari web (lihat assets/js/app.js). */
const FG_BACKUP_PROBE = 'akses-uji.txt';

/**
 * Seluruh data SEMUA dokumen (tanpa penyaringan privasi) dalam bentuk array siap di-JSON-kan.
 * Setiap orang & pernikahan membawa id_dokumen; daftar dokumen ada di bagian "dokumen".
 * Saat diimpor, satu dokumen dipilih dari berkas ini (includes/importer.php: importPickDocument).
 */
function buildBackupData(PDO $pdo): array
{
    $dokumen = [];
    if (dbHasTable($pdo, 'dokumen')) {
        foreach ($pdo->query('SELECT d.id, d.nama, d.deskripsi, p.username AS pemilik FROM dokumen d
                LEFT JOIN pengguna p ON p.id = d.id_pemilik ORDER BY d.id ASC') as $row) {
            $dokumen[] = ['id' => (int) $row['id'], 'nama' => $row['nama'], 'deskripsi' => $row['deskripsi'], 'pemilik' => $row['pemilik']];
        }
    }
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
        'jenis'         => 'cadangan-seluruh-database',
        'dokumen'       => $dokumen,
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

/** True jika BACKUP_DIR masih folder bawaan di dalam folder aplikasi (yang mungkin dapat dibuka lewat web). */
function backupDirIsDefault(): bool
{
    $a = realpath(backupDirPath());
    $b = realpath(dirname(__DIR__) . '/backups');
    return $a !== false && $b !== false && $a === $b;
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
    if (!is_file($dir . FG_BACKUP_PROBE)) {
        @file_put_contents($dir . FG_BACKUP_PROBE, "familiagraph-uji-akses\n");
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
    $name   = ($prefix !== '' ? $prefix : 'cadangan') . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.json'; // 64 bit acak: tidak dapat ditebak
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
