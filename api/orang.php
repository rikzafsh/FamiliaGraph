<?php
require_once __DIR__ . '/../includes/bootstrap.php';
apiBoot();

$action = $_GET['action'] ?? '';

switch ($action) {
    case 'get':
        requireRead();
        getOrang();
        break;
    case 'save':
        requireWrite();
        saveOrang();
        break;
    case 'delete':
        requireWrite();
        deleteOrang();
        break;
    case 'set_parent':
        requireWrite();
        setParent();
        break;
    default:
        fail('Aksi tidak dikenal', 400);
}

/** Ambil satu orang (untuk form edit / detail). */
function getOrang(): void
{
    $stmt = db()->prepare('SELECT * FROM orang WHERE id = ?');
    $stmt->execute([(int) ($_GET['id'] ?? 0)]);
    $row = $stmt->fetch();
    if (!$row) {
        fail('Data tidak ditemukan', 404);
    }
    jsonResponse(['success' => true, 'data' => applyPrivacy(normalizeOrang($row))]);
}

/** Baca input angka opsional: '' -> null. */
function intOrNull(string $key): ?int
{
    if (!isset($_POST[$key])) {
        return null;
    }
    $v = trim((string) $_POST[$key]);
    return $v === '' ? null : (int) $v;
}

/** Simpan (tambah/ubah) orang. Dikirim sebagai multipart/form-data agar bisa membawa foto. */
function saveOrang(): void
{
    $pdo = db();

    $id             = (int) ($_POST['id'] ?? 0);
    $nama_lengkap   = trim((string) ($_POST['nama_lengkap'] ?? ''));
    $nama_panggilan = trim((string) ($_POST['nama_panggilan'] ?? ''));
    $gelar_depan    = trim((string) ($_POST['gelar_depan'] ?? ''));
    $gelar_belakang = trim((string) ($_POST['gelar_belakang'] ?? ''));
    $alamat         = trim((string) ($_POST['alamat'] ?? ''));
    $catatan        = trim((string) ($_POST['catatan'] ?? ''));
    $jenis_kelamin  = (string) ($_POST['jenis_kelamin'] ?? '');
    $masih_hidup    = (($_POST['masih_hidup'] ?? '1') === '1') ? 1 : 0;
    $tahun_lahir    = intOrNull('tahun_lahir');
    $tahun_wafat    = $masih_hidup ? null : intOrNull('tahun_wafat');
    $id_ayah        = intOrNull('id_ayah');
    $id_ibu         = intOrNull('id_ibu');
    $anak_ke        = intOrNull('anak_ke');
    $hapus_foto     = (($_POST['hapus_foto'] ?? '0') === '1');

    // Seluruh orang dimuat sekali untuk berbagai pengecekan konsistensi.
    $people = [];
    foreach ($pdo->query('SELECT id, nama_lengkap, jenis_kelamin, tahun_lahir, id_ayah, id_ibu FROM orang') as $r) {
        $people[(int) $r['id']] = $r;
    }
    if ($id > 0 && !isset($people[$id])) {
        fail('Data tidak ditemukan', 404);
    }

    // ---- Validasi ----
    $errors = [];

    if ($nama_lengkap === '') {
        $errors[] = 'Nama lengkap wajib diisi';
    } elseif (textLen($nama_lengkap) > 150) {
        $errors[] = 'Nama lengkap maksimal 150 karakter';
    }
    if (!in_array($jenis_kelamin, ['L', 'P'], true)) {
        $errors[] = 'Jenis kelamin wajib dipilih';
    }
    if (textLen($nama_panggilan) > 50 || textLen($gelar_depan) > 50 || textLen($gelar_belakang) > 50) {
        $errors[] = 'Nama panggilan dan gelar maksimal 50 karakter';
    }
    foreach (['tahun_lahir' => $tahun_lahir, 'tahun_wafat' => $tahun_wafat] as $label => $yr) {
        if ($yr !== null && ($yr < 1000 || $yr > 2100)) {
            $errors[] = 'Tahun ' . ($label === 'tahun_lahir' ? 'lahir' : 'wafat') . ' harus antara 1000 dan 2100';
        }
    }
    if ($anak_ke !== null && ($anak_ke < 1 || $anak_ke > 60)) {
        $errors[] = 'Urutan "anak ke-" harus antara 1 dan 60';
    }
    if ($tahun_lahir !== null && $tahun_wafat !== null && $tahun_wafat < $tahun_lahir) {
        $errors[] = 'Tahun wafat tidak boleh sebelum tahun lahir';
    }

    // Orang tua: jenis kelamin sesuai, bukan diri sendiri / keturunan sendiri, usia masuk akal
    $keturunan = $id > 0 ? descendantIds($people, $id) : [];
    $parents = [
        ['Ayah', $id_ayah, 'L', 'laki-laki'],
        ['Ibu',  $id_ibu,  'P', 'perempuan'],
    ];
    foreach ($parents as $pp) {
        $label = $pp[0];
        $pid   = $pp[1];
        if ($pid === null) {
            continue;
        }
        if (!isset($people[$pid])) {
            $errors[] = "Data $label yang dipilih tidak ditemukan";
            continue;
        }
        if ($id > 0 && $pid === $id) {
            $errors[] = "Seseorang tidak boleh menjadi $label dari dirinya sendiri";
            continue;
        }
        if ($id > 0 && in_array($pid, $keturunan, true)) {
            $errors[] = $label . ' yang dipilih (' . $people[$pid]['nama_lengkap'] . ') adalah keturunan orang ini sendiri';
            continue;
        }
        if ($people[$pid]['jenis_kelamin'] !== $pp[2]) {
            $errors[] = "$label yang dipilih harus berjenis kelamin " . $pp[3];
        }
        $lahirOrtu = $people[$pid]['tahun_lahir'];
        if ($tahun_lahir !== null && $lahirOrtu !== null && (int) $lahirOrtu >= $tahun_lahir) {
            $errors[] = "Tahun lahir $label (" . (int) $lahirOrtu . ') harus lebih awal dari tahun lahir anaknya';
        }
    }

    // Saat mengedit: perubahan jenis kelamin / tahun lahir tidak boleh merusak relasi yang sudah ada
    if ($id > 0 && empty($errors)) {
        $lama = $people[$id];

        if ($lama['jenis_kelamin'] !== $jenis_kelamin) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM orang WHERE id_ayah = ?');
            $stmt->execute([$id]);
            $jadiAyah = (int) $stmt->fetchColumn() > 0;
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM orang WHERE id_ibu = ?');
            $stmt->execute([$id]);
            $jadiIbu = (int) $stmt->fetchColumn() > 0;
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM pernikahan WHERE id_suami = ? OR id_istri = ?');
            $stmt->execute([$id, $id]);
            $menikah = (int) $stmt->fetchColumn() > 0;

            if ($jadiAyah || $jadiIbu || $menikah) {
                $errors[] = 'Jenis kelamin tidak dapat diubah karena orang ini sudah tercatat sebagai orang tua atau pasangan. '
                          . 'Ubah atau hapus relasi tersebut terlebih dahulu.';
            }
        }

        if ($tahun_lahir !== null) {
            $stmt = $pdo->prepare('SELECT nama_lengkap, tahun_lahir FROM orang WHERE (id_ayah = ? OR id_ibu = ?) AND tahun_lahir IS NOT NULL AND tahun_lahir <= ?');
            $stmt->execute([$id, $id, $tahun_lahir]);
            $anakTuaan = $stmt->fetch();
            if ($anakTuaan) {
                $errors[] = 'Tahun lahir tidak masuk akal: anaknya, ' . $anakTuaan['nama_lengkap']
                          . ', tercatat lahir tahun ' . (int) $anakTuaan['tahun_lahir'];
            }
        }
    }

    if (!empty($errors)) {
        fail(implode('. ', $errors), 422);
    }

    // ---- Foto (jika ada file baru) ----
    $fotoBaru = null;
    if (isset($_FILES['foto']) && (int) $_FILES['foto']['error'] !== UPLOAD_ERR_NO_FILE) {
        [$fotoBaru, $fotoError] = handleFotoUpload($_FILES['foto']);
        if ($fotoBaru === null) {
            fail($fotoError, 422);
        }
    }

    $fotoLamaDihapus = null;
    try {
        if ($id > 0) {
            $stmt = $pdo->prepare('SELECT foto FROM orang WHERE id = ?');
            $stmt->execute([$id]);
            $fotoLama = $stmt->fetchColumn() ?: null;

            $foto = $fotoLama;
            if ($fotoBaru !== null) {
                $foto            = $fotoBaru;
                $fotoLamaDihapus = $fotoLama;
            } elseif ($hapus_foto && $fotoLama) {
                $foto            = null;
                $fotoLamaDihapus = $fotoLama;
            }

            $pdo->prepare(
                'UPDATE orang SET
                    nama_lengkap = ?, nama_panggilan = ?, tahun_lahir = ?, tahun_wafat = ?, masih_hidup = ?,
                    gelar_depan = ?, gelar_belakang = ?, alamat = ?, id_ayah = ?, id_ibu = ?,
                    foto = ?, catatan = ?, anak_ke = ?, jenis_kelamin = ?
                 WHERE id = ?'
            )->execute([
                $nama_lengkap, $nama_panggilan ?: null, $tahun_lahir, $tahun_wafat, $masih_hidup,
                $gelar_depan ?: null, $gelar_belakang ?: null, $alamat ?: null, $id_ayah, $id_ibu,
                $foto, $catatan ?: null, $anak_ke, $jenis_kelamin, $id,
            ]);
            $savedId = $id;
            $message = 'Data berhasil diperbarui';
        } else {
            $pdo->prepare(
                'INSERT INTO orang
                    (nama_lengkap, nama_panggilan, tahun_lahir, tahun_wafat, masih_hidup,
                     gelar_depan, gelar_belakang, alamat, id_ayah, id_ibu, foto, catatan, anak_ke, jenis_kelamin)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $nama_lengkap, $nama_panggilan ?: null, $tahun_lahir, $tahun_wafat, $masih_hidup,
                $gelar_depan ?: null, $gelar_belakang ?: null, $alamat ?: null, $id_ayah, $id_ibu,
                $fotoBaru, $catatan ?: null, $anak_ke, $jenis_kelamin,
            ]);
            $savedId = (int) $pdo->lastInsertId();
            $message = 'Data berhasil ditambahkan';
        }
    } catch (Throwable $e) {
        safeUnlink($fotoBaru); // jangan tinggalkan file yatim jika database gagal
        throw $e;
    }

    safeUnlink($fotoLamaDihapus);

    jsonResponse(['success' => true, 'message' => $message, 'id' => $savedId]);
}

