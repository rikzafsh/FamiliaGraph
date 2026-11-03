<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/response.php';

$action = $_REQUEST['action'] ?? 'list';

switch ($action) {
    case 'list':
        listOrang($pdo);
        break;
    case 'get':
        getOrang($pdo);
        break;
    case 'options':
        listOptions($pdo);
        break;
    case 'save':
        saveOrang($pdo);
        break;
    case 'delete':
        deleteOrang($pdo);
        break;
    default:
        jsonResponse(['success' => false, 'message' => 'Aksi tidak dikenal'], 400);
}

/** Daftar semua orang, dengan nama ayah/ibu (join), mendukung pencarian ?q= */
function listOrang(PDO $pdo): void
{
    $q = trim($_GET['q'] ?? '');

    $sql = "SELECT o.*, ayah.nama_lengkap AS nama_ayah, ibu.nama_lengkap AS nama_ibu
            FROM orang o
            LEFT JOIN orang ayah ON o.id_ayah = ayah.id
            LEFT JOIN orang ibu  ON o.id_ibu  = ibu.id";
    $params = [];

    if ($q !== '') {
        $sql .= ' WHERE o.nama_lengkap LIKE :q OR o.nama_panggilan LIKE :q';
        $params[':q'] = "%{$q}%";
    }
    $sql .= ' ORDER BY o.nama_lengkap ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $data = $stmt->fetchAll();
    foreach ($data as &$row) {
        $row['foto_url'] = $row['foto'] ? UPLOAD_URL . $row['foto'] : null;
    }

    jsonResponse(['success' => true, 'data' => $data]);
}

/** Ambil satu orang berdasarkan id (untuk mengisi form edit) */
function getOrang(PDO $pdo): void
{
    $id = (int) ($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM orang WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
    }
    $row['foto_url'] = $row['foto'] ? UPLOAD_URL . $row['foto'] : null;

    jsonResponse(['success' => true, 'data' => $row]);
}

/** Daftar ringkas orang untuk dropdown pilih ayah/ibu/pasangan. exclude=id untuk mencegah memilih diri sendiri */
function listOptions(PDO $pdo): void
{
    $exclude = (int) ($_GET['exclude'] ?? 0);
    $stmt = $pdo->prepare(
        'SELECT id, nama_lengkap, nama_panggilan, jenis_kelamin
         FROM orang WHERE id != ? ORDER BY nama_lengkap ASC'
    );
    $stmt->execute([$exclude]);

    jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
}

