<?php
/**
 * config.php
 * Konfigurasi koneksi database & path upload.
 * Sesuaikan DB_HOST, DB_NAME, DB_USER, DB_PASS dengan environment Anda.
 */

error_reporting(E_ALL);
ini_set('display_errors', 0); // set 1 saat development jika perlu debug

define('DB_HOST', 'localhost');
define('DB_NAME', 'silsilah_keluarga');
define('DB_USER', 'root');
define('DB_PASS', '');

define('UPLOAD_DIR', __DIR__ . '/uploads/');   // path fisik server
define('UPLOAD_URL', 'uploads/');              // path relatif untuk <img src>

if (!is_dir(UPLOAD_DIR)) {
    @mkdir(UPLOAD_DIR, 0755, true);
}

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=3307;dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    die(json_encode([
        'success' => false,
        'message' => 'Koneksi database gagal. Pastikan database "silsilah_keluarga" sudah dibuat dan kredensial di config.php sudah benar. Detail: ' . $e->getMessage(),
    ]));
}
