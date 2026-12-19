<?php
/**
 * importer.php — Impor berkas cadangan JSON (format hasil ekspor FamiliaGraph).
 *
 * Server tidak mempercayai isi berkas: semua nilai divalidasi/dibersihkan ulang, id dipetakan ulang,
 * tautan yang rusak atau membentuk lingkaran keluarga dibuang, dan seluruh proses berjalan dalam satu transaksi.
 *
 *  mode "tambah" : menambahkan data dari berkas ke data yang ada. TIDAK menimpa atau menghapus apa pun.
 *                  Orang yang tampak sama (nama + tahun lahir + jenis kelamin) dapat dilewati.
 *  mode "ganti"  : mengganti SELURUH data dengan isi berkas. Cadangan otomatis dibuat lebih dulu;
 *                  jika cadangan gagal dibuat, impor dibatalkan.
 */

function importText(array $r, string $key, int $max): ?string
{
    if (!isset($r[$key]) || !is_scalar($r[$key])) {
        return null;
    }
    $v = trim((string) $r[$key]);
    return $v === '' ? null : cutText($v, $max);
}

function importYear(array $r, string $key): ?int
{
    if (!isset($r[$key]) || $r[$key] === '' || !is_numeric($r[$key])) {
        return null;
    }
    $y = (int) $r[$key];
    return ($y >= 1000 && $y <= 2100) ? $y : null;
}

function importRef(array $r, string $key): ?int
{
    if (!isset($r[$key]) || $r[$key] === '' || !is_numeric($r[$key])) {
        return null;
    }
    $v = (int) $r[$key];
    return $v > 0 ? $v : null;
}

/** Bulan/hari dari berkas (null bila kosong atau di luar rentang). */
function importSmall(array $r, string $key, int $min, int $max): ?int
{
    if (!isset($r[$key]) || $r[$key] === '' || !is_numeric($r[$key])) {
        return null;
    }
    $v = (int) $r[$key];
    return ($v >= $min && $v <= $max) ? $v : null;
}

/** Tanggal sebagian yang sah: [bulan, hari]; bagian yang tidak sah dibuang (dengan catatan). */
function importTanggal(?int $tahun, ?int $bulan, ?int $hari, string $label, string $nama, array &$notes): array
{
    if ($tahun === null) {
        return [null, null];
    }
    if ($hari !== null && ($bulan === null || !checkdate($bulan, $hari, $tahun))) {
        $notes[] = "Tanggal $label $nama dibuang karena tidak ada di kalender (tahunnya tetap disimpan).";
        $hari = null;
    }
    return [$bulan, $hari];
}

/**
 * Bila berkas berisi orang dari beberapa dokumen (cadangan seluruh database), ambil hanya dokumen $sumberDok.
 * Melempar RuntimeException berisi daftar dokumen bila belum dipilih.
 */
function importPickDocument(array $data, ?int $sumberDok): array
{
    $docs = [];
    foreach ($data['orang'] as $r) {
        if (is_array($r) && isset($r['id_dokumen']) && is_numeric($r['id_dokumen'])) {
            $docs[(int) $r['id_dokumen']] = true;
        }
    }
    if (count($docs) <= 1) {
        return $data;
    }
    if ($sumberDok === null || !isset($docs[$sumberDok])) {
        $names = [];
        foreach ($data['dokumen'] ?? [] as $d) {
            if (is_array($d) && isset($d['id'], $d['nama']) && isset($docs[(int) $d['id']])) {
                $names[] = '"' . $d['nama'] . '"';
            }
        }
        throw new RuntimeException('Berkas cadangan ini berisi ' . count($docs) . ' dokumen'
            . ($names ? ' (' . implode(', ', $names) . ')' : '') . '. Pilih satu dokumen yang akan diimpor.');
    }
    $keep = function ($r) use ($sumberDok) {
        return is_array($r) && isset($r['id_dokumen']) && (int) $r['id_dokumen'] === $sumberDok;
    };
    $data['orang']      = array_values(array_filter($data['orang'], $keep));
    $data['pernikahan'] = array_values(array_filter(is_array($data['pernikahan'] ?? null) ? $data['pernikahan'] : [], $keep));
    return $data;
}

function importBool($v): int
{
    if ($v === false || $v === 0 || $v === '0' || $v === 'false') {
        return 0;
    }
    return 1;
}

