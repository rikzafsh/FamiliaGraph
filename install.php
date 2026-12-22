<?php
/**
 * install.php — Pemasangan FamiliaGraph dalam satu halaman.
 * Membuat database + tabel, membuat akun admin, dan (opsional) mengisi contoh keluarga.
 * Aman dijalankan pada database lama: data yang sudah ada tidak diubah.
 * Setelah ada akun admin, halaman ini otomatis terkunci.
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/seed.php';
require_once __DIR__ . '/includes/dberror.php';

startSession();
sendSecurityHeaders('page');

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Pemeriksaan lingkungan: [label, lulus?, petunjuk (teks, atau daftar langkah)] */
function systemChecks(): array
{
    $dbProblem = extension_loaded('pdo_mysql') ? dbHealthProblem() : null;
    $dbHelp    = $dbProblem ? dbErrorHelp($dbProblem) : null;
    $dbHint    = $dbHelp
        ? array_merge([$dbHelp['judul']], $dbHelp['langkah'])
        : ($dbProblem ? 'Galat: ' . $dbProblem->getMessage() : '');
    $uploadOk = (is_dir(UPLOAD_DIR) && is_writable(UPLOAD_DIR)) || (!is_dir(UPLOAD_DIR) && @mkdir(UPLOAD_DIR, 0755, true));
    return [
        ['PHP versi 7.4 atau lebih baru (terpasang ' . PHP_VERSION . ')', version_compare(PHP_VERSION, '7.4.0', '>='), 'Perbarui PHP Anda.'],
        ['Ekstensi PDO MySQL', extension_loaded('pdo_mysql'), 'Aktifkan extension=pdo_mysql di php.ini lalu restart server.'],
        ['Database dapat diakses (' . DB_HOST . ':' . DB_PORT . ', database ' . DB_NAME . ')', $dbProblem === null, $dbHint],
        ['Folder uploads dapat ditulis (untuk foto)', $uploadOk, 'Ubah hak akses folder "uploads" agar dapat ditulis oleh web server.'],
        ['Ekstensi fileinfo (validasi foto, opsional)', extension_loaded('fileinfo'), 'Tidak wajib, tetapi disarankan diaktifkan.'],
        ['Ekstensi GD (foto diperkecil & arah putarnya dirapikan, opsional)', extension_loaded('gd'),
            'Tidak wajib: tanpa GD, metadata foto (termasuk lokasi GPS) tetap dibuang, tetapi foto tidak diperkecil. Aktifkan extension=gd di php.ini.'],
        ['Akun database memakai kata sandi (opsional di komputer sendiri)', DB_PASS !== '' || in_array(strtolower(DB_HOST), ['localhost', '127.0.0.1', '::1'], true),
            'Database di server lain diakses tanpa kata sandi. Buat pengguna database khusus berkata sandi dan isi DB_USER/DB_PASS di config.local.php.'],
    ];
}

$error     = null;
$errorSteps = [];
$done      = false;
$seeded    = false;
$installed = false;
$dbReady   = true;

// Sudah terpasang? Kunci halaman ini.
try {
    $installed = !needsInstall();
} catch (Throwable $e) {
    $installed = false;
}

if (!$installed && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $sent = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals(csrfToken(), $sent)) {
        $error = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm  = (string) ($_POST['confirm'] ?? '');
        $demo     = !empty($_POST['demo']);
        $namaDok  = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nama_dokumen'] ?? '')));
        if ($namaDok === '') {
            $namaDok = 'Keluarga Saya';
        }

        if (($p = usernameProblem($username)) !== null) {
            $error = $p;
        } elseif (($p = passwordProblem($password, $username)) !== null) {
            $error = $p;
        } elseif ($password !== $confirm) {
            $error = 'Konfirmasi kata sandi tidak sama.';
        } elseif (textLen($namaDok) > 120) {
            $error = 'Nama dokumen maksimal 120 karakter.';
        } else {
            try {
                // 1) Buat database bila belum ada
                $server = connectDb(false);
                $server->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', DB_NAME)
                    . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

                // 2) Buat tabel (aman untuk database lama)
                $pdo = connectDb(true);
                installSchema($pdo);

                // 3) Buat akun admin (akun pertama selalu pengelola akun)
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $ins  = $pdo->prepare('INSERT INTO pengguna (username, password_hash, pengelola) VALUES (?, ?, 1)');
                $ins->execute([$username, $hash]);
                $uid = (int) $pdo->lastInsertId();

                // 4) Dokumen: data lama tanpa pemilik menjadi milik admin ini; bila belum punya dokumen, buat satu
                $pdo->prepare('UPDATE dokumen SET id_pemilik = ? WHERE id_pemilik IS NULL')->execute([$uid]);
                $st = $pdo->prepare('SELECT MIN(id) FROM dokumen WHERE id_pemilik = ?');
                $st->execute([$uid]);
                $docId = (int) $st->fetchColumn();
                if ($docId === 0) {
                    $docId = docCreate($pdo, $namaDok, null, $uid);
                }

                // 5) Contoh data (hanya jika dokumen masih kosong)
                if ($demo) {
                    $seeded = seedDemoData($pdo, $docId);
                }
                $done = true;
            } catch (Throwable $e) {
                $dbReady = false;
                $help    = dbErrorHelp($e);
                $error   = $help ? $help['judul']
                         : 'Tidak dapat menyiapkan database. Pastikan MySQL/MariaDB sedang berjalan dan pengaturan di config.php benar '
                         . '(host: ' . DB_HOST . ', port: ' . DB_PORT . ', pengguna: ' . DB_USER . ').';
                $errorSteps = $help ? $help['langkah'] : [];
                $detail  = $e->getMessage();
            }
        }
    }
}

