<?php
/**
 * import.php — Impor cadangan JSON.
 * POST: payload (isi berkas JSON), mode ('tambah' | 'ganti'), skip_duplicates ('1' bawaan),
 *       confirm (wajib berisi GANTI untuk mode ganti)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/importer.php';

function importDispatch(): void
{
    requireWrite();

    $mode    = (($_POST['mode'] ?? 'tambah') === 'ganti') ? 'ganti' : 'tambah';
    $skip    = (($_POST['skip_duplicates'] ?? '1') === '1');
    $payload = (string) ($_POST['payload'] ?? '');

    if (trim($payload) === '') {
        fail('Berkas cadangan kosong atau tidak terbaca.');
    }
    if ($mode === 'ganti' && (string) ($_POST['confirm'] ?? '') !== 'GANTI') {
        fail('Ketik GANTI untuk mengonfirmasi penggantian seluruh data.');
    }

    try {
        $parsed = importParse($payload);
        $stats  = importApply(db(), $parsed[0], $parsed[1], $mode, $skip);
    } catch (RuntimeException $e) {
        fail($e->getMessage(), 422);
    }

    jsonResponse([
        'success' => true,
        'message' => 'Impor selesai: ' . $stats['orang_baru'] . ' orang dan ' . $stats['pernikahan_baru'] . ' pernikahan ditambahkan'
                   . ($stats['orang_dilewati'] ? ', ' . $stats['orang_dilewati'] . ' orang dilewati karena sudah ada' : '') . '.',
        'stats'   => $stats,
        'catatan' => $parsed[2],
    ]);
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    importDispatch();
}
