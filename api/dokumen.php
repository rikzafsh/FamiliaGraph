<?php
/**
 * dokumen.php — Kelola dokumen silsilah (khusus pengguna yang sudah masuk).
 *   GET  ?action=list                       : dokumen yang dapat diakses + dokumen aktif
 *   POST ?action=pilih   (dok)              : jadikan dokumen aktif di sesi ini
 *   POST ?action=buat    (nama, deskripsi, contoh=1) : dokumen baru milik Anda (opsional berisi contoh keluarga)
 *   POST ?action=ubah    (dok, nama, deskripsi)      : ubah nama/keterangan        [pemilik]
 *   GET  ?action=akses   (dok)              : daftar orang yang dibagikan      [pemilik]
 *   POST ?action=bagikan (dok, username, peran)      : bagikan sebagai editor/pembaca [pemilik]
 *   POST ?action=cabut   (dok, id_pengguna) : cabut akses                      [pemilik]
 *   POST ?action=keluar  (dok)              : berhenti mengakses dokumen yang dibagikan kepada Anda
 *   POST ?action=hapus   (dok, konfirmasi=<nama dokumen>, sandi_saya) : hapus dokumen & seluruh isinya [pemilik]
 *
 * Menghapus dokumen selalu didahului cadangan JSON di folder backups/ (dapat diimpor kembali ke dokumen baru).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/seed.php';

function dokumenDispatch(): void
{
    $action = $_GET['action'] ?? 'list';
    switch ($action) {
        case 'list':
            requireLogin();
            dokumenList();
            break;
        case 'pilih':
            requireWrite();
            $doc = docResolve('baca');
            jsonResponse(['success' => true, 'dokumen' => dokumenPublic($doc)]);
            break;
        case 'buat':
            requireWrite();
            dokumenBuat();
            break;
        case 'ubah':
            requireWrite();
            dokumenUbah(docResolve('kelola'));
            break;
        case 'akses':
            requireLogin();
            dokumenAkses(docResolve('kelola'));
            break;
        case 'bagikan':
            requireWrite();
            dokumenBagikan(docResolve('kelola'));
            break;
        case 'cabut':
            requireWrite();
            dokumenCabut(docResolve('kelola'));
            break;
        case 'keluar':
            requireWrite();
            dokumenKeluar(docResolve('baca'));
            break;
        case 'hapus':
            requireWrite();
            dokumenHapus(docResolve('kelola'));
            break;
        default:
            fail('Aksi tidak dikenal', 400);
    }
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    dokumenDispatch();
}

function dokumenPublic(array $doc): array
{
    return ['id' => (int) $doc['id'], 'nama' => $doc['nama'], 'deskripsi' => $doc['deskripsi'] ?? null, 'peran' => $doc['peran']];
}

function dokumenList(): void
{
    $pdo  = db();
    $list = docListFor($pdo, currentUser());
    $aktif = null;
    $sesi  = (int) ($_SESSION['dok'] ?? 0);
    foreach ($list as $d) {
        if ($d['id'] === $sesi) {
            $aktif = $d['id'];
        }
    }
    jsonResponse(['success' => true, 'items' => $list, 'aktif' => $aktif ?? ($list[0]['id'] ?? null)]);
}

function dokumenBuat(): void
{
    $pdo  = db();
    $me   = currentUser();
    $nama = docCleanName((string) ($_POST['nama'] ?? ''));
    $desk = trim((string) ($_POST['deskripsi'] ?? ''));
    if (textLen($desk) > 500) {
        fail('Keterangan maksimal 500 karakter.', 422, ['field' => 'deskripsi']);
    }
    $id = docCreate($pdo, $nama, $desk, $me['id']);

    // Dokumen baru langsung menjadi dokumen aktif
    $_SESSION['dok'] = $id;
    $GLOBALS['fg_doc'] = ['id' => $id, 'nama' => $nama, 'deskripsi' => $desk ?: null, 'peran' => 'pemilik', 'id_pemilik' => $me['id']];
    auditResetBatch();
    auditLog($pdo, 'impor', 'sistem', null, 'Membuat dokumen "' . $nama . '"', null, ['mode' => 'dokumen']);
    if (($_POST['contoh'] ?? '0') === '1') {
        seedDemoData($pdo, $id);
        auditLog($pdo, 'impor', 'sistem', null, 'Memuat contoh keluarga', null, ['mode' => 'contoh']);
    }
    jsonResponse(['success' => true, 'message' => 'Dokumen "' . $nama . '" dibuat.', 'dokumen' => dokumenPublic($GLOBALS['fg_doc'])]);
}

function dokumenUbah(array $doc): void
{
    $pdo  = db();
    $nama = docCleanName((string) ($_POST['nama'] ?? ''));
    $desk = trim((string) ($_POST['deskripsi'] ?? ''));
    if (textLen($desk) > 500) {
        fail('Keterangan maksimal 500 karakter.', 422, ['field' => 'deskripsi']);
    }
    $pdo->prepare('UPDATE dokumen SET nama = ?, deskripsi = ? WHERE id = ?')->execute([$nama, $desk !== '' ? $desk : null, $doc['id']]);
    if ($nama !== $doc['nama']) {
        auditLog($pdo, 'impor', 'sistem', null, 'Mengganti nama dokumen "' . $doc['nama'] . '" menjadi "' . $nama . '"', null, ['mode' => 'dokumen']);
    }
    jsonResponse(['success' => true, 'message' => 'Dokumen disimpan.']);
}

function dokumenAkses(array $doc): void
{
    $st = db()->prepare('SELECT a.id_pengguna, p.username, a.peran, a.created_at FROM dokumen_akses a
        JOIN pengguna p ON p.id = a.id_pengguna WHERE a.id_dokumen = ? ORDER BY p.username ASC');
    $st->execute([$doc['id']]);
    $items = [];
    foreach ($st->fetchAll() as $r) {
        $items[] = ['id_pengguna' => (int) $r['id_pengguna'], 'username' => $r['username'], 'peran' => $r['peran'], 'sejak' => $r['created_at']];
    }
    jsonResponse(['success' => true, 'items' => $items]);
}

function dokumenBagikan(array $doc): void
{
    $pdo      = db();
    $username = trim((string) ($_POST['username'] ?? ''));
    $peran    = ($_POST['peran'] ?? 'editor') === 'pembaca' ? 'pembaca' : 'editor';
    $st = $pdo->prepare('SELECT id, username FROM pengguna WHERE username = ?');
    $st->execute([$username]);
    $u = $st->fetch();
    if (!$u) {
        fail('Akun "' . $username . '" tidak ditemukan. Minta pengelola akun membuatkannya terlebih dahulu.', 404, ['field' => 'username']);
    }
    if ($doc['id_pemilik'] !== null && (int) $u['id'] === (int) $doc['id_pemilik']) {
        fail('Akun itu adalah pemilik dokumen ini.', 422, ['field' => 'username']);
    }
    $pdo->prepare('INSERT INTO dokumen_akses (id_dokumen, id_pengguna, peran) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE peran = VALUES(peran)')->execute([$doc['id'], (int) $u['id'], $peran]);
    auditLog($pdo, 'impor', 'sistem', null, 'Membagikan dokumen kepada ' . $u['username'] . ' sebagai ' . $peran, null, ['mode' => 'dokumen']);
    jsonResponse(['success' => true, 'message' => 'Dokumen dibagikan kepada ' . $u['username'] . ' sebagai ' . $peran . '.']);
}

function dokumenCabut(array $doc): void
{
    $pdo = db();
    $uid = (int) ($_POST['id_pengguna'] ?? 0);
    $st  = $pdo->prepare('SELECT p.username FROM dokumen_akses a JOIN pengguna p ON p.id = a.id_pengguna WHERE a.id_dokumen = ? AND a.id_pengguna = ?');
    $st->execute([$doc['id'], $uid]);
    $name = $st->fetchColumn();
    if ($name === false) {
        fail('Akses tidak ditemukan.', 404);
    }
    $pdo->prepare('DELETE FROM dokumen_akses WHERE id_dokumen = ? AND id_pengguna = ?')->execute([$doc['id'], $uid]);
    auditLog($pdo, 'impor', 'sistem', null, 'Mencabut akses ' . $name . ' ke dokumen ini', null, ['mode' => 'dokumen']);
    jsonResponse(['success' => true, 'message' => 'Akses ' . $name . ' dicabut.']);
}

function dokumenKeluar(array $doc): void
{
    if ($doc['peran'] === 'pemilik') {
        fail('Pemilik tidak dapat keluar dari dokumennya sendiri. Hapus dokumen bila tidak lagi diperlukan.', 422);
    }
    $pdo = db();
    $pdo->prepare('DELETE FROM dokumen_akses WHERE id_dokumen = ? AND id_pengguna = ?')->execute([$doc['id'], currentUser()['id']]);
    unset($_SESSION['dok']);
    jsonResponse(['success' => true, 'message' => 'Anda tidak lagi mengakses dokumen "' . $doc['nama'] . '".']);
}

function dokumenHapus(array $doc): void
{
    $pdo = db();
    if (trim((string) ($_POST['konfirmasi'] ?? '')) !== $doc['nama']) {
        fail('Ketik nama dokumen persis seperti tertulis untuk mengonfirmasi penghapusan.', 422, ['field' => 'konfirmasi']);
    }
    verifySelfPassword($pdo, (string) ($_POST['sandi_saya'] ?? ''));

    // Cadangan wajib: tanpa cadangan, dokumen tidak dihapus
    try {
        $cadangan = writeBackupFile($pdo, 'pra-hapus-dokumen');
    } catch (Throwable $e) {
        fail('Dokumen tidak dihapus karena cadangan tidak dapat dibuat: ' . $e->getMessage(), 500);
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM orang WHERE id_dokumen = ?');
    $st->execute([$doc['id']]);
    $jumlah = (int) $st->fetchColumn();

    docDeleteAll($pdo, $doc['id']);
    unset($_SESSION['dok']);
    docForget();
    auditLog($pdo, 'akun', 'sistem', null, 'Menghapus dokumen "' . $doc['nama'] . '" (' . $jumlah . ' orang); cadangan: ' . $cadangan, null, null);
    jsonResponse([
        'success'  => true,
        'message'  => 'Dokumen "' . $doc['nama'] . '" dihapus. Cadangannya tersimpan sebagai ' . $cadangan . '.',
        'cadangan' => $cadangan,
    ]);
}
