<?php
/**
 * audit.php — Riwayat perubahan dan fitur Urungkan.
 *
 * Setiap perubahan data dicatat dengan "snapshot" sebelum & sesudah. Urungkan bersifat konservatif:
 * hanya dijalankan bila data saat ini MASIH SAMA dengan keadaan setelah perubahan itu (tidak ada perubahan
 * yang lebih baru), sehingga tidak pernah menimpa pekerjaan orang lain.
 * Perubahan yang dibuat dalam satu aksi pengguna (mis. tambah orang + tautkan + catat pernikahan) berbagi
 * satu "kelompok" dan diurungkan bersamaan.
 */

const FG_ORANG_COLS = [
    'nama_lengkap', 'nama_panggilan', 'tahun_lahir', 'tahun_wafat', 'masih_hidup', 'gelar_depan', 'gelar_belakang',
    'alamat', 'id_ayah', 'id_ibu', 'hubungan_ayah', 'hubungan_ibu', 'foto', 'catatan', 'anak_ke', 'jenis_kelamin',
    // skema v5 (tanggal & tempat). Riwayat yang dicatat sebelum v5 tidak memiliki kolom ini.
    'bulan_lahir', 'hari_lahir', 'tempat_lahir', 'lahir_kira', 'bulan_wafat', 'hari_wafat', 'tempat_wafat', 'wafat_kira',
];
const FG_ORANG_COLS_V5 = ['bulan_lahir', 'hari_lahir', 'tempat_lahir', 'lahir_kira', 'bulan_wafat', 'hari_wafat', 'tempat_wafat', 'wafat_kira'];
/** Nilai kolom bila tidak ada di snapshot lama (selain yang tercantum: null). */
const FG_ORANG_COL_DEFAULTS = ['lahir_kira' => '0', 'wafat_kira' => '0'];
const FG_NIKAH_COLS = ['id_suami', 'id_istri', 'tahun_menikah', 'catatan', 'status', 'tahun_cerai'];

/** Potong teks dengan aman untuk UTF-8. */
function cutText(string $s, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $max, 'UTF-8');
    }
    return substr($s, 0, $max);
}

/** Snapshot satu baris (semua nilai berupa string atau null agar perbandingan stabil). */
function snapRow(PDO $pdo, string $table, array $cols, int $id): ?array
{
    $st = $pdo->prepare('SELECT ' . implode(', ', $cols) . ' FROM ' . $table . ' WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $out = [];
    foreach ($cols as $c) {
        $out[$c] = ($row[$c] === null) ? null : (string) $row[$c];
    }
    return $out;
}

function snapOrang(PDO $pdo, int $id): ?array
{
    return snapRow($pdo, 'orang', FG_ORANG_COLS, $id);
}

function snapPernikahan(PDO $pdo, int $id): ?array
{
    return snapRow($pdo, 'pernikahan', FG_NIKAH_COLS, $id);
}

/** Snapshot lengkap sebelum menghapus orang: barisnya + relasi yang ikut terlepas. */
function snapDeleteOrang(PDO $pdo, int $id): array
{
    $anakAyah = [];
    $st = $pdo->prepare('SELECT id FROM orang WHERE id_ayah = ?');
    $st->execute([$id]);
    foreach ($st->fetchAll() as $r) {
        $anakAyah[] = (int) $r['id'];
    }
    $anakIbu = [];
    $st = $pdo->prepare('SELECT id FROM orang WHERE id_ibu = ?');
    $st->execute([$id]);
    foreach ($st->fetchAll() as $r) {
        $anakIbu[] = (int) $r['id'];
    }
    $nikah = [];
    $st = $pdo->prepare('SELECT id FROM pernikahan WHERE id_suami = ? OR id_istri = ?');
    $st->execute([$id, $id]);
    foreach ($st->fetchAll() as $r) {
        $snap = snapPernikahan($pdo, (int) $r['id']);
        if ($snap !== null) {
            $snap['id'] = (string) $r['id'];
            $nikah[] = $snap;
        }
    }
    return ['orang' => snapOrang($pdo, $id), 'anak_ayah' => $anakAyah, 'anak_ibu' => $anakIbu, 'pernikahan' => $nikah];
}

/**
 * Dua snapshot sama? Kolom yang tidak ada di salah satunya (snapshot dari sebelum kolom itu ditambahkan)
 * dianggap bernilai bawaannya, sehingga riwayat lama tetap dapat diurungkan setelah pembaruan skema.
 */
function sameSnap($a, $b): bool
{
    if ($a === $b) {
        return true;
    }
    if (!is_array($a) || !is_array($b)) {
        return false;
    }
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
        $def = FG_ORANG_COL_DEFAULTS[$k] ?? null;
        $va  = array_key_exists($k, $a) ? $a[$k] : $def;
        $vb  = array_key_exists($k, $b) ? $b[$k] : $def;
        if ($va !== $vb) {
            return false;
        }
    }
    return true;
}

