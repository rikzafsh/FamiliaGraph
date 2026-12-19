<?php
/**
 * tanggal.php — Tanggal lahir/wafat yang boleh sebagian: tahun saja, bulan+tahun, atau lengkap.
 * Tahun tetap menjadi patokan (dipakai untuk usia, generasi, urutan, suksesi); bulan dan hari bersifat tambahan.
 * "Perkiraan" (kira) berarti tanggalnya tidak pasti, ditampilkan dengan tanda ± (GEDCOM: ABT).
 */

const FG_BULAN_PANJANG = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

/** Pesan galat untuk kombinasi tanggal yang tidak sah, atau null. $label mis. "lahir". */
function tanggalProblem(?int $tahun, ?int $bulan, ?int $hari, string $label): ?string
{
    if ($bulan !== null && ($bulan < 1 || $bulan > 12)) {
        return "Bulan $label tidak valid";
    }
    if ($hari !== null && ($hari < 1 || $hari > 31)) {
        return "Tanggal $label harus antara 1 dan 31";
    }
    if ($hari !== null && $bulan === null) {
        return "Pilih bulan $label bila tanggalnya diisi";
    }
    if ($bulan !== null && $tahun === null) {
        return "Isi tahun $label bila bulannya diisi";
    }
    if ($hari !== null && !checkdate($bulan, $hari, $tahun)) {
        return 'Tanggal ' . $label . ' ' . $hari . ' ' . FG_BULAN_PANJANG[$bulan - 1] . ' ' . $tahun . ' tidak ada di kalender';
    }
    return null;
}

/** Bandingkan dua tanggal sebagian: -1, 0, 1; null bila tidak dapat dibandingkan (bagian yang sama tidak lengkap). */
function tanggalCompare(?int $t1, ?int $b1, ?int $h1, ?int $t2, ?int $b2, ?int $h2): ?int
{
    if ($t1 === null || $t2 === null) {
        return null;
    }
    if ($t1 !== $t2) {
        return $t1 <=> $t2;
    }
    if ($b1 === null || $b2 === null) {
        return 0;
    }
    if ($b1 !== $b2) {
        return $b1 <=> $b2;
    }
    if ($h1 === null || $h2 === null) {
        return 0;
    }
    return $h1 <=> $h2;
}

/** Tanggal sebagian dalam bentuk ISO untuk CSV: "1966", "1966-03", "1966-03-12", diawali "sekitar " bila perkiraan. */
function tanggalIso(?int $tahun, ?int $bulan, ?int $hari, bool $kira): string
{
    if ($tahun === null) {
        return '';
    }
    $s = sprintf('%04d', $tahun);
    if ($bulan !== null) {
        $s .= sprintf('-%02d', $bulan);
        if ($hari !== null) {
            $s .= sprintf('-%02d', $hari);
        }
    }
    return ($kira ? 'sekitar ' : '') . $s;
}
