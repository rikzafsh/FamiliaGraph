<?php
/**
 * seed.php — Mengisi contoh keluarga (4 generasi) agar pengguna baru langsung
 * melihat bagan silsilah yang hidup. Hanya berjalan jika DOKUMEN tujuan masih kosong.
 *
 * Skenario yang sengaja dimasukkan: menantu tanpa data orang tua, kedua pasangan
 * sama-sama punya orang tua (dua keluarga besar), dan pernikahan kedua.
 */
function seedDemoData(PDO $pdo, int $docId): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM orang WHERE id_dokumen = ?');
    $st->execute([$docId]);
    if ((int) $st->fetchColumn() > 0) {
        return false;
    }

    $insertOrang = $pdo->prepare(
        'INSERT INTO orang (id_dokumen, nama_lengkap, nama_panggilan, jenis_kelamin, tahun_lahir, tahun_wafat, masih_hidup,
                            gelar_depan, gelar_belakang, id_ayah, id_ibu, anak_ke, catatan)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $insertNikah = $pdo->prepare('INSERT INTO pernikahan (id_dokumen, id_suami, id_istri, tahun_menikah) VALUES (?,?,?,?)');

    $add = function (array $d) use ($pdo, $insertOrang, $docId): int {
        $d += [
            'panggilan' => null, 'lahir' => null, 'wafat' => null, 'gelar_d' => null, 'gelar_b' => null,
            'ayah' => null, 'ibu' => null, 'anak_ke' => null, 'catatan' => null,
        ];
        $insertOrang->execute([
            $docId, $d['nama'], $d['panggilan'], $d['jk'], $d['lahir'], $d['wafat'], $d['wafat'] === null ? 1 : 0,
            $d['gelar_d'], $d['gelar_b'], $d['ayah'], $d['ibu'], $d['anak_ke'], $d['catatan'],
        ]);
        return (int) $pdo->lastInsertId();
    };
    $nikah = function (int $suami, int $istri, ?int $tahun) use ($insertNikah, $docId): void {
        $insertNikah->execute([$docId, $suami, $istri, $tahun]);
    };

    $pdo->beginTransaction();
    try {
        // Generasi 1 — keluarga Wijaya
        $suparman = $add(['nama' => 'Suparman Wijaya', 'panggilan' => 'Parman', 'jk' => 'L', 'lahir' => 1940, 'wafat' => 2012, 'gelar_d' => 'H.']);
        $aminah   = $add(['nama' => 'Siti Aminah', 'panggilan' => 'Aminah', 'jk' => 'P', 'lahir' => 1944, 'wafat' => 2020, 'gelar_d' => 'Hj.']);
        $nikah($suparman, $aminah, 1965);

        // Generasi 1 — keluarga Kusuma (besan)
        $kusuma  = $add(['nama' => 'Kusuma Hadi', 'jk' => 'L', 'lahir' => 1938, 'wafat' => 2009]);
        $wahyuni = $add(['nama' => 'Sri Wahyuni', 'jk' => 'P', 'lahir' => 1942]);
        $nikah($kusuma, $wahyuni, 1962);

        // Generasi 2 — anak-anak Suparman & Aminah
        $budi = $add(['nama' => 'Budi Santoso Wijaya', 'panggilan' => 'Budi', 'jk' => 'L', 'lahir' => 1966, 'ayah' => $suparman, 'ibu' => $aminah, 'anak_ke' => 1, 'gelar_d' => 'Ir.', 'gelar_b' => 'M.T.']);
        $dewi = $add(['nama' => 'Dewi Lestari Wijaya', 'panggilan' => 'Dewi', 'jk' => 'P', 'lahir' => 1969, 'ayah' => $suparman, 'ibu' => $aminah, 'anak_ke' => 2, 'gelar_d' => 'Dr.']);
        $agus = $add(['nama' => 'Agus Wijaya', 'panggilan' => 'Agus', 'jk' => 'L', 'lahir' => 1972, 'ayah' => $suparman, 'ibu' => $aminah, 'anak_ke' => 3]);

        // Generasi 2 — anak Kusuma & Wahyuni
        $hendra = $add(['nama' => 'Hendra Kusuma', 'panggilan' => 'Hendra', 'jk' => 'L', 'lahir' => 1965, 'ayah' => $kusuma, 'ibu' => $wahyuni, 'anak_ke' => 1]);

        // Generasi 2 — pasangan (menantu tanpa data orang tua)
        $rina = $add(['nama' => 'Rina Marlina', 'panggilan' => 'Rina', 'jk' => 'P', 'lahir' => 1968]);
        $lina = $add(['nama' => 'Lina Kartika', 'panggilan' => 'Lina', 'jk' => 'P', 'lahir' => 1974]);
        $maya = $add(['nama' => 'Maya Anggraini', 'panggilan' => 'Maya', 'jk' => 'P', 'lahir' => 1980]);

        $nikah($budi, $rina, 1992);
        $nikah($hendra, $dewi, 1993); // Hendra (suami) & Dewi (istri): keduanya punya orang tua
        $nikah($agus, $lina, 1998);
        $nikah($agus, $maya, 2008); // pernikahan kedua

        // Generasi 3
        $andi   = $add(['nama' => 'Andi Pratama', 'panggilan' => 'Andi', 'jk' => 'L', 'lahir' => 1994, 'ayah' => $budi, 'ibu' => $rina, 'anak_ke' => 1]);
        $putri  = $add(['nama' => 'Putri Maharani', 'panggilan' => 'Putri', 'jk' => 'P', 'lahir' => 1997, 'ayah' => $budi, 'ibu' => $rina, 'anak_ke' => 2]);
        $nadia  = $add(['nama' => 'Nadia Kusuma', 'panggilan' => 'Nadia', 'jk' => 'P', 'lahir' => 1996, 'ayah' => $hendra, 'ibu' => $dewi, 'anak_ke' => 1]);
        $raka   = $add(['nama' => 'Raka Wijaya', 'panggilan' => 'Raka', 'jk' => 'L', 'lahir' => 1999, 'ayah' => $agus, 'ibu' => $lina, 'anak_ke' => 1]);
        $salsa  = $add(['nama' => 'Salsa Wijaya', 'panggilan' => 'Salsa', 'jk' => 'P', 'lahir' => 2010, 'ayah' => $agus, 'ibu' => $maya, 'anak_ke' => 2]);

        // Generasi 3 — pasangan Andi, dan Generasi 4
        $citra = $add(['nama' => 'Citra Dewi', 'panggilan' => 'Citra', 'jk' => 'P', 'lahir' => 1995]);
        $nikah($andi, $citra, 2021);
        $add(['nama' => 'Kenzo Pratama', 'panggilan' => 'Kenzo', 'jk' => 'L', 'lahir' => 2023, 'ayah' => $andi, 'ibu' => $citra, 'anak_ke' => 1]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return true;
}
