<?php
/**
 * gedcom.php — Ekspor dan impor GEDCOM 5.5.1, format pertukaran standar aplikasi silsilah
 * (MyHeritage, FamilySearch, Ancestry, Gramps, RootsMagic, dll.).
 *
 * Ekspor: semua orang (INDI) dan keluarga (FAM). Keluarga dibentuk dari data pernikahan dan dari pasangan
 *         ayah+ibu setiap anak. Hal yang tidak punya padanan baku GEDCOM disimpan dalam tag khusus berawalan
 *         _FG_ (diabaikan aplikasi lain, dibaca kembali oleh FamiliaGraph): urutan anak dan hubungan tiri/angkat.
 *         Foto tidak ikut (berkas gambar tidak dapat dibawa di dalam GEDCOM).
 *
 * Impor: berkas GEDCOM diubah menjadi struktur yang sama dengan cadangan JSON FamiliaGraph, lalu diproses oleh
 *        importer biasa (includes/importer.php) — dengan validasi, deteksi orang ganda, dan Urungkan yang sama.
 *        Tanggal disimpan sebagai tahun + bulan + hari (boleh sebagian) + tanda perkiraan; rentang/kalender lain
 *        diringkas (mis. "BET 1900 AND 1910" menjadi perkiraan 1900).
 */

const FG_GEDCOM_SOURCE = 'FamiliaGraph';
const FG_GEDCOM_BULAN  = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

/** Nilai DATE GEDCOM dari tanggal sebagian: "1966", "MAR 1966", "12 MAR 1966", diawali "ABT " bila perkiraan. */
function gedDateValue(?int $tahun, ?int $bulan, ?int $hari, bool $kira): ?string
{
    if ($tahun === null) {
        return null;
    }
    $s = (string) $tahun;
    if ($bulan !== null && $bulan >= 1 && $bulan <= 12) {
        $s = FG_GEDCOM_BULAN[$bulan - 1] . ' ' . $s;
        if ($hari !== null) {
            $s = $hari . ' ' . $s;
        }
    }
    return ($kira ? 'ABT ' : '') . $s;
}

/** Peristiwa lahir/wafat: DATE dan PLAC. Mengembalikan '' bila tidak ada isinya. */
function gedEvent(string $tag, ?int $tahun, ?int $bulan, ?int $hari, bool $kira, ?string $tempat, bool $forceY = false): string
{
    $date = gedDateValue($tahun, $bulan, $hari, $kira);
    $out  = '';
    if ($date !== null) {
        $out .= gedLine(2, 'DATE', $date);
    }
    if ($tempat !== null && $tempat !== '') {
        $out .= gedLine(2, 'PLAC', $tempat);
    }
    if ($out === '') {
        return $forceY ? gedLine(1, $tag, 'Y') : '';
    }
    return gedLine(1, $tag) . $out;
}

/* ================================================================== */
/* Ekspor                                                               */
/* ================================================================== */

/** Satu baris GEDCOM; teks panjang/bermultibaris dipecah dengan CONT (baris baru) dan CONC (sambungan). */
function gedLine(int $level, string $tag, ?string $value = null, ?string $xref = null): string
{
    $head = $level . ($xref !== null ? ' @' . $xref . '@' : '') . ' ' . $tag;
    if ($value === null || $value === '') {
        return $head . "\r\n";
    }
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $out   = '';
    foreach (explode("\n", $value) as $i => $line) {
        $line   = str_replace('@', '@@', $line); // "@" berarti penunjuk dalam GEDCOM
        $chunks = gedSplit($line, 120);
        foreach ($chunks as $j => $chunk) {
            if ($i === 0 && $j === 0) {
                $out .= $head . ' ' . $chunk . "\r\n";
            } else {
                $out .= ($level + 1) . ' ' . ($j === 0 ? 'CONT' : 'CONC') . ($chunk !== '' ? ' ' . $chunk : '') . "\r\n";
            }
        }
    }
    return $out;
}

/** Baris berisi penunjuk ke rekaman lain (tidak di-escape seperti teks biasa). */
function gedRef(int $level, string $tag, string $xref): string
{
    return $level . ' ' . $tag . ' @' . $xref . "@\r\n";
}

/** Pecah teks per $max karakter tanpa memotong karakter UTF-8 dan tanpa memotong tepat di spasi (CONC menghapus spasi di batas). */
function gedSplit(string $s, int $max): array
{
    $len = function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    if ($len <= $max) {
        return [$s];
    }
    $out = [];
    $pos = 0;
    while ($pos < $len) {
        $take = min($max, $len - $pos);
        $part = function_exists('mb_substr') ? mb_substr($s, $pos, $take, 'UTF-8') : substr($s, $pos, $take);
        // Jangan berakhir/mulai dengan spasi: beberapa pembaca GEDCOM membuang spasi di ujung baris
        while ($take > 1 && $pos + $take < $len && (substr($part, -1) === ' '
            || (function_exists('mb_substr') ? mb_substr($s, $pos + $take, 1, 'UTF-8') : substr($s, $pos + $take, 1)) === ' ')) {
            $take--;
            $part = function_exists('mb_substr') ? mb_substr($s, $pos, $take, 'UTF-8') : substr($s, $pos, $take);
        }
        $out[] = $part;
        $pos  += $take;
    }
    return $out;
}

