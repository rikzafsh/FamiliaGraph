<?php
require_once __DIR__ . '/../includes/bootstrap.php';

function pernikahanDispatch(): void
{
    $action = $_GET['action'] ?? '';

    switch ($action) {
        case 'save':
            requireDocWrite();
            savePernikahan();
            break;
        case 'delete':
            requireDocWrite();
            deletePernikahan();
            break;
        default:
            fail('Aksi tidak dikenal', 400);
    }
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    pernikahanDispatch();
}

/**
 * Simpan pernikahan. Kolom id_suami & id_istri berarti "pasangan pertama" & "pasangan kedua":
 * untuk pasangan laki-laki + perempuan urutannya dirapikan (laki-laki dulu, seperti data lama);
 * pasangan sesama jenis diperbolehkan.
 */
function savePernikahan(): void
{
    $pdo = db();

    $id       = (int) ($_POST['id'] ?? 0);
    $idA      = (int) ($_POST['id_suami'] ?? 0);
    $idB      = (int) ($_POST['id_istri'] ?? 0);
    $catatan  = trim((string) ($_POST['catatan'] ?? ''));
    $tahunRaw = isset($_POST['tahun_menikah']) ? trim((string) $_POST['tahun_menikah']) : '';
    $tahun    = $tahunRaw === '' ? null : (int) $tahunRaw;
    $status   = ((string) ($_POST['status'] ?? 'menikah')) === 'cerai' ? 'cerai' : 'menikah';
    $cerRaw   = isset($_POST['tahun_cerai']) ? trim((string) $_POST['tahun_cerai']) : '';
    $tahunCerai = ($status === 'cerai' && $cerRaw !== '') ? (int) $cerRaw : null;

    if (!$idA || !$idB) {
        fail('Kedua pasangan wajib dipilih');
    }
    if ($idA === $idB) {
        fail('Kedua pasangan tidak boleh orang yang sama');
    }
    if ($tahun !== null && ($tahun < 1000 || $tahun > 2100)) {
        fail('Tahun menikah harus antara 1000 dan 2100');
    }
    if ($tahunCerai !== null && ($tahunCerai < 1000 || $tahunCerai > 2100)) {
        fail('Tahun cerai harus antara 1000 dan 2100');
    }
    if ($tahun !== null && $tahunCerai !== null && $tahunCerai < $tahun) {
        fail('Tahun cerai tidak boleh sebelum tahun menikah');
    }

    if ($id > 0) {
        docAssertPernikahan($pdo, $id);
    }
    // Kedua pasangan harus berada di dokumen aktif
    $stmt = $pdo->prepare('SELECT id, nama_lengkap, jenis_kelamin, tahun_lahir, id_ayah, id_ibu FROM orang WHERE id IN (?, ?) AND id_dokumen = ?');
    $stmt->execute([$idA, $idB, docId()]);
    $map = [];
    foreach ($stmt->fetchAll() as $r) {
        $map[(int) $r['id']] = $r;
    }
    if (!isset($map[$idA]) || !isset($map[$idB])) {
        fail('Data salah satu pasangan tidak ditemukan', 404);
    }

    $a = $map[$idA];
    $b = $map[$idB];

    // Pasangan laki-laki + perempuan: laki-laki ditempatkan sebagai pasangan pertama (kompatibel dengan data lama)
    if ($a['jenis_kelamin'] === 'P' && $b['jenis_kelamin'] === 'L') {
        $tmp = $a;
        $a   = $b;
        $b   = $tmp;
        $idA = (int) $a['id'];
        $idB = (int) $b['id'];
    }

    // Hubungan orang tua-anak tidak boleh dicatat sebagai pernikahan
    if ((int) $a['id_ayah'] === $idB || (int) $a['id_ibu'] === $idB || (int) $b['id_ayah'] === $idA || (int) $b['id_ibu'] === $idA) {
        fail('Pernikahan tidak dapat dicatat antara orang tua dan anaknya');
    }

    // Tahun menikah tidak boleh sebelum salah satu pasangan lahir
    foreach ([$a, $b] as $p) {
        if ($tahun !== null && $p['tahun_lahir'] !== null && $tahun < (int) $p['tahun_lahir']) {
            fail('Tahun menikah tidak boleh sebelum tahun lahir ' . $p['nama_lengkap'] . ' (' . (int) $p['tahun_lahir'] . ')');
        }
    }

    // Cegah duplikasi pasangan yang sama (urutan apa pun)
    if (nikahPairExists($pdo, $idA, $idB, $id)) {
        fail('Pernikahan pasangan ini sudah tercatat sebelumnya', 409);
    }

    $nama = $a['nama_lengkap'] . ' & ' . $b['nama_lengkap'];

    if ($id > 0) {
        $sebelum = snapPernikahan($pdo, $id);
        if ($sebelum === null) {
            fail('Data pernikahan tidak ditemukan', 404);
        }
        $pdo->prepare('UPDATE pernikahan SET id_suami = ?, id_istri = ?, tahun_menikah = ?, catatan = ?, status = ?, tahun_cerai = ? WHERE id = ?')
            ->execute([$idA, $idB, $tahun, $catatan ?: null, $status, $tahunCerai, $id]);
        $sesudah = snapPernikahan($pdo, $id);
        if (!sameSnap($sebelum, $sesudah)) {
            auditLog($pdo, 'ubah', 'pernikahan', $id, 'Mengubah pernikahan ' . $nama, $sebelum, $sesudah);
        }
        jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil diperbarui', 'id' => $id]);
    }

    $pdo->prepare('INSERT INTO pernikahan (id_suami, id_istri, tahun_menikah, catatan, status, tahun_cerai, id_dokumen) VALUES (?,?,?,?,?,?,?)')
        ->execute([$idA, $idB, $tahun, $catatan ?: null, $status, $tahunCerai, docId()]);
    $newId = (int) $pdo->lastInsertId();
    auditLog($pdo, 'tambah', 'pernikahan', $newId, 'Mencatat pernikahan ' . $nama, null, snapPernikahan($pdo, $newId));
    jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil ditambahkan', 'id' => $newId]);
}

function deletePernikahan(): void
{
    $pdo = db();
    $id  = (int) ($_POST['id'] ?? 0);
    docAssertPernikahan($pdo, $id);

    $sebelum = snapPernikahan($pdo, $id);
    if ($sebelum === null) {
        fail('Data pernikahan tidak ditemukan', 404);
    }
    $stmt = $pdo->prepare('SELECT nama_lengkap FROM orang WHERE id IN (?, ?)');
    $stmt->execute([$sebelum['id_suami'], $sebelum['id_istri']]);
    $nama = implode(' & ', array_map(function ($r) {
        return $r['nama_lengkap'];
    }, $stmt->fetchAll()));

    $pdo->prepare('DELETE FROM pernikahan WHERE id = ?')->execute([$id]);
    auditLog($pdo, 'hapus', 'pernikahan', $id, 'Menghapus pernikahan ' . $nama, $sebelum, null);
    jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil dihapus']);
}
