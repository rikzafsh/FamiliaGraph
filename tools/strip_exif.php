<?php
/**
 * tools/strip_exif.php — Buang metadata (EXIF/XMP, termasuk lokasi GPS) dari foto yang SUDAH diunggah.
 *
 * Foto yang diunggah sebelum pembaruan ini disimpan apa adanya, sehingga masih membawa metadata dari ponsel.
 * Alat ini membersihkannya tanpa mengubah gambar (tidak di-encode ulang, kualitas tetap sama).
 *
 * Pemakaian (dari folder aplikasi):
 *   php tools/strip_exif.php --cek    tampilkan foto yang masih membawa metadata, tanpa mengubah apa pun
 *   php tools/strip_exif.php          bersihkan semua foto di folder uploads/
 *
 * Disarankan menyalin folder uploads/ lebih dulu sebagai cadangan.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Jalankan dari terminal: php tools/strip_exif.php');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/image.php';

$dryRun = in_array('--cek', $argv, true);
$dir    = rtrim(UPLOAD_DIR, '/\\') . DIRECTORY_SEPARATOR;
if (!is_dir($dir)) {
    exit("Folder foto tidak ditemukan: $dir\n");
}

$total = 0;
$dirty = 0;
$fixed = 0;
$bad   = [];
foreach (scandir($dir) as $f) {
    $path = $dir . $f;
    if (!is_file($path) || !preg_match('/\.(jpe?g|png|webp)$/i', $f)) {
        continue;
    }
    $total++;
    $bytes = (string) file_get_contents($path);
    $mime  = imageSniffMime($bytes);
    $clean = $mime === null ? null : imageStripMetadata($bytes, $mime);
    if ($clean === null) {
        $bad[] = $f;
        continue;
    }
    if ($clean === $bytes) {
        continue; // sudah bersih
    }
    $dirty++;
    $saved = strlen($bytes) - strlen($clean);
    if ($dryRun) {
        echo "  [metadata] $f (" . number_format($saved) . " byte metadata)\n";
        continue;
    }
    // Tulis ke berkas sementara lalu ganti, agar foto tidak rusak bila proses terhenti di tengah jalan
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $clean) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        $bad[] = $f;
        continue;
    }
    $fixed++;
    echo "  [bersih]   $f (" . number_format($saved) . " byte metadata dibuang)\n";
}

echo "\n$total foto diperiksa, $dirty masih membawa metadata"
   . ($dryRun ? " (mode --cek: tidak ada yang diubah)" : ", $fixed dibersihkan") . ".\n";
if ($bad) {
    echo count($bad) . " berkas tidak dapat diproses (format tidak dikenali atau rusak):\n  " . implode("\n  ", $bad) . "\n";
}
exit($bad ? 1 : 0);