/** PEDI baku untuk satu hubungan anak dengan keluarganya (null = tidak ada padanan baku). */
function gedPedi(?string $hubAyah, ?string $hubIbu): ?string
{
    $vals = array_values(array_unique(array_filter([$hubAyah, $hubIbu])));
    if (count($vals) !== 1) {
        return null;
    }
    return ['kandung' => 'birth', 'angkat' => 'adopted'][$vals[0]] ?? null;
}

/**
 * Bangun berkas GEDCOM dari data orang & pernikahan (keluaran normalizeOrang/normalizePernikahan).
 */
function gedcomExport(array $orang, array $pernikahan): string
{
    $byId = [];
    foreach ($orang as $o) {
        $byId[(int) $o['id']] = $o;
    }

    // ---- Keluarga: dari pernikahan, lalu dari pasangan ayah+ibu setiap anak ----
    $fams  = [];   // key => ['husb','wife','nikah'=>?array,'anak'=>[]]
    $index = [];   // "a-b" (urutan bebas) => key
    $pairKey = function (?int $a, ?int $b): string {
        $a = (int) $a; // null = orang tua tidak diketahui (0)
        $b = (int) $b;
        return min($a, $b) . '-' . max($a, $b);
    };
    foreach ($pernikahan as $m) {
        $a = (int) $m['id_suami'];
        $b = (int) $m['id_istri'];
        if (!isset($byId[$a]) || !isset($byId[$b])) {
            continue;
        }
        $k = $pairKey($a, $b);
        if (!isset($index[$k])) {
            $index[$k]   = 'F' . (count($fams) + 1);
            $fams[$index[$k]] = ['husb' => $a, 'wife' => $b, 'nikah' => $m, 'anak' => []];
        }
    }
    $famc = []; // id anak => key keluarga
    foreach ($byId as $id => $o) {
        $ay = $o['id_ayah'] !== null && isset($byId[$o['id_ayah']]) ? (int) $o['id_ayah'] : null;
        $ib = $o['id_ibu'] !== null && isset($byId[$o['id_ibu']]) ? (int) $o['id_ibu'] : null;
        if ($ay === null && $ib === null) {
            continue;
        }
        $k = $pairKey($ay, $ib);
        if (!isset($index[$k])) {
            $index[$k] = 'F' . (count($fams) + 1);
            $fams[$index[$k]] = ['husb' => $ay, 'wife' => $ib, 'nikah' => null, 'anak' => []];
        }
        $fams[$index[$k]]['anak'][] = $id;
        $famc[$id] = $index[$k];
    }
    $fams_of = []; // id => [key...] (sebagai pasangan/orang tua)
    foreach ($fams as $k => $f) {
        foreach (['husb', 'wife'] as $r) {
            if ($f[$r] !== null) {
                $fams_of[$f[$r]][] = $k;
            }
        }
        // anak diurutkan: anak ke-, lalu tahun lahir, lalu id
        usort($fams[$k]['anak'], function ($x, $y) use ($byId) {
            $ax = $byId[$x]['anak_ke'] ?? 999;
            $ay = $byId[$y]['anak_ke'] ?? 999;
            if ($ax !== $ay) {
                return $ax <=> $ay;
            }
            $bx = $byId[$x]['tahun_lahir'] ?? 9999;
            $by = $byId[$y]['tahun_lahir'] ?? 9999;
            return $bx !== $by ? $bx <=> $by : $x <=> $y;
        });
    }

    // ---- Kepala berkas ----
    $g  = gedLine(0, 'HEAD');
    $g .= gedLine(1, 'SOUR', FG_GEDCOM_SOURCE);
    $g .= gedLine(2, 'NAME', FG_GEDCOM_SOURCE);
    $g .= gedLine(2, 'VERS', 'skema ' . (defined('FG_SCHEMA_VERSION') ? FG_SCHEMA_VERSION : 1));
    $g .= gedLine(1, 'DEST', 'ANY');
    $g .= gedLine(1, 'DATE', strtoupper(date('j M Y')));
    $g .= gedLine(2, 'TIME', date('H:i:s'));
    $g .= gedRef(1, 'SUBM', 'SUBM1');
    $g .= gedLine(1, 'FILE', 'familiagraph.ged');
    $g .= gedLine(1, 'GEDC');
    $g .= gedLine(2, 'VERS', '5.5.1');
    $g .= gedLine(2, 'FORM', 'LINEAGE-LINKED');
    $g .= gedLine(1, 'CHAR', 'UTF-8');
    $g .= gedLine(1, 'LANG', 'Indonesian');
    $g .= gedLine(0, 'SUBM', null, 'SUBM1');
    $g .= gedLine(1, 'NAME', defined('APP_NAME') ? APP_NAME : FG_GEDCOM_SOURCE);

    // ---- Orang ----
    foreach ($byId as $id => $o) {
        $g .= gedLine(0, 'INDI', null, 'I' . $id);
        $g .= gedLine(1, 'NAME', (string) $o['nama_lengkap']); // tanpa /marga/: nama Indonesia umumnya tanpa marga baku
        if (!empty($o['gelar_depan'])) {
            $g .= gedLine(2, 'NPFX', $o['gelar_depan']);
        }
        if (!empty($o['gelar_belakang'])) {
            $g .= gedLine(2, 'NSFX', $o['gelar_belakang']);
        }
        if (!empty($o['nama_panggilan'])) {
            $g .= gedLine(2, 'NICK', $o['nama_panggilan']);
        }
        $g .= gedLine(1, 'SEX', $o['jenis_kelamin'] === 'P' ? 'F' : 'M');
        $g .= gedEvent('BIRT', $o['tahun_lahir'], $o['bulan_lahir'] ?? null, $o['hari_lahir'] ?? null,
            !empty($o['lahir_kira']), $o['tempat_lahir'] ?? null);
        if (!$o['masih_hidup']) { // "1 DEAT Y" = wafat, tanggal tidak diketahui
            $g .= gedEvent('DEAT', $o['tahun_wafat'], $o['bulan_wafat'] ?? null, $o['hari_wafat'] ?? null,
                !empty($o['wafat_kira']), $o['tempat_wafat'] ?? null, true);
        }
        if (!empty($o['alamat'])) {
            $g .= gedLine(1, 'RESI');
            $g .= gedLine(2, 'ADDR', $o['alamat']);
        }
        if (!empty($o['catatan'])) {
            $g .= gedLine(1, 'NOTE', $o['catatan']);
        }
        if ($o['anak_ke'] !== null) {
            $g .= gedLine(1, '_FG_ANAK_KE', (string) $o['anak_ke']);
        }
        if (isset($famc[$id])) {
            $ha = $o['id_ayah'] !== null ? $o['hubungan_ayah'] : null;
            $hi = $o['id_ibu'] !== null ? $o['hubungan_ibu'] : null;
            $g .= gedRef(1, 'FAMC', $famc[$id]);
            $pedi = gedPedi($ha, $hi);
            if ($pedi !== null) {
                $g .= gedLine(2, 'PEDI', $pedi);
            }
            if ($ha !== null && $ha !== 'kandung') {
                $g .= gedLine(2, '_FG_HUB_AYAH', $ha);
            }
            if ($hi !== null && $hi !== 'kandung') {
                $g .= gedLine(2, '_FG_HUB_IBU', $hi);
            }
        }
        foreach (array_unique($fams_of[$id] ?? []) as $k) {
            $g .= gedRef(1, 'FAMS', $k);
        }
    }

    // ---- Keluarga ----
    foreach ($fams as $k => $f) {
        $g .= gedLine(0, 'FAM', null, $k);
        if ($f['husb'] !== null) {
            $g .= gedRef(1, 'HUSB', 'I' . $f['husb']);
        }
        if ($f['wife'] !== null) {
            $g .= gedRef(1, 'WIFE', 'I' . $f['wife']);
        }
        $m = $f['nikah'];
        if ($m !== null) {
            if ($m['tahun_menikah'] !== null) {
                $g .= gedLine(1, 'MARR');
                $g .= gedLine(2, 'DATE', (string) $m['tahun_menikah']);
            } else {
                $g .= gedLine(1, 'MARR', 'Y');
            }
            if (($m['status'] ?? 'menikah') === 'cerai') {
                if ($m['tahun_cerai'] !== null) {
                    $g .= gedLine(1, 'DIV');
                    $g .= gedLine(2, 'DATE', (string) $m['tahun_cerai']);
                } else {
                    $g .= gedLine(1, 'DIV', 'Y');
                }
            }
            if (!empty($m['catatan'])) {
                $g .= gedLine(1, 'NOTE', $m['catatan']);
            }
        }
        foreach ($f['anak'] as $cid) {
            $g .= gedRef(1, 'CHIL', 'I' . $cid);
        }
    }
    $g .= gedLine(0, 'TRLR');
    return $g;
}

