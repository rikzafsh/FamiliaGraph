<?php
/**
 * tools/selftest.php — Pengujian otomatis untuk server Anda.
 *
 * Menguji migrasi dari skema LAMA (dengan data) dan seluruh endpoint API pada sebuah DATABASE SEMENTARA
 * bernama familiagraph_selftest_XXXX. Database Anda yang sebenarnya TIDAK disentuh. Database sementara
 * dihapus setelah selesai.
 *
 * Pemakaian (dari folder aplikasi):   php tools/selftest.php
 * Syarat: pengguna database di config.php boleh membuat/menghapus database (root di XAMPP boleh).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Jalankan dari terminal: php tools/selftest.php');
}

define('FG_SELFTEST', true);
$testDb = 'familiagraph_selftest_' . substr(md5((string) mt_rand() . microtime()), 0, 6);
$tmpDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . $testDb;
define('DB_NAME', $testDb);                 // harus sebelum memuat config.php
define('BACKUP_DIR', $tmpDir . '_backups' . DIRECTORY_SEPARATOR);
define('UPLOAD_DIR', $tmpDir . '_uploads' . DIRECTORY_SEPARATOR);

// (Jika config.local.php ikut mendefinisikan DB_NAME, PHP akan mencetak peringatan "already defined"; nilai pengujian tetap dipakai.)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/schema.php';
require_once __DIR__ . '/../includes/seed.php';
require_once __DIR__ . '/../includes/importer.php';
require_once __DIR__ . '/../includes/gedcom.php';
foreach (['auth', 'graph', 'orang', 'pernikahan', 'export', 'seed', 'import', 'riwayat', 'backup', 'pengguna', 'dokumen'] as $apiFile) {
    require_once __DIR__ . '/../api/' . $apiFile . '.php';
}

if (strpos(DB_NAME, 'familiagraph_selftest_') !== 0) {
    exit("Keamanan: nama database uji tidak valid.\n");
}

/* ------------------------------------------------------------------ */
/* Kerangka uji                                                         */
/* ------------------------------------------------------------------ */
$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;

