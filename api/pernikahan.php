<?php
require_once __DIR__ . '/../includes/bootstrap.php';
apiBoot();

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'save':
        requireWrite();
        savePernikahan();
        break;
    case 'delete':
        requireWrite();
        deletePernikahan();
        break;
    default:
        fail('Aksi tidak dikenal', 400);
}

function savePernikahan(): void
{
    $pdo = db();

    $id        = (int) ($_POST['id'] ?? 0);
    $idSuami   = (int) ($_POST['id_suami'] ?? 0);
    $idIstri   = (int) ($_POST['id_istri'] ?? 0);
    $catatan   = trim((string) ($_POST['catatan'] ?? ''));
    $tahunRaw  = isset($_POST['tahun_menikah']) ? trim((string) $_POST['tahun_menikah']) : '';
    $tahun     = $tahunRaw === '' ? null : (int) $tahunRaw;

    if (!$idSuami || !$idIstri) {
        fail('Suami dan istri wajib dipilih');
    }
    if ($idSuami === $idIstri) {
        fail('Suami dan istri tidak boleh orang yang sama');
    }
    if ($tahun !== null && ($tahun < 1000 || $tahun > 2100)) {
        fail('Tahun menikah harus antara 1000 dan 2100');
    }

    $stmt = $pdo->prepare('SELECT id, nama_lengkap, jenis_kelamin, tahun_lahir, id_ayah, id_ibu FROM orang WHERE id IN (?, ?)');
    $stmt->execute([$idSuami, $idIstri]);
    $map = [];
    foreach ($stmt->fetchAll() as $r) {
        $map[(int) $r['id']] = $r;
    }

    if (!isset($map[$idSuami]) || $map[$idSuami]['jenis_kelamin'] !== 'L') {
        fail('Orang yang dipilih sebagai suami harus berjenis kelamin laki-laki');
    }
    if (!isset($map[$idIstri]) || $map[$idIstri]['jenis_kelamin'] !== 'P') {
        fail('Orang yang dipilih sebagai istri harus berjenis kelamin perempuan');
    }

    $suami = $map[$idSuami];
    $istri = $map[$idIstri];

    // Hubungan orang tua-anak tidak boleh dicatat sebagai pernikahan
    if ((int) $istri['id_ayah'] === $idSuami || (int) $suami['id_ibu'] === $idIstri) {
        fail('Pernikahan tidak dapat dicatat antara orang tua dan anaknya');
    }

    // Tahun menikah tidak boleh sebelum salah satu pasangan lahir
    foreach ([$suami, $istri] as $p) {
        if ($tahun !== null && $p['tahun_lahir'] !== null && $tahun < (int) $p['tahun_lahir']) {
            fail('Tahun menikah tidak boleh sebelum tahun lahir ' . $p['nama_lengkap'] . ' (' . (int) $p['tahun_lahir'] . ')');
        }
    }

    // Cegah duplikasi pasangan yang sama
    $dup = $pdo->prepare('SELECT id FROM pernikahan WHERE id_suami = ? AND id_istri = ? AND id <> ?');
    $dup->execute([$idSuami, $idIstri, $id]);
    if ($dup->fetch()) {
        fail('Pernikahan pasangan ini sudah tercatat sebelumnya', 409);
    }

    if ($id > 0) {
        $cek = $pdo->prepare('SELECT id FROM pernikahan WHERE id = ?');
        $cek->execute([$id]);
        if (!$cek->fetch()) {
            fail('Data pernikahan tidak ditemukan', 404);
        }
        $pdo->prepare('UPDATE pernikahan SET id_suami = ?, id_istri = ?, tahun_menikah = ?, catatan = ? WHERE id = ?')
            ->execute([$idSuami, $idIstri, $tahun, $catatan ?: null, $id]);
        jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil diperbarui', 'id' => $id]);
    }

    $pdo->prepare('INSERT INTO pernikahan (id_suami, id_istri, tahun_menikah, catatan) VALUES (?,?,?,?)')
        ->execute([$idSuami, $idIstri, $tahun, $catatan ?: null]);
    jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil ditambahkan', 'id' => (int) $pdo->lastInsertId()]);
}

function deletePernikahan(): void
{
    $pdo = db();
    $id  = (int) ($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT id FROM pernikahan WHERE id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) {
        fail('Data pernikahan tidak ditemukan', 404);
    }

    $pdo->prepare('DELETE FROM pernikahan WHERE id = ?')->execute([$id]);
    jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil dihapus']);
}