/* ================================================================== */
/* Impor                                                                */
/* ================================================================== */

/** Ubah isi berkas ke UTF-8 sesuai BOM / CHAR di kepala berkas. Melempar RuntimeException bila tidak bisa. */
function gedDecode(string $raw): string
{
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
        return substr($raw, 3);
    }
    $from = null;
    if (strncmp($raw, "\xFF\xFE", 2) === 0) {
        $from = 'UTF-16LE';
        $raw  = substr($raw, 2);
    } elseif (strncmp($raw, "\xFE\xFF", 2) === 0) {
        $from = 'UTF-16BE';
        $raw  = substr($raw, 2);
    } elseif (preg_match('/^\s*1\s+CHAR\s+(\S+)/mi', substr($raw, 0, 4000), $m)) {
        $char = strtoupper($m[1]);
        if ($char === 'ANSEL') {
            if (preg_match('/[\x80-\xFF]/', $raw)) {
                throw new RuntimeException('Berkas memakai pengodean ANSEL yang tidak didukung. Ekspor ulang dari aplikasi asalnya dengan pilihan UTF-8.');
            }
            return $raw; // ANSEL tanpa huruf khusus = ASCII biasa
        }
        if (in_array($char, ['ANSI', 'WINDOWS-1252', 'CP1252', 'IBMPC', 'ISO-8859-1', 'LATIN1'], true)) {
            $from = 'Windows-1252';
        }
    }
    if ($from === null) {
        if (preg_match('//u', $raw)) {
            return $raw; // UTF-8 (atau ASCII)
        }
        $from = 'Windows-1252'; // bukan UTF-8 yang sah: pengodean lama yang paling umum
    }
    $out = false;
    if (function_exists('mb_convert_encoding')) {
        $out = @mb_convert_encoding($raw, 'UTF-8', $from);
    } elseif (function_exists('iconv')) {
        $out = @iconv($from, 'UTF-8//IGNORE', $raw);
    }
    if (!is_string($out) || $out === '' || !preg_match('//u', $out)) {
        throw new RuntimeException('Pengodean karakter berkas tidak dapat dibaca. Ekspor ulang dari aplikasi asalnya dengan pilihan UTF-8.');
    }
    return $out;
}

