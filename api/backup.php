<?php
/**
 * backup.php — Cadangan di sisi server (folder backups/).
 * Cadangan berisi SEMUA dokumen milik semua akun, jadi hanya pengelola akun yang dapat melihat dan mengunduhnya.
 * (Pengguna lain mengekspor dokumennya sendiri lewat api/export.php.)
 *   GET  ?action=list                 : daftar berkas cadangan
 *   POST ?action=create               : buat cadangan manual
 *   GET  ?action=download&file=NAMA   : unduh satu berkas cadangan
 */
require_once __DIR__ . '/../includes/bootstrap.php';

function backupDispatch(): void
{
    requirePengelola();
    $action = $_GET['action'] ?? 'list';

    switch ($action) {
        case 'list':
            jsonResponse(['success' => true, 'files' => listBackupFiles(), 'folder_bawaan' => backupDirIsDefault()]);
            break;
        case 'create':
            requireWrite();
            try {
                $name = writeBackupFile(db(), 'manual');
            } catch (RuntimeException $e) {
                fail($e->getMessage(), 500);
            }
            jsonResponse(['success' => true, 'message' => 'Cadangan dibuat: ' . $name, 'name' => $name]);
            break;
        case 'download':
            backupDownload();
            break;
        default:
            fail('Aksi tidak dikenal', 400);
    }
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    backupDispatch();
}

function backupDownload(): void
{
    $name = (string) ($_GET['file'] ?? '');
    if (!backupFileValid($name)) {
        fail('Nama berkas tidak valid', 400);
    }
    $path = backupDirPath() . $name;
    if (!is_file($path)) {
        fail('Berkas tidak ditemukan', 404);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
}