function importEnum(array $r, string $key, array $allowed, string $default): string
{
    $v = (isset($r[$key]) && is_scalar($r[$key])) ? (string) $r[$key] : $default;
    return in_array($v, $allowed, true) ? $v : $default;
}

/** Nama berkas foto yang aman (tanpa path). */
function importFoto(array $r): ?string
{
    $f = (isset($r['foto']) && is_scalar($r['foto'])) ? (string) $r['foto'] : '';
    if ($f !== '' && preg_match('/^[A-Za-z0-9._-]{1,255}$/', $f) && strpos($f, '..') === false) {
        return $f;
    }
    return null;
}

/** Putus tautan orang tua yang membentuk lingkaran (A leluhur B sekaligus B leluhur A). Mengembalikan jumlah tautan diputus. */
function importBreakCycles(array &$byId): int
{
    $cut   = 0;
    $color = [];
    $visit = function ($id) use (&$byId, &$color, &$cut, &$visit) {
        $color[$id] = 1;
        foreach (['id_ayah', 'id_ibu'] as $slot) {
            $p = $byId[$id][$slot];
            if ($p === null) {
                continue;
            }
            if (!isset($color[$p])) {
                $visit($p);
            } elseif ($color[$p] === 1) {
                $byId[$id][$slot] = null;
                $cut++;
            }
        }
        $color[$id] = 2;
    };
    foreach (array_keys($byId) as $id) {
        if (!isset($color[$id])) {
            $visit($id);
        }
    }
    return $cut;
}

/**
 * Baca & bersihkan isi berkas. Mengembalikan [daftarOrang, daftarPernikahan, catatan[]].
 * Melempar RuntimeException jika berkas tidak valid.
 */
