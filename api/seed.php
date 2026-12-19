<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/seed.php';

function seedDispatch(): void
{
    $doc = requireDocWrite();

    $pdo = db();
    if (!seedDemoData($pdo, $doc['id'])) {
        fail('Contoh keluarga hanya dapat dimuat saat dokumen ini masih kosong.', 409);
    }
    auditLog($pdo, 'impor', 'sistem', null, 'Memuat contoh keluarga', null, ['mode' => 'contoh']);
    jsonResponse(['success' => true, 'message' => 'Contoh keluarga berhasil dimuat']);
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    seedDispatch();
}
