<?php
/**
 * Migrasi database dari terminal.
 *   php tools/migrate.php            : terapkan migrasi yang belum dijalankan (cadangan otomatis dibuat lebih dulu)
 *   php tools/migrate.php --cek      : hanya tampilkan status, tanpa mengubah apa pun
 *   php tools/migrate.php --cadangan : buat cadangan JSON manual di folder backups/
 * Migrasi hanya MENAMBAH tabel/kolom (nilai bawaan); data yang ada tidak pernah dihapus atau diubah.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Skrip ini hanya dapat dijalankan dari terminal.');
}
require_once __DIR__ . '/../includes/bootstrap.php';

$args = array_slice($argv, 1);
try {
    if (in_array('--cek', $args, true)) {
        $pdo = connectDb(true); // tanpa migrasi otomatis
        $ver = currentSchemaVersion($pdo);
        echo "Versi skema saat ini : $ver\nVersi terbaru        : " . FG_SCHEMA_VERSION . "\n";
        foreach (migrationSteps() as $step) {
            echo ($step['version'] > $ver ? '  [menunggu] ' : '  [selesai]  ') . 'v' . $step['version'] . ' ' . $step['name'] . "\n";
        }
        exit(0);
    }

    $pdo = db(); // memicu migrasi otomatis bila perlu
    if (migrationError() !== null) {
        fwrite(STDERR, migrationError() . "\n");
        exit(1);
    }
    echo 'Versi skema: ' . currentSchemaVersion($pdo) . ' (terbaru: ' . FG_SCHEMA_VERSION . ")\n";
    echo 'Orang: ' . (int) $pdo->query('SELECT COUNT(*) FROM orang')->fetchColumn()
       . ', Pernikahan: ' . (int) $pdo->query('SELECT COUNT(*) FROM pernikahan')->fetchColumn() . "\n";
    if (in_array('--cadangan', $args, true)) {
        echo 'Cadangan dibuat: ' . backupDirPath() . writeBackupFile($pdo, 'manual') . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