/**
 * Tautkan (atau lepaskan) ayah/ibu seseorang tanpa mengubah data lainnya.
 * POST: id (anak), role ('ayah' | 'ibu'), parent_id (kosong = lepaskan)
 */
function setParent(): void
{
    $pdo  = db();
    $id   = (int) ($_POST['id'] ?? 0);
    $role = (string) ($_POST['role'] ?? '');
    $pid  = (int) ($_POST['parent_id'] ?? 0);

    if (!in_array($role, ['ayah', 'ibu'], true)) {
        fail('Peran orang tua tidak valid');
    }

    $people = [];
    foreach ($pdo->query('SELECT id, nama_lengkap, jenis_kelamin, tahun_lahir, id_ayah, id_ibu FROM orang') as $r) {
        $people[(int) $r['id']] = $r;
    }
    if (!isset($people[$id])) {
        fail('Data tidak ditemukan', 404);
    }

    if ($pid > 0) {
        $label  = $role === 'ayah' ? 'Ayah' : 'Ibu';
        $gender = $role === 'ayah' ? 'L' : 'P';

        if (!isset($people[$pid])) {
            fail("Data $label yang dipilih tidak ditemukan");
        }
        if ($pid === $id) {
            fail("Seseorang tidak boleh menjadi $label dari dirinya sendiri");
        }
        if (in_array($pid, descendantIds($people, $id), true)) {
            fail($label . ' yang dipilih (' . $people[$pid]['nama_lengkap'] . ') adalah keturunan orang ini sendiri');
        }
        if ($people[$pid]['jenis_kelamin'] !== $gender) {
            fail("$label harus berjenis kelamin " . ($gender === 'L' ? 'laki-laki' : 'perempuan'));
        }
        $lahirOrtu  = $people[$pid]['tahun_lahir'];
        $lahirAnak  = $people[$id]['tahun_lahir'];
        if ($lahirOrtu !== null && $lahirAnak !== null && (int) $lahirOrtu >= (int) $lahirAnak) {
            fail("Tahun lahir $label (" . (int) $lahirOrtu . ') harus lebih awal dari tahun lahir anaknya (' . (int) $lahirAnak . ')');
        }
    }

    $column = $role === 'ayah' ? 'id_ayah' : 'id_ibu'; // daftar putih, bukan input pengguna
    $pdo->prepare("UPDATE orang SET $column = ? WHERE id = ?")->execute([$pid > 0 ? $pid : null, $id]);

    jsonResponse(['success' => true, 'message' => $pid > 0 ? 'Orang tua berhasil ditautkan' : 'Orang tua berhasil dilepas']);
}

