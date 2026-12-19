<?php
/**
 * dokumen.php — Beberapa silsilah terpisah ("dokumen") dalam satu aplikasi.
 *
 * Setiap orang, pernikahan, dan catatan riwayat milik tepat satu dokumen. Hak akses:
 *   pemilik  : semua (ubah data, ubah nama, bagikan, hapus dokumen)
 *   editor   : membaca, mengubah data, mengekspor, mengimpor (dibagikan oleh pemilik)
 *   pembaca  : membaca dan mengekspor saja
 * Dokumen tanpa pemilik (mis. dari data lama tanpa akun) dikelola oleh pengelola akun.
 * Pengunjung yang belum masuk tidak dapat membuka dokumen apa pun.
 *
 * Dokumen yang dipakai untuk satu request dipilih dari parameter "dok" (GET/POST); bila tidak ada,
 * dokumen terakhir yang dibuka di sesi ini, lalu dokumen pertama yang dapat diakses.
 */

const FG_PERAN_LABEL = ['pemilik' => 'Pemilik', 'editor' => 'Editor', 'pembaca' => 'Pembaca'];

/** Peran pengguna pada dokumen: 'pemilik' | 'editor' | 'pembaca' | null (tanpa akses). */
function docRole(PDO $pdo, int $docId, array $user): ?string
{
    $st = $pdo->prepare('SELECT d.id_pemilik, a.peran FROM dokumen d
        LEFT JOIN dokumen_akses a ON a.id_dokumen = d.id AND a.id_pengguna = ? WHERE d.id = ?');
    $st->execute([$user['id'], $docId]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    if ($r['id_pemilik'] !== null && (int) $r['id_pemilik'] === $user['id']) {
        return 'pemilik';
    }
    if ($r['id_pemilik'] === null && !empty($user['pengelola'])) {
        return 'pemilik';
    }
    return $r['peran'] ?: null;
}

/** Semua dokumen yang dapat diakses pengguna, beserta peran dan ringkasan isinya. */
function docListFor(PDO $pdo, array $user): array
{
    $st = $pdo->prepare('SELECT d.id, d.nama, d.deskripsi, d.id_pemilik, d.created_at, d.updated_at, a.peran, p.username AS pemilik,
            (SELECT COUNT(*) FROM orang o WHERE o.id_dokumen = d.id) AS jumlah_orang
        FROM dokumen d
        LEFT JOIN dokumen_akses a ON a.id_dokumen = d.id AND a.id_pengguna = ?
        LEFT JOIN pengguna p ON p.id = d.id_pemilik
        WHERE d.id_pemilik = ? OR a.id_pengguna IS NOT NULL OR (d.id_pemilik IS NULL AND ? = 1)
        ORDER BY d.nama ASC, d.id ASC');
    $st->execute([$user['id'], $user['id'], empty($user['pengelola']) ? 0 : 1]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $peran = ($r['id_pemilik'] !== null && (int) $r['id_pemilik'] === $user['id']) || $r['id_pemilik'] === null
            ? 'pemilik' : $r['peran'];
        $out[] = [
            'id'           => (int) $r['id'],
            'nama'         => $r['nama'],
            'deskripsi'    => $r['deskripsi'],
            'pemilik'      => $r['pemilik'],
            'peran'        => $peran,
            'jumlah_orang' => (int) $r['jumlah_orang'],
            'dibuat'       => $r['created_at'],
            'diubah'       => $r['updated_at'],
        ];
    }
    return $out;
}

/** Dokumen aktif request ini (setelah docResolve), atau null. */
function docCurrent(): ?array
{
    return $GLOBALS['fg_doc'] ?? null;
}

/** ID dokumen aktif. Melempar galat pemrograman bila belum dipilih. */
function docId(): int
{
    $d = docCurrent();
    if ($d === null) {
        throw new LogicException('Dokumen belum dipilih untuk request ini (panggil requireDocRead/requireDocWrite).');
    }
    return (int) $d['id'];
}

/** Lupakan dokumen aktif (dipakai selftest yang mensimulasikan banyak request dalam satu proses). */
function docForget(): void
{
    unset($GLOBALS['fg_doc']);
}

/**
 * Tentukan dokumen untuk request ini dan pastikan pengguna boleh melakukan $need ('baca' | 'ubah' | 'kelola').
 */
function docResolve(string $need = 'baca'): array
{
    $user = currentUser();
    if ($user === null) {
        fail('Silakan masuk terlebih dahulu.', 401, ['code' => 'auth']);
    }
    $pdo = db();
    $raw = $_GET['dok'] ?? ($_POST['dok'] ?? null);
    $explicit = $raw !== null && $raw !== '';
    $id = $explicit ? (int) $raw : (int) ($_SESSION['dok'] ?? 0);

    $role = $id > 0 ? docRole($pdo, $id, $user) : null;
    if ($role === null) {
        if ($explicit) {
            unset($_SESSION['dok']);
            fail('Dokumen tidak ditemukan, atau Anda tidak memiliki akses ke dokumen ini.', 404, ['code' => 'dokumen']);
        }
        $list = docListFor($pdo, $user);
        if (!$list) {
            fail('Anda belum memiliki dokumen. Buat dokumen baru terlebih dahulu.', 409, ['code' => 'no_dokumen']);
        }
        $id   = $list[0]['id'];
        $role = $list[0]['peran'];
    }

    $allowed = ['baca' => ['pemilik', 'editor', 'pembaca'], 'ubah' => ['pemilik', 'editor'], 'kelola' => ['pemilik']];
    if (!in_array($role, $allowed[$need] ?? [], true)) {
        $pesan = $need === 'kelola'
            ? 'Hanya pemilik dokumen yang dapat melakukan ini.'
            : 'Anda hanya dapat membaca dokumen ini (peran: pembaca).';
        fail($pesan, 403, ['code' => 'peran']);
    }

    $st = $pdo->prepare('SELECT id, nama, deskripsi, id_pemilik FROM dokumen WHERE id = ?');
    $st->execute([$id]);
    $doc          = $st->fetch();
    $doc['id']    = (int) $doc['id'];
    $doc['peran'] = $role;
    $_SESSION['dok']   = $doc['id'];
    $GLOBALS['fg_doc'] = $doc;
    return $doc;
}

/** Endpoint data yang hanya membaca: wajib masuk + punya akses ke dokumen. */
function requireDocRead(): array
{
    return docResolve('baca');
}

/** Endpoint data yang mengubah: POST + masuk + token CSRF + peran pemilik/editor. */
function requireDocWrite(): array
{
    requirePost();
    requireLogin();
    verifyCsrf();
    return docResolve('ubah');
}

/**
 * Pastikan semua id orang (yang tidak null) ada di dokumen aktif. Mencegah menautkan atau mengubah orang
 * dari dokumen lain dengan menebak id-nya.
 */
function docAssertOrang(PDO $pdo, ...$ids): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) {
        return $v > 0;
    })));
    if (!$ids) {
        return;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT COUNT(*) FROM orang WHERE id_dokumen = ? AND id IN ($in)");
    $st->execute(array_merge([docId()], $ids));
    if ((int) $st->fetchColumn() !== count($ids)) {
        fail('Data anggota tidak ditemukan di dokumen ini.', 404);
    }
}

