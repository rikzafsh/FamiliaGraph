<?php
/**
 * tools/build-icons.php — Membuat includes/icons.php (sprite ikon SVG) dari Lucide + ikon khusus FamiliaGraph.
 *
 * Ikon antarmuka diambil dari Lucide (https://lucide.dev, lisensi ISC — lihat THIRD-PARTY-NOTICES.md).
 * Untuk menambah/mengganti ikon:
 *   1. npm install lucide-static   (di folder mana saja)
 *   2. ubah daftar $LUCIDE di bawah
 *   3. php tools/build-icons.php /path/ke/node_modules/lucide-static
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Jalankan dari terminal.');
}

// nama ikon di FamiliaGraph => nama berkas Lucide
$LUCIDE = [
    'home'      => 'house',
    'tree'      => 'network',
    'users'     => 'users',
    'link'      => 'link',
    'crown'     => 'crown',
    'history'   => 'history',
    'sun'       => 'sun',
    'moon'      => 'moon',
    'folder'    => 'folder-open',
    'logout'    => 'log-out',
    'user'      => 'user-round',
    'printer'   => 'printer',
    'download'  => 'download',
    'upload'    => 'upload',
    'backup'    => 'hard-drive-download',
    'lock'      => 'lock',
    'sprout'    => 'sprout',
    'check-circle' => 'circle-check',
    'check'     => 'check',
    'x'         => 'x',
    'pencil'    => 'pencil',
    'share'     => 'share-2',
    'chevron'   => 'chevron-down',
    'plus'      => 'plus',
    'minus'     => 'minus',
    'fit'       => 'maximize',
    'expand'    => 'unfold-vertical',
    'collapse'  => 'fold-vertical',
    'swap'      => 'arrow-left-right',
    'jump'      => 'arrow-up-right',
    'undo'      => 'undo-2',
    'fullscreen'      => 'expand',
    'fullscreen-exit' => 'shrink',
    'arrow'     => 'arrow-right',
];

// Ikon khusus (viewBox 24, gaya garis yang sama dengan Lucide)
$CUSTOM = [
    // Logo: bagan silsilah — satu leluhur bercabang ke dua keturunan
    'logo' => '<circle cx="12" cy="5" r="2.6"/><circle cx="5.5" cy="18.5" r="2.6"/><circle cx="18.5" cy="18.5" r="2.6"/>'
            . '<path d="M12 7.6V11"/><path d="M5.5 15.9v-2.4a2.5 2.5 0 0 1 2.5-2.5h8a2.5 2.5 0 0 1 2.5 2.5v2.4"/>',
    // Menikah: dua cincin bertaut
    'rings' => '<circle cx="8.5" cy="12" r="6"/><circle cx="15.5" cy="12" r="6"/>',
    // Bercerai: dua cincin terpisah, dipisah garis miring
    'rings-broken' => '<circle cx="6" cy="12" r="4.5"/><circle cx="18" cy="12" r="4.5"/><path d="m13.5 4-3 16"/>',
];

$dir = rtrim($argv[1] ?? '', '/') . '/icons';
if (!is_dir($dir)) {
    fwrite(STDERR, "Pemakaian: php tools/build-icons.php /path/ke/node_modules/lucide-static\n");
    exit(1);
}
$pkg = json_decode((string) @file_get_contents(dirname($dir) . '/package.json'), true);

$symbols = [];
foreach ($LUCIDE as $name => $file) {
    $svg = @file_get_contents("$dir/$file.svg");
    if ($svg === false || !preg_match('#<svg[^>]*>(.*)</svg>#s', $svg, $m)) {
        fwrite(STDERR, "Ikon Lucide tidak ditemukan: $file\n");
        exit(1);
    }
    $inner = trim(preg_replace('/\s+/', ' ', preg_replace('/<!--.*?-->/s', '', $m[1])));
    $symbols[$name] = $inner;
}
foreach ($CUSTOM as $name => $inner) {
    $symbols[$name] = $inner;
}
ksort($symbols);

$sprite = '<svg xmlns="http://www.w3.org/2000/svg" class="icon-sprite" aria-hidden="true" focusable="false" style="position:absolute;width:0;height:0;overflow:hidden">';
foreach ($symbols as $name => $inner) {
    $sprite .= "\n" . '<symbol id="i-' . $name . '" viewBox="0 0 24 24">' . $inner . '</symbol>';
}
$sprite .= "\n</svg>";

// Favicon: logo putih di atas kotak berwarna merek (data URI, tanpa berkas terpisah)
$favicon = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">'
    . '<rect width="24" height="24" rx="6" fill="#1f7a5e"/><g fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" '
    . 'stroke-linejoin="round" transform="translate(3 3) scale(.75)">' . $CUSTOM['logo'] . '</g></svg>');

$out = "<?php\n/**\n * icons.php — DIBUAT OTOMATIS oleh tools/build-icons.php; jangan diubah manual.\n"
     . " * Ikon dari Lucide " . ($pkg['version'] ?? '') . " (lisensi ISC, lihat THIRD-PARTY-NOTICES.md) + ikon khusus FamiliaGraph.\n"
     . " * Pakai: echo fgIconSprite(); sekali di <body>, lalu icon('nama') di mana saja (JS: ic('nama')).\n */\n\n"
     . "const FG_FAVICON = " . var_export($favicon, true) . ";\n\n"
     . "const FG_ICON_NAMES = " . var_export(array_keys($symbols), true) . ";\n\n"
     . "function fgIconSprite(): string\n{\n    return <<<'SVG'\n" . $sprite . "\nSVG;\n}\n\n"
     . "/** <svg> yang merujuk satu ikon di sprite. Dekoratif (aria-hidden): beri teks/aria-label pada elemen induknya. */\n"
     . "function icon(string \$name, string \$class = ''): string\n{\n"
     . "    return '<svg class=\"ic' . (\$class !== '' ? ' ' . htmlspecialchars(\$class, ENT_QUOTES) : '') . '\" aria-hidden=\"true\" focusable=\"false\"><use href=\"#i-'\n"
     . "        . htmlspecialchars(\$name, ENT_QUOTES) . '\"></use></svg>';\n}\n";
file_put_contents(__DIR__ . '/../includes/icons.php', $out);
echo count($symbols) . " ikon ditulis ke includes/icons.php (Lucide " . ($pkg['version'] ?? '?') . ").\n";