/** Nilai satu kolom dari snapshot (bawaan bila snapshot lama belum memiliki kolom itu). */
function snapValue(array $snap, string $col)
{
    return array_key_exists($col, $snap) ? $snap[$col] : (FG_ORANG_COL_DEFAULTS[$col] ?? null);
}

/** Hash snapshot cocok dengan hash yang tersimpan, termasuk hash yang dibuat sebelum kolom v5 ada. */
function rowHashMatches(?array $snap, string $stored): bool
{
    if ($snap === null) {
        return false;
    }
    if (rowHash($snap) === $stored) {
        return true;
    }
    $legacy = $snap;
    foreach (FG_ORANG_COLS_V5 as $c) {
        if (!array_key_exists($c, $legacy)) {
            continue;
        }
        if ($legacy[$c] !== (FG_ORANG_COL_DEFAULTS[$c] ?? null)) {
            return false; // kolom baru sudah diisi: memang berubah sejak impor
        }
        unset($legacy[$c]);
    }
    return rowHash($legacy) === $stored;
}

function rowHash(?array $snap): string
{
    return md5((string) json_encode($snap));
}

/* ------------------------------------------------------------------ */
/* Pencatatan                                                           */
/* ------------------------------------------------------------------ */

/** Id kelompok untuk satu aksi pengguna. Klien boleh mengirim X-Batch-Id agar beberapa request satu kelompok. */
function auditBatchId(): string
{
    if (empty($GLOBALS['fg_batch'])) {
        $h = preg_replace('/[^A-Za-z0-9-]/', '', (string) ($_SERVER['HTTP_X_BATCH_ID'] ?? ''));
        $GLOBALS['fg_batch'] = ($h !== '' && strlen($h) <= 40) ? $h : bin2hex(random_bytes(8));
    }
    return $GLOBALS['fg_batch'];
}

function auditResetBatch(): void
{
    $GLOBALS['fg_batch'] = null;
}

function auditLog(PDO $pdo, string $aksi, string $entitas, ?int $idEntitas, string $ringkasan, $sebelum, $sesudah): void
{
    $user  = currentUser();
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $pdo->prepare(
        'INSERT INTO riwayat (id_dokumen, kelompok, pengguna, aksi, entitas, id_entitas, ringkasan, sebelum, sesudah) VALUES (?,?,?,?,?,?,?,?,?)'
    )->execute([
        $aksi === 'akun' ? null : (docCurrent()['id'] ?? null), // tindakan akun berlaku untuk seluruh aplikasi
        auditBatchId(),
        $user ? cutText($user['username'], 50) : null,
        $aksi,
        $entitas,
        $idEntitas,
        cutText($ringkasan, 255),
        $sebelum === null ? null : json_encode($sebelum, $flags),
        $sesudah === null ? null : json_encode($sesudah, $flags),
    ]);
}

/* ------------------------------------------------------------------ */
/* Urungkan                                                             */
/* ------------------------------------------------------------------ */

function orangPunyaRelasi(PDO $pdo, int $id): bool
{
    $st = $pdo->prepare('SELECT (SELECT COUNT(*) FROM orang WHERE id_ayah = ? OR id_ibu = ?) + (SELECT COUNT(*) FROM pernikahan WHERE id_suami = ? OR id_istri = ?)');
    $st->execute([$id, $id, $id, $id]);
    return (int) $st->fetchColumn() > 0;
}

