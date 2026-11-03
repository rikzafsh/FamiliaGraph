<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/response.php';

$action = $_REQUEST['action'] ?? 'list';

switch ($action) {
    case 'list':
        listPernikahan($pdo);
        break;
    case 'get':
        getPernikahan($pdo);
        break;
    case 'save':
        savePernikahan($pdo);
        break;
    case 'delete':
        deletePernikahan($pdo);
        break;
    default:
        jsonResponse(['success' => false, 'message' => 'Aksi tidak dikenal'], 400);
}

function listPernikahan(PDO $pdo): void
{
    $sql = 'SELECT p.*, s.nama_lengkap AS nama_suami, i.nama_lengkap AS nama_istri
            FROM pernikahan p
            JOIN orang s ON p.id_suami = s.id
            JOIN orang i ON p.id_istri = i.id
            ORDER BY p.tahun_menikah ASC, s.nama_lengkap ASC';

    jsonResponse(['success' => true, 'data' => $pdo->query($sql)->fetchAll()]);
}

function getPernikahan(PDO $pdo): void
{
    $id = (int) ($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM pernikahan WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
    }

    jsonResponse(['success' => true, 'data' => $row]);
}

function savePernikahan(PDO $pdo): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
    }

    $id            = (int) ($_POST['id'] ?? 0);
    $id_suami      = (int) ($_POST['id_suami'] ?? 0);
    $id_istri      = (int) ($_POST['id_istri'] ?? 0);
    $tahun_menikah = ($_POST['tahun_menikah'] ?? '') !== '' ? (int) $_POST['tahun_menikah'] : null;
    $catatan       = trim($_POST['catatan'] ?? '');

    if (!$id_suami || !$id_istri) {
        jsonResponse(['success' => false, 'message' => 'Suami dan istri wajib dipilih'], 422);
    }
    if ($id_suami === $id_istri) {
        jsonResponse(['success' => false, 'message' => 'Suami dan istri tidak boleh orang yang sama'], 422);
    }

    $stmt = $pdo->prepare('SELECT id, jenis_kelamin FROM orang WHERE id IN (?, ?)');
    $stmt->execute([$id_suami, $id_istri]);
    $map = [];
    foreach ($stmt->fetchAll() as $r) {
        $map[$r['id']] = $r['jenis_kelamin'];
    }

    if (($map[$id_suami] ?? null) !== 'L') {
        jsonResponse(['success' => false, 'message' => 'Data yang dipilih sebagai suami harus berjenis kelamin Laki-laki'], 422);
    }
    if (($map[$id_istri] ?? null) !== 'P') {
        jsonResponse(['success' => false, 'message' => 'Data yang dipilih sebagai istri harus berjenis kelamin Perempuan'], 422);
    }

    // cek duplikasi pasangan (kecuali diri sendiri saat edit)
    $dupSql = 'SELECT id FROM pernikahan WHERE id_suami = ? AND id_istri = ? AND id != ?';
    $dupStmt = $pdo->prepare($dupSql);
    $dupStmt->execute([$id_suami, $id_istri, $id]);
    if ($dupStmt->fetch()) {
        jsonResponse(['success' => false, 'message' => 'Data pernikahan pasangan ini sudah tercatat sebelumnya'], 409);
    }

    if ($id > 0) {
        $pdo->prepare('UPDATE pernikahan SET id_suami=?, id_istri=?, tahun_menikah=?, catatan=? WHERE id=?')
            ->execute([$id_suami, $id_istri, $tahun_menikah, $catatan ?: null, $id]);

        jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil diperbarui']);
    } else {
        $pdo->prepare('INSERT INTO pernikahan (id_suami, id_istri, tahun_menikah, catatan) VALUES (?,?,?,?)')
            ->execute([$id_suami, $id_istri, $tahun_menikah, $catatan ?: null]);

        jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil ditambahkan', 'id' => (int) $pdo->lastInsertId()]);
    }
}

function deletePernikahan(PDO $pdo): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
    }

    $id = (int) ($_POST['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT id FROM pernikahan WHERE id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) {
        jsonResponse(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
    }

    $pdo->prepare('DELETE FROM pernikahan WHERE id = ?')->execute([$id]);
    jsonResponse(['success' => true, 'message' => 'Data pernikahan berhasil dihapus']);
}