$checks   = systemChecks();
$allOk    = true;
foreach ($checks as $c) {
    // fileinfo bersifat opsional
    if (!$c[1] && strpos($c[0], 'opsional') === false) {
        $allOk = false;
    }
}
$token = csrfToken();
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Pasang <?= h(APP_NAME) ?></title>
<link rel="icon" href="<?= h(FG_FAVICON) ?>">
<style>
    :root { --brand:#1f6f5c; --brand-d:#165244; --bg:#f3f6f4; --card:#fff; --text:#1f2d27; --muted:#62736b; --line:#dbe3df; --bad:#b3372c; --good:#1f7a4d; }
    * { box-sizing: border-box; }
    body { margin:0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; background:var(--bg); color:var(--text); line-height:1.5; }
    .wrap { max-width: 560px; margin: 0 auto; padding: 32px 16px 64px; }
    .brand { display:flex; align-items:center; gap:10px; font-size:1.5rem; font-weight:700; color:var(--brand-d); margin-bottom:4px; }
    .sub { color:var(--muted); margin:0 0 20px; }
    .card { background:var(--card); border:1px solid var(--line); border-radius:14px; padding:22px; box-shadow:0 2px 10px rgba(0,0,0,.05); margin-bottom:16px; }
    h2 { margin:0 0 12px; font-size:1.1rem; }
    ul.checks { list-style:none; padding:0; margin:0; }
    ul.checks li { display:flex; gap:10px; padding:6px 0; font-size:.95rem; }
    .ok { color:var(--good); } .no { color:var(--bad); }
    .sr-only { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }
    .ic { width:1.15em; height:1.15em; flex:none; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; vertical-align:-0.2em; }
    .ok .ic, .no .ic { stroke-width:2.6; margin-top:.15em; }
    .brand .ic { width:1.3em; height:1.3em; }
    .hint { color:var(--muted); font-size:.85rem; display:block; }
    label { display:block; font-weight:600; margin:14px 0 4px; font-size:.93rem; }
    input[type=text], input[type=password] { width:100%; padding:10px 12px; border:1px solid var(--line); border-radius:8px; font-size:1rem; background:#fff; color:var(--text); }
    input:focus { outline:3px solid rgba(31,111,92,.25); border-color:var(--brand); }
    .check { display:flex; gap:8px; align-items:flex-start; margin-top:16px; font-weight:400; }
    .check input { margin-top:4px; }
    button, .btn { display:inline-block; margin-top:20px; background:var(--brand); color:#fff; border:0; padding:12px 20px; border-radius:10px; font-size:1rem; font-weight:600; cursor:pointer; text-decoration:none; }
    button:hover, .btn:hover { background:var(--brand-d); }
    .alert { border-radius:10px; padding:12px 14px; margin-bottom:14px; font-size:.95rem; }
    .alert.err { background:#fdecea; color:#7a1f17; border:1px solid #f3c2bd; }
    .alert.okk { background:#e8f6ee; color:#14583a; border:1px solid #bfe3cf; }
    details { margin-top:8px; font-size:.85rem; color:var(--muted); }
    code { background:#eef3f0; padding:1px 6px; border-radius:5px; }
    ol.steps { margin:6px 0 0; padding-left:20px; font-size:.88rem; }
    ol.steps li { margin:4px 0; overflow-wrap:anywhere; }
</style>
</head>
<body>
<?= fgIconSprite() ?>
<div class="wrap">
    <div class="brand"><?= icon('logo') ?> <?= h(APP_NAME) ?></div>
    <p class="sub">Pemasangan awal — hanya perlu satu kali.</p>

<?php if ($done): ?>
    <div class="card">
        <div class="alert okk"><strong>Pemasangan berhasil!</strong>
            Akun <code><?= h($username) ?></code> sudah dibuat<?= $seeded ? ' dan contoh keluarga telah dimuat' : '' ?>.</div>
        <p>Silakan buka aplikasi, lalu masuk dengan akun tersebut untuk mulai menambah anggota keluarga.</p>
        <a class="btn" href="index.php">Buka <?= h(APP_NAME) ?></a>
    </div>

<?php elseif ($installed): ?>
    <div class="card">
        <h2>Sudah terpasang</h2>
        <p>FamiliaGraph sudah dipasang dan memiliki akun admin, sehingga halaman ini dikunci demi keamanan.</p>
        <p class="hint">Lupa kata sandi? Jalankan perintah ini dari terminal di folder aplikasi:<br>
            <code>php tools/reset_password.php admin KataSandiBaru123</code></p>
        <a class="btn" href="index.php">Buka aplikasi</a>
    </div>

<?php else: ?>
    <div class="card">
        <h2>1. Pemeriksaan sistem</h2>
        <ul class="checks">
        <?php foreach ($checks as $c): ?>
            <li>
                <span class="<?= $c[1] ? 'ok' : 'no' ?>"><?= icon($c[1] ? 'check' : 'x') ?><span class="sr-only"><?= $c[1] ? 'lulus' : 'belum' ?></span></span>
                <span><?= h($c[0]) ?><?php if (!$c[1] && is_array($c[2])): ?>
                    <span class="hint"><strong><?= h($c[2][0]) ?></strong></span>
                    <ol class="steps"><?php foreach (array_slice($c[2], 1) as $step): ?><li><?= h($step) ?></li><?php endforeach; ?></ol>
                <?php elseif (!$c[1] && $c[2] !== ''): ?><span class="hint"><?= h($c[2]) ?></span><?php endif; ?></span>
            </li>
        <?php endforeach; ?>
        </ul>
        <p class="hint" style="margin-top:10px">Database: <code><?= h(DB_NAME) ?></code> di <code><?= h(DB_HOST . ':' . DB_PORT) ?></code>
            (pengguna <code><?= h(DB_USER) ?></code>). Ubah di <code>config.php</code> bila perlu.</p>
    </div>

    <form class="card" method="post" autocomplete="off">
        <h2>2. Buat akun admin</h2>
        <?php if ($error): ?>
            <div class="alert err" role="alert"><?= h($error) ?>
                <?php if (!empty($errorSteps)): ?><ol class="steps"><?php foreach ($errorSteps as $step): ?><li><?= h($step) ?></li><?php endforeach; ?></ol><?php endif; ?>
                <?php if (!empty($detail)): ?><details><summary>Detail teknis</summary><?= h($detail) ?></details><?php endif; ?>
            </div>
        <?php endif; ?>
        <input type="hidden" name="csrf" value="<?= h($token) ?>">

        <label for="username">Nama pengguna</label>
        <input type="text" id="username" name="username" value="<?= h($_POST['username'] ?? 'admin') ?>" required minlength="3" maxlength="50">

        <label for="password">Kata sandi <span class="hint" style="display:inline">(minimal 8 karakter)</span></label>
        <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password">

        <label for="confirm">Ulangi kata sandi</label>
        <input type="password" id="confirm" name="confirm" required minlength="8" autocomplete="new-password">

        <label for="nama_dokumen">Nama dokumen silsilah pertama</label>
        <input type="text" id="nama_dokumen" name="nama_dokumen" maxlength="120" placeholder="Keluarga Saya"
               value="<?= h($_POST['nama_dokumen'] ?? '') ?>">
        <small style="color:var(--muted)">Satu dokumen = satu silsilah. Dokumen lain dapat dibuat kapan saja agar data keluarga yang berbeda tidak bercampur.</small>

        <label class="check">
            <input type="checkbox" name="demo" value="1" <?= (!isset($_POST['username']) || !empty($_POST['demo'])) ? 'checked' : '' ?>>
            <span>Isi dengan contoh keluarga (4 generasi) agar bisa langsung mencoba.
                <span class="hint">Hanya berlaku bila data masih kosong. Bisa dihapus kapan saja.</span></span>
        </label>

        <button type="submit" <?= $allOk ? '' : 'disabled title="Perbaiki pemeriksaan sistem terlebih dahulu"' ?>>Pasang sekarang</button>
        <?php if (!$allOk): ?><p class="hint">Perbaiki item bertanda silang merah di atas, lalu muat ulang halaman.</p><?php endif; ?>
    </form>
<?php endif; ?>
</div>
</body>
</html>