/** Pastikan pernikahan ada di dokumen aktif. */
function docAssertPernikahan(PDO $pdo, int $id): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM pernikahan WHERE id = ? AND id_dokumen = ?');
    $st->execute([$id, docId()]);
    if ((int) $st->fetchColumn() === 0) {
        fail('Data pernikahan tidak ditemukan di dokumen ini.', 404);
    }
}

/** Potongan nama berkas dari nama dokumen: huruf kecil, angka, strip (mis. "keluarga-besar-wijaya"). */
function docSlug(string $nama): string
{
    $s = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nama) : $nama;
    $s = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $s));
    $s = trim($s, '-');
    return $s !== '' ? substr($s, 0, 60) : 'dokumen';
}

/** Nama dokumen yang sah (dirapikan), atau galat. */
function docCleanName(string $nama): string
{
    $nama = trim(preg_replace('/\s+/u', ' ', $nama));
    if ($nama === '') {
        fail('Nama dokumen wajib diisi.', 422, ['field' => 'nama']);
    }
    if (textLen($nama) > 120) {
        fail('Nama dokumen maksimal 120 karakter.', 422, ['field' => 'nama']);
    }
    return $nama;
}

/** Buat dokumen baru milik $ownerId. Mengembalikan id-nya. */
function docCreate(PDO $pdo, string $nama, ?string $deskripsi, ?int $ownerId): int
{
    $pdo->prepare('INSERT INTO dokumen (nama, deskripsi, id_pemilik) VALUES (?, ?, ?)')
        ->execute([$nama, $deskripsi !== null && trim($deskripsi) !== '' ? cutText(trim($deskripsi), 500) : null, $ownerId]);
    return (int) $pdo->lastInsertId();
}

/**
 * Hapus satu dokumen beserta seluruh isinya (orang, pernikahan, riwayat, akses).
 * Urutan eksplisit (bukan hanya ON DELETE CASCADE) agar tautan antar-orang di tabel yang sama terlepas dulu.
 */
function docDeleteAll(PDO $pdo, int $docId): array
{
    $foto = [];
    $st   = $pdo->prepare('SELECT foto FROM orang WHERE id_dokumen = ? AND foto IS NOT NULL');
    $st->execute([$docId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $f) {
        $foto[] = $f;
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE orang SET id_ayah = NULL, id_ibu = NULL WHERE id_dokumen = ?')->execute([$docId]);
        $pdo->prepare('DELETE FROM pernikahan WHERE id_dokumen = ?')->execute([$docId]);
        $pdo->prepare('DELETE FROM orang WHERE id_dokumen = ?')->execute([$docId]);
        $pdo->prepare('DELETE FROM riwayat WHERE id_dokumen = ?')->execute([$docId]);
        $pdo->prepare('DELETE FROM dokumen_akses WHERE id_dokumen = ?')->execute([$docId]);
        $pdo->prepare('DELETE FROM dokumen WHERE id = ?')->execute([$docId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $foto;
}
