<?php
/**
 * riwayat.php — Riwayat perubahan (khusus pengguna yang sudah masuk).
 *   GET  ?action=list&limit=50&offset=0 : daftar catatan (terbaru di atas)
 *   GET  ?action=get&id=N               : snapshot sebelum/sesudah satu catatan
 *   POST ?action=undo  (id=N | kelompok=K) : urungkan satu catatan atau satu kelompok
 *   POST ?action=purge (hari=N)         : hapus catatan lebih lama dari N hari (0 = semua) + bersihkan foto yatim
 */
require_once __DIR__ . '/../includes/bootstrap.php';

function riwayatDispatch(): void
{
    requireLogin();
    $action = $_GET['action'] ?? 'list';

    switch ($action) {
        case 'list':
            riwayatList();
            break;
        case 'get':
            riwayatGet();
            break;
        case 'undo':
            requireWrite();
            riwayatUndo();
            break;
        case 'purge':
            requireWrite();
            riwayatPurge();
            break;
        default:
            fail('Aksi tidak dikenal', 400);
    }
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    riwayatDispatch();
}

function riwayatList(): void
{
    $pdo    = db();
    $limit  = max(1, min(200, (int) ($_GET['limit'] ?? 50)));
    $offset = max(0, (int) ($_GET['offset'] ?? 0));

    $total = (int) $pdo->query('SELECT COUNT(*) FROM riwayat')->fetchColumn();
    $st = $pdo->prepare(
        'SELECT id, waktu, kelompok, pengguna, aksi, entitas, id_entitas, ringkasan, diurungkan,
                (sesudah LIKE \'{"mode":"tambah"%\') AS impor_tambah
         FROM riwayat ORDER BY id DESC LIMIT ? OFFSET ?'
    );
    $st->bindValue(1, $limit, PDO::PARAM_INT);
    $st->bindValue(2, $offset, PDO::PARAM_INT);
    $st->execute();

    $items = [];
    foreach ($st->fetchAll() as $r) {
        $items[] = [
            'id'         => (int) $r['id'],
            'waktu'      => $r['waktu'],
            'kelompok'   => $r['kelompok'],
            'pengguna'   => $r['pengguna'],
            'aksi'       => $r['aksi'],
            'entitas'    => $r['entitas'],
            'id_entitas' => $r['id_entitas'] === null ? null : (int) $r['id_entitas'],
            'ringkasan'  => $r['ringkasan'],
            'diurungkan' => (int) $r['diurungkan'],
            // hanya perubahan data biasa dan impor mode "tambah" yang dapat diurungkan
            'bisa_urung' => (int) $r['diurungkan'] === 0 && $r['aksi'] !== 'urungkan'
                && ($r['entitas'] !== 'sistem' || (int) $r['impor_tambah'] === 1),
        ];
    }
    jsonResponse(['success' => true, 'total' => $total, 'items' => $items]);
}

function riwayatGet(): void
{
    $st = db()->prepare('SELECT id, waktu, pengguna, aksi, entitas, id_entitas, ringkasan, sebelum, sesudah, diurungkan FROM riwayat WHERE id = ?');
    $st->execute([(int) ($_GET['id'] ?? 0)]);
    $r = $st->fetch();
    if (!$r) {
        fail('Catatan tidak ditemukan', 404);
    }
    $r['sebelum'] = $r['sebelum'] === null ? null : json_decode($r['sebelum'], true);
    $r['sesudah'] = $r['sesudah'] === null ? null : json_decode($r['sesudah'], true);
    jsonResponse(['success' => true, 'data' => $r]);
}

function riwayatUndo(): void
{
    $pdo = db();
    $ids = [];

    $kelompok = (string) ($_POST['kelompok'] ?? '');
    if ($kelompok !== '') {
        $st = $pdo->prepare("SELECT id FROM riwayat WHERE kelompok = ? AND diurungkan = 0 AND aksi <> 'urungkan' ORDER BY id DESC");
        $st->execute([$kelompok]);
        foreach ($st->fetchAll() as $r) {
            $ids[] = (int) $r['id'];
        }
    } else {
        $one = (int) ($_POST['id'] ?? 0);
        if ($one > 0) {
            $ids[] = $one;
        }
    }
    if (!$ids) {
        fail('Tidak ada perubahan yang dapat diurungkan.', 404);
    }

    try {
        $warnings = auditUndo($pdo, $ids);
    } catch (RuntimeException $e) {
        fail($e->getMessage(), 409);
    }
    jsonResponse(['success' => true, 'message' => count($ids) > 1 ? count($ids) . ' perubahan berhasil diurungkan' : 'Perubahan berhasil diurungkan', 'peringatan' => $warnings]);
}

function riwayatPurge(): void
{
    $pdo  = db();
    $hari = (int) ($_POST['hari'] ?? 0);

    if ($hari > 0) {
        $st = $pdo->prepare('DELETE FROM riwayat WHERE waktu < DATE_SUB(NOW(), INTERVAL ? DAY)');
        $st->execute([$hari]);
        $dihapus = $st->rowCount();
    } else {
        $dihapus = (int) $pdo->exec('DELETE FROM riwayat');
    }
    $foto = cleanupOrphanPhotos($pdo);
    auditLog($pdo, 'impor', 'sistem', null, 'Membersihkan riwayat (' . $dihapus . ' catatan, ' . $foto . ' foto yatim)', null, ['mode' => 'pembersihan']);
    jsonResponse(['success' => true, 'message' => $dihapus . ' catatan riwayat dihapus, ' . $foto . ' foto yang tidak terpakai dibersihkan', 'dihapus' => $dihapus, 'foto' => $foto]);
}
