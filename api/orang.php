<?php
require_once __DIR__ . '/../includes/bootstrap.php';

function orangDispatch(): void
{
    $action = $_GET['action'] ?? '';

    switch ($action) {
        case 'get':
            requireDocRead();
            getOrang();
            break;
        case 'save':
            requireDocWrite();
            saveOrang();
            break;
        case 'delete':
            requireDocWrite();
            deleteOrang();
            break;
        case 'set_parent':
            requireDocWrite();
            setParent();
            break;
        default:
            fail('Aksi tidak dikenal', 400);
    }
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    orangDispatch();
}

/** Ambil satu orang (untuk form edit / detail). */
function getOrang(): void
{
    $stmt = db()->prepare('SELECT * FROM orang WHERE id = ? AND id_dokumen = ?');
    $stmt->execute([(int) ($_GET['id'] ?? 0), docId()]);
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

/** Jenis hubungan anak dengan orang tuanya; nilai tak dikenal menjadi 'kandung'. */
function hubunganAnak(string $key, ?int $parentId): string
{
    if ($parentId === null) {
        return 'kandung';
    }
    $v = (string) ($_POST[$key] ?? 'kandung');
    return in_array($v, ['kandung', 'angkat', 'tiri'], true) ? $v : 'kandung';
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
    $hub_ayah       = hubunganAnak('hubungan_ayah', $id_ayah);
    $hub_ibu        = hubunganAnak('hubungan_ibu', $id_ibu);
    // Tanggal & tempat (opsional; boleh sebagian). Data wafat dikosongkan bila masih hidup.
    $bulan_lahir    = intOrNull('bulan_lahir');
    $hari_lahir     = intOrNull('hari_lahir');
    $tempat_lahir   = trim((string) ($_POST['tempat_lahir'] ?? ''));
    $lahir_kira     = (($_POST['lahir_kira'] ?? '0') === '1' && $tahun_lahir !== null) ? 1 : 0;
    $bulan_wafat    = $masih_hidup ? null : intOrNull('bulan_wafat');
    $hari_wafat     = $masih_hidup ? null : intOrNull('hari_wafat');
    $tempat_wafat   = $masih_hidup ? '' : trim((string) ($_POST['tempat_wafat'] ?? ''));
    $wafat_kira     = (!$masih_hidup && ($_POST['wafat_kira'] ?? '0') === '1' && $tahun_wafat !== null) ? 1 : 0;

    // Seluruh orang dimuat sekali untuk berbagai pengecekan konsistensi.
    $people = [];
    $stPeople = $pdo->prepare('SELECT id, nama_lengkap, jenis_kelamin, tahun_lahir, id_ayah, id_ibu FROM orang WHERE id_dokumen = ?');
    $stPeople->execute([docId()]); // hanya dokumen aktif: orang dari dokumen lain tidak dapat dipilih maupun diubah
    foreach ($stPeople as $r) {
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
    } elseif (tanggalCompare($tahun_wafat, $bulan_wafat, $hari_wafat, $tahun_lahir, $bulan_lahir, $hari_lahir) === -1) {
        $errors[] = 'Tanggal wafat tidak boleh sebelum tanggal lahir';
    }
    foreach ([['lahir', $tahun_lahir, $bulan_lahir, $hari_lahir], ['wafat', $tahun_wafat, $bulan_wafat, $hari_wafat]] as $tg) {
        $p = tanggalProblem($tg[1], $tg[2], $tg[3], $tg[0]);
        if ($p !== null) {
            $errors[] = $p;
        }
    }
    if (textLen($tempat_lahir) > 150 || textLen($tempat_wafat) > 150) {
        $errors[] = 'Tempat lahir/wafat maksimal 150 karakter';
    }
    if ($id_ayah !== null && $id_ayah === $id_ibu) {
        $errors[] = 'Ayah dan ibu tidak boleh orang yang sama';
    }

    // Orang tua: bukan diri sendiri / keturunan sendiri, usia masuk akal.
    // Jenis kelamin orang tua tidak dibatasi (mendukung orang tua sesama jenis).
    $keturunan = $id > 0 ? descendantIds($people, $id) : [];
    $parents = [['Ayah', $id_ayah], ['Ibu', $id_ibu]];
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
        $lahirOrtu = $people[$pid]['tahun_lahir'];
        if ($tahun_lahir !== null && $lahirOrtu !== null && (int) $lahirOrtu >= $tahun_lahir) {
            $errors[] = "Tahun lahir $label (" . (int) $lahirOrtu . ') harus lebih awal dari tahun lahir anaknya';
        }
    }

    // Saat mengedit: perubahan tahun lahir tidak boleh membuat anaknya lahir lebih awal dari orang tuanya
    if ($id > 0 && empty($errors) && $tahun_lahir !== null) {
        $stmt = $pdo->prepare('SELECT nama_lengkap, tahun_lahir FROM orang WHERE (id_ayah = ? OR id_ibu = ?) AND tahun_lahir IS NOT NULL AND tahun_lahir <= ?');
        $stmt->execute([$id, $id, $tahun_lahir]);
        $anakTuaan = $stmt->fetch();
        if ($anakTuaan) {
            $errors[] = 'Tahun lahir tidak masuk akal: anaknya, ' . $anakTuaan['nama_lengkap']
                      . ', tercatat lahir tahun ' . (int) $anakTuaan['tahun_lahir'];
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

    $sebelum = $id > 0 ? snapOrang($pdo, $id) : null;
    try {
        if ($id > 0) {
            $stmt = $pdo->prepare('SELECT foto FROM orang WHERE id = ?');
            $stmt->execute([$id]);
            $fotoLama = $stmt->fetchColumn() ?: null;

            // Berkas foto lama sengaja TIDAK dihapus di sini agar perubahan ini bisa diurungkan.
            $foto = $fotoLama;
            if ($fotoBaru !== null) {
                $foto = $fotoBaru;
            } elseif ($hapus_foto && $fotoLama) {
                $foto = null;
            }

            $pdo->prepare(
                'UPDATE orang SET
                    nama_lengkap = ?, nama_panggilan = ?, tahun_lahir = ?, tahun_wafat = ?, masih_hidup = ?,
                    gelar_depan = ?, gelar_belakang = ?, alamat = ?, id_ayah = ?, id_ibu = ?,
                    hubungan_ayah = ?, hubungan_ibu = ?,
                    foto = ?, catatan = ?, anak_ke = ?, jenis_kelamin = ?,
                    bulan_lahir = ?, hari_lahir = ?, tempat_lahir = ?, lahir_kira = ?,
                    bulan_wafat = ?, hari_wafat = ?, tempat_wafat = ?, wafat_kira = ?
                 WHERE id = ?'
            )->execute([
                $nama_lengkap, $nama_panggilan ?: null, $tahun_lahir, $tahun_wafat, $masih_hidup,
                $gelar_depan ?: null, $gelar_belakang ?: null, $alamat ?: null, $id_ayah, $id_ibu,
                $hub_ayah, $hub_ibu,
                $foto, $catatan ?: null, $anak_ke, $jenis_kelamin,
                $bulan_lahir, $hari_lahir, $tempat_lahir ?: null, $lahir_kira,
                $bulan_wafat, $hari_wafat, $tempat_wafat ?: null, $wafat_kira, $id,
            ]);
            $savedId = $id;
            $message = 'Data berhasil diperbarui';
        } else {
            $pdo->prepare(
                'INSERT INTO orang
                    (nama_lengkap, nama_panggilan, tahun_lahir, tahun_wafat, masih_hidup,
                     gelar_depan, gelar_belakang, alamat, id_ayah, id_ibu, hubungan_ayah, hubungan_ibu,
                     foto, catatan, anak_ke, jenis_kelamin,
                     bulan_lahir, hari_lahir, tempat_lahir, lahir_kira, bulan_wafat, hari_wafat, tempat_wafat, wafat_kira, id_dokumen)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $nama_lengkap, $nama_panggilan ?: null, $tahun_lahir, $tahun_wafat, $masih_hidup,
                $gelar_depan ?: null, $gelar_belakang ?: null, $alamat ?: null, $id_ayah, $id_ibu, $hub_ayah, $hub_ibu,
                $fotoBaru, $catatan ?: null, $anak_ke, $jenis_kelamin,
                $bulan_lahir, $hari_lahir, $tempat_lahir ?: null, $lahir_kira,
                $bulan_wafat, $hari_wafat, $tempat_wafat ?: null, $wafat_kira, docId(),
            ]);
            $savedId = (int) $pdo->lastInsertId();
            $message = 'Data berhasil ditambahkan';
        }
    } catch (Throwable $e) {
        safeUnlink($fotoBaru); // jangan tinggalkan file yatim jika database gagal
        throw $e;
    }

    $sesudah = snapOrang($pdo, $savedId);
    if ($id === 0) {
        auditLog($pdo, 'tambah', 'orang', $savedId, 'Menambah ' . $nama_lengkap, null, $sesudah);
    } elseif (!sameSnap($sebelum, $sesudah)) {
        auditLog($pdo, 'ubah', 'orang', $savedId, 'Mengubah data ' . $nama_lengkap, $sebelum, $sesudah);
    }

    jsonResponse(['success' => true, 'message' => $message, 'id' => $savedId]);
}

/**
 * Tautkan (atau lepaskan) ayah/ibu seseorang tanpa mengubah data lainnya.
 * POST: id (anak), role ('ayah' | 'ibu'), parent_id (kosong = lepaskan), hubungan ('kandung'|'angkat'|'tiri')
 */
function setParent(): void
{
    $pdo  = db();
    $id   = (int) ($_POST['id'] ?? 0);
    $role = (string) ($_POST['role'] ?? '');
    $pid  = (int) ($_POST['parent_id'] ?? 0);
    $hub  = (string) ($_POST['hubungan'] ?? 'kandung');
    if (!in_array($hub, ['kandung', 'angkat', 'tiri'], true)) {
        $hub = 'kandung';
    }

    if (!in_array($role, ['ayah', 'ibu'], true)) {
        fail('Peran orang tua tidak valid');
    }

    $people = [];
    $stPeople = $pdo->prepare('SELECT id, nama_lengkap, jenis_kelamin, tahun_lahir, id_ayah, id_ibu FROM orang WHERE id_dokumen = ?');
    $stPeople->execute([docId()]); // hanya dokumen aktif: orang dari dokumen lain tidak dapat dipilih maupun diubah
    foreach ($stPeople as $r) {
        $people[(int) $r['id']] = $r;
    }
    if (!isset($people[$id])) {
        fail('Data tidak ditemukan', 404);
    }

    if ($pid > 0) {
        $label    = $role === 'ayah' ? 'Ayah' : 'Ibu';
        $slotLain = $role === 'ayah' ? 'id_ibu' : 'id_ayah';

        if (!isset($people[$pid])) {
            fail("Data $label yang dipilih tidak ditemukan");
        }
        if ($pid === $id) {
            fail("Seseorang tidak boleh menjadi $label dari dirinya sendiri");
        }
        if (in_array($pid, descendantIds($people, $id), true)) {
            fail($label . ' yang dipilih (' . $people[$pid]['nama_lengkap'] . ') adalah keturunan orang ini sendiri');
        }
        if ($people[$id][$slotLain] !== null && (int) $people[$id][$slotLain] === $pid) {
            fail('Ayah dan ibu tidak boleh orang yang sama');
        }
        $lahirOrtu = $people[$pid]['tahun_lahir'];
        $lahirAnak = $people[$id]['tahun_lahir'];
        if ($lahirOrtu !== null && $lahirAnak !== null && (int) $lahirOrtu >= (int) $lahirAnak) {
            fail("Tahun lahir $label (" . (int) $lahirOrtu . ') harus lebih awal dari tahun lahir anaknya (' . (int) $lahirAnak . ')');
        }
    }

    $sebelum = snapOrang($pdo, $id);
    $kolom   = $role === 'ayah' ? 'id_ayah' : 'id_ibu';          // daftar putih, bukan input pengguna
    $kolomH  = $role === 'ayah' ? 'hubungan_ayah' : 'hubungan_ibu';
    $pdo->prepare("UPDATE orang SET $kolom = ?, $kolomH = ? WHERE id = ?")
        ->execute([$pid > 0 ? $pid : null, $pid > 0 ? $hub : 'kandung', $id]);

    $sesudah = snapOrang($pdo, $id);
    if (!sameSnap($sebelum, $sesudah)) {
        $nama    = $people[$id]['nama_lengkap'];
        $ringkas = $pid > 0
            ? 'Menautkan ' . $people[$pid]['nama_lengkap'] . ' sebagai ' . $role . ' dari ' . $nama
            : 'Melepas ' . $role . ' dari ' . $nama;
        auditLog($pdo, 'ubah', 'orang', $id, $ringkas, $sebelum, $sesudah);
    }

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

    if (!defined('FG_SELFTEST') && !is_uploaded_file($file['tmp_name'])) {
        return [null, 'Upload foto gagal. Silakan coba lagi'];
    }
    if (!is_dir(UPLOAD_DIR)) {
        @mkdir(UPLOAD_DIR, 0755, true);
    }
    if (!is_writable(UPLOAD_DIR)) {
        return [null, 'Folder "uploads" tidak dapat ditulis oleh server. Periksa hak akses folder tersebut'];
    }

    // Foto tidak disalin apa adanya: metadata (termasuk lokasi GPS) dibuang dan ukurannya dirapikan.
    $nama  = 'foto_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    $error = imageSanitizeUpload($file['tmp_name'], $mime, UPLOAD_DIR . $nama);
    if ($error !== null) {
        safeUnlink($nama);
        return [null, $error];
    }
    @chmod(UPLOAD_DIR . $nama, 0644);
    return [$nama, null];
}

/**
 * Hapus orang. Relasi dibersihkan secara eksplisit (anak dilepas dari orang tua,
 * pernikahan terkait dihapus). Snapshot lengkap dicatat di riwayat sehingga bisa diurungkan;
 * berkas foto tidak dihapus (pembersihan dilakukan lewat menu Riwayat).
 */
function deleteOrang(): void
{
    $pdo = db();
    $id  = (int) ($_POST['id'] ?? 0);
    docAssertOrang($pdo, $id);

    $snap = snapDeleteOrang($pdo, $id);
    if ($snap['orang'] === null) {
        fail('Data tidak ditemukan', 404);
    }
    $nama = $snap['orang']['nama_lengkap'];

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

    auditLog($pdo, 'hapus', 'orang', $id, 'Menghapus ' . $nama, $snap, null);
    jsonResponse(['success' => true, 'message' => 'Data berhasil dihapus']);
}
