<?php
/**
 * graph.php — Mengembalikan SELURUH data (orang + pernikahan) dalam satu response.
 * Bagan silsilah, pencarian, statistik, dan pencari hubungan dihitung di sisi browser
 * dari data ini, sehingga terasa instan dan konsisten.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

function graphDispatch(): void
{
    requireRead();

    $pdo = db();

    $orang = [];
    foreach ($pdo->query('SELECT * FROM orang ORDER BY nama_lengkap ASC') as $row) {
        $orang[] = applyPrivacy(normalizeOrang($row));
    }

    $pernikahan = [];
    foreach ($pdo->query('SELECT * FROM pernikahan ORDER BY tahun_menikah ASC, id ASC') as $row) {
        $pernikahan[] = normalizePernikahan($row);
    }

    jsonResponse([
        'success'    => true,
        'orang'      => $orang,
        'pernikahan' => $pernikahan,
    ]);
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    graphDispatch();
}