/** Simpan (tambah/ubah) data orang. Dikirim sebagai multipart/form-data agar bisa membawa file foto. */
function saveOrang(PDO $pdo): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
    }

    $id             = (int) ($_POST['id'] ?? 0);
    $nama_lengkap   = trim($_POST['nama_lengkap'] ?? '');
    $nama_panggilan = trim($_POST['nama_panggilan'] ?? '');
    $tahun_lahir    = ($_POST['tahun_lahir'] ?? '') !== '' ? (int) $_POST['tahun_lahir'] : null;
    $masih_hidup    = isset($_POST['masih_hidup']) && $_POST['masih_hidup'] == '1' ? 1 : 0;
    $tahun_wafat    = (!$masih_hidup && ($_POST['tahun_wafat'] ?? '') !== '') ? (int) $_POST['tahun_wafat'] : null;
    $gelar_depan    = trim($_POST['gelar_depan'] ?? '');
    $gelar_belakang = trim($_POST['gelar_belakang'] ?? '');
    $alamat         = trim($_POST['alamat'] ?? '');
    $id_ayah        = ($_POST['id_ayah'] ?? '') !== '' ? (int) $_POST['id_ayah'] : null;
    $id_ibu         = ($_POST['id_ibu'] ?? '') !== '' ? (int) $_POST['id_ibu'] : null;
    $catatan        = trim($_POST['catatan'] ?? '');
    $anak_ke        = ($_POST['anak_ke'] ?? '') !== '' ? (int) $_POST['anak_ke'] : null;
    $jenis_kelamin  = $_POST['jenis_kelamin'] ?? '';
    $hapus_foto     = isset($_POST['hapus_foto']) && $_POST['hapus_foto'] == '1';

    // ---- Validasi ----
    $errors = [];
    if ($nama_lengkap === '') {
        $errors[] = 'Nama lengkap wajib diisi';
    }
    if (!in_array($jenis_kelamin, ['L', 'P'], true)) {
        $errors[] = 'Jenis kelamin wajib dipilih';
    }
    if ($id > 0 && $id_ayah === $id) {
        $errors[] = 'Seseorang tidak boleh menjadi ayah dari dirinya sendiri';
    }
    if ($id > 0 && $id_ibu === $id) {
        $errors[] = 'Seseorang tidak boleh menjadi ibu dari dirinya sendiri';
    }
    if ($tahun_lahir !== null && $tahun_wafat !== null && $tahun_wafat < $tahun_lahir) {
        $errors[] = 'Tahun wafat tidak boleh sebelum tahun lahir';
    }

    if ($id_ayah !== null) {
        $chk = $pdo->prepare('SELECT jenis_kelamin FROM orang WHERE id = ?');
        $chk->execute([$id_ayah]);
        $g = $chk->fetchColumn();
        if ($g === false) {
            $errors[] = 'Data ayah yang dipilih tidak ditemukan';
        } elseif ($g !== 'L') {
            $errors[] = 'Ayah yang dipilih harus berjenis kelamin Laki-laki';
        }
    }
    if ($id_ibu !== null) {
        $chk = $pdo->prepare('SELECT jenis_kelamin FROM orang WHERE id = ?');
        $chk->execute([$id_ibu]);
        $g = $chk->fetchColumn();
        if ($g === false) {
            $errors[] = 'Data ibu yang dipilih tidak ditemukan';
        } elseif ($g !== 'P') {
            $errors[] = 'Ibu yang dipilih harus berjenis kelamin Perempuan';
        }
    }

    if (!empty($errors)) {
        jsonResponse(['success' => false, 'message' => implode('. ', $errors)], 422);
    }

    // ---- Upload foto (jika ada file baru) ----
    $fotoNameBaru = null;
    if (!empty($_FILES['foto']['name'])) {
        $fotoNameBaru = handleFotoUpload($_FILES['foto']);
        if ($fotoNameBaru === false) {
            jsonResponse(['success' => false, 'message' => 'Upload foto gagal. Gunakan format JPG/PNG/WEBP, maksimal 2MB'], 422);
        }
    }

    if ($id > 0) {
        // ---- UPDATE ----
        $stmt = $pdo->prepare('SELECT foto FROM orang WHERE id = ?');
        $stmt->execute([$id]);
        $old = $stmt->fetch();
        if (!$old) {
            jsonResponse(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }

        $foto = $old['foto'];
        if ($fotoNameBaru) {
            if ($old['foto']) {
                @unlink(UPLOAD_DIR . $old['foto']);
            }
            $foto = $fotoNameBaru;
        } elseif ($hapus_foto && $old['foto']) {
            @unlink(UPLOAD_DIR . $old['foto']);
            $foto = null;
        }

        $sql = 'UPDATE orang SET
                    nama_lengkap = ?, nama_panggilan = ?, tahun_lahir = ?, tahun_wafat = ?, masih_hidup = ?,
                    gelar_depan = ?, gelar_belakang = ?, alamat = ?, id_ayah = ?, id_ibu = ?,
                    foto = ?, catatan = ?, anak_ke = ?, jenis_kelamin = ?
                WHERE id = ?';
        $pdo->prepare($sql)->execute([
            $nama_lengkap, $nama_panggilan ?: null, $tahun_lahir, $tahun_wafat, $masih_hidup,
            $gelar_depan ?: null, $gelar_belakang ?: null, $alamat ?: null, $id_ayah, $id_ibu,
            $foto, $catatan ?: null, $anak_ke, $jenis_kelamin, $id,
        ]);

        jsonResponse(['success' => true, 'message' => 'Data berhasil diperbarui', 'id' => $id]);
    } else {
        // ---- INSERT ----
        $sql = 'INSERT INTO orang
                    (nama_lengkap, nama_panggilan, tahun_lahir, tahun_wafat, masih_hidup,
                     gelar_depan, gelar_belakang, alamat, id_ayah, id_ibu, foto, catatan, anak_ke, jenis_kelamin)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
        $pdo->prepare($sql)->execute([
            $nama_lengkap, $nama_panggilan ?: null, $tahun_lahir, $tahun_wafat, $masih_hidup,
            $gelar_depan ?: null, $gelar_belakang ?: null, $alamat ?: null, $id_ayah, $id_ibu,
            $fotoNameBaru, $catatan ?: null, $anak_ke, $jenis_kelamin,
        ]);

        jsonResponse(['success' => true, 'message' => 'Data berhasil ditambahkan', 'id' => (int) $pdo->lastInsertId()]);
    }
}

/** Validasi & pindahkan file foto yang diupload. Return nama file baru atau false jika gagal. */
function handleFotoUpload(array $file)
{
    $allowedMime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $maxSize = 2 * 1024 * 1024; // 2MB

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return false;
    }
    if ($file['size'] > $maxSize) {
        return false;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!isset($allowedMime[$mime])) {
        return false;
    }

    $newName = 'foto_' . uniqid('', true) . '.' . $allowedMime[$mime];
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $newName)) {
        return false;
    }

    return $newName;
}

/** Hapus data orang, dengan pengecekan relasi agar data tidak menjadi yatim/rusak */
function deleteOrang(PDO $pdo): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
    }

    $id = (int) ($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM orang WHERE id_ayah = ? OR id_ibu = ?');
    $stmt->execute([$id, $id]);
    if ((int) $stmt->fetchColumn() > 0) {
        jsonResponse(['success' => false, 'message' => 'Tidak dapat menghapus: orang ini masih tercatat sebagai ayah/ibu pada data lain. Ubah data anak tersebut terlebih dahulu.'], 409);
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM pernikahan WHERE id_suami = ? OR id_istri = ?');
    $stmt->execute([$id, $id]);
    if ((int) $stmt->fetchColumn() > 0) {
        jsonResponse(['success' => false, 'message' => 'Tidak dapat menghapus: orang ini masih tercatat dalam data pernikahan. Hapus data pernikahan tersebut terlebih dahulu.'], 409);
    }

    $stmt = $pdo->prepare('SELECT foto FROM orang WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
    }

    $pdo->prepare('DELETE FROM orang WHERE id = ?')->execute([$id]);
    if ($row['foto']) {
        @unlink(UPLOAD_DIR . $row['foto']);
    }

    jsonResponse(['success' => true, 'message' => 'Data berhasil dihapus']);
}
