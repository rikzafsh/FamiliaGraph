<?php
/**
 * image.php — Pembersihan foto yang diunggah.
 *
 * Foto dari ponsel biasanya membawa metadata EXIF/XMP: lokasi GPS, waktu pemotretan, merek dan nomor seri
 * perangkat, kadang juga gambar kecil (thumbnail) atau gambar tambahan. Untuk aplikasi keluarga, lokasi GPS
 * berarti alamat rumah ikut tersebar ke siapa pun yang bisa membuka foto. Karena itu SETIAP foto dibersihkan:
 *
 *  1. Jika ekstensi GD tersedia: foto digambar ulang (re-encode). Hasilnya bebas metadata, arah putar foto
 *     ponsel (EXIF Orientation) diterapkan lebih dulu agar tidak miring, dan foto yang terlalu besar diperkecil.
 *  2. Jika GD tidak tersedia atau gagal: metadata dibuang langsung dari berkas (tanpa mengubah gambar).
 *     Dipakai juga oleh tools/strip_exif.php untuk membersihkan foto lama.
 *
 * Jika keduanya gagal, foto ditolak — lebih baik tidak menyimpan foto daripada menyimpan lokasi rumah.
 */

// Sisi terpanjang foto setelah diperkecil (piksel). Bisa diubah lewat config.local.php.
if (!defined('FOTO_MAX_DIM')) {
    define('FOTO_MAX_DIM', 1600);
}

/**
 * Bersihkan foto $src (jenis $mime) dan tulis hasilnya ke $dest.
 * Mengembalikan null bila berhasil, atau pesan galat untuk pengguna.
 */
function imageSanitizeUpload(string $src, string $mime, string $dest, int $maxDim = FOTO_MAX_DIM): ?string
{
    if (imageReencodeGd($src, $mime, $dest, $maxDim)) {
        return null;
    }
    $bytes = @file_get_contents($src);
    $clean = ($bytes === false) ? null : imageStripMetadata($bytes, $mime);
    if ($clean === null) {
        return 'Foto tidak dapat diproses. Coba simpan ulang foto sebagai JPG atau PNG, lalu unggah kembali';
    }
    if (@file_put_contents($dest, $clean) === false) {
        return 'Folder "uploads" tidak dapat ditulis oleh server. Periksa hak akses folder tersebut';
    }
    return null;
}

/** Batas memori PHP dalam byte (-1 = tanpa batas). */
function imageMemoryLimit(): int
{
    $v = trim((string) ini_get('memory_limit'));
    if ($v === '' || $v === '-1') {
        return -1;
    }
    $num  = (int) $v;
    $unit = strtolower(substr($v, -1));
    if ($unit === 'g') {
        $num *= 1024 * 1024 * 1024;
    } elseif ($unit === 'm') {
        $num *= 1024 * 1024;
    } elseif ($unit === 'k') {
        $num *= 1024;
    }
    return $num;
}

/** Terapkan EXIF Orientation (foto ponsel) sebelum metadata dibuang. */
function imageApplyOrientation($img, string $path)
{
    if (!function_exists('exif_read_data')) {
        return $img;
    }
    $exif = @exif_read_data($path);
    $o    = is_array($exif) && isset($exif['Orientation']) ? (int) $exif['Orientation'] : 1;
    $flipH = function ($im) {
        if (function_exists('imageflip')) {
            imageflip($im, IMG_FLIP_HORIZONTAL);
        }
        return $im;
    };
    $rotate = function ($im, int $deg) {
        $r = imagerotate($im, $deg, 0); // sudut berlawanan arah jarum jam
        if ($r === false) {
            return $im;
        }
        imagedestroy($im);
        return $r;
    };
    switch ($o) {
        case 2: return $flipH($img);
        case 3: return $rotate($img, 180);
        case 4:
            if (function_exists('imageflip')) {
                imageflip($img, IMG_FLIP_VERTICAL);
            }
            return $img;
        case 5: return $flipH($rotate($img, 270));
        case 6: return $rotate($img, 270);
        case 7: return $flipH($rotate($img, 90));
        case 8: return $rotate($img, 90);
        default: return $img;
    }
}

