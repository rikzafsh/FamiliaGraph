<?php
/**
 * graph.php — Mengembalikan SELURUH data (orang + pernikahan) dalam satu response.
 * Bagan silsilah, pencarian, statistik, dan pencari hubungan dihitung di sisi browser
 * dari data ini, sehingga terasa instan dan konsisten.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

function graphDispatch(): void
{
    $doc = requireDocRead();
    $pdo = db();

    $orang = [];
    $st    = $pdo->prepare('SELECT * FROM orang WHERE id_dokumen = ? ORDER BY nama_lengkap ASC');
    $st->execute([$doc['id']]);
    foreach ($st as $row) {
        $orang[] = applyPrivacy(normalizeOrang($row));
    }

    $pernikahan = [];
    $st = $pdo->prepare('SELECT * FROM pernikahan WHERE id_dokumen = ? ORDER BY tahun_menikah ASC, id ASC');
    $st->execute([$doc['id']]);
    foreach ($st as $row) {
        $pernikahan[] = normalizePernikahan($row);
    }

    jsonResponse([
        'success'    => true,
        'dokumen'    => ['id' => $doc['id'], 'nama' => $doc['nama'], 'peran' => $doc['peran']],
        'orang'      => $orang,
        'pernikahan' => $pernikahan,
    ]);
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    graphDispatch();
}