function orangAda(PDO $pdo, $id): bool
{
    if ($id === null || $id === '') {
        return false;
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM orang WHERE id = ?');
    $st->execute([(int) $id]);
    return (int) $st->fetchColumn() > 0;
}

/** Pulihkan kolom orang dari snapshot; referensi ke orang yang sudah tidak ada dikosongkan (dengan peringatan). */
function restoreOrangCols(PDO $pdo, int $id, array $snap, array &$warn): void
{
    foreach (['id_ayah', 'id_ibu'] as $slot) {
        if ($snap[$slot] !== null && !orangAda($pdo, $snap[$slot])) {
            $snap[$slot] = null;
            $warn[] = 'Salah satu orang tua yang tercatat sudah tidak ada, sehingga tautannya dikosongkan.';
        }
    }
    $sets = [];
    $vals = [];
    foreach (FG_ORANG_COLS as $c) {
        $sets[] = $c . ' = ?';
        $vals[] = snapValue($snap, $c);
    }
    $vals[] = $id;
    $pdo->prepare('UPDATE orang SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
}

function restoreNikahRow(PDO $pdo, int $id, array $snap, bool $insert): void
{
    if ($insert) {
        $pdo->prepare('INSERT INTO pernikahan (id, id_dokumen, id_suami, id_istri, tahun_menikah, catatan, status, tahun_cerai) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$id, docId(), $snap['id_suami'], $snap['id_istri'], $snap['tahun_menikah'], $snap['catatan'], $snap['status'], $snap['tahun_cerai']]);
        return;
    }
    $pdo->prepare('UPDATE pernikahan SET id_suami = ?, id_istri = ?, tahun_menikah = ?, catatan = ?, status = ?, tahun_cerai = ? WHERE id = ?')
        ->execute([$snap['id_suami'], $snap['id_istri'], $snap['tahun_menikah'], $snap['catatan'], $snap['status'], $snap['tahun_cerai'], $id]);
}

function nikahPairExists(PDO $pdo, $a, $b, int $exceptId = 0): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM pernikahan WHERE ((id_suami = ? AND id_istri = ?) OR (id_suami = ? AND id_istri = ?)) AND id <> ?');
    $st->execute([$a, $b, $b, $a, $exceptId]);
    return (int) $st->fetchColumn() > 0;
}

/** Urungkan satu catatan riwayat. Melempar RuntimeException bila tidak aman. Mengembalikan daftar peringatan. */
function undoEntry(PDO $pdo, array $e): array
{
    $warn    = [];
    $sebelum = ($e['sebelum'] !== null) ? json_decode($e['sebelum'], true) : null;
    $sesudah = ($e['sesudah'] !== null) ? json_decode($e['sesudah'], true) : null;
    $id      = (int) $e['id_entitas'];
    $key     = $e['entitas'] . ':' . $e['aksi'];

    switch ($key) {
        case 'orang:tambah':
            $now = snapOrang($pdo, $id);
            if ($now === null) {
                throw new RuntimeException('Orang ini sudah tidak ada.');
            }
            if (!sameSnap($now, $sesudah)) {
                throw new RuntimeException('Data orang ini sudah diubah setelah ditambahkan. Urungkan perubahan yang lebih baru terlebih dahulu.');
            }
            if (orangPunyaRelasi($pdo, $id)) {
                throw new RuntimeException('Orang ini sudah terhubung dengan anggota lain. Lepaskan relasinya terlebih dahulu.');
            }
            $pdo->prepare('DELETE FROM orang WHERE id = ?')->execute([$id]);
            break;

        case 'orang:ubah':
            $now = snapOrang($pdo, $id);
            if ($now === null) {
                throw new RuntimeException('Orang ini sudah tidak ada.');
            }
            if (!sameSnap($now, $sesudah)) {
                throw new RuntimeException('Data ini sudah berubah lagi setelahnya. Urungkan perubahan yang lebih baru terlebih dahulu.');
            }
            restoreOrangCols($pdo, $id, $sebelum, $warn);
            break;

        case 'orang:hapus':
            if (snapOrang($pdo, $id) !== null) {
                throw new RuntimeException('Orang dengan id ini sudah ada kembali.');
            }
            $o = $sebelum['orang'];
            foreach (['id_ayah', 'id_ibu'] as $slot) {
                if ($o[$slot] !== null && !orangAda($pdo, $o[$slot])) {
                    $o[$slot] = null;
                    $warn[] = 'Salah satu orang tua yang tercatat sudah tidak ada, sehingga tautannya dikosongkan.';
                }
            }
            $cols = array_merge(['id', 'id_dokumen'], FG_ORANG_COLS);
            $vals = [$id, docId()]; // riwayat.php memastikan catatan ini milik dokumen aktif
            foreach (FG_ORANG_COLS as $c) {
                $vals[] = snapValue($o, $c);
            }
            $pdo->prepare('INSERT INTO orang (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute($vals);
            foreach ($sebelum['anak_ayah'] as $cid) {
                $pdo->prepare('UPDATE orang SET id_ayah = ? WHERE id = ? AND id_ayah IS NULL')->execute([$id, (int) $cid]);
            }
            foreach ($sebelum['anak_ibu'] as $cid) {
                $pdo->prepare('UPDATE orang SET id_ibu = ? WHERE id = ? AND id_ibu IS NULL')->execute([$id, (int) $cid]);
            }
            foreach ($sebelum['pernikahan'] as $m) {
                $mid = (int) $m['id'];
                $st  = $pdo->prepare('SELECT COUNT(*) FROM pernikahan WHERE id = ?');
                $st->execute([$mid]);
                if ((int) $st->fetchColumn() > 0 || !orangAda($pdo, $m['id_suami']) || !orangAda($pdo, $m['id_istri']) || nikahPairExists($pdo, $m['id_suami'], $m['id_istri'])) {
                    $warn[] = 'Satu data pernikahan tidak dapat dipulihkan karena pasangannya sudah tidak ada atau sudah tercatat lagi.';
                    continue;
                }
                restoreNikahRow($pdo, $mid, $m, true);
            }
            break;

        case 'pernikahan:tambah':
            $now = snapPernikahan($pdo, $id);
            if ($now === null) {
                throw new RuntimeException('Data pernikahan ini sudah tidak ada.');
            }
            if (!sameSnap($now, $sesudah)) {
                throw new RuntimeException('Data pernikahan ini sudah diubah setelah ditambahkan. Urungkan perubahan yang lebih baru terlebih dahulu.');
            }
            $pdo->prepare('DELETE FROM pernikahan WHERE id = ?')->execute([$id]);
            break;

        case 'pernikahan:ubah':
            $now = snapPernikahan($pdo, $id);
            if ($now === null) {
                throw new RuntimeException('Data pernikahan ini sudah tidak ada.');
            }
            if (!sameSnap($now, $sesudah)) {
                throw new RuntimeException('Data pernikahan ini sudah berubah lagi setelahnya. Urungkan perubahan yang lebih baru terlebih dahulu.');
            }
            restoreNikahRow($pdo, $id, $sebelum, false);
            break;

        case 'pernikahan:hapus':
            if (snapPernikahan($pdo, $id) !== null) {
                throw new RuntimeException('Data pernikahan dengan id ini sudah ada kembali.');
            }
            if (!orangAda($pdo, $sebelum['id_suami']) || !orangAda($pdo, $sebelum['id_istri'])) {
                throw new RuntimeException('Salah satu pasangan sudah tidak ada, sehingga pernikahan ini tidak dapat dipulihkan.');
            }
            if (nikahPairExists($pdo, $sebelum['id_suami'], $sebelum['id_istri'])) {
                throw new RuntimeException('Pasangan ini sudah tercatat menikah lagi.');
            }
            restoreNikahRow($pdo, $id, $sebelum, true);
            break;

        case 'sistem:impor':
            if (!is_array($sesudah) || ($sesudah['mode'] ?? '') !== 'tambah') {
                throw new RuntimeException('Impor jenis ini tidak dapat diurungkan. Pulihkan dari berkas cadangan di folder backups/.');
            }
            undoImportAdd($pdo, $sesudah);
            break;

        default:
            throw new RuntimeException('Jenis perubahan ini tidak dapat diurungkan.');
    }
    return $warn;
}

/** Urungkan impor mode "tambah": hapus hanya yang dibuat impor, selama belum diubah dan belum dipakai pihak lain. */
function undoImportAdd(PDO $pdo, array $after): void
{
    $orangPairs = isset($after['orang']) && is_array($after['orang']) ? $after['orang'] : [];
    $nikahPairs = isset($after['pernikahan']) && is_array($after['pernikahan']) ? $after['pernikahan'] : [];
    $orangIds = array_map(function ($p) {
        return (int) $p[0];
    }, $orangPairs);
    $nikahIds = array_map(function ($p) {
        return (int) $p[0];
    }, $nikahPairs);

    foreach ($nikahPairs as $pair) {
        $snap = snapPernikahan($pdo, (int) $pair[0]);
        if (!rowHashMatches($snap, (string) $pair[1])) {
            throw new RuntimeException('Data hasil impor sudah diubah atau dihapus, sehingga impor tidak dapat diurungkan dengan aman.');
        }
    }
    foreach ($orangPairs as $pair) {
        $snap = snapOrang($pdo, (int) $pair[0]);
        if (!rowHashMatches($snap, (string) $pair[1])) {
            throw new RuntimeException('Data hasil impor sudah diubah atau dihapus, sehingga impor tidak dapat diurungkan dengan aman.');
        }
    }
    if ($orangIds) {
        $in = implode(',', array_fill(0, count($orangIds), '?'));
        // anggota di luar hasil impor yang menjadikan orang impor sebagai orang tua
        $st = $pdo->prepare('SELECT COUNT(*) FROM orang WHERE (id_ayah IN (' . $in . ') OR id_ibu IN (' . $in . ')) AND id NOT IN (' . $in . ')');
        $st->execute(array_merge($orangIds, $orangIds, $orangIds));
        if ((int) $st->fetchColumn() > 0) {
            throw new RuntimeException('Ada anggota lain yang sudah dihubungkan ke orang hasil impor. Lepaskan hubungan itu terlebih dahulu.');
        }
        $params = array_merge($orangIds, $orangIds);
        $notIn  = $nikahIds ? ' AND id NOT IN (' . implode(',', array_fill(0, count($nikahIds), '?')) . ')' : '';
        $st = $pdo->prepare('SELECT COUNT(*) FROM pernikahan WHERE (id_suami IN (' . $in . ') OR id_istri IN (' . $in . '))' . $notIn);
        $st->execute(array_merge($params, $nikahIds));
        if ((int) $st->fetchColumn() > 0) {
            throw new RuntimeException('Ada pernikahan lain yang melibatkan orang hasil impor. Hapus pernikahan itu terlebih dahulu.');
        }
    }
    foreach ($nikahIds as $mid) {
        $pdo->prepare('DELETE FROM pernikahan WHERE id = ?')->execute([$mid]);
    }
    foreach ($orangIds as $oid) {
        $pdo->prepare('UPDATE orang SET id_ayah = NULL, id_ibu = NULL WHERE id = ?')->execute([$oid]);
    }
    foreach ($orangIds as $oid) {
        $pdo->prepare('DELETE FROM orang WHERE id = ?')->execute([$oid]);
    }
}

/**
 * Urungkan beberapa catatan sekaligus (terbaru lebih dulu) dalam SATU transaksi:
 * jika salah satu tidak aman, tidak ada yang berubah. Mengembalikan daftar peringatan.
 */
function auditUndo(PDO $pdo, array $ids): array
{
    $ids = array_map('intval', $ids);
    rsort($ids);
    if (!$ids) {
        throw new RuntimeException('Tidak ada perubahan yang dapat diurungkan.');
    }
    $warnings = [];
    $names    = [];
    $pdo->beginTransaction();
    try {
        $sel  = $pdo->prepare('SELECT * FROM riwayat WHERE id = ?');
        $mark = $pdo->prepare('UPDATE riwayat SET diurungkan = 1 WHERE id = ?');
        foreach ($ids as $rid) {
            $sel->execute([$rid]);
            $e = $sel->fetch();
            if (!$e) {
                throw new RuntimeException('Catatan riwayat tidak ditemukan.');
            }
            if ((int) $e['diurungkan'] !== 0) {
                throw new RuntimeException('Perubahan ini sudah diurungkan atau sudah kedaluwarsa.');
            }
            if ($e['aksi'] === 'urungkan') {
                throw new RuntimeException('Pengurungan tidak dapat diurungkan lagi.');
            }
            $warnings = array_merge($warnings, undoEntry($pdo, $e));
            $mark->execute([(int) $e['id']]);
            $names[] = $e['ringkasan'];
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
    auditLog($pdo, 'urungkan', 'sistem', null, 'Mengurungkan: ' . implode('; ', $names), null, null);
    return array_values(array_unique($warnings));
}

/** Hapus berkas foto yang tidak lagi dipakai orang mana pun maupun riwayat mana pun. Mengembalikan jumlah berkas. */
function cleanupOrphanPhotos(PDO $pdo): int
{
    $used = [];
    foreach ($pdo->query('SELECT foto FROM orang WHERE foto IS NOT NULL') as $r) {
        $used[$r['foto']] = true;
    }
    foreach ($pdo->query('SELECT sebelum, sesudah FROM riwayat') as $r) {
        foreach (['sebelum', 'sesudah'] as $k) {
            if (!empty($r[$k]) && preg_match_all('/"foto":"([A-Za-z0-9._-]+)"/', $r[$k], $m)) {
                foreach ($m[1] as $f) {
                    $used[$f] = true;
                }
            }
        }
    }
    $dir     = rtrim(UPLOAD_DIR, '/\\') . DIRECTORY_SEPARATOR;
    $removed = 0;
    if (!is_dir($dir)) {
        return 0;
    }
    foreach (scandir($dir) as $f) {
        if (preg_match('/^foto_[a-f0-9]+\.(jpg|png|webp)$/', $f) && !isset($used[$f])) {
            if (@unlink($dir . $f)) {
                $removed++;
            }
        }
    }
    return $removed;
}
