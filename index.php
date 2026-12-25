<?php
require_once __DIR__ . '/includes/bootstrap.php';

// Belum dipasang (database/tabel/akun admin belum ada)? Arahkan ke wizard instalasi.
if (needsInstall()) {
    header('Location: install.php');
    exit;
}

// Migrasi otomatis gagal (mis. hak akses database kurang)? Tampilkan penjelasan yang jelas, bukan layar rusak.
if (migrationError() !== null) {
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="id"><meta charset="UTF-8"><title>Migrasi database gagal</title>'
       . '<body style="font-family:system-ui,sans-serif;max-width:640px;margin:60px auto;padding:0 16px;line-height:1.6">'
       . '<h1>Migrasi database gagal</h1><p>' . htmlspecialchars(migrationError(), ENT_QUOTES, 'UTF-8') . '</p>'
       . '<p>Data Anda tidak dihapus. Anda dapat menjalankan <code>php tools/migrate.php</code> dari terminal untuk melihat detailnya.</p></body></html>';
    exit;
}

sendSecurityHeaders('page');

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
/** Tambahkan versi file agar browser selalu memuat aset terbaru setelah update. */
function asset(string $path): string
{
    $file = __DIR__ . '/' . $path;
    return h($path . '?v=' . (is_file($file) ? filemtime($file) : '1'));
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= h(APP_NAME) ?> — Silsilah Keluarga</title>
<link rel="icon" href="<?= h(FG_FAVICON) ?>">
<!-- Tema diterapkan sebelum halaman tampil agar tidak berkedip (berkas terpisah: CSP tidak mengizinkan skrip inline) -->
<script src="<?= asset('assets/js/theme.js') ?>"></script>
<link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>">
</head>
<body>
<?= fgIconSprite() ?>
<a class="skip-link" href="#main">Lewati ke konten utama</a>

<header class="topbar">
    <div class="topbar-inner">
        <a class="brand" href="#/beranda" aria-label="<?= h(APP_NAME) ?> — beranda">
            <span class="brand-mark"><?= icon('logo') ?></span>
            <span class="brand-name"><?= h(APP_NAME) ?></span>
        </a>

        <nav class="tabs" aria-label="Menu utama">
            <a href="#/beranda" data-route="beranda" title="Beranda"><span class="ico"><?= icon('home') ?></span><span class="tab-text">Beranda</span></a>
            <a href="#/silsilah" data-route="silsilah" title="Silsilah"><span class="ico"><?= icon('tree') ?></span><span class="tab-text">Silsilah</span></a>
            <a href="#/anggota" data-route="anggota" title="Anggota"><span class="ico"><?= icon('users') ?></span><span class="tab-text">Anggota</span></a>
            <a href="#/pernikahan" data-route="pernikahan" title="Pernikahan"><span class="ico"><?= icon('rings') ?></span><span class="tab-text"><span class="t-long">Pernikahan</span><span class="t-short">Nikah</span></span></a>
            <a href="#/hubungan" data-route="hubungan" title="Hubungan"><span class="ico"><?= icon('link') ?></span><span class="tab-text"><span class="t-long">Hubungan</span><span class="t-short">Relasi</span></span></a>
            <a href="#/suksesi" data-route="suksesi" title="Suksesi"><span class="ico"><?= icon('crown') ?></span><span class="tab-text">Suksesi</span></a>
            <a href="#/riwayat" data-route="riwayat" title="Riwayat, ekspor &amp; impor" class="login-only"><span class="ico"><?= icon('history') ?></span><span class="tab-text">Riwayat</span></a>
        </nav>

        <div class="topbar-actions">
            <button type="button" class="icon-btn" data-action="toggle-theme" aria-label="Ganti tema terang/gelap" title="Ganti tema">
                <span class="theme-ico theme-ico-dark"><?= icon('moon') ?></span><span class="theme-ico theme-ico-light"><?= icon('sun') ?></span>
            </button>
            <button type="button" class="btn btn-light btn-sm guest-only" data-action="open-login">Masuk</button>
            <button type="button" class="btn btn-light btn-sm dok-btn login-only" id="dok-btn" data-action="open-dokumen"
                    title="Pilih atau kelola dokumen silsilah" aria-haspopup="dialog"><?= icon('folder') ?><span class="dok-name" id="dok-name">Dokumen</span><?= icon('chevron', 'ic-sm') ?></button>
            <div class="user-chip login-only">
                <button type="button" class="btn btn-light btn-sm user-name" id="user-name" data-action="open-akun" title="Akun &amp; kata sandi" aria-label="Akun dan kata sandi"><?= icon('user') ?><span id="user-name-text"></span></button>
                <button type="button" class="btn btn-light btn-sm logout-btn" data-action="logout" title="Keluar" aria-label="Keluar"><?= icon('logout') ?><span class="logout-text">Keluar</span></button>
            </div>
        </div>
    </div>
</header>

<main id="main" tabindex="-1">

    <div id="app-error" class="banner banner-error" role="alert" hidden></div>

    <!-- ==================== BERANDA ==================== -->
    <section id="view-beranda" class="view" aria-labelledby="h-beranda">
        <h1 id="h-beranda" class="sr-only">Beranda</h1>
        <div id="home-content"><div class="skeleton" style="height:180px"></div></div>
    </section>

    <!-- ==================== SILSILAH ==================== -->
    <section id="view-silsilah" class="view" aria-labelledby="h-silsilah">
        <h1 id="h-silsilah" class="sr-only">Bagan silsilah</h1>

        <div class="toolbar tree-toolbar">
            <div class="search-box">
                <input type="search" id="tree-search" placeholder="Cari nama di bagan…" autocomplete="off"
                       role="combobox" aria-expanded="false" aria-controls="tree-suggest" aria-label="Cari orang di bagan">
                <ul id="tree-suggest" class="suggest" role="listbox" hidden></ul>
            </div>

            <label class="field-inline">
                <span>Mulai dari</span>
                <select id="select-root" aria-label="Mulai bagan dari"></select>
            </label>

            <div class="tgl-group" role="group" aria-label="Isi bagan (bisa dipilih bersamaan)">
                <button type="button" class="tgl" id="opt-anc" data-action="tree-opt" data-opt="anc" aria-pressed="false">Leluhur</button>
                <button type="button" class="tgl" id="opt-desc" data-action="tree-opt" data-opt="desc" aria-pressed="true">Keturunan</button>
                <button type="button" class="tgl" id="opt-sib" data-action="tree-opt" data-opt="sib" aria-pressed="false">Saudara</button>
                <button type="button" class="tgl" id="opt-sp" data-action="tree-opt" data-opt="sp" aria-pressed="false">Pasangan</button>
            </div>

            <label class="check"><input type="checkbox" id="tree-photos" checked><span>Tampilkan foto</span></label>
            <label class="field-inline field-compact">
                <span>Gaya</span>
                <select id="tree-style">
                    <option value="poster">Poster</option>
                    <option value="klasik">Klasik</option>
                </select>
            </label>
            <label class="field-inline field-compact">
                <span>Warna</span>
                <select id="tree-color">
                    <option value="cabang">Per cabang</option>
                    <option value="gender">Jenis kelamin</option>
                </select>
            </label>
        </div>

        <div class="tree-shell">
            <div class="tree-controls" role="group" aria-label="Kontrol bagan">
                <button type="button" class="icon-btn" data-action="zoom-out" aria-label="Perkecil" title="Perkecil"><?= icon('minus') ?></button>
                <span id="zoom-label" class="zoom-label" aria-live="polite">100%</span>
                <button type="button" class="icon-btn" data-action="zoom-in" aria-label="Perbesar" title="Perbesar"><?= icon('plus') ?></button>
                <button type="button" class="icon-btn" data-action="zoom-fit" aria-label="Sesuaikan ke layar" title="Sesuaikan ke layar"><?= icon('fit') ?></button>
                <span class="sep" aria-hidden="true"></span>
                <button type="button" class="icon-btn" data-action="tree-expand" aria-label="Buka semua cabang" title="Buka semua cabang"><?= icon('expand') ?></button>
                <button type="button" class="icon-btn" data-action="tree-collapse" aria-label="Ringkas cabang" title="Ringkas cabang"><?= icon('collapse') ?></button>
                <button type="button" class="icon-btn" data-action="tree-print" aria-label="Cetak bagan" title="Cetak bagan"><?= icon('printer') ?></button>
                <button type="button" class="icon-btn" id="btn-fullscreen" data-action="tree-fullscreen" aria-pressed="false" aria-label="Layar penuh" title="Layar penuh (F)">
                    <span class="fs-off"><?= icon('fullscreen') ?></span><span class="fs-on"><?= icon('fullscreen-exit') ?></span>
                </button>
            </div>

            <div id="tree-viewport" class="tree-viewport" tabindex="0" aria-label="Bagan silsilah. Tarik untuk menggeser, Ctrl+scroll untuk zoom.">
                <div id="tree-canvas" class="tree-canvas"></div>
            </div>

            <div class="tree-legend" aria-hidden="true">
                <span class="lg-gender"><i class="dot dot-L"></i>Laki-laki</span>
                <span class="lg-gender"><i class="dot dot-P"></i>Perempuan</span>
                <span class="lg-branch"><i class="dot dot-branch"></i>Satu warna = satu cabang keturunan</span>
                <span class="lg-branch"><i class="dot dot-neutral"></i>Pasangan yang menikah masuk</span>
                <span>† Sudah wafat</span>
                <span class="legend-ic"><i class="line-dash"></i>anak angkat / tiri</span>
                <span class="legend-ic"><?= icon('rings') ?> menikah (tahun)</span><span class="legend-ic"><?= icon('rings-broken') ?> bercerai</span>
                <span class="hide-mobile">Tarik untuk menggeser · Ctrl+scroll untuk zoom · Klik kartu untuk detail · Kartu berbingkai putus-putus = orang yang sama di keluarga lain (klik <?= icon('jump', 'ic-inline') ?> untuk melompat)</span>
            </div>
        </div>
    </section>

    <!-- ==================== ANGGOTA ==================== -->
    <section id="view-anggota" class="view" aria-labelledby="h-anggota">
        <div class="view-head">
            <h1 id="h-anggota">Anggota keluarga</h1>
            <button type="button" class="btn btn-primary admin-only" data-action="add-person">+ Tambah anggota</button>
        </div>

        <div class="toolbar">
            <div class="search-box">
                <input type="search" id="search-orang" placeholder="Cari nama atau panggilan…" autocomplete="off" aria-label="Cari anggota">
            </div>
            <select id="filter-status" aria-label="Filter status">
                <option value="all">Semua status</option>
                <option value="hidup">Masih hidup</option>
                <option value="wafat">Sudah wafat</option>
            </select>
            <select id="filter-gender" aria-label="Filter jenis kelamin">
                <option value="all">Semua jenis kelamin</option>
                <option value="L">Laki-laki</option>
                <option value="P">Perempuan</option>
            </select>
            <select id="sort-orang" aria-label="Urutkan">
                <option value="nama">Urut nama (A–Z)</option>
                <option value="tertua">Tertua dahulu</option>
                <option value="termuda">Termuda dahulu</option>
                <option value="terbaru">Terakhir ditambahkan</option>
            </select>
        </div>
        <p id="orang-count" class="muted small" aria-live="polite"></p>

        <div class="table-wrap">
            <table class="data-table responsive">
                <thead>
                    <tr>
                        <th scope="col">Nama</th>
                        <th scope="col">JK</th>
                        <th scope="col">Tahun</th>
                        <th scope="col">Orang tua</th>
                        <th scope="col">Pasangan</th>
                        <th scope="col" class="admin-only"><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody id="tbody-orang"></tbody>
            </table>
        </div>
        <div class="center"><button type="button" class="btn btn-light" id="btn-more" data-action="more-people" hidden>Tampilkan lebih banyak</button></div>
    </section>

    <!-- ==================== PERNIKAHAN ==================== -->
    <section id="view-pernikahan" class="view" aria-labelledby="h-pernikahan">
        <div class="view-head">
            <h1 id="h-pernikahan">Data pernikahan</h1>
            <button type="button" class="btn btn-primary admin-only" data-action="add-marriage">+ Tambah pernikahan</button>
        </div>
        <div class="table-wrap">
            <table class="data-table responsive">
                <thead>
                    <tr>
                        <th scope="col" id="th-p1">Suami</th>
                        <th scope="col" id="th-p2">Istri</th>
                        <th scope="col">Tahun menikah</th>
                        <th scope="col">Status</th>
                        <th scope="col">Catatan</th>
                        <th scope="col" class="admin-only"><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody id="tbody-pernikahan"></tbody>
            </table>
        </div>
    </section>

    <!-- ==================== HUBUNGAN ==================== -->
    <section id="view-hubungan" class="view" aria-labelledby="h-hubungan">
        <div class="view-head"><h1 id="h-hubungan">Cek hubungan kekerabatan</h1></div>
        <p class="muted">Pilih dua orang untuk mengetahui hubungan mereka — misalnya sepupu, paman, ipar, atau kakek buyut.</p>

        <div class="card rel-form">
            <label class="field">
                <span>Orang pertama</span>
                <select id="rel-a"></select>
            </label>
            <button type="button" class="icon-btn swap" data-action="rel-swap" aria-label="Tukar kedua orang" title="Tukar"><?= icon('swap') ?></button>
            <label class="field">
                <span>Orang kedua</span>
                <select id="rel-b"></select>
            </label>
        </div>
        <div id="rel-result" class="rel-result" aria-live="polite"></div>
    </section>

    <!-- ==================== SUKSESI ==================== -->
    <section id="view-suksesi" class="view" aria-labelledby="h-suksesi">
        <div class="view-head"><h1 id="h-suksesi">Garis suksesi</h1></div>
        <p class="muted">Pilih pemegang takhta, gelar, atau warisan beserta aturan suksesinya untuk melihat urutan penerusnya dari keturunan yang tercatat.</p>

        <div class="card suk-form">
            <div class="suk-grid">
                <label class="field"><span>Orang yang dipilih (pemegang)</span>
                    <select id="suk-person" aria-label="Pemegang takhta atau gelar"></select></label>
                <label class="field"><span>Aturan suksesi</span>
                    <select id="suk-rule"></select></label>
            </div>
            <p class="suk-rule-desc" id="suk-rule-desc"></p>
            <div class="suk-opts">
                <label class="field-inline"><span>Tampilkan</span>
                    <select id="suk-limit" aria-label="Jumlah pewaris ditampilkan">
                        <option value="5">5 teratas</option><option value="10">10 teratas</option><option value="25">25 teratas</option>
                        <option value="50">50 teratas</option><option value="0">Semua</option>
                    </select></label>
                <label class="check"><input type="checkbox" id="suk-excl"><span>Tampilkan yang tidak berhak (beserta alasannya)</span></label>
                <label class="check"><input type="checkbox" id="suk-adopt" checked><span>Hitung anak angkat</span></label>
                <label class="check"><input type="checkbox" id="suk-step"><span>Hitung anak tiri</span></label>
                <div class="segmented" role="group" aria-label="Bentuk tampilan">
                    <button type="button" id="suk-v-list" data-action="suk-view" data-view="list" aria-pressed="true">Daftar</button>
                    <button type="button" id="suk-v-tree" data-action="suk-view" data-view="tree" aria-pressed="false">Bagan</button>
                </div>
            </div>
        </div>
        <div id="suk-result"></div>
    </section>

    <!-- ==================== RIWAYAT & CADANGAN ==================== -->
    <section id="view-riwayat" class="view" aria-labelledby="h-riwayat">
        <div class="view-head"><h1 id="h-riwayat">Riwayat &amp; cadangan</h1></div>
        <div id="riwayat-locked" class="card muted" style="text-align:center" hidden>
            Masuk untuk melihat riwayat perubahan dan cadangan.
            <div style="margin-top:10px"><button type="button" class="btn btn-primary" data-action="open-login">Masuk</button></div>
        </div>
        <div id="riwayat-body">
            <div class="card">
                <h2>Ekspor &amp; impor dokumen ini</h2>
                <p class="muted small">Ekspor hanya berisi dokumen <strong class="dok-label"></strong>. Berkas JSON dapat diimpor kembali ke dokumen mana pun; GEDCOM untuk aplikasi silsilah lain.</p>
                <div class="quick-actions" style="margin-top:6px">
                    <a class="btn btn-light" data-export="json" href="api/export.php?format=json"><?= icon('download') ?>Ekspor JSON</a>
                    <a class="btn btn-light" data-export="gedcom" href="api/export.php?format=gedcom" title="Untuk dibuka di aplikasi silsilah lain: MyHeritage, FamilySearch, Gramps, Ancestry, dll."><?= icon('download') ?>GEDCOM (.ged)</a>
                    <a class="btn btn-light" data-export="csv" href="api/export.php?format=csv" title="Daftar anggota untuk Excel / Google Sheets"><?= icon('download') ?>CSV</a>
                    <button type="button" class="btn btn-primary admin-only" data-action="open-import"><?= icon('upload') ?>Impor dari berkas…</button>
                </div>
              <div class="pengelola-only">
                <h3 class="suc-h">Cadangan seluruh database di server</h3>
                <p class="muted small" style="margin-top:0">Berisi <strong>semua dokumen</strong> milik semua akun, sehingga hanya terlihat oleh pengelola akun.
                    Cadangan otomatis dibuat sebelum database diperbarui, sebelum mengganti isi dokumen lewat impor, dan sebelum menghapus dokumen.</p>
                <div class="quick-actions"><button type="button" class="btn btn-light" data-action="backup-create"><?= icon('backup') ?>Buat cadangan sekarang</button></div>
                <div id="backup-exposed" class="banner banner-error" role="alert" hidden>
                    <span><strong>Folder cadangan dapat dibuka dari internet.</strong>
                    Server Anda tidak membaca berkas <code>.htaccess</code> (umumnya Nginx), sehingga siapa pun yang
                    mengetahui nama berkas cadangan dapat mengunduh seluruh data keluarga. Pindahkan cadangan ke luar
                    folder web dengan <code>define('BACKUP_DIR', '/path/di/luar/web/');</code> di <code>config.local.php</code>,
                    atau blokir folder <code>backups/</code> di konfigurasi server (lihat README, bagian Keamanan).</span>
                </div>
                <ul id="backup-list" class="backup-list"></ul>
              </div>
            </div>

            <div class="card" style="margin-top:14px">
                <div class="view-head" style="margin-bottom:6px">
                    <h2>Riwayat perubahan</h2>
                    <div class="hist-tools owner-only">
                        <select id="purge-days" aria-label="Hapus riwayat lebih lama dari">
                            <option value="90">Lebih lama dari 90 hari</option><option value="30">Lebih lama dari 30 hari</option>
                            <option value="0">Semua riwayat</option></select>
                        <button type="button" class="btn btn-light btn-sm" data-action="history-purge">Bersihkan…</button>
                    </div>
                </div>
                <p class="muted small">Setiap perubahan dicatat. “Urungkan” hanya berjalan bila data masih sama seperti setelah perubahan itu, sehingga tidak menimpa pekerjaan yang lebih baru.</p>
                <div id="history-list"></div>
                <div class="center"><button type="button" class="btn btn-light" id="history-more" data-action="history-more" hidden>Muat lebih banyak</button></div>
            </div>
        </div>
    </section>

</main>

<footer class="footer">
    <span><?= h(APP_NAME) ?> · Merawat cerita keluarga</span>
</footer>

<!-- ==================== MODAL: FORM ORANG ==================== -->
<div class="modal" id="modal-orang" role="dialog" aria-modal="true" aria-labelledby="modal-orang-title" data-static aria-hidden="true">
    <div class="modal-box modal-lg">
        <div class="modal-header">
            <h2 id="modal-orang-title">Tambah anggota</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <form id="form-orang" novalidate>
            <div class="modal-body">
                <input type="hidden" id="f-id">

                <fieldset>
                    <legend>Identitas</legend>
                    <div class="grid-2">
                        <label class="field"><span>Gelar depan</span>
                            <input type="text" id="f-gelar-depan" maxlength="50" placeholder="mis. Dr., H."></label>
                        <label class="field"><span>Gelar belakang</span>
                            <input type="text" id="f-gelar-belakang" maxlength="50" placeholder="mis. S.E., M.M."></label>
                    </div>
                    <label class="field"><span>Nama lengkap <b class="req" title="wajib">*</b></span>
                        <input type="text" id="f-nama-lengkap" maxlength="150" required data-autofocus autocomplete="off"></label>
                    <div class="grid-2">
                        <label class="field"><span>Nama panggilan</span>
                            <input type="text" id="f-nama-panggilan" maxlength="50"></label>
                        <div class="field">
                            <span id="lbl-jk">Jenis kelamin <b class="req" title="wajib">*</b></span>
                            <div class="radio-row" role="radiogroup" aria-labelledby="lbl-jk">
                                <label class="radio"><input type="radio" name="jk" value="L"><span>Laki-laki</span></label>
                                <label class="radio"><input type="radio" name="jk" value="P"><span>Perempuan</span></label>
                            </div>
                            <small class="hint" id="jk-hint" hidden></small>
                        </div>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>Kehidupan</legend>
                    <div class="grid-2">
                    <div class="field date-field"><span>Tanggal lahir <small class="muted">(boleh hanya tahun)</small></span>
                        <div class="date-row">
                            <input type="number" id="f-hari-lahir" min="1" max="31" inputmode="numeric" placeholder="Tgl" aria-label="Tanggal lahir">
                            <select id="f-bulan-lahir" aria-label="Bulan lahir"><option value="">Bulan</option><option value="1">Januari</option><option value="2">Februari</option><option value="3">Maret</option><option value="4">April</option><option value="5">Mei</option><option value="6">Juni</option><option value="7">Juli</option><option value="8">Agustus</option><option value="9">September</option><option value="10">Oktober</option><option value="11">November</option><option value="12">Desember</option></select>
                            <input type="number" id="f-tahun-lahir" min="1000" max="2100" inputmode="numeric" placeholder="Tahun" aria-label="Tahun lahir">
                        </div>
                        <label class="check small"><input type="checkbox" id="f-lahir-kira"><span>Perkiraan (tanggal tidak pasti)</span></label>
                    </div>
                    <label class="field"><span>Tempat lahir</span>
                        <input type="text" id="f-tempat-lahir" maxlength="150" placeholder="mis. Bandung" autocomplete="off"></label>
                    </div>
                    <label class="field" style="max-width:200px"><span>Anak ke-</span>
                        <input type="number" id="f-anak-ke" min="1" max="60" inputmode="numeric">
                        <small class="hint" id="anak-hint" hidden></small></label>
                    <label class="check"><input type="checkbox" id="f-masih-hidup" checked><span>Masih hidup</span></label>
                    <div class="grid-2" id="wrap-wafat" hidden>
                    <div class="field date-field"><span>Tanggal wafat <small class="muted">(boleh hanya tahun)</small></span>
                        <div class="date-row">
                            <input type="number" id="f-hari-wafat" min="1" max="31" inputmode="numeric" placeholder="Tgl" aria-label="Tanggal wafat">
                            <select id="f-bulan-wafat" aria-label="Bulan wafat"><option value="">Bulan</option><option value="1">Januari</option><option value="2">Februari</option><option value="3">Maret</option><option value="4">April</option><option value="5">Mei</option><option value="6">Juni</option><option value="7">Juli</option><option value="8">Agustus</option><option value="9">September</option><option value="10">Oktober</option><option value="11">November</option><option value="12">Desember</option></select>
                            <input type="number" id="f-tahun-wafat" min="1000" max="2100" inputmode="numeric" placeholder="Tahun" aria-label="Tahun wafat">
                        </div>
                        <label class="check small"><input type="checkbox" id="f-wafat-kira"><span>Perkiraan (tanggal tidak pasti)</span></label>
                    </div>
                    <label class="field"><span>Tempat wafat</span>
                        <input type="text" id="f-tempat-wafat" maxlength="150" placeholder="mis. Bandung" autocomplete="off"></label>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>Keluarga</legend>
                    <div class="grid-2">
                        <label class="field"><span>Ayah</span><select id="f-id-ayah"></select>
                            <select id="f-hub-ayah" class="hub-select" hidden aria-label="Hubungan dengan ayah">
                                <option value="kandung">Anak kandung</option><option value="angkat">Anak angkat</option><option value="tiri">Anak tiri</option></select></label>
                        <label class="field"><span>Ibu</span><select id="f-id-ibu"></select>
                            <select id="f-hub-ibu" class="hub-select" hidden aria-label="Hubungan dengan ibu">
                                <option value="kandung">Anak kandung</option><option value="angkat">Anak angkat</option><option value="tiri">Anak tiri</option></select></label>
                    </div>
                    <label class="check"><input type="checkbox" id="f-parent-any"><span>Tampilkan semua jenis kelamin (mis. orang tua sesama jenis)</span></label>
                    <small class="hint">Pilih dari anggota yang sudah ada. Belum ada? Kosongkan dulu — Anda bisa menambahkannya nanti.</small>
                </fieldset>

                <fieldset>
                    <legend>Lainnya</legend>
                    <label class="field"><span>Alamat</span><textarea id="f-alamat" rows="2"></textarea></label>
                    <label class="field"><span>Catatan</span><textarea id="f-catatan" rows="2" placeholder="Cerita singkat, pekerjaan, dsb."></textarea></label>
                    <div class="field">
                        <span>Foto</span>
                        <div class="photo-row">
                            <div id="foto-preview" class="avatar avatar-lg photo-preview" aria-hidden="true">?</div>
                            <div class="photo-actions">
                                <input type="file" id="f-foto" accept="image/jpeg,image/png,image/webp" aria-label="Pilih foto">
                                <button type="button" class="btn btn-ghost btn-sm" id="btn-hapus-foto" hidden>Hapus foto</button>
                                <small class="hint">JPG, PNG, atau WEBP · maksimal 2 MB</small>
                            </div>
                        </div>
                    </div>
                </fieldset>

                <div id="form-orang-error" class="form-error" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-close>Batal</button>
                <button type="submit" class="btn btn-primary" id="btn-save-orang">Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL: FORM PERNIKAHAN ==================== -->
<div class="modal" id="modal-pernikahan" role="dialog" aria-modal="true" aria-labelledby="modal-pernikahan-title" data-static aria-hidden="true">
    <div class="modal-box">
        <div class="modal-header">
            <h2 id="modal-pernikahan-title">Tambah pernikahan</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <form id="form-pernikahan" novalidate>
            <div class="modal-body">
                <input type="hidden" id="p-id">
                <div class="grid-2">
                    <label class="field"><span>Pasangan pertama <b class="req">*</b></span><select id="p-suami" data-autofocus></select></label>
                    <label class="field"><span>Pasangan kedua <b class="req">*</b></span><select id="p-istri"></select></label>
                </div>
                <small class="hint" style="display:block;margin:-6px 0 12px">Boleh laki-laki + perempuan, maupun pasangan sesama jenis. Untuk laki-laki + perempuan, urutannya dirapikan otomatis (suami lalu istri).</small>
                <div class="grid-2">
                    <label class="field"><span>Tahun menikah</span>
                        <input type="number" id="p-tahun" min="1000" max="2100" inputmode="numeric" placeholder="mis. 1992"></label>
                    <label class="field"><span>Status</span>
                        <select id="p-status"><option value="menikah">Menikah</option><option value="cerai">Bercerai</option></select></label>
                </div>
                <label class="field" id="p-cerai-wrap" hidden><span>Tahun cerai</span>
                    <input type="number" id="p-cerai" min="1000" max="2100" inputmode="numeric" placeholder="boleh dikosongkan"></label>
                <label class="field"><span>Catatan</span><textarea id="p-catatan" rows="2"></textarea></label>
                <div id="form-pernikahan-error" class="form-error" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-close>Batal</button>
                <button type="submit" class="btn btn-primary" id="btn-save-nikah">Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL: TAMBAH KERABAT (ayah / ibu / pasangan) ==================== -->
<div class="modal" id="modal-relatif" role="dialog" aria-modal="true" aria-labelledby="relatif-title" data-static aria-hidden="true">
    <div class="modal-box">
        <div class="modal-header">
            <h2 id="relatif-title">Tambah ayah</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <form id="form-relatif" novalidate>
            <div class="modal-body">
                <p class="muted small" id="relatif-intro"></p>

                <div class="segmented seg-full" role="group" aria-label="Sumber data">
                    <button type="button" id="rtab-baru" data-action="relatif-tab" data-tab="baru" aria-pressed="true">Orang baru</button>
                    <button type="button" id="rtab-ada" data-action="relatif-tab" data-tab="ada" aria-pressed="false">Pilih yang sudah terdaftar</button>
                </div>

                <div id="relatif-baru">
                    <label class="field"><span>Nama lengkap <b class="req" title="wajib">*</b></span>
                        <input type="text" id="r-nama" maxlength="150" autocomplete="off" data-autofocus></label>
                    <div class="grid-2">
                        <label class="field"><span>Nama panggilan</span>
                            <input type="text" id="r-panggilan" maxlength="50"></label>
                        <label class="field"><span>Tahun lahir</span>
                            <input type="number" id="r-lahir" min="1000" max="2100" inputmode="numeric" placeholder="boleh dikosongkan"></label>
                    </div>
                    <div class="field">
                        <span id="lbl-r-jk">Jenis kelamin</span>
                        <div class="radio-row" role="radiogroup" aria-labelledby="lbl-r-jk">
                            <label class="radio"><input type="radio" name="rjk" value="L"><span>Laki-laki</span></label>
                            <label class="radio"><input type="radio" name="rjk" value="P"><span>Perempuan</span></label>
                        </div>
                        <small class="hint" id="r-jk-hint"></small>
                    </div>
                    <label class="check"><input type="checkbox" id="r-hidup" checked><span>Masih hidup</span></label>
                    <label class="field" id="r-wafat-wrap" hidden><span>Tahun wafat</span>
                        <input type="number" id="r-wafat" min="1000" max="2100" inputmode="numeric"></label>
                    <p class="hint">Data lain (gelar, alamat, foto, dll.) bisa dilengkapi nanti lewat tombol “Ubah”.</p>
                </div>

                <div id="relatif-ada" hidden>
                    <label class="field"><span>Pilih orang</span><select id="r-existing"></select></label>
                    <label class="check"><input type="checkbox" id="r-allgender"><span>Tampilkan semua jenis kelamin</span></label>
                </div>

                <label class="field" id="r-hub-wrap" hidden><span>Hubungan dengan <span id="r-hub-for"></span></span>
                    <select id="r-hub"><option value="kandung">Kandung (biologis)</option><option value="angkat">Angkat</option><option value="tiri">Tiri</option></select></label>
                <label class="field" id="r-tahun-wrap" hidden><span>Tahun menikah</span>
                    <input type="number" id="r-tahun" min="1000" max="2100" inputmode="numeric" placeholder="boleh dikosongkan"></label>
                <div class="kids-pick" id="r-kids-wrap" hidden>
                    <p id="r-kids-title"></p>
                    <div id="r-kids-list"></div>
                    <label class="field" style="margin:8px 0 0"><span>Hubungan pasangan ini dengan anak-anak tersebut</span>
                        <select id="r-kids-hub"><option value="kandung">Orang tua kandung</option><option value="angkat">Orang tua angkat</option><option value="tiri">Orang tua tiri</option></select></label>
                </div>
                <label class="check" id="r-wed-wrap" hidden><input type="checkbox" id="r-wed" checked><span id="r-wed-label"></span></label>

                <div id="form-relatif-error" class="form-error" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-close>Batal</button>
                <button type="submit" class="btn btn-primary" id="btn-save-relatif">Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL: IMPOR CADANGAN ==================== -->
<div class="modal" id="modal-impor" role="dialog" aria-modal="true" aria-labelledby="impor-title" data-static aria-hidden="true">
    <div class="modal-box modal-lg">
        <div class="modal-header">
            <h2 id="impor-title">Impor data</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <form id="form-impor" novalidate>
            <div class="modal-body">
                <label class="field"><span>Berkas cadangan FamiliaGraph (.json) atau GEDCOM (.ged) dari aplikasi silsilah lain</span>
                    <input type="file" id="imp-file" accept=".json,application/json,.ged,.gedcom" data-autofocus></label>
                <div id="imp-preview" class="imp-preview" hidden></div>
                <fieldset id="imp-modes" hidden>
                    <legend>Cara impor</legend>
                    <label class="mode-card"><input type="radio" name="imode" value="tambah" checked>
                        <span><strong>Tambahkan ke data yang ada</strong><small>Aman: tidak menimpa atau menghapus apa pun. Dapat diurungkan dari Riwayat.</small></span></label>
                    <label class="check" id="imp-skip-wrap" style="margin-left:30px"><input type="checkbox" id="imp-skip" checked>
                        <span>Lewati orang yang sudah ada (nama, tahun lahir, dan jenis kelamin sama)</span></label>
                    <label class="mode-card owner-only"><input type="radio" name="imode" value="ganti">
                        <span><strong>Ganti seluruh isi dokumen ini</strong><small>Semua anggota dan pernikahan di dokumen ini diganti isi berkas; dokumen lain tidak tersentuh. Cadangan otomatis dibuat lebih dulu. Hanya pemilik dokumen.</small></span></label>
                    <label class="field" id="imp-confirm-wrap" hidden style="margin-left:30px"><span>Ketik <b>GANTI</b> untuk mengonfirmasi</span>
                        <input type="text" id="imp-confirm" autocomplete="off" placeholder="GANTI"></label>
                </fieldset>
                <div id="form-impor-error" class="form-error" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-close>Batal</button>
                <button type="submit" class="btn btn-primary" id="btn-impor" disabled>Impor</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL: DETAIL RIWAYAT ==================== -->
<div class="modal" id="modal-riwayat" role="dialog" aria-modal="true" aria-labelledby="riwayat-title" aria-hidden="true">
    <div class="modal-box modal-lg">
        <div class="modal-header">
            <h2 id="riwayat-title">Rincian perubahan</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <div class="modal-body" id="riwayat-detail"></div>
    </div>
</div>

<!-- ==================== MODAL: DETAIL ==================== -->
<div class="modal" id="modal-detail" role="dialog" aria-modal="true" aria-labelledby="detail-title" aria-hidden="true">
    <div class="modal-box modal-lg">
        <div class="modal-header">
            <h2 id="detail-title">Detail</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <div class="modal-body" id="detail-content"></div>
        <div class="modal-footer" id="detail-actions"></div>
    </div>
</div>

<!-- ==================== MODAL: LOGIN ==================== -->
<div class="modal" id="modal-login" role="dialog" aria-modal="true" aria-labelledby="login-title" aria-hidden="true">
    <div class="modal-box modal-sm">
        <div class="modal-header">
            <h2 id="login-title">Masuk</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <form id="form-login" novalidate>
            <div class="modal-body">
                <p class="muted small" id="login-note">Masuk untuk menambah atau mengubah data keluarga.</p>
                <label class="field"><span>Nama pengguna</span>
                    <input type="text" id="l-user" autocomplete="username" required data-autofocus></label>
                <label class="field"><span>Kata sandi</span>
                    <input type="password" id="l-pass" autocomplete="current-password" required></label>
                <div id="form-login-error" class="form-error" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-close>Batal</button>
                <button type="submit" class="btn btn-primary" id="btn-login">Masuk</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL: AKUN ==================== -->
<div class="modal" id="modal-akun" role="dialog" aria-modal="true" aria-labelledby="akun-title" aria-hidden="true">
    <div class="modal-box">
        <div class="modal-header">
            <h2 id="akun-title">Akun</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <div class="modal-body">
            <h3 class="suc-h" style="margin-top:0">Ganti kata sandi</h3>
            <form id="form-sandi" novalidate>
                <input type="text" id="s-username" autocomplete="username" hidden>
                <label class="field"><span>Kata sandi lama</span>
                    <input type="password" id="s-lama" autocomplete="current-password" required data-autofocus></label>
                <label class="field"><span>Kata sandi baru <small class="muted">(minimal 8 karakter)</small></span>
                    <input type="password" id="s-baru" autocomplete="new-password" minlength="8" maxlength="72" required></label>
                <label class="field"><span>Ulangi kata sandi baru</span>
                    <input type="password" id="s-ulang" autocomplete="new-password" minlength="8" maxlength="72" required></label>
                <div id="form-sandi-error" class="form-error" role="alert" hidden></div>
                <div class="quick-actions" style="margin-top:8px">
                    <button type="submit" class="btn btn-primary" id="btn-sandi">Ganti kata sandi</button>
                    <button type="button" class="btn btn-light" data-action="akun-keluar-lain">Keluarkan perangkat lain</button>
                </div>
                <p class="muted small">Setelah kata sandi diganti, perangkat lain yang sedang memakai akun ini otomatis keluar.</p>
            </form>

            <h3 class="suc-h">Akun</h3>
            <p class="muted small" style="margin-top:0">Setiap akun hanya dapat membuka dokumen miliknya sendiri dan dokumen yang dibagikan kepadanya.
                <span class="pengelola-only">Sebagai pengelola akun, Anda dapat menambah akun, mengatur ulang kata sandi, dan menghapus akun lain.</span></p>
            <ul id="akun-list" class="backup-list"></ul>

            <details id="akun-baru-wrap" class="akun-baru pengelola-only">
                <summary class="btn btn-light btn-sm">+ Tambah akun</summary>
                <form id="form-akun-baru" novalidate>
                    <label class="field"><span>Nama pengguna baru</span>
                        <input type="text" id="a-username" autocomplete="off" maxlength="50" required
                            pattern="[A-Za-z0-9_.\-]{3,50}"></label>
                    <label class="field"><span>Kata sandi untuk akun baru</span>
                        <input type="password" id="a-baru" autocomplete="new-password" minlength="8" maxlength="72" required></label>
                    <label class="field"><span>Ulangi kata sandi</span>
                        <input type="password" id="a-ulang" autocomplete="new-password" minlength="8" maxlength="72" required></label>
                    <label class="check"><input type="checkbox" id="a-pengelola"><span>Pengelola akun <small class="muted">(boleh menambah, mengatur ulang sandi, dan menghapus akun lain, serta melihat cadangan seluruh database)</small></span></label>
                    <label class="field"><span>Kata sandi Anda <small class="muted">(untuk konfirmasi)</small></span>
                        <input type="password" id="a-saya" autocomplete="current-password" required></label>
                    <div id="form-akun-baru-error" class="form-error" role="alert" hidden></div>
                    <button type="submit" class="btn btn-primary" id="btn-akun-baru" style="margin-top:8px">Buat akun</button>
                </form>
            </details>
        </div>
    </div>
</div>

<!-- ==================== MODAL: ATUR ULANG / HAPUS AKUN LAIN ==================== -->
<div class="modal" id="modal-akun-aksi" role="dialog" aria-modal="true" aria-labelledby="akun-aksi-title" aria-hidden="true" data-static>
    <div class="modal-box modal-sm">
        <div class="modal-header">
            <h2 id="akun-aksi-title">Akun</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <form id="form-akun-aksi" novalidate>
            <div class="modal-body">
                <p id="akun-aksi-intro"></p>
                <div id="akun-aksi-sandi">
                    <label class="field"><span>Kata sandi baru untuk akun ini</span>
                        <input type="password" id="x-baru" autocomplete="new-password" minlength="8" maxlength="72"></label>
                    <label class="field"><span>Ulangi kata sandi baru</span>
                        <input type="password" id="x-ulang" autocomplete="new-password" minlength="8" maxlength="72"></label>
                </div>
                <label class="field"><span>Kata sandi Anda <small class="muted">(untuk konfirmasi)</small></span>
                    <input type="password" id="x-saya" autocomplete="current-password" required></label>
                <div id="form-akun-aksi-error" class="form-error" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-close>Batal</button>
                <button type="submit" class="btn btn-primary" id="btn-akun-aksi">Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL: DOKUMEN ==================== -->
<div class="modal" id="modal-dokumen" role="dialog" aria-modal="true" aria-labelledby="dokumen-title" aria-hidden="true">
    <div class="modal-box">
        <div class="modal-header">
            <h2 id="dokumen-title">Dokumen silsilah</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <div class="modal-body">
            <div class="dok-current" id="dok-current"></div>
            <h3 class="suc-h" style="margin-top:0">Semua dokumen Anda</h3>
            <p class="muted small" style="margin-top:0">Setiap dokumen berisi silsilah tersendiri; data antar-dokumen tidak pernah tercampur.</p>
            <ul id="dok-list" class="backup-list dok-list"></ul>
            <div style="margin-top:12px"><button type="button" class="btn btn-primary" data-action="open-dokumen-baru">+ Dokumen baru</button></div>
        </div>
    </div>
</div>

<!-- ==================== MODAL: BUAT / UBAH DOKUMEN ==================== -->
<div class="modal" id="modal-dok-form" role="dialog" aria-modal="true" aria-labelledby="dok-form-title" aria-hidden="true" data-static>
    <div class="modal-box modal-sm">
        <div class="modal-header">
            <h2 id="dok-form-title">Dokumen baru</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <form id="form-dok" novalidate>
            <div class="modal-body">
                <label class="field"><span>Nama dokumen</span>
                    <input type="text" id="d-nama" maxlength="120" required placeholder="mis. Keluarga Besar Wijaya" autocomplete="off" data-autofocus></label>
                <label class="field"><span>Keterangan <small class="muted">(opsional)</small></span>
                    <textarea id="d-deskripsi" maxlength="500" rows="2" placeholder="mis. Silsilah dari pihak ibu"></textarea></label>
                <label class="check" id="d-contoh-wrap"><input type="checkbox" id="d-contoh"><span>Isi dengan contoh keluarga (untuk mencoba)</span></label>
                <div id="form-dok-error" class="form-error" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-close>Batal</button>
                <button type="submit" class="btn btn-primary" id="btn-dok">Buat dokumen</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL: BAGIKAN DOKUMEN ==================== -->
<div class="modal" id="modal-dok-bagikan" role="dialog" aria-modal="true" aria-labelledby="dok-bagikan-title" aria-hidden="true">
    <div class="modal-box">
        <div class="modal-header">
            <h2 id="dok-bagikan-title">Bagikan dokumen</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <div class="modal-body">
            <p class="muted small" style="margin-top:0"><strong>Editor</strong> dapat menambah dan mengubah data; <strong>pembaca</strong> hanya dapat melihat dan mengekspor.
                Hanya Anda (pemilik) yang dapat mengganti nama, membagikan, dan menghapus dokumen ini.</p>
            <ul id="dok-akses-list" class="backup-list"></ul>
            <form id="form-dok-bagikan" class="grid-2" style="margin-top:12px" novalidate>
                <label class="field"><span>Nama pengguna</span>
                    <input type="text" id="b-username" list="b-username-list" autocomplete="off" required data-autofocus>
                    <datalist id="b-username-list"></datalist></label>
                <label class="field"><span>Peran</span>
                    <select id="b-peran"><option value="editor">Editor (boleh mengubah)</option><option value="pembaca">Pembaca (hanya melihat)</option></select></label>
                <div id="form-dok-bagikan-error" class="form-error" role="alert" hidden style="grid-column:1/-1"></div>
                <div style="grid-column:1/-1"><button type="submit" class="btn btn-primary" id="btn-dok-bagikan">Bagikan</button></div>
            </form>
        </div>
    </div>
</div>

<!-- ==================== MODAL: HAPUS DOKUMEN ==================== -->
<div class="modal" id="modal-dok-hapus" role="dialog" aria-modal="true" aria-labelledby="dok-hapus-title" aria-hidden="true" data-static>
    <div class="modal-box modal-sm">
        <div class="modal-header">
            <h2 id="dok-hapus-title">Hapus dokumen</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup"><?= icon('x') ?></button>
        </div>
        <form id="form-dok-hapus" novalidate>
            <div class="modal-body">
                <p id="dok-hapus-intro"></p>
                <label class="field"><span>Ketik nama dokumen: <strong id="dok-hapus-nama"></strong></span>
                    <input type="text" id="h-konfirmasi" autocomplete="off" required data-autofocus></label>
                <label class="field"><span>Kata sandi Anda</span>
                    <input type="password" id="h-sandi" autocomplete="current-password" required></label>
                <div id="form-dok-hapus-error" class="form-error" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-close>Batal</button>
                <button type="submit" class="btn btn-danger" id="btn-dok-hapus">Hapus dokumen</button>
            </div>
        </form>
    </div>
</div>

<!-- ==================== MODAL: KONFIRMASI ==================== -->
<div class="modal" id="modal-confirm" role="alertdialog" aria-modal="true" aria-labelledby="confirm-title" aria-describedby="confirm-body" aria-hidden="true" data-static>
    <div class="modal-box modal-sm">
        <div class="modal-header"><h2 id="confirm-title">Konfirmasi</h2></div>
        <div class="modal-body" id="confirm-body"></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-light" id="confirm-no" data-autofocus>Batal</button>
            <button type="button" class="btn btn-danger" id="confirm-yes">Ya</button>
        </div>
    </div>
</div>

<!-- ==================== LAYAR TERKUNCI (jika PUBLIC_READ = false) ==================== -->
<div class="lock-screen" id="nodoc-screen" hidden>
    <div class="card lock-card">
        <div class="lock-ic"><?= icon('folder') ?></div>
        <h2>Belum ada dokumen silsilah</h2>
        <p class="muted">Satu dokumen berisi satu silsilah keluarga. Buat dokumen pertama Anda, atau minta pemilik dokumen lain untuk membagikannya kepada akun Anda.</p>
        <button type="button" class="btn btn-primary" data-action="open-dokumen-baru">+ Buat dokumen</button>
    </div>
</div>

<div class="lock-screen" id="lock-screen" hidden>
    <div class="card lock-card">
        <div class="lock-ic"><?= icon('lock') ?></div>
        <h2>Silsilah ini bersifat pribadi</h2>
        <p class="muted">Silakan masuk untuk melihat silsilah keluarga.</p>
        <button type="button" class="btn btn-primary" data-action="open-login">Masuk</button>
    </div>
</div>

<div class="toast" id="toast" role="status" aria-live="polite"></div>

<script src="<?= asset('assets/js/graph.js') ?>"></script>
<script src="<?= asset('assets/js/app.js') ?>"></script>
</body>
</html>
