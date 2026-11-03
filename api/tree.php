<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/response.php';

$rootId = (isset($_GET['root']) && $_GET['root'] !== '') ? (int) $_GET['root'] : null;

// Muat semua data orang ke memori (indexed by id)
$allOrang = [];
foreach ($pdo->query('SELECT * FROM orang') as $row) {
    $allOrang[(int) $row['id']] = $row;
}

// Index pasangan: personId => [ ['partner' => id, 'tahun_menikah' => y], ... ]
$spouseOf = [];
foreach ($pdo->query('SELECT * FROM pernikahan') as $p) {
    $s = (int) $p['id_suami'];
    $i = (int) $p['id_istri'];
    $spouseOf[$s][] = ['partner' => $i, 'tahun_menikah' => $p['tahun_menikah']];
    $spouseOf[$i][] = ['partner' => $s, 'tahun_menikah' => $p['tahun_menikah']];
}

// Index anak per orang tua (dari sisi ayah maupun ibu)
$childrenOfParent = [];
foreach ($allOrang as $row) {
    if (!empty($row['id_ayah'])) {
        $childrenOfParent[(int) $row['id_ayah']][] = (int) $row['id'];
    }
    if (!empty($row['id_ibu'])) {
        $childrenOfParent[(int) $row['id_ibu']][] = (int) $row['id'];
    }
}

function simplifyPerson(?array $row): ?array
{
    if (!$row) {
        return null;
    }

    return [
        'id'             => (int) $row['id'],
        'nama_lengkap'   => $row['nama_lengkap'],
        'nama_panggilan' => $row['nama_panggilan'],
        'gelar_depan'    => $row['gelar_depan'],
        'gelar_belakang' => $row['gelar_belakang'],
        'tahun_lahir'    => $row['tahun_lahir'],
        'tahun_wafat'    => $row['tahun_wafat'],
        'masih_hidup'    => (bool) $row['masih_hidup'],
        'foto'           => $row['foto'] ? UPLOAD_URL . $row['foto'] : null,
        'jenis_kelamin'  => $row['jenis_kelamin'],
    ];
}

/**
 * Bangun node rekursif: orang + daftar pasangan + anak-anak (gabungan dari semua pasangan).
 * $visited mencegah perulangan tak berhingga jika data mengandung siklus yang tidak wajar.
 */
function buildNode(int $id, array &$allOrang, array &$spouseOf, array &$childrenOfParent, array &$visited): ?array
{
    if (isset($visited[$id])) {
        return null;
    }
    $visited[$id] = true;

    $row = $allOrang[$id] ?? null;
    if (!$row) {
        return null;
    }

    $node = simplifyPerson($row);
    $node['pasangan'] = [];

    $childIdsOfThis = $childrenOfParent[$id] ?? [];
    $addedChildIds = [];

    foreach (($spouseOf[$id] ?? []) as $s) {
        $partnerData = simplifyPerson($allOrang[$s['partner']] ?? null);
        if ($partnerData) {
            $partnerData['tahun_menikah'] = $s['tahun_menikah'];
            $node['pasangan'][] = $partnerData;

            // anak bersama pasangan ini = irisan anak-dari-this dan anak-dari-partner
            $childIdsOfPartner = $childrenOfParent[$s['partner']] ?? [];
            foreach (array_intersect($childIdsOfThis, $childIdsOfPartner) as $cid) {
                $addedChildIds[$cid] = true;
            }
        }
    }

    // Jika orang ini tidak punya pasangan tercatat, atau ada anak yang induk pasangannya
    // tidak cocok dengan pernikahan manapun, tetap tampilkan anak tersebut di bawah orang ini.
    foreach ($childIdsOfThis as $cid) {
        if (!isset($addedChildIds[$cid])) {
            $addedChildIds[$cid] = true;
        }
    }

    $childRows = array_map(fn ($cid) => $allOrang[$cid], array_keys($addedChildIds));
    usort($childRows, function ($a, $b) {
        $ak = $a['anak_ke'] !== null ? (int) $a['anak_ke'] : 999;
        $bk = $b['anak_ke'] !== null ? (int) $b['anak_ke'] : 999;
        if ($ak !== $bk) {
            return $ak <=> $bk;
        }
        $ay = $a['tahun_lahir'] !== null ? (int) $a['tahun_lahir'] : 9999;
        $by = $b['tahun_lahir'] !== null ? (int) $b['tahun_lahir'] : 9999;
        return $ay <=> $by;
    });

    $node['anak'] = [];
    foreach ($childRows as $cr) {
        $childNode = buildNode((int) $cr['id'], $allOrang, $spouseOf, $childrenOfParent, $visited);
        if ($childNode) {
            $node['anak'][] = $childNode;
        }
    }

    return $node;
}

if ($rootId) {
    $visited = [];
    $tree = buildNode($rootId, $allOrang, $spouseOf, $childrenOfParent, $visited);
    jsonResponse(['success' => true, 'data' => $tree ? [$tree] : []]);
} else {
    // Tanpa root spesifik: tampilkan "hutan" dari semua orang yang tidak punya ayah & ibu tercatat
    $roots = array_values(array_filter($allOrang, fn ($r) => empty($r['id_ayah']) && empty($r['id_ibu'])));
    usort($roots, fn ($a, $b) => strcmp($a['nama_lengkap'], $b['nama_lengkap']));

    $visited = [];
    $skipAsRoot = []; // pasangan yang sudah tampil sebagai "pasangan" pada root lain tidak perlu jadi root sendiri
    $forest = [];
    foreach ($roots as $r) {
        $rid = (int) $r['id'];
        if (isset($skipAsRoot[$rid])) {
            continue;
        }

        $node = buildNode($rid, $allOrang, $spouseOf, $childrenOfParent, $visited);
        if ($node) {
            $forest[] = $node;
            foreach (($spouseOf[$rid] ?? []) as $s) {
                $skipAsRoot[$s['partner']] = true;
            }
        }
    }

    jsonResponse(['success' => true, 'data' => $forest]);
}