function ok(string $name, bool $cond, $detail = ''): void
{
    if ($cond) {
        $GLOBALS['pass']++;
        echo "  [ok]    $name\n";
    } else {
        $GLOBALS['fail']++;
        echo "  [GAGAL] $name" . ($detail !== '' ? ' -> ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE)) : '') . "\n";
    }
}

function section(string $title): void
{
    echo "\n== $title\n";
}

/** Panggil satu endpoint seperti request sungguhan. $fn = nama fungsi dispatch. */
function call(string $fn, string $action, array $post = [], array $opts = []): array
{
    $_GET    = array_merge(['action' => $action], $opts['get'] ?? []);
    $_POST   = $post;
    $_FILES  = [];
    $_SERVER['REQUEST_METHOD'] = ($post || !empty($opts['post'])) ? 'POST' : 'GET';
    unset($_SERVER['HTTP_X_BATCH_ID'], $_SERVER['HTTP_X_CSRF_TOKEN']);
    if (!empty($opts['batch'])) {
        $_SERVER['HTTP_X_BATCH_ID'] = $opts['batch'];
    }
    if (($opts['csrf'] ?? true) === true) {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = csrfToken();
    }
    auditResetBatch();
    docForget(); // setiap panggilan = request baru: dokumen aktif ditentukan ulang
    ob_start();
    try {
        $fn();
        $out = ob_get_clean();
        return ['status' => 200, 'json' => null, 'raw' => $out];
    } catch (ApiResponse $r) {
        ob_end_clean();
        return ['status' => $r->status, 'json' => $r->payload, 'raw' => ''];
    } catch (Throwable $e) {
        ob_end_clean();
        return ['status' => 500, 'json' => ['success' => false, 'message' => get_class($e) . ': ' . $e->getMessage()], 'raw' => ''];
    }
}

function msg(array $r): string
{
    return (string) ($r['json']['message'] ?? '');
}

function newOrang(array $f): int
{
    $r = call('orangDispatch', 'save', $f);
    return (int) ($r['json']['id'] ?? 0);
}

function rows(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function one(PDO $pdo, string $sql, array $params = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

/* ------------------------------------------------------------------ */
/* Siapkan database sementara                                           */
/* ------------------------------------------------------------------ */
echo "FamiliaGraph selftest — database sementara: " . DB_NAME . "\n";
try {
    $server = connectDb(false);
} catch (Throwable $e) {
    exit("Tidak dapat terhubung ke MySQL: " . $e->getMessage() . "\nPeriksa DB_HOST/DB_PORT/DB_USER/DB_PASS di config.php.\n");
}
$server->exec('CREATE DATABASE `' . DB_NAME . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

try {
    /* ============ A. Migrasi dari skema lama (data tidak boleh hilang) ============ */
    section('A. Migrasi dari skema lama yang sudah berisi data');
    $old = connectDb(true); // koneksi mentah: tanpa migrasi otomatis
    foreach (schemaStatements() as $sql) {
        $old->exec($sql);
    }
    // data bergaya versi lama (tanpa kolom baru)
    $old->exec("INSERT INTO orang (nama_lengkap, nama_panggilan, tahun_lahir, masih_hidup, jenis_kelamin, alamat, catatan) VALUES ('Siti Ä Café', 'Siti', 1950, 1, 'P', 'Jl. Malioboro 1', 'catatan lama')");
    $old->exec("INSERT INTO orang (nama_lengkap, tahun_lahir, masih_hidup, jenis_kelamin) VALUES ('Budi Lama', 1948, 0, 'L')");
    $old->exec("INSERT INTO orang (nama_lengkap, tahun_lahir, masih_hidup, jenis_kelamin, id_ayah, id_ibu, anak_ke) VALUES ('Anak Lama', 1975, 1, 'L', 2, 1, 1)");
    $old->exec("INSERT INTO pernikahan (id_suami, id_istri, tahun_menikah, catatan) VALUES (2, 1, 1970, 'nikah lama')");
    $beforeOrang = rows($old, 'SELECT * FROM orang ORDER BY id');
    $beforeNikah = rows($old, 'SELECT * FROM pernikahan ORDER BY id');

    ok('skema lama terdeteksi sebagai versi 1', currentSchemaVersion($old) === 1);
    ok('kolom baru belum ada sebelum migrasi', !dbHasColumn($old, 'orang', 'hubungan_ayah') && !dbHasTable($old, 'riwayat'));

    $applied = migrateSchema($old, true);
    ok('migrasi menerapkan ' . (FG_SCHEMA_VERSION - 1) . ' langkah (v1 -> v' . FG_SCHEMA_VERSION . ')', count($applied) === FG_SCHEMA_VERSION - 1, $applied);
    ok('versi skema naik ke ' . FG_SCHEMA_VERSION, currentSchemaVersion($old) === FG_SCHEMA_VERSION);
    ok('kolom & tabel baru ada', dbHasColumn($old, 'orang', 'hubungan_ayah') && dbHasColumn($old, 'orang', 'hubungan_ibu')
        && dbHasColumn($old, 'pernikahan', 'status') && dbHasColumn($old, 'pernikahan', 'tahun_cerai')
        && dbHasTable($old, 'riwayat') && dbHasTable($old, 'pengaturan'));

    $afterOrang = rows($old, 'SELECT * FROM orang ORDER BY id');
    $afterNikah = rows($old, 'SELECT * FROM pernikahan ORDER BY id');
    ok('jumlah baris orang & pernikahan tidak berubah', count($afterOrang) === 3 && count($afterNikah) === 1);
    $same = true;
    foreach ($beforeOrang as $i => $row) {
        foreach ($row as $k => $v) {
            if ($afterOrang[$i][$k] !== $v) {
                $same = false;
            }
        }
    }
    foreach ($beforeNikah as $i => $row) {
        foreach ($row as $k => $v) {
            if ($afterNikah[$i][$k] !== $v) {
                $same = false;
            }
        }
    }
    ok('SEMUA nilai kolom lama identik setelah migrasi (termasuk huruf beraksen)', $same);
    ok('data lama mendapat nilai bawaan yang benar (kandung / menikah)', $afterOrang[2]['hubungan_ayah'] === 'kandung'
        && $afterOrang[2]['hubungan_ibu'] === 'kandung' && $afterNikah[0]['status'] === 'menikah' && $afterNikah[0]['tahun_cerai'] === null);

    $backups = array_values(array_filter(listBackupFiles(), function ($f) {
        return strpos($f['name'], 'pra-migrasi-') === 0;
    }));
    ok('cadangan otomatis pra-migrasi dibuat', count($backups) === 1);
    if ($backups) {
        $bk = json_decode(file_get_contents(BACKUP_DIR . $backups[0]['name']), true);
        ok('isi cadangan memuat 3 orang & 1 pernikahan lama', is_array($bk) && count($bk['orang']) === 3 && count($bk['pernikahan']) === 1);
    }
    ok('migrasi kedua tidak melakukan apa-apa (idempoten)', migrateSchema($old, true) === []);
    ok('kunci migrasi dilepas (bisa diambil lagi)', (int) one($old, "SELECT GET_LOCK('familiagraph_migrate', 1)") === 1);
    $old->query("SELECT RELEASE_LOCK('familiagraph_migrate')")->fetchColumn();

    /* ============ Siapkan akun admin untuk uji API ============ */
    $pdo = db(); // koneksi aplikasi (ensureSchema: sudah versi terbaru)
    $pdo->prepare('INSERT INTO pengguna (username, password_hash, pengelola) VALUES (?, ?, 1)')->execute(['penguji', password_hash('sandi-uji-123', PASSWORD_DEFAULT)]);
    $idPenguji = (int) $pdo->lastInsertId();
    $docUji    = docCreate($pdo, 'Dokumen Uji', null, $idPenguji); // seperti install.php: akun pertama mendapat dokumen pertama

    /* ============ B. Autentikasi & hak akses ============ */
    section('B. Autentikasi, CSRF, dan hak akses');
    $_SESSION = [];
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'X', 'jenis_kelamin' => 'L']);
    ok('menulis tanpa login ditolak (401)', $r['status'] === 401, $r['status']);
    $r = call('authDispatch', 'login', ['username' => 'penguji', 'password' => 'salah']);
    ok('login dengan sandi salah ditolak (401)', $r['status'] === 401);
    $r = call('authDispatch', 'login', ['username' => 'penguji', 'password' => 'sandi-uji-123']);
    ok('login benar berhasil', $r['status'] === 200 && ($r['json']['logged_in'] ?? false) === true, msg($r));
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'X', 'jenis_kelamin' => 'L'], ['csrf' => false]);
    ok('menulis tanpa token CSRF ditolak (419)', $r['status'] === 419, $r['status']);
    $r = call('riwayatDispatch', 'list');
    ok('riwayat dapat dibuka setelah login', $r['status'] === 200 && isset($r['json']['items']));

    /* ============ C. Orang: CRUD dan validasi ============ */
    section('C. Orang: tambah, ubah, validasi konsistensi');
    $kakek = newOrang(['nama_lengkap' => 'Kakek Uji', 'jenis_kelamin' => 'L', 'tahun_lahir' => '1930']);
    $nenek = newOrang(['nama_lengkap' => 'Nenek Uji', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1935']);
    ok('orang baru tersimpan (id > 0)', $kakek > 0 && $nenek > 0);
    $ayah = newOrang(['nama_lengkap' => 'Ayah Uji', 'jenis_kelamin' => 'L', 'tahun_lahir' => '1960', 'id_ayah' => (string) $kakek, 'id_ibu' => (string) $nenek]);
    $ibu  = newOrang(['nama_lengkap' => 'Ibu Uji', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1962']);
    $anak = newOrang(['nama_lengkap' => 'Anak Uji', 'jenis_kelamin' => 'L', 'tahun_lahir' => '1990', 'id_ayah' => (string) $ayah, 'id_ibu' => (string) $ibu,
                      'hubungan_ibu' => 'angkat']);
    ok('anak dengan orang tua tersimpan', $anak > 0);
    $row = rows($pdo, 'SELECT hubungan_ayah, hubungan_ibu FROM orang WHERE id = ?', [$anak])[0];
    ok('hubungan anak tersimpan (ayah kandung, ibu angkat)', $row['hubungan_ayah'] === 'kandung' && $row['hubungan_ibu'] === 'angkat', $row);

    $r = call('orangDispatch', 'save', ['nama_lengkap' => '', 'jenis_kelamin' => 'L']);
    ok('nama kosong ditolak (422)', $r['status'] === 422);
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Z', 'jenis_kelamin' => 'L', 'tahun_lahir' => '2000', 'masih_hidup' => '0', 'tahun_wafat' => '1990']);
    ok('wafat sebelum lahir ditolak', $r['status'] === 422);
    $r = call('orangDispatch', 'save', ['id' => (string) $kakek, 'nama_lengkap' => 'Kakek Uji', 'jenis_kelamin' => 'L', 'id_ayah' => (string) $anak]);
    ok('leluhur tidak boleh memiliki keturunannya sebagai orang tua (siklus)', $r['status'] === 422 && strpos(msg($r), 'keturunan') !== false, msg($r));
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Anak Aneh', 'jenis_kelamin' => 'L', 'tahun_lahir' => '1950', 'id_ayah' => (string) $ayah]);
    ok('orang tua yang lahir setelah anak ditolak', $r['status'] === 422, msg($r));
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Anak Aneh', 'jenis_kelamin' => 'L', 'id_ayah' => (string) $ayah, 'id_ibu' => (string) $ayah]);
    ok('ayah dan ibu tidak boleh orang yang sama', $r['status'] === 422);
    $r = call('orangDispatch', 'save', ['id' => (string) $ayah, 'nama_lengkap' => 'Ayah Uji', 'jenis_kelamin' => 'L', 'tahun_lahir' => '1995', 'id_ayah' => (string) $kakek, 'id_ibu' => (string) $nenek]);
    ok('mengubah tahun lahir hingga lebih muda dari anaknya ditolak', $r['status'] === 422, msg($r));

    $ibu2 = newOrang(['nama_lengkap' => 'Ibu Kedua', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1963']);
    $r = call('orangDispatch', 'set_parent', ['id' => (string) $anak, 'role' => 'ayah', 'parent_id' => (string) $ibu2, 'hubungan' => 'angkat']);
    ok('orang tua sesama jenis diperbolehkan (dua ibu pada slot ayah/ibu)', $r['status'] === 200, msg($r));
    $r = call('orangDispatch', 'set_parent', ['id' => (string) $anak, 'role' => 'ayah', 'parent_id' => (string) $ayah]);
    ok('menautkan kembali ayah semula', $r['status'] === 200);
    $r = call('orangDispatch', 'set_parent', ['id' => (string) $kakek, 'role' => 'ayah', 'parent_id' => (string) $anak]);
    ok('set_parent menolak siklus', $r['status'] === 422);

    /* ============ D. Pernikahan ============ */
    section('D. Pernikahan: cerai, sesama jenis, duplikasi');
    $r = call('pernikahanDispatch', 'save', ['id_suami' => (string) $nenek, 'id_istri' => (string) $kakek, 'tahun_menikah' => '1955']);
    ok('pernikahan tersimpan', $r['status'] === 200, msg($r));
    $mid = (int) ($r['json']['id'] ?? 0);
    $m = rows($pdo, 'SELECT id_suami, id_istri FROM pernikahan WHERE id = ?', [$mid])[0];
    ok('urutan pasangan L+P dirapikan (laki-laki dulu)', (int) $m['id_suami'] === $kakek && (int) $m['id_istri'] === $nenek, $m);
    $r = call('pernikahanDispatch', 'save', ['id_suami' => (string) $kakek, 'id_istri' => (string) $nenek]);
    ok('pernikahan ganda ditolak (409)', $r['status'] === 409, $r['status']);
    $r = call('pernikahanDispatch', 'save', ['id_suami' => (string) $nenek, 'id_istri' => (string) $kakek]);
    ok('pernikahan ganda dengan urutan terbalik ditolak (409)', $r['status'] === 409);
    $r = call('pernikahanDispatch', 'save', ['id_suami' => (string) $ayah, 'id_istri' => (string) $nenek]);
    ok('pernikahan orang tua–anak ditolak', $r['status'] === 422, msg($r));
    $r = call('pernikahanDispatch', 'save', ['id_suami' => (string) $ayah, 'id_istri' => (string) $ayah]);
    ok('menikah dengan diri sendiri ditolak', $r['status'] === 422);
    $r = call('pernikahanDispatch', 'save', ['id_suami' => (string) $ibu, 'id_istri' => (string) $ibu2, 'tahun_menikah' => '1990']);
    ok('pasangan sesama jenis diperbolehkan', $r['status'] === 200, msg($r));
    $mid2 = (int) ($r['json']['id'] ?? 0);
    $r = call('pernikahanDispatch', 'save', ['id' => (string) $mid2, 'id_suami' => (string) $ibu, 'id_istri' => (string) $ibu2, 'tahun_menikah' => '1990', 'status' => 'cerai', 'tahun_cerai' => '1995']);
    ok('status cerai + tahun cerai tersimpan', $r['status'] === 200, msg($r));
    $m = rows($pdo, 'SELECT status, tahun_cerai FROM pernikahan WHERE id = ?', [$mid2])[0];
    ok('nilai status/tahun cerai benar di database', $m['status'] === 'cerai' && (int) $m['tahun_cerai'] === 1995, $m);
    $r = call('pernikahanDispatch', 'save', ['id' => (string) $mid2, 'id_suami' => (string) $ibu, 'id_istri' => (string) $ibu2, 'tahun_menikah' => '1990', 'status' => 'cerai', 'tahun_cerai' => '1980']);
    ok('tahun cerai sebelum tahun menikah ditolak', $r['status'] === 422);

    /* ============ E. Riwayat & Urungkan ============ */
    section('E. Riwayat perubahan dan Urungkan');
    $n0 = (int) one($pdo, 'SELECT COUNT(*) FROM riwayat');
    ok('perubahan sebelumnya tercatat di riwayat', $n0 >= 10, $n0);
    $r = call('orangDispatch', 'save', ['id' => (string) $ibu2, 'nama_lengkap' => 'Ibu Kedua BARU', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1963']);
    $last = rows($pdo, "SELECT id FROM riwayat WHERE aksi = 'ubah' AND entitas = 'orang' ORDER BY id DESC LIMIT 1")[0]['id'];
    $r = call('riwayatDispatch', 'undo', ['id' => (string) $last]);
    ok('Urungkan perubahan nama berhasil', $r['status'] === 200, msg($r));
    ok('nama kembali seperti semula', one($pdo, 'SELECT nama_lengkap FROM orang WHERE id = ?', [$ibu2]) === 'Ibu Kedua');
    $r = call('riwayatDispatch', 'undo', ['id' => (string) $last]);
    ok('mengurungkan dua kali ditolak (409)', $r['status'] === 409);

    // konflik: ubah dua kali, lalu coba urungkan yang lama
    call('orangDispatch', 'save', ['id' => (string) $ibu2, 'nama_lengkap' => 'Versi Satu', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1963']);
    $e1 = (int) one($pdo, "SELECT MAX(id) FROM riwayat WHERE aksi = 'ubah'");
    call('orangDispatch', 'save', ['id' => (string) $ibu2, 'nama_lengkap' => 'Versi Dua', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1963']);
    $r = call('riwayatDispatch', 'undo', ['id' => (string) $e1]);
    ok('urungkan perubahan LAMA saat sudah ada yang lebih baru ditolak (tidak menimpa)', $r['status'] === 409, msg($r));
    ok('data tidak berubah oleh pengurungan yang ditolak', one($pdo, 'SELECT nama_lengkap FROM orang WHERE id = ?', [$ibu2]) === 'Versi Dua');

    // hapus lalu urungkan: orang, tautan anak, dan pernikahan harus pulih
    $r = call('orangDispatch', 'delete', ['id' => (string) $ayah]);
    ok('menghapus orang berhasil', $r['status'] === 200);
    ok('anak dilepas dari ayah yang dihapus', one($pdo, 'SELECT id_ayah FROM orang WHERE id = ?', [$anak]) === null);
    $del = (int) one($pdo, "SELECT MAX(id) FROM riwayat WHERE aksi = 'hapus'");
    $r = call('riwayatDispatch', 'undo', ['id' => (string) $del]);
    ok('Urungkan penghapusan berhasil', $r['status'] === 200, msg($r));
    ok('orang yang dihapus pulih dengan id yang sama', one($pdo, 'SELECT nama_lengkap FROM orang WHERE id = ?', [$ayah]) === 'Ayah Uji');
    ok('tautan ke anak dan ke orang tua pulih', (int) one($pdo, 'SELECT id_ayah FROM orang WHERE id = ?', [$anak]) === $ayah
        && (int) one($pdo, 'SELECT id_ayah FROM orang WHERE id = ?', [$ayah]) === $kakek);

    // hapus orang yang menikah: pernikahan ikut pulih
    $r = call('orangDispatch', 'delete', ['id' => (string) $nenek]);
    ok('hapus orang yang menikah (pernikahan ikut terhapus)', (int) one($pdo, 'SELECT COUNT(*) FROM pernikahan WHERE id = ?', [$mid]) === 0);
    $del = (int) one($pdo, "SELECT MAX(id) FROM riwayat WHERE aksi = 'hapus'");
    $r = call('riwayatDispatch', 'undo', ['id' => (string) $del]);
    ok('Urungkan: pernikahan juga pulih', $r['status'] === 200 && (int) one($pdo, 'SELECT COUNT(*) FROM pernikahan WHERE id = ?', [$mid]) === 1, msg($r));

    // satu kelompok (aksi gabungan) diurungkan sekaligus
    $batch = 'uji-kelompok-1';
    $x = (int) (call('orangDispatch', 'save', ['nama_lengkap' => 'Orang Kelompok', 'jenis_kelamin' => 'L', 'tahun_lahir' => '1991'], ['batch' => $batch])['json']['id'] ?? 0);
    call('orangDispatch', 'set_parent', ['id' => (string) $x, 'role' => 'ayah', 'parent_id' => (string) $ayah], ['batch' => $batch]);
    ok('dua perubahan tercatat dalam satu kelompok', (int) one($pdo, 'SELECT COUNT(*) FROM riwayat WHERE kelompok = ?', [$batch]) === 2);
    $r = call('riwayatDispatch', 'undo', ['kelompok' => $batch]);
    ok('Urungkan satu kelompok berhasil', $r['status'] === 200, msg($r));
    ok('orang kelompok itu hilang (tautan dilepas dulu, lalu dihapus)', (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id = ?', [$x]) === 0);

    $r = call('riwayatDispatch', 'get', [], ['get' => ['id' => (string) $last]]);
    ok('detail catatan memuat snapshot sebelum/sesudah', $r['status'] === 200 && isset($r['json']['data']['sebelum']['nama_lengkap']));

    /* ============ F. Ekspor & impor ============ */
    section('F. Ekspor dan impor cadangan');
    $r = call('exportDispatch', 'x', [], ['get' => ['format' => 'json']]);
    $exp = json_decode($r['raw'], true);
    ok('ekspor JSON valid dan memuat kolom baru', is_array($exp) && isset($exp['orang'][0]['hubungan_ayah']) && isset($exp['pernikahan'][0]['status']), substr($r['raw'], 0, 120));
    $r = call('exportDispatch', 'x', [], ['get' => ['format' => 'csv']]);
    ok('ekspor CSV berisi header', strpos($r['raw'], 'Hubungan Ayah') !== false);

    $countO = (int) one($pdo, 'SELECT COUNT(*) FROM orang');
    $countN = (int) one($pdo, 'SELECT COUNT(*) FROM pernikahan');
    $r = call('importDispatch', 'x', ['payload' => json_encode($exp), 'mode' => 'tambah', 'skip_duplicates' => '1']);
    ok('impor ulang berkas yang sama (lewati duplikat): tidak ada yang bertambah', $r['status'] === 200
        && (int) one($pdo, 'SELECT COUNT(*) FROM orang') === $countO && (int) one($pdo, 'SELECT COUNT(*) FROM pernikahan') === $countN, msg($r));
    $countODok = (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen = ?', [$docUji]);
    ok('semua orang di dokumen ini dilaporkan dilewati', ($r['json']['stats']['orang_dilewati'] ?? -1) === $countODok, $r['json']['stats'] ?? []);

    // berkas dengan orang baru, tautan rusak, dan lingkaran keluarga
    $payload = [
        'orang' => [
            ['id' => 501, 'nama_lengkap' => 'Impor A', 'jenis_kelamin' => 'L', 'tahun_lahir' => 1900, 'masih_hidup' => false, 'tahun_wafat' => 1960, 'id_ayah' => 502, 'alamat' => 'Jl. Impor'],
            ['id' => 502, 'nama_lengkap' => 'Impor B', 'jenis_kelamin' => 'L', 'tahun_lahir' => 1925, 'id_ayah' => 501],
            ['id' => 503, 'nama_lengkap' => 'Impor C', 'jenis_kelamin' => 'P', 'id_ayah' => 999, 'foto' => '../../etc/passwd'],
            ['id' => 504, 'nama_lengkap' => 'Impor D', 'jenis_kelamin' => 'P', 'tahun_lahir' => 1930, 'hubungan_ayah' => 'ngawur'],
        ],
        'pernikahan' => [
            ['id_suami' => 501, 'id_istri' => 504, 'tahun_menikah' => 1950, 'status' => 'cerai', 'tahun_cerai' => 1955],
            ['id_suami' => 501, 'id_istri' => 9999],
            ['id_suami' => 504, 'id_istri' => 501],
        ],
    ];
    $r = call('importDispatch', 'x', ['payload' => json_encode($payload), 'mode' => 'tambah', 'skip_duplicates' => '1']);
    ok('impor berkas dengan data rusak tetap berhasil setelah dibersihkan', $r['status'] === 200, msg($r));
    ok('4 orang baru, 1 pernikahan (yang tidak valid/ganda dilewati)', ($r['json']['stats']['orang_baru'] ?? 0) === 4 && ($r['json']['stats']['pernikahan_baru'] ?? 0) === 1, $r['json']['stats'] ?? []);
    ok('catatan pembersihan dikembalikan ke pengguna', !empty($r['json']['catatan']));
    $a = rows($pdo, "SELECT id, id_ayah FROM orang WHERE nama_lengkap IN ('Impor A','Impor B') ORDER BY nama_lengkap");
    ok('lingkaran keluarga diputus (tidak ada saling-orang-tua)', ($a[0]['id_ayah'] === null) || ($a[1]['id_ayah'] === null), $a);
    ok('nama foto berbahaya dibuang', one($pdo, "SELECT foto FROM orang WHERE nama_lengkap = 'Impor C'") === null);
    ok('hubungan ngawur menjadi kandung', one($pdo, "SELECT hubungan_ayah FROM orang WHERE nama_lengkap = 'Impor D'") === 'kandung');
    ok('status cerai pada impor tersimpan', one($pdo, "SELECT status FROM pernikahan WHERE tahun_menikah = 1950") === 'cerai');
    ok('data lama tidak tersentuh oleh impor mode tambah', (int) one($pdo, 'SELECT COUNT(*) FROM orang') === $countO + 4);

    $imp = (int) one($pdo, "SELECT MAX(id) FROM riwayat WHERE aksi = 'impor'");
    $r = call('riwayatDispatch', 'undo', ['id' => (string) $imp]);
    ok('Urungkan impor (mode tambah) berhasil', $r['status'] === 200, msg($r));
    ok('data kembali seperti sebelum impor', (int) one($pdo, 'SELECT COUNT(*) FROM orang') === $countO && (int) one($pdo, 'SELECT COUNT(*) FROM pernikahan') === $countN);

    $r = call('importDispatch', 'x', ['payload' => '{bukan json', 'mode' => 'tambah']);
    ok('berkas rusak ditolak (422)', $r['status'] === 422, msg($r));
    $r = call('importDispatch', 'x', ['payload' => json_encode(['orang' => [['id' => 1, 'nama_lengkap' => '', 'jenis_kelamin' => 'L']]]), 'mode' => 'tambah']);
    ok('orang tanpa nama ditolak', $r['status'] === 422);
    $r = call('importDispatch', 'x', ['payload' => json_encode($exp), 'mode' => 'ganti']);
    ok('mode ganti tanpa konfirmasi GANTI ditolak', $r['status'] === 422 && (int) one($pdo, 'SELECT COUNT(*) FROM orang') === $countO);

    $before   = (int) one($pdo, 'SELECT COUNT(*) FROM orang');
    $lainDok  = (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen <> ?', [$docUji]);
    $small = ['orang' => [['id' => 7, 'nama_lengkap' => 'Satu-satunya', 'jenis_kelamin' => 'P', 'tahun_lahir' => 1980]], 'pernikahan' => []];
    $r = call('importDispatch', 'x', ['payload' => json_encode($small), 'mode' => 'ganti', 'confirm' => 'GANTI']);
    ok('mode ganti dengan konfirmasi berhasil', $r['status'] === 200, msg($r));
    ok('seluruh isi dokumen ini diganti isi berkas', (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen = ?', [$docUji]) === 1
        && one($pdo, 'SELECT nama_lengkap FROM orang WHERE id_dokumen = ?', [$docUji]) === 'Satu-satunya');
    ok('mode ganti tidak menyentuh dokumen lain', $lainDok > 0 && (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen <> ?', [$docUji]) === $lainDok);
    $bkName = $r['json']['stats']['cadangan'] ?? '';
    ok('cadangan pra-impor dibuat sebelum mengganti', $bkName !== '' && is_file(BACKUP_DIR . $bkName));
    $bk = json_decode((string) @file_get_contents(BACKUP_DIR . $bkName), true);
    ok('cadangan pra-impor memuat data sebelum diganti (' . $before . ' orang)', is_array($bk) && count($bk['orang']) === $before, is_array($bk) ? count($bk['orang']) : 'tidak terbaca');
    ok('catatan riwayat lama dinyatakan kedaluwarsa', (int) one($pdo, "SELECT COUNT(*) FROM riwayat WHERE diurungkan = 2") > 0);
    $imp = (int) one($pdo, "SELECT MAX(id) FROM riwayat WHERE aksi = 'impor'");
    $r = call('riwayatDispatch', 'undo', ['id' => (string) $imp]);
    ok('impor mode ganti tidak dapat diurungkan (harus lewat cadangan)', $r['status'] === 409, msg($r));
    $lst = call('riwayatDispatch', 'list', [], ['get' => ['limit' => '200']]);
    $itemImp = null;
    foreach (($lst['json']['items'] ?? []) as $it) {
        if ((int) $it['id'] === $imp) {
            $itemImp = $it;
        }
    }
    ok('daftar riwayat menandai impor mode ganti sebagai tidak dapat diurungkan (bisa_urung = false)', $itemImp !== null && $itemImp['bisa_urung'] === false, $itemImp);

    // pulihkan dari cadangan pra-impor lewat impor mode ganti
    $r = call('importDispatch', 'x', ['payload' => (string) file_get_contents(BACKUP_DIR . $bkName), 'mode' => 'ganti', 'confirm' => 'GANTI']);
    ok('cadangan berisi beberapa dokumen: diminta memilih satu dokumen (422)', $r['status'] === 422 && strpos(msg($r), 'Pilih satu dokumen') !== false, msg($r));
    $r = call('importDispatch', 'x', ['payload' => (string) file_get_contents(BACKUP_DIR . $bkName), 'mode' => 'ganti', 'confirm' => 'GANTI',
        'sumber_dok' => (string) $docUji]);
    ok('data dapat dipulihkan penuh dari cadangan pra-impor (memilih dokumennya)', $r['status'] === 200 && (int) one($pdo, 'SELECT COUNT(*) FROM orang') === $before, msg($r));

    /* ============ G. Cadangan, graf, privasi, seed ============ */
    section('G. Cadangan di server, graf, privasi, dan contoh data');
    $r = call('backupDispatch', 'create', ['_' => '1']);
    ok('cadangan manual dibuat', $r['status'] === 200 && is_file(BACKUP_DIR . ($r['json']['name'] ?? 'x')), msg($r));
    $r = call('backupDispatch', 'list');
    ok('daftar cadangan memuat berkas', $r['status'] === 200 && count($r['json']['files'] ?? []) >= 3);
    $r = call('backupDispatch', 'download', [], ['get' => ['file' => '../../config.php']]);
    ok('unduh dengan path berbahaya ditolak', $r['status'] === 400);
    ok('nama berkas cadangan divalidasi ketat', backupFileValid('manual-20260101-000000-ab12.json') && !backupFileValid('../x.json') && !backupFileValid('a/b.json'));

    $r = call('graphDispatch', 'x');
    ok('graf: orang & pernikahan dikembalikan beserta kolom baru', $r['status'] === 200 && isset($r['json']['orang'][0]['hubungan_ayah']) && isset($r['json']['pernikahan']));
    $pdo->exec("UPDATE orang SET alamat = 'Rahasia 1' WHERE id = " . $ayah);
    $savedSession = $_SESSION;
    $_SESSION = [];
    $r = call('graphDispatch', 'x');
    ok('pengunjung tanpa login tidak dapat membuka silsilah sama sekali (401)', $r['status'] === 401, $r['status']);
    $r = call('exportDispatch', 'x', [], ['get' => ['format' => 'json']]);
    ok('pengunjung tanpa login tidak dapat mengekspor (401)', $r['status'] === 401, $r['status']);
    $r = call('riwayatDispatch', 'list');
    ok('pengunjung tanpa login tidak dapat membuka riwayat (401)', $r['status'] === 401);
    $_SESSION = $savedSession;

    $r = call('riwayatDispatch', 'purge', ['hari' => '0']);
    ok('pembersihan riwayat berhasil', $r['status'] === 200, msg($r));
    $pdo->exec('DELETE FROM pernikahan');
    $pdo->exec('DELETE FROM orang');
    $r = call('seedDispatch', 'x', ['_' => '1']);
    ok('contoh keluarga dimuat pada database kosong', $r['status'] === 200 && (int) one($pdo, 'SELECT COUNT(*) FROM orang') === 18, msg($r));
    $r = call('seedDispatch', 'x', ['_' => '1']);
    ok('contoh keluarga ditolak jika data sudah ada (409)', $r['status'] === 409);

    /* ============ Pembatasan login & pembersihan metadata foto ============ */
    section('Pembatasan login (di database) dan pembersihan metadata foto');
    ok('tabel login_gagal dibuat oleh migrasi', dbHasTable($pdo, 'login_gagal'));
    $savedSession = $_SESSION;
    for ($k = 0; $k < FG_LOGIN_MAX_USER; $k++) {
        $_SESSION = []; // seperti penyerang yang membuang cookie sesi pada setiap percobaan
        call('authDispatch', 'login', ['username' => 'penguji', 'password' => 'salah-' . $k]);
    }
    $_SESSION = [];
    $r = call('authDispatch', 'login', ['username' => 'penguji', 'password' => 'sandi-uji-123']);
    ok('setelah ' . FG_LOGIN_MAX_USER . ' kali gagal, login dikunci (429) walau sesi dibuang', $r['status'] === 429, $r['status']);
    $r = call('authDispatch', 'login', ['username' => 'PENGUJI', 'password' => 'sandi-uji-123']);
    ok('kunci tidak bisa dihindari dengan huruf besar/kecil', $r['status'] === 429, $r['status']);
    $pdo->exec('DELETE FROM login_gagal');
    $r = call('authDispatch', 'login', ['username' => 'penguji', 'password' => 'sandi-uji-123']);
    ok('setelah masa tunggu berakhir, login benar berhasil', $r['status'] === 200, msg($r));
    ok('login berhasil menghapus hitungan gagal', (int) one($pdo, 'SELECT COUNT(*) FROM login_gagal') === 0);
    $_SESSION = $savedSession;

    $png   = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    $chunk = 'GPS 52.1,4.3';
    $dirty = substr($png, 0, 33) . pack('N', strlen($chunk)) . 'tEXt' . $chunk . pack('N', crc32('tEXt' . $chunk)) . substr($png, 33);
    ok('metadata PNG dibuang tanpa mengubah gambar', pngStripMetadata($dirty) === $png);
    $tmpIn = $tmpDir . '_foto_uji.png';
    @mkdir(UPLOAD_DIR, 0755, true);
    file_put_contents($tmpIn, $dirty);
    $e = imageSanitizeUpload($tmpIn, 'image/png', UPLOAD_DIR . 'foto_uji.png');
    $hasil = (string) @file_get_contents(UPLOAD_DIR . 'foto_uji.png');
    ok('foto yang diunggah disimpan tanpa metadata' . (extension_loaded('gd') ? ' (lewat GD)' : ' (tanpa GD)'),
        $e === null && $hasil !== '' && strpos($hasil, 'GPS') === false && @getimagesize(UPLOAD_DIR . 'foto_uji.png') !== false, (string) $e);
    @unlink($tmpIn);

    /* ============ Pengelolaan akun ============ */
    section('Pengelolaan akun: tambah, ganti/atur ulang sandi, hapus, sesi lama kedaluwarsa');
    $r = call('penggunaDispatch', 'list');
    ok('daftar akun berisi akun yang sedang masuk', $r['status'] === 200 && count($r['json']['items']) === 1 && $r['json']['items'][0]['saya'] === true, msg($r));
    $baru = ['username' => 'kedua', 'password' => 'Sandi-Kedua-1', 'confirm' => 'Sandi-Kedua-1'];
    $r = call('penggunaDispatch', 'tambah', $baru);
    ok('tambah akun tanpa kata sandi sendiri ditolak (403)', $r['status'] === 403, $r['status']);
    $r = call('penggunaDispatch', 'tambah', $baru + ['sandi_saya' => 'salah']);
    ok('tambah akun dengan kata sandi sendiri yang salah ditolak (403)', $r['status'] === 403, $r['status']);
    $r = call('penggunaDispatch', 'tambah', ['username' => 'ketiga', 'password' => '12345678', 'confirm' => '12345678', 'sandi_saya' => 'sandi-uji-123']);
    ok('kata sandi yang mudah ditebak ditolak (422)', $r['status'] === 422, $r['status']);
    $r = call('penggunaDispatch', 'tambah', $baru + ['sandi_saya' => 'sandi-uji-123']);
    ok('tambah akun berhasil', $r['status'] === 200, msg($r));
    $idKedua = (int) ($r['json']['id'] ?? 0);
    $r = call('penggunaDispatch', 'tambah', $baru + ['sandi_saya' => 'sandi-uji-123']);
    ok('nama pengguna ganda ditolak (409)', $r['status'] === 409, $r['status']);
    ok('kata sandi tidak tersimpan di riwayat', (int) one($pdo, "SELECT COUNT(*) FROM riwayat WHERE sebelum LIKE '%Sandi-Kedua%' OR sesudah LIKE '%Sandi-Kedua%' OR ringkasan LIKE '%Sandi-Kedua%'") === 0);

    $sesiA = $_SESSION;
    $_SESSION = [];
    $r = call('authDispatch', 'login', ['username' => 'kedua', 'password' => 'Sandi-Kedua-1']);
    ok('akun baru dapat masuk', $r['status'] === 200, msg($r));
    $sesiB = $_SESSION;

    $_SESSION = $sesiA;
    $r = call('penggunaDispatch', 'reset', ['id' => $idKedua, 'password' => 'Sandi-Baru-22', 'confirm' => 'Sandi-Baru-22', 'sandi_saya' => 'sandi-uji-123']);
    ok('atur ulang sandi akun lain berhasil', $r['status'] === 200, msg($r));
    $_SESSION = $sesiB;
    $r = call('riwayatDispatch', 'list');
    ok('sesi akun itu otomatis keluar setelah sandinya diatur ulang (401)', $r['status'] === 401, $r['status']);
    $r = call('authDispatch', 'login', ['username' => 'kedua', 'password' => 'Sandi-Baru-22']);
    ok('akun itu dapat masuk dengan sandi baru', $r['status'] === 200, msg($r));

    $_SESSION = $sesiA;
    $sesiALama = $_SESSION;
    $r = call('penggunaDispatch', 'sandi', ['sandi_lama' => 'salah', 'password' => 'Sandi-Uji-456', 'confirm' => 'Sandi-Uji-456']);
    ok('ganti sandi dengan sandi lama yang salah ditolak (403)', $r['status'] === 403, $r['status']);
    $r = call('penggunaDispatch', 'sandi', ['sandi_lama' => 'sandi-uji-123', 'password' => 'Sandi-Uji-456', 'confirm' => 'Sandi-Uji-456x']);
    ok('konfirmasi sandi baru yang berbeda ditolak (422)', $r['status'] === 422, $r['status']);
    $r = call('penggunaDispatch', 'sandi', ['sandi_lama' => 'sandi-uji-123', 'password' => 'Sandi-Uji-456', 'confirm' => 'Sandi-Uji-456']);
    ok('ganti sandi sendiri berhasil', $r['status'] === 200, msg($r));
    $r = call('riwayatDispatch', 'list');
    ok('perangkat ini tetap masuk setelah ganti sandi', $r['status'] === 200, $r['status']);
    $sesiABaru = $_SESSION;
    $_SESSION = $sesiALama;
    $r = call('riwayatDispatch', 'list');
    ok('salinan sesi dari sebelum ganti sandi (perangkat lain) otomatis keluar (401)', $r['status'] === 401, $r['status']);
    $_SESSION = $sesiABaru;

    $r = call('penggunaDispatch', 'hapus', ['id' => (int) $_SESSION['uid'], 'sandi_saya' => 'Sandi-Uji-456']);
    ok('tidak dapat menghapus akun sendiri (422)', $r['status'] === 422, $r['status']);
    $r = call('penggunaDispatch', 'hapus', ['id' => $idKedua, 'sandi_saya' => 'Sandi-Uji-456']);
    ok('hapus akun lain berhasil', $r['status'] === 200, msg($r));
    $pdo->exec('DELETE FROM login_gagal');

    /* ============ GEDCOM ============ */
    section('GEDCOM: ekspor, konversi, dan impor kembali');
    $jmlOrang = (int) one($pdo, 'SELECT COUNT(*) FROM orang');
    $jmlNikah = (int) one($pdo, 'SELECT COUNT(*) FROM pernikahan');
    $r = call('exportDispatch', 'x', [], ['get' => ['format' => 'gedcom']]);
    $ged = (string) $r['raw'];
    ok('ekspor GEDCOM menghasilkan berkas GEDCOM 5.5.1', strpos($ged, "0 HEAD\r\n") === 0 && strpos($ged, '2 VERS 5.5.1') !== false && substr($ged, -8) === "0 TRLR\r\n");
    ok('jumlah INDI = jumlah orang', substr_count($ged, ' INDI' . "\r\n") === $jmlOrang, substr_count($ged, ' INDI' . "\r\n") . ' vs ' . $jmlOrang);
    $r = call('importDispatch', 'gedcom', ['payload' => $ged]);
    ok('konversi GEDCOM berhasil', $r['status'] === 200 && count($r['json']['data']['orang'] ?? []) === $jmlOrang
        && count($r['json']['data']['pernikahan'] ?? []) === $jmlNikah, msg($r));
    $payload = json_encode($r['json']['data'] ?? []);
    $r = call('importDispatch', 'x', ['payload' => $payload, 'mode' => 'tambah', 'skip_duplicates' => '1']);
    ok('impor kembali (mode tambah) melewati semua orang yang sudah ada', $r['status'] === 200
        && ($r['json']['stats']['orang_baru'] ?? -1) === 0 && ($r['json']['stats']['orang_dilewati'] ?? -1) === $jmlOrang, msg($r));
    ok('data tidak berubah setelah impor kembali', (int) one($pdo, 'SELECT COUNT(*) FROM orang') === $jmlOrang
        && (int) one($pdo, 'SELECT COUNT(*) FROM pernikahan') === $jmlNikah);
    $r = call('importDispatch', 'gedcom', ['payload' => 'bukan gedcom']);
    ok('berkas yang bukan GEDCOM ditolak (422)', $r['status'] === 422, $r['status']);

    /* ============ Tanggal & tempat ============ */
    section('Tanggal lengkap, tempat, perkiraan, dan kompatibilitas riwayat lama');
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Uji Tanggal', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1990', 'bulan_lahir' => '2',
        'hari_lahir' => '30']);
    ok('tanggal yang tidak ada di kalender ditolak (30 Februari)', $r['status'] === 422 && strpos(msg($r), 'kalender') !== false, msg($r));
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Uji Tanggal', 'jenis_kelamin' => 'P', 'hari_lahir' => '5']);
    ok('tanggal tanpa bulan/tahun ditolak', $r['status'] === 422, $r['status']);
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Uji Tanggal', 'jenis_kelamin' => 'P', 'masih_hidup' => '0',
        'tahun_lahir' => '1990', 'bulan_lahir' => '6', 'hari_lahir' => '15', 'tahun_wafat' => '1990', 'bulan_wafat' => '3']);
    ok('wafat sebelum lahir pada tahun yang sama ditolak', $r['status'] === 422, msg($r));
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Uji Tanggal', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1990', 'bulan_lahir' => '2',
        'hari_lahir' => '28', 'tempat_lahir' => 'Bandung', 'lahir_kira' => '1']);
    $idTgl = (int) ($r['json']['id'] ?? 0);
    $row   = rows($pdo, 'SELECT * FROM orang WHERE id = ?', [$idTgl])[0] ?? [];
    ok('tanggal lengkap, tempat, dan perkiraan tersimpan', $r['status'] === 200 && (int) ($row['bulan_lahir'] ?? 0) === 2
        && (int) $row['hari_lahir'] === 28 && $row['tempat_lahir'] === 'Bandung' && (int) $row['lahir_kira'] === 1, msg($r));

    $simpan = $_SESSION;
    $_SESSION = [];
    $r = call('orangDispatch', 'get', [], ['get' => ['id' => $idTgl]]);
    ok('pengunjung tanpa login tidak dapat membuka data anggota (401)', $r['status'] === 401, $r['status']);
    // Penyembunyian tanggal lahir lengkap tetap berlaku di tingkat fungsi (cadangan bila akses publik dibuka kembali)
    $p = applyPrivacy(['masih_hidup' => true, 'tahun_lahir' => 1990, 'bulan_lahir' => 2, 'hari_lahir' => 28, 'alamat' => 'x', 'catatan' => 'y']);
    ok('applyPrivacy: tanggal & bulan lahir orang hidup disembunyikan bagi yang belum masuk', $p['tahun_lahir'] === 1990 && $p['bulan_lahir'] === null && $p['alamat'] === null);
    $_SESSION = $simpan;
    $r = call('exportDispatch', 'x', [], ['get' => ['format' => 'csv']]);
    ok('CSV memuat tanggal & tempat lahir', (bool) preg_match('/"?sekitar 1990-02-28"?,"?Bandung"?/', (string) $r['raw'])); // fputcsv memberi tanda kutip pada teks berspasi

    // Riwayat dari sebelum skema v5 (tanpa kolom tanggal/tempat) harus tetap dapat diurungkan
    $now    = snapOrang($pdo, $idTgl);
    $pdo->prepare('UPDATE orang SET bulan_lahir = NULL, hari_lahir = NULL, tempat_lahir = NULL, lahir_kira = 0 WHERE id = ?')->execute([$idTgl]);
    $now    = snapOrang($pdo, $idTgl);
    $lama   = array_diff_key($now, array_flip(FG_ORANG_COLS_V5));
    $before = $lama;
    $before['nama_lengkap'] = 'Uji Tanggal Lama';
    auditResetBatch();
    auditLog($pdo, 'ubah', 'orang', $idTgl, 'Perubahan dari versi lama', $before, $lama);
    $ridLama = (int) $pdo->lastInsertId();
    $r = call('riwayatDispatch', 'undo', ['id' => $ridLama]);
    ok('riwayat dari sebelum pembaruan skema tetap dapat diurungkan', $r['status'] === 200
        && one($pdo, 'SELECT nama_lengkap FROM orang WHERE id = ?', [$idTgl]) === 'Uji Tanggal Lama', msg($r));

    /* ============ Dokumen: isolasi & hak akses ============ */
    section('Dokumen: pemisahan data, berbagi, hak akses, dan penghapusan');
    $docA = $docUji;
    $r = call('dokumenDispatch', 'list');
    ok('daftar dokumen memuat dokumen uji sebagai pemilik', $r['status'] === 200
        && in_array($docA, array_column($r['json']['items'], 'id'), true), msg($r));
    $r = call('dokumenDispatch', 'buat', ['nama' => '  Keluarga   Besar Sitompul ', 'deskripsi' => 'Dari pihak ibu']);
    $docB = (int) ($r['json']['dokumen']['id'] ?? 0);
    ok('dokumen baru dibuat (nama dirapikan) dan menjadi dokumen aktif', $r['status'] === 200 && $docB > 0
        && $r['json']['dokumen']['nama'] === 'Keluarga Besar Sitompul' && (int) $_SESSION['dok'] === $docB, msg($r));
    $r = call('graphDispatch', 'x');
    ok('dokumen baru kosong (data dokumen lain tidak ikut)', $r['status'] === 200 && $r['json']['orang'] === [] && $r['json']['dokumen']['id'] === $docB, msg($r));
    $r = call('dokumenDispatch', 'buat', ['nama' => '   ']);
    ok('dokumen tanpa nama ditolak (422)', $r['status'] === 422, $r['status']);

    $b1 = newOrang(['nama_lengkap' => 'Ompu Sitompul', 'jenis_kelamin' => 'L', 'tahun_lahir' => '1900']);
    $b2 = newOrang(['nama_lengkap' => 'Boru Sitompul', 'jenis_kelamin' => 'P', 'tahun_lahir' => '1930', 'id_ayah' => (string) $b1]);
    ok('orang tersimpan di dokumen B', $b1 > 0 && $b2 > 0 && (int) one($pdo, 'SELECT id_dokumen FROM orang WHERE id = ?', [$b2]) === $docB);

    // Pindah ke dokumen A lewat parameter dok
    $a1 = (int) one($pdo, 'SELECT MIN(id) FROM orang WHERE id_dokumen = ?', [$docA]);
    $r  = call('graphDispatch', 'x', [], ['get' => ['dok' => (string) $docA]]);
    $namaA = array_column($r['json']['orang'] ?? [], 'nama_lengkap');
    ok('dokumen A hanya berisi datanya sendiri', $r['status'] === 200 && !in_array('Ompu Sitompul', $namaA, true) && $namaA !== []);
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Penyusup', 'jenis_kelamin' => 'L', 'id_ayah' => (string) $b1], ['get' => ['dok' => (string) $docA]]);
    ok('tidak dapat memakai orang dari dokumen lain sebagai orang tua', $r['status'] === 422 && (int) one($pdo, "SELECT COUNT(*) FROM orang WHERE nama_lengkap = 'Penyusup'") === 0, msg($r));
    $r = call('orangDispatch', 'save', ['id' => (string) $b1, 'nama_lengkap' => 'Diubah dari A', 'jenis_kelamin' => 'L'], ['get' => ['dok' => (string) $docA]]);
    ok('tidak dapat mengubah orang dokumen lain dengan menebak id (404)', $r['status'] === 404 && one($pdo, 'SELECT nama_lengkap FROM orang WHERE id = ?', [$b1]) === 'Ompu Sitompul', $r['status']);
    $r = call('orangDispatch', 'delete', ['id' => (string) $b1], ['get' => ['dok' => (string) $docA]]);
    ok('tidak dapat menghapus orang dokumen lain (404)', $r['status'] === 404 && (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id = ?', [$b1]) === 1, $r['status']);
    $r = call('orangDispatch', 'get', [], ['get' => ['dok' => (string) $docA, 'id' => (string) $b1]]);
    ok('tidak dapat membaca orang dokumen lain (404)', $r['status'] === 404, $r['status']);
    $r = call('orangDispatch', 'set_parent', ['id' => (string) $a1, 'role' => 'ayah', 'parent_id' => (string) $b1], ['get' => ['dok' => (string) $docA]]);
    ok('set_parent lintas dokumen ditolak', $r['status'] !== 200 && one($pdo, 'SELECT id_ayah FROM orang WHERE id = ?', [$a1]) !== $b1, $r['status']);
    $r = call('pernikahanDispatch', 'save', ['id_suami' => (string) $a1, 'id_istri' => (string) $b2], ['get' => ['dok' => (string) $docA]]);
    ok('pernikahan lintas dokumen ditolak (404)', $r['status'] === 404, $r['status']);
    $ridB = (int) one($pdo, "SELECT MAX(id) FROM riwayat WHERE id_dokumen = ? AND aksi = 'tambah'", [$docB]);
    $r = call('riwayatDispatch', 'undo', ['id' => (string) $ridB], ['get' => ['dok' => (string) $docA]]);
    ok('tidak dapat mengurungkan riwayat dokumen lain', $r['status'] === 404 && (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id = ?', [$b2]) === 1, $r['status']);
    $r = call('riwayatDispatch', 'list', [], ['get' => ['dok' => (string) $docA, 'limit' => '200']]);
    ok('riwayat dokumen A tidak memuat perubahan dokumen B', $r['status'] === 200 && !in_array($ridB, array_column($r['json']['items'], 'id'), true));
    $r = call('graphDispatch', 'x', [], ['get' => ['dok' => '999999']]);
    ok('dokumen yang tidak ada ditolak (404)', $r['status'] === 404 && ($r['json']['code'] ?? '') === 'dokumen', $r['status']);

    // Ekspor per dokumen
    $r = call('exportDispatch', 'x', [], ['get' => ['dok' => (string) $docB, 'format' => 'json']]);
    $expB = json_decode((string) $r['raw'], true);
    ok('ekspor dokumen B hanya berisi 2 orangnya', is_array($expB) && count($expB['orang']) === 2 && $expB['dokumen'][0]['nama'] === 'Keluarga Besar Sitompul');
    $r = call('exportDispatch', 'x', [], ['get' => ['dok' => (string) $docB, 'format' => 'gedcom']]);
    ok('ekspor GEDCOM dokumen B hanya berisi 2 INDI', substr_count((string) $r['raw'], " INDI\r\n") === 2);
    ok('nama berkas unduhan dari nama dokumen', docSlug('Keluarga Besar Sitompul') === 'keluarga-besar-sitompul' && docSlug('Ñame / Ümlaut!') !== '');
    // Impor ekspor dokumen B ke dokumen baru = salinan utuh
    $r = call('dokumenDispatch', 'buat', ['nama' => 'Salinan Sitompul']);
    $docC = (int) ($r['json']['dokumen']['id'] ?? 0);
    $r = call('importDispatch', 'x', ['payload' => json_encode($expB), 'mode' => 'tambah'], ['get' => ['dok' => (string) $docC]]);
    ok('ekspor satu dokumen dapat diimpor ke dokumen baru', $r['status'] === 200 && (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen = ?', [$docC]) === 2
        && (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen = ?', [$docB]) === 2, msg($r));
    $r = call('seedDispatch', 'x', ['_' => '1'], ['get' => ['dok' => (string) $docC]]);
    ok('contoh keluarga ditolak bila dokumen tidak kosong (409)', $r['status'] === 409, $r['status']);

    // Akun kedua (bukan pengelola) dan berbagi dokumen
    $sesiPemilik = $_SESSION;
    $r = call('penggunaDispatch', 'tambah', ['username' => 'sepupu', 'password' => 'Sandi-Sepupu-1', 'confirm' => 'Sandi-Sepupu-1', 'sandi_saya' => 'Sandi-Uji-456']);
    ok('pengelola menambah akun biasa', $r['status'] === 200, msg($r));
    $idSepupu = (int) ($r['json']['id'] ?? 0);
    $_SESSION = [];
    call('authDispatch', 'login', ['username' => 'sepupu', 'password' => 'Sandi-Sepupu-1']);
    $sesiSepupu = $_SESSION;
    $r = call('graphDispatch', 'x');
    ok('akun tanpa dokumen diminta membuat dokumen (409 no_dokumen)', $r['status'] === 409 && ($r['json']['code'] ?? '') === 'no_dokumen', $r['status']);
    $r = call('graphDispatch', 'x', [], ['get' => ['dok' => (string) $docB]]);
    ok('akun lain tidak dapat membuka dokumen yang tidak dibagikan (404)', $r['status'] === 404, $r['status']);
    $r = call('penggunaDispatch', 'tambah', ['username' => 'lagi', 'password' => 'Sandi-Lagi-11', 'confirm' => 'Sandi-Lagi-11', 'sandi_saya' => 'Sandi-Sepupu-1']);
    ok('akun biasa tidak dapat menambah akun (403)', $r['status'] === 403, $r['status']);
    $r = call('backupDispatch', 'list');
    ok('akun biasa tidak dapat melihat cadangan seluruh database (403)', $r['status'] === 403, $r['status']);

    $_SESSION = $sesiPemilik;
    $r = call('dokumenDispatch', 'bagikan', ['dok' => (string) $docB, 'username' => 'sepupu', 'peran' => 'pembaca']);
    ok('pemilik membagikan dokumen sebagai pembaca', $r['status'] === 200, msg($r));
    $r = call('dokumenDispatch', 'bagikan', ['dok' => (string) $docB, 'username' => 'tidak-ada']);
    ok('berbagi ke akun yang tidak ada ditolak (404)', $r['status'] === 404, $r['status']);

    $_SESSION = $sesiSepupu;
    $r = call('graphDispatch', 'x', [], ['get' => ['dok' => (string) $docB]]);
    ok('pembaca dapat membuka dokumen', $r['status'] === 200 && count($r['json']['orang']) === 2 && $r['json']['dokumen']['peran'] === 'pembaca', msg($r));
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Oleh Pembaca', 'jenis_kelamin' => 'L'], ['get' => ['dok' => (string) $docB]]);
    ok('pembaca tidak dapat mengubah data (403)', $r['status'] === 403 && (int) one($pdo, "SELECT COUNT(*) FROM orang WHERE nama_lengkap = 'Oleh Pembaca'") === 0, $r['status']);
    $r = call('exportDispatch', 'x', [], ['get' => ['dok' => (string) $docB, 'format' => 'csv']]);
    ok('pembaca dapat mengekspor', $r['status'] === 200 && strpos((string) $r['raw'], 'Ompu Sitompul') !== false);

    $_SESSION = $sesiPemilik;
    call('dokumenDispatch', 'bagikan', ['dok' => (string) $docB, 'username' => 'sepupu', 'peran' => 'editor']);
    $_SESSION = $sesiSepupu;
    $r = call('orangDispatch', 'save', ['nama_lengkap' => 'Oleh Editor', 'jenis_kelamin' => 'L'], ['get' => ['dok' => (string) $docB]]);
    ok('editor dapat mengubah data', $r['status'] === 200, msg($r));
    $r = call('dokumenDispatch', 'ubah', ['dok' => (string) $docB, 'nama' => 'Diambil alih']);
    ok('editor tidak dapat mengganti nama dokumen (403)', $r['status'] === 403, $r['status']);
    $r = call('dokumenDispatch', 'bagikan', ['dok' => (string) $docB, 'username' => 'kedua']);
    ok('editor tidak dapat membagikan dokumen (403)', $r['status'] === 403, $r['status']);
    $r = call('importDispatch', 'x', ['payload' => json_encode($expB), 'mode' => 'ganti', 'confirm' => 'GANTI'], ['get' => ['dok' => (string) $docB]]);
    ok('editor tidak dapat mengganti seluruh isi dokumen (403)', $r['status'] === 403, $r['status']);
    $r = call('dokumenDispatch', 'hapus', ['dok' => (string) $docB, 'konfirmasi' => 'Keluarga Besar Sitompul', 'sandi_saya' => 'Sandi-Sepupu-1']);
    ok('editor tidak dapat menghapus dokumen (403)', $r['status'] === 403 && (int) one($pdo, 'SELECT COUNT(*) FROM dokumen WHERE id = ?', [$docB]) === 1, $r['status']);
    $r = call('dokumenDispatch', 'buat', ['nama' => 'Milik Sepupu']);
    $docS = (int) ($r['json']['dokumen']['id'] ?? 0);
    ok('akun biasa dapat membuat dokumen sendiri', $r['status'] === 200 && $docS > 0, msg($r));

    $_SESSION = $sesiPemilik;
    $r = call('graphDispatch', 'x', [], ['get' => ['dok' => (string) $docS]]);
    ok('pemilik dokumen lain pun tidak dapat membuka dokumen sepupu (404)', $r['status'] === 404, $r['status']);
    $r = call('dokumenDispatch', 'akses', [], ['get' => ['dok' => (string) $docB]]);
    ok('pemilik melihat daftar akses', $r['status'] === 200 && ($r['json']['items'][0]['username'] ?? '') === 'sepupu' && $r['json']['items'][0]['peran'] === 'editor', msg($r));
    $r = call('dokumenDispatch', 'cabut', ['dok' => (string) $docB, 'id_pengguna' => (string) $idSepupu]);
    ok('pemilik mencabut akses', $r['status'] === 200, msg($r));
    $_SESSION = $sesiSepupu;
    $r = call('graphDispatch', 'x', [], ['get' => ['dok' => (string) $docB]]);
    ok('setelah dicabut, dokumen tidak dapat dibuka lagi (404)', $r['status'] === 404, $r['status']);

    // Menghapus akun yang memiliki dokumen: dokumennya pindah ke pengelola, tidak ikut terhapus
    $_SESSION = $sesiPemilik;
    $r = call('penggunaDispatch', 'hapus', ['id' => (string) $idSepupu, 'sandi_saya' => 'Sandi-Uji-456']);
    ok('menghapus akun pemilik dokumen: dokumennya pindah ke pengelola', $r['status'] === 200 && ($r['json']['dokumen_dipindahkan'] ?? 0) === 1
        && (int) one($pdo, 'SELECT id_pemilik FROM dokumen WHERE id = ?', [$docS]) === $idPenguji, msg($r));

    // Menghapus dokumen
    $orangB = (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen = ?', [$docB]);
    $orangLain = (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen <> ?', [$docB]);
    $r = call('dokumenDispatch', 'hapus', ['dok' => (string) $docB, 'konfirmasi' => 'keluarga besar', 'sandi_saya' => 'Sandi-Uji-456']);
    ok('hapus dokumen dengan konfirmasi nama yang salah ditolak', $r['status'] === 422 && (int) one($pdo, 'SELECT COUNT(*) FROM dokumen WHERE id = ?', [$docB]) === 1, $r['status']);
    $r = call('dokumenDispatch', 'hapus', ['dok' => (string) $docB, 'konfirmasi' => 'Keluarga Besar Sitompul', 'sandi_saya' => 'salah']);
    ok('hapus dokumen dengan kata sandi salah ditolak', $r['status'] === 403 && (int) one($pdo, 'SELECT COUNT(*) FROM dokumen WHERE id = ?', [$docB]) === 1, $r['status']);
    $r = call('dokumenDispatch', 'hapus', ['dok' => (string) $docB, 'konfirmasi' => 'Keluarga Besar Sitompul', 'sandi_saya' => 'Sandi-Uji-456']);
    $bkHapus = (string) ($r['json']['cadangan'] ?? '');
    $isiBk   = json_decode((string) @file_get_contents(BACKUP_DIR . $bkHapus), true);
    $orangBk = is_array($isiBk) ? count(array_filter($isiBk['orang'], function ($o) use ($docB) { return (int) $o['id_dokumen'] === $docB; })) : -1;
    ok('dokumen terhapus beserta isinya', $r['status'] === 200 && (int) one($pdo, 'SELECT COUNT(*) FROM dokumen WHERE id = ?', [$docB]) === 0
        && (int) one($pdo, 'SELECT COUNT(*) FROM orang WHERE id_dokumen = ?', [$docB]) === 0
        && (int) one($pdo, 'SELECT COUNT(*) FROM riwayat WHERE id_dokumen = ?', [$docB]) === 0, msg($r));
    ok('dokumen lain tidak tersentuh', (int) one($pdo, 'SELECT COUNT(*) FROM orang') === $orangLain);
    ok('cadangan dibuat sebelum menghapus dan memuat isi dokumen itu', $bkHapus !== '' && $orangBk === $orangB, $orangBk . ' vs ' . $orangB);
    $r = call('importDispatch', 'x', ['payload' => (string) @file_get_contents(BACKUP_DIR . $bkHapus), 'mode' => 'tambah', 'sumber_dok' => (string) $docB],
        ['get' => ['dok' => (string) $docC]]);
    ok('dokumen yang terhapus dapat dipulihkan dari cadangannya ke dokumen lain', $r['status'] === 200 && ($r['json']['stats']['orang_baru'] ?? 0) >= 1, msg($r));
    ok('penghapusan dokumen tercatat di riwayat akun', (int) one($pdo, "SELECT COUNT(*) FROM riwayat WHERE aksi = 'akun' AND ringkasan LIKE 'Menghapus dokumen%'") === 1);
} catch (Throwable $e) {
    $GLOBALS['fail']++;
    echo "\n[GAGAL TAK TERDUGA] " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
}

/* ------------------------------------------------------------------ */
/* Bersihkan                                                            */
/* ------------------------------------------------------------------ */
try {
    $server->exec('DROP DATABASE `' . DB_NAME . '`'); // hanya database sementara (nama dijaga di atas)
} catch (Throwable $e) {
    echo "\nPeringatan: database sementara " . DB_NAME . " tidak dapat dihapus otomatis: " . $e->getMessage() . "\n";
}
foreach ([BACKUP_DIR, UPLOAD_DIR] as $d) {
    if (is_dir($d)) {
        foreach (scandir($d) as $f) {
            if ($f !== '.' && $f !== '..' && is_file($d . $f)) {
                @unlink($d . $f);
            }
        }
        @rmdir($d);
    }
}

echo "\n" . str_repeat('=', 60) . "\n";
echo $GLOBALS['pass'] . ' lulus, ' . $GLOBALS['fail'] . " gagal\n";
if ($GLOBALS['fail'] === 0) {
    echo "Semua pengujian lulus. Migrasi aman untuk data yang sudah ada.\n";
}
exit($GLOBALS['fail'] === 0 ? 0 : 1);
