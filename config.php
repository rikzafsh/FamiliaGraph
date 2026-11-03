<?php
/**
 * config.php — Konfigurasi FamiliaGraph
 *
 * Cara paling aman mengubah pengaturan: buat file `config.local.php` (di folder yang sama)
 * lalu define() konstanta yang ingin diubah di sana. File itu dimuat lebih dulu,
 * sehingga nilai di bawah ini hanya menjadi nilai bawaan.
 *
 * Contoh isi config.local.php:
 *     <?php
 *     define('DB_PORT', 3306);
 *     define('DB_PASS', 'rahasia');
 */

$localConfig = __DIR__ . '/config.local.php';
if (is_file($localConfig)) {
    require $localConfig;
}

/** Definisikan konstanta hanya jika belum didefinisikan di config.local.php */
function cfg(string $name, $value): void
{
    if (!defined($name)) {
        define($name, $value);
    }
}

// ---- Database (MySQL / MariaDB) ----
cfg('DB_HOST', 'localhost');
cfg('DB_PORT', 3307);                 // XAMPP/Laragon biasanya 3306; sesuaikan dengan server Anda
cfg('DB_NAME', 'silsilah_keluarga');
cfg('DB_USER', 'root');
cfg('DB_PASS', '');

// ---- Aplikasi ----
cfg('APP_NAME', 'FamiliaGraph');
cfg('APP_TIMEZONE', 'Asia/Jakarta');
cfg('DEBUG', false);                  // true = tampilkan detail error teknis (hanya saat pengembangan)

// ---- Hak akses ----
// true  : pengunjung tanpa login boleh MELIHAT silsilah (tidak boleh mengubah)
// false : semua orang wajib login, bahkan untuk melihat
cfg('PUBLIC_READ', true);
// true  : alamat & catatan disembunyikan dari pengunjung yang belum login (privasi)
cfg('HIDE_PRIVATE_FOR_VISITORS', true);

// ---- Upload foto ----
cfg('UPLOAD_DIR', __DIR__ . '/uploads/');   // path fisik di server
cfg('UPLOAD_URL', 'uploads/');              // path relatif untuk <img src>
cfg('MAX_UPLOAD_BYTES', 2 * 1024 * 1024);   // 2 MB

error_reporting(E_ALL);
ini_set('display_errors', DEBUG ? '1' : '0');
