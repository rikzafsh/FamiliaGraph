<?php
/**
 * export.php — Unduh cadangan data.
 *   ?format=json  (bawaan)  : seluruh data orang + pernikahan (dapat diimpor kembali lewat menu Riwayat)
 *   ?format=csv             : daftar anggota keluarga (bisa dibuka di Excel)
 *   ?format=gedcom          : GEDCOM 5.5.1 untuk aplikasi silsilah lain (MyHeritage, FamilySearch, Gramps, dll.)
 * Mengikuti aturan privasi: pengunjung yang belum login tidak mendapat alamat/catatan.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/gedcom.php';

function exportDispatch(): void
{
    requireRead();

    $pdo    = db();
    $format = $_GET['format'] ?? 'json';
    $stamp  = date('Ymd-His');

    $orang = [];
    foreach ($pdo->query('SELECT * FROM orang ORDER BY id ASC') as $row) {
        $orang[] = applyPrivacy(normalizeOrang($row));
    }

    if ($format === 'csv') {
        $names = [];
        foreach ($orang as $o) {
            $names[$o['id']] = $o['nama_lengkap'];
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="familiagraph-anggota-' . $stamp . '.csv"');
        header('Cache-Control: no-store');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8 dengan benar
        fputcsv($out, ['ID', 'Nama Lengkap', 'Nama Panggilan', 'Jenis Kelamin', 'Tahun Lahir', 'Tanggal Lahir', 'Tempat Lahir',
                       'Status', 'Tahun Wafat', 'Tanggal Wafat', 'Tempat Wafat',
                       'Ayah', 'Hubungan Ayah', 'Ibu', 'Hubungan Ibu', 'Anak ke', 'Alamat', 'Catatan']);
        foreach ($orang as $o) {
            fputcsv($out, [
                $o['id'],
                trim(($o['gelar_depan'] ? $o['gelar_depan'] . ' ' : '') . $o['nama_lengkap'] . ($o['gelar_belakang'] ? ', ' . $o['gelar_belakang'] : '')),
                $o['nama_panggilan'],
                $o['jenis_kelamin'] === 'L' ? 'Laki-laki' : 'Perempuan',
                $o['tahun_lahir'],
                tanggalIso($o['tahun_lahir'], $o['bulan_lahir'], $o['hari_lahir'], $o['lahir_kira']),
                $o['tempat_lahir'],
                $o['masih_hidup'] ? 'Hidup' : 'Wafat',
                $o['tahun_wafat'],
                tanggalIso($o['tahun_wafat'], $o['bulan_wafat'], $o['hari_wafat'], $o['wafat_kira']),
                $o['tempat_wafat'],
                $o['id_ayah'] ? ($names[$o['id_ayah']] ?? '') : '',
                $o['id_ayah'] ? $o['hubungan_ayah'] : '',
                $o['id_ibu'] ? ($names[$o['id_ibu']] ?? '') : '',
                $o['id_ibu'] ? $o['hubungan_ibu'] : '',
                $o['anak_ke'],
                $o['alamat'],
                $o['catatan'],
            ]);
        }
        fclose($out);
        return;
    }

    $pernikahan = [];
    foreach ($pdo->query('SELECT * FROM pernikahan ORDER BY id ASC') as $row) {
        $pernikahan[] = normalizePernikahan($row);
    }

    if ($format === 'gedcom') {
        header('Content-Type: application/x-gedcom; charset=utf-8');
        header('Content-Disposition: attachment; filename="familiagraph-' . $stamp . '.ged"');
        header('Cache-Control: no-store');
        echo gedcomExport($orang, $pernikahan);
        return;
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="familiagraph-cadangan-' . $stamp . '.json"');
    header('Cache-Control: no-store');
    echo json_encode([
        'aplikasi'      => APP_NAME,
        'versi_skema'   => FG_SCHEMA_VERSION,
        'diekspor_pada' => date('c'),
        'orang'         => $orang,
        'pernikahan'    => $pernikahan,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    exportDispatch();
}
