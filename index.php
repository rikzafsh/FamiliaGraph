<?php
require_once __DIR__ . '/includes/bootstrap.php';

// Belum dipasang (database/tabel/akun admin belum ada)? Arahkan ke wizard instalasi.
if (needsInstall()) {
    header('Location: install.php');
    exit;
}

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
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Ctext y='.9em' font-size='90'%3E%F0%9F%8C%B3%3C/text%3E%3C/svg%3E">
<script>
    // Terapkan tema tersimpan sebelum halaman tampil agar tidak berkedip
    (function () {
        try {
            var t = localStorage.getItem('fg-theme');
            if (!t) t = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            document.documentElement.setAttribute('data-theme', t);
        } catch (e) { document.documentElement.setAttribute('data-theme', 'light'); }
    })();
</script>
<link rel="stylesheet" href="<?= asset('assets/css/style.css') ?>">
</head>
<body>
<a class="skip-link" href="#main">Lewati ke konten utama</a>

<header class="topbar">
    <div class="topbar-inner">
        <a class="brand" href="#/beranda" aria-label="<?= h(APP_NAME) ?> — beranda">
            <span class="brand-mark" aria-hidden="true">🌳</span>
            <span class="brand-name"><?= h(APP_NAME) ?></span>
        </a>

        <nav class="tabs" aria-label="Menu utama">
            <a href="#/beranda" data-route="beranda"><span class="ico" aria-hidden="true">🏠</span><span>Beranda</span></a>
            <a href="#/silsilah" data-route="silsilah"><span class="ico" aria-hidden="true">🌳</span><span>Silsilah</span></a>
            <a href="#/anggota" data-route="anggota"><span class="ico" aria-hidden="true">👥</span><span>Anggota</span></a>
            <a href="#/pernikahan" data-route="pernikahan"><span class="ico" aria-hidden="true">💍</span><span>Pernikahan</span></a>
            <a href="#/hubungan" data-route="hubungan"><span class="ico" aria-hidden="true">🔗</span><span>Hubungan</span></a>
        </nav>

        <div class="topbar-actions">
            <button type="button" class="icon-btn" data-action="toggle-theme" aria-label="Ganti tema terang/gelap" title="Ganti tema">
                <span class="theme-ico" aria-hidden="true">🌓</span>
            </button>
            <button type="button" class="btn btn-light btn-sm guest-only" data-action="open-login">Masuk</button>
            <div class="user-chip admin-only">
                <span class="user-name" id="user-name"></span>
                <button type="button" class="btn btn-light btn-sm" data-action="logout">Keluar</button>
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
        </div>

        <div class="tree-shell">
            <div class="tree-controls" role="group" aria-label="Kontrol bagan">
                <button type="button" class="icon-btn" data-action="zoom-out" aria-label="Perkecil" title="Perkecil">−</button>
                <span id="zoom-label" class="zoom-label" aria-live="polite">100%</span>
                <button type="button" class="icon-btn" data-action="zoom-in" aria-label="Perbesar" title="Perbesar">+</button>
                <button type="button" class="icon-btn" data-action="zoom-fit" aria-label="Sesuaikan ke layar" title="Sesuaikan ke layar">⤢</button>
                <span class="sep" aria-hidden="true"></span>
                <button type="button" class="icon-btn" data-action="tree-expand" aria-label="Buka semua cabang" title="Buka semua cabang">⊞</button>
                <button type="button" class="icon-btn" data-action="tree-collapse" aria-label="Ringkas cabang" title="Ringkas cabang">⊟</button>
                <button type="button" class="icon-btn" data-action="tree-print" aria-label="Cetak bagan" title="Cetak bagan">🖨</button>
            </div>

            <div id="tree-viewport" class="tree-viewport" tabindex="0" aria-label="Bagan silsilah. Tarik untuk menggeser, Ctrl+scroll untuk zoom.">
                <div id="tree-canvas" class="tree-canvas"></div>
            </div>

            <div class="tree-legend" aria-hidden="true">
                <span><i class="dot dot-L"></i>Laki-laki</span>
                <span><i class="dot dot-P"></i>Perempuan</span>
                <span><i class="dot dot-dec"></i>Sudah wafat</span>
                <span>⚭ = menikah (tahun)</span>
                <span class="hide-mobile">Tarik untuk menggeser · Ctrl+scroll untuk zoom · Klik kartu untuk detail · Garis putus-putus oranye = orang yang sama di keluarga lain (klik ↗ untuk melompat)</span>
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
                        <th scope="col">Suami</th>
                        <th scope="col">Istri</th>
                        <th scope="col">Tahun menikah</th>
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
            <button type="button" class="icon-btn swap" data-action="rel-swap" aria-label="Tukar kedua orang" title="Tukar">⇄</button>
            <label class="field">
                <span>Orang kedua</span>
                <select id="rel-b"></select>
            </label>
        </div>
        <div id="rel-result" class="rel-result" aria-live="polite"></div>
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
            <button type="button" class="icon-btn" data-close aria-label="Tutup">&times;</button>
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
                        <label class="field"><span>Tahun lahir</span>
                            <input type="number" id="f-tahun-lahir" min="1000" max="2100" inputmode="numeric" placeholder="mis. 1980"></label>
                        <label class="field"><span>Anak ke-</span>
                            <input type="number" id="f-anak-ke" min="1" max="60" inputmode="numeric">
                            <small class="hint" id="anak-hint" hidden></small></label>
                    </div>
                    <label class="check"><input type="checkbox" id="f-masih-hidup" checked><span>Masih hidup</span></label>
                    <label class="field" id="wrap-wafat" hidden><span>Tahun wafat</span>
                        <input type="number" id="f-tahun-wafat" min="1000" max="2100" inputmode="numeric"></label>
                </fieldset>

                <fieldset>
                    <legend>Keluarga</legend>
                    <div class="grid-2">
                        <label class="field"><span>Ayah</span><select id="f-id-ayah"></select></label>
                        <label class="field"><span>Ibu</span><select id="f-id-ibu"></select></label>
                    </div>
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
            <button type="button" class="icon-btn" data-close aria-label="Tutup">&times;</button>
        </div>
        <form id="form-pernikahan" novalidate>
            <div class="modal-body">
                <input type="hidden" id="p-id">
                <label class="field"><span>Suami <b class="req">*</b></span><select id="p-suami" data-autofocus></select></label>
                <label class="field"><span>Istri <b class="req">*</b></span><select id="p-istri"></select></label>
                <label class="field"><span>Tahun menikah</span>
                    <input type="number" id="p-tahun" min="1000" max="2100" inputmode="numeric" placeholder="mis. 1992"></label>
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
            <button type="button" class="icon-btn" data-close aria-label="Tutup">&times;</button>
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
                    <label class="check"><input type="checkbox" id="r-hidup" checked><span>Masih hidup</span></label>
                    <label class="field" id="r-wafat-wrap" hidden><span>Tahun wafat</span>
                        <input type="number" id="r-wafat" min="1000" max="2100" inputmode="numeric"></label>
                    <p class="hint">Data lain (gelar, alamat, foto, dll.) bisa dilengkapi nanti lewat tombol “Ubah”.</p>
                </div>

                <div id="relatif-ada" hidden>
                    <label class="field"><span>Pilih orang</span><select id="r-existing"></select></label>
                </div>

                <label class="field" id="r-tahun-wrap" hidden><span>Tahun menikah</span>
                    <input type="number" id="r-tahun" min="1000" max="2100" inputmode="numeric" placeholder="boleh dikosongkan"></label>
                <div class="kids-pick" id="r-kids-wrap" hidden>
                    <p id="r-kids-title"></p>
                    <div id="r-kids-list"></div>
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

<!-- ==================== MODAL: DETAIL ==================== -->
<div class="modal" id="modal-detail" role="dialog" aria-modal="true" aria-labelledby="detail-title" aria-hidden="true">
    <div class="modal-box modal-lg">
        <div class="modal-header">
            <h2 id="detail-title">Detail</h2>
            <button type="button" class="icon-btn" data-close aria-label="Tutup">&times;</button>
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
            <button type="button" class="icon-btn" data-close aria-label="Tutup">&times;</button>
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
<div class="lock-screen" id="lock-screen" hidden>
    <div class="card lock-card">
        <div class="brand-mark big" aria-hidden="true">🔒</div>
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