/**
 * Urai GEDCOM menjadi rekaman tingkat 0. Setiap simpul: ['tag', 'value', 'xref', 'kids' => [...]].
 * CONT/CONC digabungkan ke nilai simpul induknya.
 */
function gedParse(string $text): array
{
    $lines   = preg_split('/\r\n|\r|\n/', $text);
    $records = [];
    $stack   = []; // indeks level => referensi simpul
    $bad     = 0;
    foreach ($lines as $line) {
        $line = ltrim($line, " \t\x{FEFF}");
        if ($line === '') {
            continue;
        }
        if (!preg_match('/^(\d{1,2})\s+(?:(@[^@\s]+@)\s+)?([A-Za-z0-9_]+)(?:\s(.*))?$/u', $line, $m)) {
            $bad++;
            continue;
        }
        $level = (int) $m[1];
        $xref  = isset($m[2]) && $m[2] !== '' ? trim($m[2], '@') : null;
        $tag   = strtoupper($m[3]);
        $value = isset($m[4]) ? $m[4] : '';

        if (($tag === 'CONT' || $tag === 'CONC') && $level > 0 && isset($stack[$level - 1])) {
            $parent = &$stack[$level - 1];
            $parent['value'] .= ($tag === 'CONT' ? "\n" : '') . gedUnescape($value);
            unset($parent);
            continue;
        }
        if ($level > 0 && !isset($stack[$level - 1])) {
            $bad++; // tingkat melompat: lewati baris rusak
            continue;
        }
        $node = ['tag' => $tag, 'value' => gedUnescape($value), 'xref' => $xref, 'kids' => []];
        if ($level === 0) {
            $records[] = $node;
            $stack     = [];
            $stack[0]  = &$records[count($records) - 1];
        } else {
            $parent           = &$stack[$level - 1];
            $parent['kids'][] = $node;
            foreach (array_keys($stack) as $l) {
                if ($l >= $level) {
                    unset($stack[$l]);
                }
            }
            $stack[$level] = &$parent['kids'][count($parent['kids']) - 1];
            unset($parent);
        }
    }
    unset($stack);
    return [$records, $bad];
}

function gedUnescape(string $v): string
{
    return str_replace('@@', '@', $v);
}

/** Anak pertama dengan tag tertentu (atau null). */
function gedKid(array $node, string $tag): ?array
{
    foreach ($node['kids'] as $k) {
        if ($k['tag'] === $tag) {
            return $k;
        }
    }
    return null;
}

/** Semua anak dengan tag tertentu. */
function gedKids(array $node, string $tag): array
{
    return array_values(array_filter($node['kids'], function ($k) use ($tag) {
        return $k['tag'] === $tag;
    }));
}