/**
 * Validasi & simpan foto. Mengembalikan [namaFileBaru, null] atau [null, pesanError].
 */
function handleFotoUpload(array $file): array
{
    $err = (int) $file['error'];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return [null, 'Ukuran foto melebihi batas yang diizinkan server (maksimal 2 MB)'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return [null, 'Upload foto gagal. Silakan coba lagi'];
    }
    if ((int) $file['size'] > MAX_UPLOAD_BYTES) {
        return [null, 'Ukuran foto maksimal 2 MB'];
    }

    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime    = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = (string) finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
    } else {
        $info = @getimagesize($file['tmp_name']);
        $mime = $info ? (string) $info['mime'] : '';
    }
    if (!isset($allowed[$mime]) || @getimagesize($file['tmp_name']) === false) {
        return [null, 'Format foto harus JPG, PNG, atau WEBP'];
    }

    if (!is_dir(UPLOAD_DIR)) {
        @mkdir(UPLOAD_DIR, 0755, true);
    }
    $nama = 'foto_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    if (!is_writable(UPLOAD_DIR) || !move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $nama)) {
        return [null, 'Folder "uploads" tidak dapat ditulis oleh server. Periksa hak akses folder tersebut'];
    }
    return [$nama, null];
}

/**
 * Hapus orang. Relasi dibersihkan secara eksplisit (anak dilepas dari orang tua,
 * pernikahan terkait dihapus) agar tidak bergantung pada pengaturan foreign key.
 */
function deleteOrang(): void
{
    $pdo = db();
    $id  = (int) ($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT foto FROM orang WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        fail('Data tidak ditemukan', 404);
    }

    $pdo->beginTransaction();
    try {
        $s1 = $pdo->prepare('UPDATE orang SET id_ayah = NULL WHERE id_ayah = ?');
        $s1->execute([$id]);
        $s2 = $pdo->prepare('UPDATE orang SET id_ibu = NULL WHERE id_ibu = ?');
        $s2->execute([$id]);
        $s3 = $pdo->prepare('DELETE FROM pernikahan WHERE id_suami = ? OR id_istri = ?');
        $s3->execute([$id, $id]);
        $s4 = $pdo->prepare('DELETE FROM orang WHERE id = ?');
        $s4->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    safeUnlink($row['foto'] ?: null);
    jsonResponse(['success' => true, 'message' => 'Data berhasil dihapus']);
}