function importParse(string $json, ?int $sumberDok = null): array
{
    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['orang']) || !is_array($data['orang'])) {
        throw new RuntimeException('Berkas bukan cadangan FamiliaGraph yang valid (bagian "orang" tidak ditemukan).');
    }
    // Cadangan seluruh database (berisi beberapa dokumen): hanya satu dokumen yang diimpor sekaligus
    $data = importPickDocument($data, $sumberDok);
    if (count($data['orang']) > 50000) {
        throw new RuntimeException('Berkas terlalu besar (lebih dari 50.000 orang).');
    }

    $notes = [];
    $byId  = [];
    foreach ($data['orang'] as $i => $r) {
        $n = (int) $i + 1;
        if (!is_array($r)) {
            throw new RuntimeException("Data orang ke-$n tidak valid.");
        }
        $oid = (isset($r['id']) && is_numeric($r['id'])) ? (int) $r['id'] : 0;
        if ($oid <= 0) {
            throw new RuntimeException("Data orang ke-$n tidak memiliki id yang valid.");
        }
        if (isset($byId[$oid])) {
            throw new RuntimeException("Id orang $oid muncul lebih dari sekali dalam berkas.");
        }
        $nama = (isset($r['nama_lengkap']) && is_scalar($r['nama_lengkap'])) ? trim((string) $r['nama_lengkap']) : '';
        if ($nama === '') {
            throw new RuntimeException("Data orang ke-$n tidak memiliki nama lengkap.");
        }
        $jk = isset($r['jenis_kelamin']) ? (string) $r['jenis_kelamin'] : '';
        if (!in_array($jk, ['L', 'P'], true)) {
            throw new RuntimeException("Jenis kelamin orang ke-$n ($nama) harus L atau P.");
        }

        $hidup = array_key_exists('masih_hidup', $r) ? importBool($r['masih_hidup']) : 1;
        $lahir = importYear($r, 'tahun_lahir');
        $wafat = $hidup ? null : importYear($r, 'tahun_wafat');
        if ($lahir !== null && $wafat !== null && $wafat < $lahir) {
            $wafat   = null;
            $notes[] = "Tahun wafat $nama dibuang karena lebih awal dari tahun lahir.";
        }
        [$bLahir, $hLahir] = importTanggal($lahir, importSmall($r, 'bulan_lahir', 1, 12), importSmall($r, 'hari_lahir', 1, 31), 'lahir', $nama, $notes);
        [$bWafat, $hWafat] = $hidup ? [null, null]
            : importTanggal($wafat, importSmall($r, 'bulan_wafat', 1, 12), importSmall($r, 'hari_wafat', 1, 31), 'wafat', $nama, $notes);
        $anakKe = (isset($r['anak_ke']) && is_numeric($r['anak_ke'])) ? (int) $r['anak_ke'] : null;
        if ($anakKe !== null && ($anakKe < 1 || $anakKe > 60)) {
            $anakKe = null;
        }

        $byId[$oid] = [
            'id'             => $oid,
            'nama_lengkap'   => cutText($nama, 150),
            'nama_panggilan' => importText($r, 'nama_panggilan', 50),
            'jenis_kelamin'  => $jk,
            'tahun_lahir'    => $lahir,
            'tahun_wafat'    => $wafat,
            'masih_hidup'    => $hidup,
            'gelar_depan'    => importText($r, 'gelar_depan', 50),
            'gelar_belakang' => importText($r, 'gelar_belakang', 50),
            'alamat'         => importText($r, 'alamat', 20000),
            'catatan'        => importText($r, 'catatan', 20000),
            'foto'           => importFoto($r),
            'anak_ke'        => $anakKe,
            'id_ayah'        => importRef($r, 'id_ayah'),
            'id_ibu'         => importRef($r, 'id_ibu'),
            'hubungan_ayah'  => importEnum($r, 'hubungan_ayah', ['kandung', 'angkat', 'tiri'], 'kandung'),
            'hubungan_ibu'   => importEnum($r, 'hubungan_ibu', ['kandung', 'angkat', 'tiri'], 'kandung'),
            'bulan_lahir'    => $bLahir,
            'hari_lahir'     => $hLahir,
            'tempat_lahir'   => importText($r, 'tempat_lahir', 150),
            'lahir_kira'     => $lahir !== null ? importBool($r['lahir_kira'] ?? 0) : 0,
            'bulan_wafat'    => $bWafat,
            'hari_wafat'     => $hWafat,
            'tempat_wafat'   => $hidup ? null : importText($r, 'tempat_wafat', 150),
            'wafat_kira'     => (!$hidup && $wafat !== null) ? importBool($r['wafat_kira'] ?? 0) : 0,
        ];
    }

    // Tautan orang tua yang rusak: merujuk orang yang tidak ada, diri sendiri, atau ayah = ibu
    $broken = 0;
    foreach ($byId as $oid => $o) {
        foreach (['id_ayah', 'id_ibu'] as $slot) {
            if ($o[$slot] !== null && ($o[$slot] === $oid || !isset($byId[$o[$slot]]))) {
                $byId[$oid][$slot] = null;
                $broken++;
            }
        }
        if ($byId[$oid]['id_ayah'] !== null && $byId[$oid]['id_ayah'] === $byId[$oid]['id_ibu']) {
            $byId[$oid]['id_ibu'] = null;
            $broken++;
        }
    }
    $broken += importBreakCycles($byId);
    foreach ($byId as $oid => $o) {
        if ($o['id_ayah'] === null) {
            $byId[$oid]['hubungan_ayah'] = 'kandung';
        }
        if ($o['id_ibu'] === null) {
            $byId[$oid]['hubungan_ibu'] = 'kandung';
        }
    }
    if ($broken > 0) {
        $notes[] = "$broken tautan orang tua dibuang karena merujuk orang yang tidak ada atau membentuk lingkaran keluarga.";
    }

    // Pernikahan
    $rawNikah = (isset($data['pernikahan']) && is_array($data['pernikahan'])) ? $data['pernikahan'] : [];
    $nikah    = [];
    $pairs    = [];
    $mids     = [];
    $skipped  = 0;
    foreach ($rawNikah as $m) {
        if (!is_array($m)) {
            $skipped++;
            continue;
        }
        $a = (isset($m['id_suami']) && is_numeric($m['id_suami'])) ? (int) $m['id_suami'] : 0;
        $b = (isset($m['id_istri']) && is_numeric($m['id_istri'])) ? (int) $m['id_istri'] : 0;
        if ($a <= 0 || $b <= 0 || $a === $b || !isset($byId[$a]) || !isset($byId[$b])) {
            $skipped++;
            continue;
        }
        $key = min($a, $b) . '-' . max($a, $b);
        if (isset($pairs[$key])) {
            $skipped++;
            continue;
        }
        if ($byId[$a]['id_ayah'] === $b || $byId[$a]['id_ibu'] === $b || $byId[$b]['id_ayah'] === $a || $byId[$b]['id_ibu'] === $a) {
            $skipped++; // orang tua-anak tidak dicatat sebagai pernikahan
            continue;
        }
        $pairs[$key] = true;
        if ($byId[$a]['jenis_kelamin'] === 'P' && $byId[$b]['jenis_kelamin'] === 'L') {
            $tmp = $a;
            $a   = $b;
            $b   = $tmp;
        }
        $status = importEnum($m, 'status', ['menikah', 'cerai'], 'menikah');
        $tahun  = importYear($m, 'tahun_menikah');
        $cerai  = $status === 'cerai' ? importYear($m, 'tahun_cerai') : null;
        if ($tahun !== null && $cerai !== null && $cerai < $tahun) {
            $cerai = null;
        }
        $mid = (isset($m['id']) && is_numeric($m['id'])) ? (int) $m['id'] : 0;
        if ($mid <= 0 || isset($mids[$mid])) {
            $mid = 0;
        } else {
            $mids[$mid] = true;
        }
        $nikah[] = [
            'id' => $mid, 'a' => $a, 'b' => $b, 'tahun_menikah' => $tahun,
            'catatan' => importText($m, 'catatan', 20000), 'status' => $status, 'tahun_cerai' => $cerai,
        ];
    }
    if ($skipped > 0) {
        $notes[] = "$skipped data pernikahan dilewati karena tidak valid atau ganda.";
    }

    return [array_values($byId), $nikah, $notes];
}