/** Gambar ulang foto lewat GD (bebas metadata, arah putar benar, diperkecil). False bila tidak bisa. */
function imageReencodeGd(string $src, string $mime, string $dest, int $maxDim): bool
{
    $fn = [
        'image/jpeg' => ['imagecreatefromjpeg', 'imagejpeg'],
        'image/png'  => ['imagecreatefrompng', 'imagepng'],
        'image/webp' => ['imagecreatefromwebp', 'imagewebp'],
    ];
    if (!isset($fn[$mime]) || !function_exists('imagecreatetruecolor')
        || !function_exists($fn[$mime][0]) || !function_exists($fn[$mime][1])) {
        return false;
    }
    $info = @getimagesize($src);
    if (!$info || $info[0] < 1 || $info[1] < 1) {
        return false;
    }

    // Perkiraan kebutuhan memori GD (sekitar 5 byte/piksel untuk sumber + hasil). Jika tidak cukup,
    // jangan memaksa (PHP akan berhenti dengan fatal error) — pakai pembersihan tanpa GD saja.
    $scale = min(1, $maxDim / max($info[0], $info[1]));
    $need  = (int) ($info[0] * $info[1] * 5 + ($info[0] * $scale) * ($info[1] * $scale) * 5 + 8 * 1024 * 1024);
    $limit = imageMemoryLimit();
    if ($limit !== -1 && memory_get_usage() + $need > $limit) {
        return false;
    }

    $img = @$fn[$mime][0]($src);
    if (!$img) {
        return false; // mis. WEBP beranimasi: GD tidak mendukung
    }
    if ($mime === 'image/jpeg') {
        $img = imageApplyOrientation($img, $src);
    }

    $w     = imagesx($img);
    $h     = imagesy($img);
    $scale = min(1, $maxDim / max($w, $h));
    $alpha = $mime !== 'image/jpeg';
    if ($scale < 1) {
        $nw  = max(1, (int) round($w * $scale));
        $nh  = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        if ($alpha) {
            imagealphablending($dst, false);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        }
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img);
        $img = $dst;
    }
    if ($alpha) {
        imagesavealpha($img, true);
    }

    switch ($mime) {
        case 'image/jpeg':
            if (function_exists('imageinterlace')) {
                imageinterlace($img, true);
            }
            $ok = imagejpeg($img, $dest, 85);
            break;
        case 'image/png':
            $ok = imagepng($img, $dest, 6);
            break;
        default:
            $ok = imagewebp($img, $dest, 85);
    }
    imagedestroy($img);

    if (!$ok || !is_file($dest) || @getimagesize($dest) === false) {
        @unlink($dest);
        return false;
    }
    return true;
}

/* ------------------------------------------------------------------ */
/* Pembersihan metadata tanpa GD (gambar tidak diubah sama sekali)      */
/* ------------------------------------------------------------------ */

/** Buang metadata dari isi berkas. Mengembalikan isi yang bersih, atau null jika format tidak dikenali/rusak. */
function imageStripMetadata(string $bytes, string $mime): ?string
{
    switch ($mime) {
        case 'image/jpeg': return jpegStripMetadata($bytes);
        case 'image/png':  return pngStripMetadata($bytes);
        case 'image/webp': return webpStripMetadata($bytes);
        default:           return null;
    }
}

/** Jenis gambar dari tanda tangan berkas (tanpa ekstensi fileinfo). */
function imageSniffMime(string $bytes): ?string
{
    if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0) {
        return 'image/jpeg';
    }
    if (strncmp($bytes, "\x89PNG\r\n\x1a\n", 8) === 0) {
        return 'image/png';
    }
    if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
        return 'image/webp';
    }
    return null;
}

/**
 * JPEG: buang APP1 (EXIF/XMP), APP2 selain profil warna ICC (mis. MPF yang menunjuk gambar tambahan),
 * APP3–APP13 & APP15 (mis. IPTC/Photoshop), komentar (COM), dan semua data setelah penanda akhir (EOI) —
 * beberapa ponsel menempelkan gambar tambahan beserta EXIF-nya di sana.
 */
