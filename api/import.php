<?php
/**
 * import.php — Impor cadangan JSON.
 * POST: payload (isi berkas JSON), mode ('tambah' | 'ganti'), skip_duplicates ('1' bawaan),
 *       confirm (wajib berisi GANTI untuk mode ganti)
 *
 * POST ?action=gedcom : ubah berkas GEDCOM (field berkas, atau payload) menjadi data cadangan JSON untuk
 *                       dipratinjau. Tidak menyimpan apa pun; penyimpanan tetap lewat impor biasa di atas.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/importer.php';
require_once __DIR__ . '/../includes/gedcom.php';

function importDispatch(): void
{
    requireDocWrite();
    if (($_GET['action'] ?? '') === 'gedcom') {
        importGedcomConvert();
        return;
    }

    $mode    = (($_POST['mode'] ?? 'tambah') === 'ganti') ? 'ganti' : 'tambah';
    if ($mode === 'ganti') {
        docResolve('kelola'); // mengganti seluruh isi dokumen: hanya pemilik
    }
    $sumber  = isset($_POST['sumber_dok']) && $_POST['sumber_dok'] !== '' ? (int) $_POST['sumber_dok'] : null;
    $skip    = (($_POST['skip_duplicates'] ?? '1') === '1');
    $payload = (string) ($_POST['payload'] ?? '');

    if (trim($payload) === '') {
        fail('Berkas cadangan kosong atau tidak terbaca.');
    }
    if ($mode === 'ganti' && (string) ($_POST['confirm'] ?? '') !== 'GANTI') {
        fail('Ketik GANTI untuk mengonfirmasi penggantian seluruh isi dokumen ini.');
    }

    try {
        $parsed = importParse($payload, $sumber);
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

/** Ubah GEDCOM menjadi data cadangan FamiliaGraph (tanpa menyimpan). */
function importGedcomConvert(): void
{
    $raw = '';
    if (isset($_FILES['berkas']) && (int) $_FILES['berkas']['error'] === UPLOAD_ERR_OK) {
        if ((int) $_FILES['berkas']['size'] > 16 * 1024 * 1024) {
            fail('Berkas terlalu besar (maksimal 16 MB).');
        }
        $raw = (string) file_get_contents($_FILES['berkas']['tmp_name']);
    } elseif (isset($_FILES['berkas']) && in_array((int) $_FILES['berkas']['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        fail('Berkas melebihi batas unggah server (upload_max_filesize / post_max_size di php.ini).');
    } else {
        $raw = (string) ($_POST['payload'] ?? '');
    }
    if (trim($raw) === '') {
        fail('Berkas GEDCOM kosong atau tidak terbaca.');
    }
    try {
        [$data, $catatan] = gedcomToBackup($raw);
    } catch (RuntimeException $e) {
        fail($e->getMessage(), 422);
    }
    jsonResponse(['success' => true, 'data' => $data, 'catatan' => $catatan]);
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    importDispatch();
}