function importDupKey(string $nama, ?int $tahun, string $jk): string
{
    $n = function_exists('mb_strtolower') ? mb_strtolower($nama, 'UTF-8') : strtolower($nama);
    $n = (string) preg_replace('/\s+/u', ' ', trim($n));
    return $n . '|' . ($tahun === null ? '' : (string) $tahun) . '|' . $jk;
}

/**
 * Terapkan hasil importParse ke database. Mengembalikan ringkasan jumlah.
 * Melempar RuntimeException jika cadangan pra-impor (mode ganti) gagal dibuat.
 */
function importApply(PDO $pdo, array $orang, array $nikah, string $mode, bool $skipDup): array
{
    $stats = ['mode' => $mode, 'orang_baru' => 0, 'orang_dilewati' => 0, 'pernikahan_baru' => 0, 'pernikahan_dilewati' => 0, 'cadangan' => null];

    if ($mode === 'ganti') {
        $stats['cadangan'] = writeBackupFile($pdo, 'pra-impor'); // gagal -> impor dibatalkan
    }

    $cols    = ['nama_lengkap', 'nama_panggilan', 'tahun_lahir', 'tahun_wafat', 'masih_hidup', 'gelar_depan', 'gelar_belakang', 'alamat', 'foto', 'catatan', 'anak_ke', 'jenis_kelamin',
                'bulan_lahir', 'hari_lahir', 'tempat_lahir', 'lahir_kira', 'bulan_wafat', 'hari_wafat', 'tempat_wafat', 'wafat_kira'];
    $marks   = implode(', ', array_fill(0, count($cols), '?'));
    // ID dari berkas TIDAK dipakai ulang (juga pada mode ganti): setiap dokumen berbagi tabel yang sama,
    // jadi orang & pernikahan selalu mendapat id baru dan tautannya dipetakan ulang.
    $doc     = docId();
    $sqlAuto = 'INSERT INTO orang (id_dokumen, ' . implode(', ', $cols) . ') VALUES (?, ' . $marks . ')';
    $nAuto   = 'INSERT INTO pernikahan (id_dokumen, id_suami, id_istri, tahun_menikah, catatan, status, tahun_cerai) VALUES (?,?,?,?,?,?,?)';

    $map        = [];   // id di berkas -> id di database
    $created    = [];   // id di berkas -> id baru (hanya yang benar-benar dibuat)
    $createdMar = [];
    $pdo->beginTransaction();
    try {
        $existing = [];
        if ($mode === 'tambah' && $skipDup) {
            $stEx = $pdo->prepare('SELECT id, nama_lengkap, tahun_lahir, jenis_kelamin FROM orang WHERE id_dokumen = ?');
            $stEx->execute([$doc]);
            foreach ($stEx as $r) {
                $tl = ($r['tahun_lahir'] === null) ? null : (int) $r['tahun_lahir'];
                $existing[importDupKey($r['nama_lengkap'], $tl, $r['jenis_kelamin'])] = (int) $r['id'];
            }
        }
        if ($mode === 'ganti') { // hanya isi dokumen aktif; dokumen lain tidak tersentuh
            $pdo->prepare('DELETE FROM pernikahan WHERE id_dokumen = ?')->execute([$doc]);
            $pdo->prepare('UPDATE orang SET id_ayah = NULL, id_ibu = NULL WHERE id_dokumen = ?')->execute([$doc]);
            $pdo->prepare('DELETE FROM orang WHERE id_dokumen = ?')->execute([$doc]);
        }

        $stIns = $pdo->prepare($sqlAuto);
        foreach ($orang as $o) {
            $k = importDupKey($o['nama_lengkap'], $o['tahun_lahir'], $o['jenis_kelamin']);
            if ($mode === 'tambah' && $skipDup && isset($existing[$k])) {
                $map[$o['id']] = $existing[$k];
                $stats['orang_dilewati']++;
                continue;
            }
            $vals = [$doc];
            foreach ($cols as $c) {
                $vals[] = $o[$c];
            }
            $stIns->execute($vals);
            $newId = (int) $pdo->lastInsertId();
            $map[$o['id']]     = $newId;
            $created[$o['id']] = $newId;
            $stats['orang_baru']++;
            if ($mode === 'tambah' && $skipDup) {
                $existing[$k] = $newId;
            }
        }

        // Tautan orang tua (hanya untuk orang yang baru dibuat; data yang sudah ada tidak disentuh)
        $stLink = $pdo->prepare('UPDATE orang SET id_ayah = ?, id_ibu = ?, hubungan_ayah = ?, hubungan_ibu = ? WHERE id = ?');
        foreach ($orang as $o) {
            if (!isset($created[$o['id']])) {
                continue;
            }
            $ay = ($o['id_ayah'] !== null && isset($map[$o['id_ayah']])) ? $map[$o['id_ayah']] : null;
            $ib = ($o['id_ibu'] !== null && isset($map[$o['id_ibu']])) ? $map[$o['id_ibu']] : null;
            if ($ay !== null && $ay === $ib) {
                $ib = null;
            }
            if ($ay === null && $ib === null) {
                continue;
            }
            $stLink->execute([$ay, $ib, $ay !== null ? $o['hubungan_ayah'] : 'kandung', $ib !== null ? $o['hubungan_ibu'] : 'kandung', $created[$o['id']]]);
        }

        // Pernikahan
        $stMarAuto = $pdo->prepare($nAuto);
        foreach ($nikah as $m) {
            $a = $map[$m['a']] ?? null;
            $b = $map[$m['b']] ?? null;
            if ($a === null || $b === null || $a === $b || ($mode === 'tambah' && nikahPairExists($pdo, $a, $b))) {
                $stats['pernikahan_dilewati']++;
                continue;
            }
            $stMarAuto->execute([$doc, $a, $b, $m['tahun_menikah'], $m['catatan'], $m['status'], $m['tahun_cerai']]);
            $mid = (int) $pdo->lastInsertId();
            $createdMar[] = $mid;
            $stats['pernikahan_baru']++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Riwayat
    if ($mode === 'tambah') {
        $after = ['mode' => 'tambah', 'orang' => [], 'pernikahan' => []];
        foreach ($created as $newId) {
            $after['orang'][] = [(int) $newId, rowHash(snapOrang($pdo, (int) $newId))];
        }
        foreach ($createdMar as $mid) {
            $after['pernikahan'][] = [(int) $mid, rowHash(snapPernikahan($pdo, (int) $mid))];
        }
    } else {
        // catatan lama dokumen ini kedaluwarsa: datanya sudah diganti seluruhnya
        $pdo->prepare('UPDATE riwayat SET diurungkan = 2 WHERE id_dokumen = ?')->execute([$doc]);
        $after = ['mode' => 'ganti', 'cadangan' => $stats['cadangan']];
    }
    auditLog($pdo, 'impor', 'sistem', null,
        'Mengimpor ' . $stats['orang_baru'] . ' orang dan ' . $stats['pernikahan_baru'] . ' pernikahan (mode ' . $mode . ')', null, $after);

    return $stats;
}