/** Penunjuk "@X@" -> "X" (atau null). */
function gedPtr(?string $v): ?string
{
    return ($v !== null && preg_match('/^@([^@\s]+)@$/', trim($v), $m)) ? $m[1] : null;
}

/** Tahun dari nilai DATE GEDCOM ("12 MAR 1966", "ABT 1920", "BET 1900 AND 1910", "1700/01"). */
function gedYear(?array $event): ?int
{
    return gedDateParts($event)['tahun'];
}

/**
 * Uraikan DATE GEDCOM menjadi ['tahun','bulan','hari','kira'].
 * Bentuk tepat ("12 MAR 1966", "MAR 1966", "1966") disimpan apa adanya; ABT/CAL/EST, BEF/AFT, BET…AND, FROM…TO,
 * dan teks bebas "(...)" ditandai perkiraan dengan memakai tanggal pertama yang disebut. Kalender selain Gregorian
 * (@#DJULIAN@ dll.) hanya diambil tahunnya, sebagai perkiraan.
 */
function gedDateParts(?array $event): array
{
    $none = ['tahun' => null, 'bulan' => null, 'hari' => null, 'kira' => false];
    $date = $event ? gedKid($event, 'DATE') : null;
    if (!$date) {
        return $none;
    }
    $v    = strtoupper(trim($date['value']));
    $kira = false;
    if (preg_match('/^@#D(\w+)@\s*/', $v, $cal)) {
        $v = substr($v, strlen($cal[0]));
        if ($cal[1] !== 'GREGORIAN') {
            $kira = true;
            $v    = preg_replace('/[A-Z]{3,}\s+/', '', $v); // nama bulan kalender lain tidak dipakai
        }
    }
    if (preg_match('/^(ABT|CAL|EST|BEF|AFT|BET|FROM|TO|INT)\b\s*/', $v, $q)) {
        $kira = true;
        $v    = substr($v, strlen($q[0]));
    }
    if (strpos($v, '(') !== false) { // tanggal berupa teks bebas, mis. "INT 1950 (sekitar lebaran)"
        $kira = true;
    }
    $bulanIdx = array_flip(FG_GEDCOM_BULAN);
    if (preg_match('/^(?:(\d{1,2})\s+)?(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\s+(\d{3,4})(?!\d)/', $v, $m)) {
        $tahun = (int) $m[3];
        $bulan = $bulanIdx[$m[2]] + 1;
        $hari  = $m[1] !== '' ? (int) $m[1] : null;
    } elseif (preg_match('/(?<!\d)(\d{3,4})(?!\d)/', $v, $m)) {
        $tahun = (int) $m[1];
        $bulan = null;
        $hari  = null;
    } else {
        return $none;
    }
    if ($tahun < 1000 || $tahun > 2100) {
        return $none;
    }
    if ($hari !== null && !checkdate($bulan, $hari, $tahun)) {
        $hari = null;
    }
    return ['tahun' => $tahun, 'bulan' => $bulan, 'hari' => $hari, 'kira' => $kira];
}

/** Tempat (PLAC) suatu peristiwa, atau null. */
function gedPlace(?array $event): ?string
{
    $pl = $event ? gedKid($event, 'PLAC') : null;
    $v  = $pl ? trim(preg_replace('/\s*,\s*/', ', ', $pl['value']), " ,") : '';
    if ($v === '') {
        return null;
    }
    return function_exists('mb_substr') ? mb_substr($v, 0, 150, 'UTF-8') : substr($v, 0, 150);
}

/** Gabungkan teks catatan: NOTE langsung atau penunjuk ke rekaman NOTE. */
function gedNotes(array $node, array $noteRecs): ?string
{
    $parts = [];
    foreach (gedKids($node, 'NOTE') as $n) {
        $ptr = gedPtr($n['value']);
        $txt = $ptr !== null ? ($noteRecs[$ptr] ?? '') : $n['value'];
        if (trim($txt) !== '') {
            $parts[] = trim($txt);
        }
    }
    return $parts ? implode("\n\n", $parts) : null;
}

/** Hubungan anak dari nilai PEDI / _FREL / _MREL / _FG_HUB_*. */
function gedHub(?string $v): ?string
{
    $v = strtolower(trim((string) $v));
    if ($v === '') {
        return null;
    }
    if (in_array($v, ['kandung', 'angkat', 'tiri'], true)) {
        return $v;
    }
    if (in_array($v, ['birth', 'natural', 'biological'], true)) {
        return 'kandung';
    }
    if (in_array($v, ['adopted', 'foster', 'guardian'], true)) {
        return 'angkat';
    }
    if (in_array($v, ['step', 'stepchild'], true)) {
        return 'tiri';
    }
    return null;
}

/**
 * Ubah isi berkas GEDCOM menjadi data cadangan FamiliaGraph: ['orang' => [...], 'pernikahan' => [...]],
 * ditambah daftar catatan untuk pengguna. Melempar RuntimeException bila berkas bukan GEDCOM.
 */
