<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/seed.php';
apiBoot();
requireWrite();

if (!seedDemoData(db())) {
    fail('Contoh keluarga hanya dapat dimuat saat data masih kosong.', 409);
}
jsonResponse(['success' => true, 'message' => 'Contoh keluarga berhasil dimuat']);
