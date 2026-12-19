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
 *     define('DB_PORT', 3306);   // mis. bila MySQL Anda memakai port standar XAMPP/Laragon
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
cfg('DB_PORT', 3307);                 // port MySQL/MariaDB proyek ini; XAMPP/Laragon bawaan memakai 3306 (ubah lewat config.local.php)
cfg('DB_NAME', 'silsilah_keluarga');
cfg('DB_USER', 'root');
cfg('DB_PASS', '');

// ---- Aplikasi ----
cfg('APP_NAME', 'FamiliaGraph');
cfg('APP_TIMEZONE', 'Asia/Jakarta');
cfg('DEBUG', false);                  // true = tampilkan detail error teknis (hanya saat pengembangan)

// ---- Hak akses ----
// Sejak fitur dokumen (skema v6), silsilah hanya dapat dibuka setelah masuk, dan setiap akun hanya melihat
// dokumen miliknya serta dokumen yang dibagikan kepadanya. PUBLIC_READ tidak lagi berpengaruh (dibiarkan agar
// config.local.php lama tetap berjalan).
cfg('PUBLIC_READ', false);
// Penyembunyian alamat, catatan, dan tanggal lahir lengkap bagi yang belum masuk (lapisan pengaman tambahan)
cfg('HIDE_PRIVATE_FOR_VISITORS', true);

// ---- Upload foto ----
cfg('UPLOAD_DIR', __DIR__ . '/uploads/');   // path fisik di server
cfg('UPLOAD_URL', 'uploads/');              // path relatif untuk <img src>
cfg('MAX_UPLOAD_BYTES', 2 * 1024 * 1024);   // 2 MB
cfg('FOTO_MAX_DIM', 1600);                  // sisi terpanjang foto (piksel) setelah diperkecil; metadata/GPS selalu dibuang

// ---- Cadangan ----
// Cadangan berisi SELURUH data, termasuk alamat & catatan. Bawaannya disimpan di folder backups/ yang dilindungi
// .htaccess — perlindungan itu hanya berlaku di Apache. Di Nginx/server lain, simpan di luar document root:
//     define('BACKUP_DIR', '/home/namaanda/familiagraph-backups/');   // tulis di config.local.php

error_reporting(E_ALL);
ini_set('display_errors', DEBUG ? '1' : '0');