function jpegStripMetadata(string $d): ?string
{
    $n = strlen($d);
    if ($n < 4 || substr($d, 0, 2) !== "\xFF\xD8") {
        return null;
    }
    $out = "\xFF\xD8";
    $i   = 2;
    while ($i < $n) {
        if ($d[$i] !== "\xFF") {
            return null;
        }
        while ($i < $n && $d[$i] === "\xFF") { // byte pengisi
            $i++;
        }
        if ($i >= $n) {
            return null;
        }
        $m = ord($d[$i]);
        $i++;

        if ($m === 0xD9) { // EOI: selesai, buang apa pun yang menempel sesudahnya
            return $out . "\xFF\xD9";
        }
        if (($m >= 0xD0 && $m <= 0xD7) || $m === 0x01) { // penanda tanpa panjang
            $out .= "\xFF" . chr($m);
            continue;
        }
        if ($i + 2 > $n) {
            return null;
        }
        $len = unpack('n', substr($d, $i, 2))[1];
        if ($len < 2 || $i + $len > $n) {
            return null;
        }
        $seg = substr($d, $i, $len);
        $i  += $len;

        $drop = false;
        if ($m === 0xFE || $m === 0xE1 || ($m >= 0xE3 && $m <= 0xED) || $m === 0xEF) {
            $drop = true;
        } elseif ($m === 0xE2) {
            $drop = substr($seg, 2, 12) !== "ICC_PROFILE\0"; // profil warna dipertahankan
        }
        if (!$drop) {
            $out .= "\xFF" . chr($m) . $seg;
        }

        if ($m === 0xDA) { // SOS: salin data gambar sampai penanda berikutnya
            $start = $i;
            while (true) {
                $p = strpos($d, "\xFF", $i);
                if ($p === false || $p + 1 >= $n) {
                    return null;
                }
                $b = ord($d[$p + 1]);
                if ($b === 0x00 || ($b >= 0xD0 && $b <= 0xD7)) {
                    $i = $p + 2; // byte isian atau penanda restart: masih bagian data gambar
                    continue;
                }
                if ($b === 0xFF) {
                    $i = $p + 1;
                    continue;
                }
                $out .= substr($d, $start, $p - $start);
                $i = $p;
                break;
            }
        }
    }
    return null;
}

/** PNG: buang chunk eXIf, tEXt, zTXt, iTXt (tempat XMP), tIME, dan data setelah IEND. */
function pngStripMetadata(string $d): ?string
{
    $sig = "\x89PNG\r\n\x1a\n";
    $n   = strlen($d);
    if (strncmp($d, $sig, 8) !== 0) {
        return null;
    }
    $drop = ['eXIf' => 1, 'tEXt' => 1, 'zTXt' => 1, 'iTXt' => 1, 'tIME' => 1];
    $out  = $sig;
    $i    = 8;
    while ($i + 12 <= $n) {
        $len  = unpack('N', substr($d, $i, 4))[1];
        $type = substr($d, $i + 4, 4);
        if ($len > $n - $i - 12) {
            return null;
        }
        if (!isset($drop[$type])) {
            $out .= substr($d, $i, 12 + $len);
        }
        $i += 12 + $len;
        if ($type === 'IEND') {
            return $out;
        }
    }
    return null;
}

/** WEBP: buang chunk EXIF dan XMP, lalu matikan penandanya di header VP8X. */
function webpStripMetadata(string $d): ?string
{
    $n = strlen($d);
    if ($n < 12 || substr($d, 0, 4) !== 'RIFF' || substr($d, 8, 4) !== 'WEBP') {
        return null;
    }
    $end  = min($n, 8 + unpack('V', substr($d, 4, 4))[1]);
    $body = 'WEBP';
    $i    = 12;
    while ($i + 8 <= $end) {
        $type = substr($d, $i, 4);
        $len  = unpack('V', substr($d, $i + 4, 4))[1];
        if ($len > $end - $i - 8) {
            return null;
        }
        $payload = substr($d, $i + 8, $len);
        $i += 8 + $len + ($len & 1);
        if ($type === 'EXIF' || $type === 'XMP ') {
            continue;
        }
        if ($type === 'VP8X' && $len >= 1) {
            $payload[0] = chr(ord($payload[0]) & ~0x0C); // bit EXIF (0x08) dan XMP (0x04)
        }
        $body .= $type . pack('V', $len) . $payload . (($len & 1) ? "\0" : '');
    }
    if ($body === 'WEBP') {
        return null;
    }
    return 'RIFF' . pack('V', strlen($body)) . $body;
}
