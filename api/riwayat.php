<?php
/**
 * riwayat.php — Riwayat perubahan per dokumen (khusus pengguna yang sudah masuk).
 * Catatan tindakan akun (berlaku untuk seluruh aplikasi) hanya ditampilkan kepada pengelola akun.
 *   GET  ?action=list&limit=50&offset=0 : daftar catatan (terbaru di atas)
 *   GET  ?action=get&id=N               : snapshot sebelum/sesudah satu catatan
 *   POST ?action=undo  (id=N | kelompok=K) : urungkan satu catatan atau satu kelompok
 *   POST ?action=purge (hari=N)         : hapus catatan lebih lama dari N hari (0 = semua) + bersihkan foto yatim
 */
require_once __DIR__ . '/../includes/bootstrap.php';

function riwayatDispatch(): void
{
    $action = $_GET['action'] ?? 'list';

    switch ($action) {
        case 'list':
            requireDocRead();
            riwayatList();
            break;
        case 'get':
            requireDocRead();
            riwayatGet();
            break;
        case 'undo':
            requireDocWrite();
            riwayatUndo();
            break;
        case 'purge':
            requireDocWrite();
            docResolve('kelola'); // menghapus riwayat dokumen: hanya pemilik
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

/** Syarat WHERE + parameter: catatan dokumen aktif, ditambah catatan akun bagi pengelola. */
function riwayatScope(): array
{
    $pengelola = !empty(currentUser()['pengelola']) ? 1 : 0;
    return ['(id_dokumen = ? OR (id_dokumen IS NULL AND ? = 1))', [docId(), $pengelola]];
}

function riwayatList(): void
{
    $pdo    = db();
    [$where, $wp] = riwayatScope();
    $limit  = max(1, min(200, (int) ($_GET['limit'] ?? 50)));
    $offset = max(0, (int) ($_GET['offset'] ?? 0));

    $stT = $pdo->prepare("SELECT COUNT(*) FROM riwayat WHERE $where");
    $stT->execute($wp);
    $total = (int) $stT->fetchColumn();
    $st = $pdo->prepare(
        "SELECT id, waktu, kelompok, pengguna, aksi, entitas, id_entitas, ringkasan, diurungkan,
                (sesudah LIKE '{\"mode\":\"tambah\"%') AS impor_tambah
         FROM riwayat WHERE $where ORDER BY id DESC LIMIT ? OFFSET ?"
    );
    $st->bindValue(1, $wp[0], PDO::PARAM_INT);
    $st->bindValue(2, $wp[1], PDO::PARAM_INT);
    $st->bindValue(3, $limit, PDO::PARAM_INT);
    $st->bindValue(4, $offset, PDO::PARAM_INT);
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
            'bisa_urung' => (int) $r['diurungkan'] === 0 && !in_array($r['aksi'], ['urungkan', 'akun'], true)
                && ($r['entitas'] !== 'sistem' || (int) $r['impor_tambah'] === 1),
        ];
    }
    jsonResponse(['success' => true, 'total' => $total, 'items' => $items]);
}

function riwayatGet(): void
{
    [$where, $wp] = riwayatScope();
    $st = db()->prepare("SELECT id, waktu, pengguna, aksi, entitas, id_entitas, ringkasan, sebelum, sesudah, diurungkan FROM riwayat WHERE id = ? AND $where");
    $st->execute(array_merge([(int) ($_GET['id'] ?? 0)], $wp));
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
        $st = $pdo->prepare("SELECT id FROM riwayat WHERE kelompok = ? AND id_dokumen = ? AND diurungkan = 0 AND aksi NOT IN ('urungkan', 'akun') ORDER BY id DESC");
        $st->execute([$kelompok, docId()]);
        foreach ($st->fetchAll() as $r) {
            $ids[] = (int) $r['id'];
        }
    } else {
        $one = (int) ($_POST['id'] ?? 0);
        $st  = $pdo->prepare('SELECT COUNT(*) FROM riwayat WHERE id = ? AND id_dokumen = ?');
        $st->execute([$one, docId()]);
        if ($one > 0 && (int) $st->fetchColumn() > 0) { // hanya catatan milik dokumen aktif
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
        $st = $pdo->prepare('DELETE FROM riwayat WHERE id_dokumen = ? AND waktu < DATE_SUB(NOW(), INTERVAL ? DAY)');
        $st->execute([docId(), $hari]);
    } else {
        $st = $pdo->prepare('DELETE FROM riwayat WHERE id_dokumen = ?');
        $st->execute([docId()]);
    }
    $dihapus = $st->rowCount();
    $foto = cleanupOrphanPhotos($pdo);
    auditLog($pdo, 'impor', 'sistem', null, 'Membersihkan riwayat (' . $dihapus . ' catatan, ' . $foto . ' foto yatim)', null, ['mode' => 'pembersihan']);
    jsonResponse(['success' => true, 'message' => $dihapus . ' catatan riwayat dihapus, ' . $foto . ' foto yang tidak terpakai dibersihkan', 'dihapus' => $dihapus, 'foto' => $foto]);
}