function gedcomToBackup(string $raw): array
{
    $text = gedDecode($raw);
    if (!preg_match('/^\s*0\s+HEAD\b/u', $text)) {
        throw new RuntimeException('Berkas ini bukan GEDCOM (tidak diawali "0 HEAD").');
    }
    [$records, $bad] = gedParse($text);

    $indi = [];
    $fam  = [];
    $note = [];
    $own  = false;
    $ignored = [];
    foreach ($records as $r) {
        if ($r['tag'] === 'HEAD') {
            $sour = gedKid($r, 'SOUR');
            $own  = $sour !== null && strcasecmp(trim($sour['value']), FG_GEDCOM_SOURCE) === 0;
        } elseif ($r['tag'] === 'INDI' && $r['xref'] !== null) {
            $indi[$r['xref']] = $r;
        } elseif ($r['tag'] === 'FAM' && $r['xref'] !== null) {
            $fam[$r['xref']] = $r;
        } elseif ($r['tag'] === 'NOTE' && $r['xref'] !== null) {
            $note[$r['xref']] = $r['value'];
        } elseif (!in_array($r['tag'], ['TRLR', 'SUBM', 'SUBN'], true)) {
            $ignored[$r['tag']] = ($ignored[$r['tag']] ?? 0) + 1;
        }
    }
    if (!$indi) {
        throw new RuntimeException('Tidak ada data orang (INDI) di dalam berkas GEDCOM ini.');
    }
    if (count($indi) > 50000) {
        throw new RuntimeException('Berkas terlalu besar (lebih dari 50.000 orang).');
    }

    // Nomor urut untuk setiap xref
    $num = [];
    foreach (array_keys($indi) as $i => $x) {
        $num[$x] = $i + 1;
    }

    // Peran di keluarga: untuk menebak jenis kelamin yang tidak tercatat
    $roleSex = [];
    foreach ($fam as $f) {
        $h = gedPtr(($k = gedKid($f, 'HUSB')) ? $k['value'] : null);
        $w = gedPtr(($k = gedKid($f, 'WIFE')) ? $k['value'] : null);
        if ($h !== null) {
            $roleSex[$h] = $roleSex[$h] ?? 'L';
        }
        if ($w !== null) {
            $roleSex[$w] = $roleSex[$w] ?? 'P';
        }
    }

    // Anak -> keluarga tempat ia menjadi anak, dari dua sisi: FAMC di INDI dan CHIL di FAM
    $childFams = []; // xref anak => [famXref => ['pedi'=>?, 'ayah'=>?, 'ibu'=>?, 'urut'=>?]]
    foreach ($fam as $fx => $f) {
        foreach (gedKids($f, 'CHIL') as $i => $c) {
            $cx = gedPtr($c['value']);
            if ($cx === null || !isset($indi[$cx])) {
                continue;
            }
            $frel = gedKid($c, '_FREL');
            $mrel = gedKid($c, '_MREL');
            $childFams[$cx][$fx] = [
                'pedi' => null,
                'ayah' => $frel ? gedHub($frel['value']) : null,
                'ibu'  => $mrel ? gedHub($mrel['value']) : null,
                'urut' => $i + 1,
            ];
        }
    }
    foreach ($indi as $x => $p) {
        foreach (gedKids($p, 'FAMC') as $fc) {
            $fx = gedPtr($fc['value']);
            if ($fx === null || !isset($fam[$fx])) {
                continue;
            }
            $cur  = $childFams[$x][$fx] ?? ['pedi' => null, 'ayah' => null, 'ibu' => null, 'urut' => null];
            $pedi = gedKid($fc, 'PEDI');
            $ha   = gedKid($fc, '_FG_HUB_AYAH');
            $hi   = gedKid($fc, '_FG_HUB_IBU');
            $cur['pedi'] = $pedi ? gedHub($pedi['value']) : $cur['pedi'];
            $cur['ayah'] = $ha ? gedHub($ha['value']) : $cur['ayah'];
            $cur['ibu']  = $hi ? gedHub($hi['value']) : $cur['ibu'];
            $childFams[$x][$fx] = $cur;
        }
    }

    $orang      = [];
    $tanpaNama  = 0;
    $tebakJk    = 0;
    $banyakOrtu = 0;
    $denganFoto = 0;
    foreach ($indi as $x => $p) {
        // Nama
        $nameNode = gedKid($p, 'NAME');
        $nama     = '';
        $npfx = $nsfx = $nick = null;
        if ($nameNode) {
            $nama = trim(preg_replace('/\s+/u', ' ', str_replace('/', ' ', $nameNode['value'])));
            if ($nama === '') {
                $giv  = gedKid($nameNode, 'GIVN');
                $sur  = gedKid($nameNode, 'SURN');
                $nama = trim(($giv ? $giv['value'] : '') . ' ' . ($sur ? $sur['value'] : ''));
            }
            $npfx = ($k = gedKid($nameNode, 'NPFX')) ? trim($k['value']) : null;
            $nsfx = ($k = gedKid($nameNode, 'NSFX')) ? trim($k['value']) : null;
            $nick = ($k = gedKid($nameNode, 'NICK')) ? trim($k['value']) : null;
            // Banyak aplikasi menulis gelar juga di dalam nama: jangan ganda
            if ($npfx && stripos($nama, $npfx . ' ') === 0) {
                $nama = trim(substr($nama, strlen($npfx)));
            }
            if ($nsfx && preg_match('/[ ,]+' . preg_quote($nsfx, '/') . '$/u', $nama)) {
                $nama = trim(preg_replace('/[ ,]+' . preg_quote($nsfx, '/') . '$/u', '', $nama));
            }
        }
        if ($nama === '') {
            $nama = '(tanpa nama)';
            $tanpaNama++;
        }

        // Jenis kelamin
        $sexNode = gedKid($p, 'SEX');
        $sex     = $sexNode ? strtoupper(substr(trim($sexNode['value']), 0, 1)) : '';
        $catatan = gedNotes($p, $note);
        if ($sex === 'M') {
            $jk = 'L';
        } elseif ($sex === 'F') {
            $jk = 'P';
        } else {
            $jk = $roleSex[$x] ?? 'L';
            $tebakJk++;
            $catatan = trim(($catatan ? $catatan . "\n\n" : '') . '[Impor GEDCOM: jenis kelamin tidak tercatat, diisi otomatis — mohon periksa.]');
        }

        // Peristiwa
        $birt  = gedKid($p, 'BIRT') ?: gedKid($p, 'CHR') ?: gedKid($p, 'BAPM');
        $deat  = gedKid($p, 'DEAT');
        $buri  = gedKid($p, 'BURI') ?: gedKid($p, 'CREM');
        $wafat = $deat !== null || $buri !== null;
        $occu  = array_filter(array_map(function ($o) {
            return trim($o['value']);
        }, gedKids($p, 'OCCU')));
        if ($occu) {
            $catatan = trim(($catatan ? $catatan . "\n\n" : '') . 'Pekerjaan: ' . implode(', ', $occu));
        }

        // Alamat: RESI terakhir (ADDR + kota/negara, atau tempat)
        $alamat = null;
        $resis  = gedKids($p, 'RESI');
        if ($resis) {
            $resi  = end($resis);
            $addr  = gedKid($resi, 'ADDR');
            $parts = [];
            if ($addr) {
                $parts[] = trim($addr['value']);
                foreach (['CITY', 'STAE', 'POST', 'CTRY'] as $t) {
                    if (($k = gedKid($addr, $t)) && trim($k['value']) !== '' && stripos($parts[0], trim($k['value'])) === false) {
                        $parts[] = trim($k['value']);
                    }
                }
            } elseif (($pl = gedKid($resi, 'PLAC'))) {
                $parts[] = trim($pl['value']);
            } elseif (trim($resi['value']) !== '') {
                $parts[] = trim($resi['value']);
            }
            $alamat = trim(implode(', ', array_filter($parts))) ?: null;
        }
        if (gedKid($p, 'OBJE')) {
            $denganFoto++;
        }

        // Orang tua: pilih keluarga kandung lebih dulu
        $idAyah = $idIbu = null;
        $hubAyah = $hubIbu = 'kandung';
        $anakKe = null;
        $cands  = $childFams[$x] ?? [];
        if (count($cands) > 1) {
            $banyakOrtu++;
            uksort($cands, function ($a, $b) use ($cands) {
                $ra = in_array($cands[$a]['pedi'], [null, 'kandung'], true) ? 0 : 1;
                $rb = in_array($cands[$b]['pedi'], [null, 'kandung'], true) ? 0 : 1;
                return $ra <=> $rb;
            });
        }
        if ($cands) {
            $fx = array_key_first($cands);
            $c  = $cands[$fx];
            $f  = $fam[$fx];
            $h  = gedPtr(($k = gedKid($f, 'HUSB')) ? $k['value'] : null);
            $w  = gedPtr(($k = gedKid($f, 'WIFE')) ? $k['value'] : null);
            $idAyah  = ($h !== null && isset($num[$h])) ? $num[$h] : null;
            $idIbu   = ($w !== null && isset($num[$w])) ? $num[$w] : null;
            $hubAyah = $c['ayah'] ?? $c['pedi'] ?? 'kandung';
            $hubIbu  = $c['ibu'] ?? $c['pedi'] ?? 'kandung';
            if (!$own && $c['urut'] !== null) {
                $anakKe = $c['urut']; // urutan CHIL dalam GEDCOM = urutan kelahiran
            }
        }
        if (($k = gedKid($p, '_FG_ANAK_KE')) && is_numeric(trim($k['value']))) {
            $anakKe = (int) trim($k['value']);
        }

        $dl = gedDateParts($birt);
        $dw = $wafat ? gedDateParts($deat ?: $buri) : gedDateParts(null);
        if ($wafat && $dw['tahun'] === null && $deat && $buri) {
            $dw = gedDateParts($buri); // tanggal wafat kosong tetapi tanggal pemakaman ada
        }
        $orang[] = [
            'id'             => $num[$x],
            'nama_lengkap'   => $nama,
            'nama_panggilan' => $nick,
            'gelar_depan'    => $npfx,
            'gelar_belakang' => $nsfx,
            'jenis_kelamin'  => $jk,
            'tahun_lahir'    => $dl['tahun'],
            'bulan_lahir'    => $dl['bulan'],
            'hari_lahir'     => $dl['hari'],
            'lahir_kira'     => $dl['kira'],
            'tempat_lahir'   => gedPlace($birt),
            'masih_hidup'    => !$wafat,
            'tahun_wafat'    => $dw['tahun'],
            'bulan_wafat'    => $dw['bulan'],
            'hari_wafat'     => $dw['hari'],
            'wafat_kira'     => $dw['kira'],
            'tempat_wafat'   => $wafat ? (gedPlace($deat) ?? gedPlace($buri)) : null,
            'alamat'         => $alamat,
            'catatan'        => $catatan,
            'anak_ke'        => $anakKe,
            'id_ayah'        => $idAyah,
            'id_ibu'         => $idIbu,
            'hubungan_ayah'  => $hubAyah,
            'hubungan_ibu'   => $hubIbu,
        ];
    }

    // Pernikahan: keluarga dengan dua pasangan. Untuk berkas dari FamiliaGraph sendiri, hanya yang bertanda
    // MARR/DIV (keluarga lain hanya menghubungkan anak dengan orang tuanya, tanpa catatan pernikahan).
    $pernikahan = [];
    foreach ($fam as $fx => $f) {
        $h = gedPtr(($k = gedKid($f, 'HUSB')) ? $k['value'] : null);
        $w = gedPtr(($k = gedKid($f, 'WIFE')) ? $k['value'] : null);
        if ($h === null || $w === null || !isset($num[$h]) || !isset($num[$w])) {
            continue;
        }
        $marr = gedKid($f, 'MARR');
        $div  = gedKid($f, 'DIV');
        if ($own && !$marr && !$div) {
            continue;
        }
        $pernikahan[] = [
            'id_suami'      => $num[$h],
            'id_istri'      => $num[$w],
            'tahun_menikah' => gedYear($marr),
            'status'        => $div ? 'cerai' : 'menikah',
            'tahun_cerai'   => $div ? gedYear($div) : null,
            'catatan'       => gedNotes($f, $note),
        ];
    }

    $catatan = [];
    if (!$own) {
        $catatan[] = 'Berkas berasal dari aplikasi lain. Tanggal berupa rentang (mis. "antara 1900 dan 1910") atau kalender selain Masehi disimpan sebagai perkiraan.';
    }
    if ($tanpaNama) {
        $catatan[] = "$tanpaNama orang tidak memiliki nama di berkas dan dicatat sebagai \"(tanpa nama)\".";
    }
    if ($tebakJk) {
        $catatan[] = "$tebakJk orang tidak memiliki jenis kelamin di berkas; diisi otomatis dari perannya dalam keluarga (atau laki-laki) dan diberi catatan untuk diperiksa.";
    }
    if ($banyakOrtu) {
        $catatan[] = "$banyakOrtu orang tercatat di lebih dari satu keluarga orang tua (mis. kandung dan angkat); hanya satu yang dipakai, keluarga kandung diutamakan.";
    }
    if ($denganFoto) {
        $catatan[] = "Foto/media pada $denganFoto orang tidak ikut diimpor (berkas gambar tidak ada di dalam GEDCOM).";
    }
    if ($bad) {
        $catatan[] = "$bad baris yang tidak sesuai format GEDCOM dilewati.";
    }
    if ($ignored) {
        $list = [];
        foreach ($ignored as $t => $n) {
            $list[] = "$n $t";
        }
        $catatan[] = 'Rekaman yang tidak dipakai FamiliaGraph dilewati: ' . implode(', ', $list) . ' (mis. SOUR = sumber, OBJE = media, REPO = arsip).';
    }

    return [[
        'aplikasi'      => 'GEDCOM' . ($own ? ' (FamiliaGraph)' : ''),
        'diekspor_pada' => null,
        'orang'         => $orang,
        'pernikahan'    => $pernikahan,
    ], $catatan];
}
