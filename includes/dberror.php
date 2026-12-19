<?php
/**
 * dberror.php — Menerjemahkan galat database yang umum menjadi penjelasan dan langkah perbaikan yang bisa diikuti.
 * Dipakai oleh install.php (pemeriksaan sistem dan saat pemasangan gagal).
 */

/**
 * Penjelasan untuk satu galat database, atau null bila galatnya tidak dikenali.
 * Mengembalikan ['judul' => string, 'langkah' => string[]].
 */
function dbErrorHelp(Throwable $e): ?array
{
    $msg  = $e->getMessage();
    $code = 0;
    if ($e instanceof PDOException && isset($e->errorInfo[1])) {
        $code = (int) $e->errorInfo[1];
    } elseif (preg_match('/\[(\d{4})\]/', $msg, $m)) { // galat koneksi: "SQLSTATE[HY000] [2002] ..."
        $code = (int) $m[1];
    }
    $hostPort = DB_HOST . ':' . DB_PORT;
    $isLocalhostName = strtolower(DB_HOST) === 'localhost';

    // Tabel tercatat, tetapi data InnoDB-nya hilang (umumnya setelah ibdata1 diganti/dihapus di XAMPP)
    if ($code === 1932 || stripos($msg, "doesn't exist in engine") !== false) {
        return [
            'judul'   => 'Tabel database rusak: tabel tercatat, tetapi datanya tidak ditemukan oleh MySQL/MariaDB.',
            'langkah' => [
                'Ini masalah di server database, bukan di FamiliaGraph. Di XAMPP biasanya terjadi setelah berkas ibdata1 diganti atau dihapus '
                    . '(mis. saat memperbaiki "MySQL shutdown unexpectedly" dengan menyalin folder mysql\\backup), setelah memasang ulang XAMPP, '
                    . 'atau setelah MySQL mati mendadak.',
                'Jika database ini TIDAK berisi data penting: pakai database baru dengan membuat config.local.php berisi '
                    . "<?php define('DB_NAME', 'familiagraph'); lalu muat ulang halaman ini.",
                'Jika berisi data penting: JANGAN hapus apa pun. Salin dulu folder data database ' . DB_NAME . ' (di XAMPP: C:\\xampp\\mysql\\data\\'
                    . DB_NAME . ') ke tempat lain. Data dapat dipulihkan dari berkas .json di folder backups/ aplikasi (menu Riwayat → Impor), '
                    . 'dari ekspor phpMyAdmin, atau dari berkas .ibd lewat prosedur "import tablespace".',
            ],
        ];
    }
    if ($code === 1045) {
        return [
            'judul'   => 'Nama pengguna atau kata sandi database ditolak (pengguna: ' . DB_USER . ').',
            'langkah' => [
                'Cocokkan DB_USER dan DB_PASS dengan akun MySQL/MariaDB Anda. Di XAMPP bawaan: pengguna root tanpa kata sandi.',
                'Ubah lewat config.local.php, mis.: ' . "<?php define('DB_USER', 'root'); define('DB_PASS', 'sandi-anda');",
            ],
        ];
    }
    if (in_array($code, [1044, 1142, 1227], true)) {
        return [
            'judul'   => 'Akun database ' . DB_USER . ' tidak memiliki hak yang dibutuhkan.',
            'langkah' => [
                'Pemasangan perlu hak CREATE (membuat database dan tabel) serta ALTER (pembaruan otomatis). Akun root di XAMPP memilikinya.',
                'Di hosting: buat database ' . DB_NAME . ' lewat panel hosting, beri akun Anda semua hak atas database itu, lalu coba lagi.',
            ],
        ];
    }
    if (in_array($code, [2002, 2003, 2005, 2006], true)
        || stripos($msg, 'Connection refused') !== false
        || stripos($msg, 'No connection could be made') !== false
        || stripos($msg, 'No such file or directory') !== false) {
        $langkah = [
            'Pastikan MySQL/MariaDB menyala (XAMPP Control Panel: tombol Start pada MySQL; Laragon: Start All).',
            'Pastikan port sama dengan yang dipakai MySQL. Pengaturan saat ini: ' . $hostPort
                . '. Port terlihat di XAMPP Control Panel (kolom Port) atau di my.ini. Ubah lewat config.local.php: '
                . "<?php define('DB_PORT', 3306);",
        ];
        if ($isLocalhostName && DIRECTORY_SEPARATOR === '/') {
            $langkah[] = 'Di Linux/macOS, host "localhost" memakai socket dan MENGABAIKAN port. Untuk memakai port, isi DB_HOST dengan 127.0.0.1.';
        }
        return ['judul' => 'Tidak dapat terhubung ke MySQL/MariaDB di ' . $hostPort . '.', 'langkah' => $langkah];
    }
    if ($code === 2054 || stripos($msg, 'authentication method unknown') !== false) {
        return [
            'judul'   => 'Metode login MySQL tidak didukung versi PHP ini.',
            'langkah' => ['Perbarui PHP ke 7.4 atau lebih baru, atau ubah akun MySQL ke mysql_native_password.'],
        ];
    }
    return null;
}

/**
 * Pemeriksaan kesehatan database untuk halaman pemasangan.
 * Mengembalikan null bila sehat (atau database belum ada), atau Throwable galat pertama yang ditemukan.
 */
function dbHealthProblem(): ?Throwable
{
    try {
        $server = connectDb(false);
    } catch (Throwable $e) {
        return $e;
    }
    try {
        $st = $server->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (?, ?, ?)');
        $st->execute([DB_NAME, 'orang', 'pernikahan', 'pengguna']);
        $tables = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$tables) {
            return null; // database atau tabel belum ada: akan dibuat saat pemasangan
        }
        $db = connectDb(true);
        foreach ($tables as $t) {
            $db->query('SELECT 1 FROM `' . str_replace('`', '', $t) . '` LIMIT 1')->fetchAll();
        }
    } catch (Throwable $e) {
        return $e;
    }
    return null;
}
