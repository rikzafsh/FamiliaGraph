<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sistem Silsilah Keluarga</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<header class="app-header">
    <h1>🌳 Sistem Silsilah Keluarga</h1>
    <nav class="tabs">
        <button class="tab-btn active" data-tab="tab-orang">Data Orang</button>
        <button class="tab-btn" data-tab="tab-pernikahan">Data Pernikahan</button>
        <button class="tab-btn" data-tab="tab-silsilah">Bagan Silsilah</button>
    </nav>
</header>

<main class="app-main">

    <!-- ===================== TAB: DATA ORANG ===================== -->
    <section id="tab-orang" class="tab-panel active">
        <div class="panel-toolbar">
            <input type="search" id="search-orang" placeholder="Cari nama...">
            <button class="btn btn-primary" id="btn-tambah-orang">+ Tambah Orang</button>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Foto</th>
                        <th>Nama</th>
                        <th>JK</th>
                        <th>Lahir</th>
                        <th>Wafat</th>
                        <th>Ayah</th>
                        <th>Ibu</th>
                        <th>Anak ke</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody id="tbody-orang">
                    <tr><td colspan="9" class="empty-row">Memuat data...</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ===================== TAB: DATA PERNIKAHAN ===================== -->
    <section id="tab-pernikahan" class="tab-panel">
        <div class="panel-toolbar">
            <div></div>
            <button class="btn btn-primary" id="btn-tambah-pernikahan">+ Tambah Pernikahan</button>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Suami</th>
                        <th>Istri</th>
                        <th>Tahun Menikah</th>
                        <th>Catatan</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody id="tbody-pernikahan">
                    <tr><td colspan="5" class="empty-row">Memuat data...</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ===================== TAB: BAGAN SILSILAH ===================== -->
    <section id="tab-silsilah" class="tab-panel">
        <div class="panel-toolbar">
            <select id="select-root">
                <option value="">-- Tampilkan semua garis keturunan (leluhur teratas) --</option>
            </select>
            <button class="btn btn-secondary" id="btn-refresh-tree">↻ Muat Ulang</button>
        </div>
        <div id="tree-container" class="tree-container">
            <p class="empty-row">Memuat bagan...</p>
        </div>
    </section>

</main>

<!-- ===================== MODAL: FORM ORANG ===================== -->
<div class="modal-overlay" id="modal-orang">
    <div class="modal-box">
        <div class="modal-header">
            <h2 id="modal-orang-title">Tambah Orang</h2>
            <button class="modal-close" data-close="modal-orang">&times;</button>
        </div>
        <form id="form-orang" enctype="multipart/form-data">
            <input type="hidden" name="id" id="f-id">
            <input type="hidden" name="hapus_foto" id="f-hapus-foto" value="0">

            <div class="form-row form-row-2">
                <div class="form-group">
                    <label>Gelar Depan</label>
                    <input type="text" name="gelar_depan" id="f-gelar-depan" placeholder="Contoh: Dr., H.">
                </div>
                <div class="form-group">
                    <label>Gelar Belakang</label>
                    <input type="text" name="gelar_belakang" id="f-gelar-belakang" placeholder="Contoh: S.E., M.M.">
                </div>
            </div>

            <div class="form-group">
                <label>Nama Lengkap <span class="req">*</span></label>
                <input type="text" name="nama_lengkap" id="f-nama-lengkap" required>
            </div>

            <div class="form-row form-row-2">
                <div class="form-group">
                    <label>Nama Panggilan</label>
                    <input type="text" name="nama_panggilan" id="f-nama-panggilan">
                </div>
                <div class="form-group">
                    <label>Jenis Kelamin <span class="req">*</span></label>
                    <select name="jenis_kelamin" id="f-jenis-kelamin" required>
                        <option value="L">Laki-laki</option>
                        <option value="P">Perempuan</option>
                    </select>
                </div>
            </div>

            <div class="form-row form-row-2">
                <div class="form-group">
                    <label>Tahun Lahir</label>
                    <input type="number" name="tahun_lahir" id="f-tahun-lahir" min="1800" max="2100" placeholder="cth: 1980">
                </div>
                <div class="form-group">
                    <label>Anak ke-</label>
                    <input type="number" name="anak_ke" id="f-anak-ke" min="1" max="30">
                </div>
            </div>

            <div class="form-group">
                <label class="checkbox-label">
                    <input type="checkbox" name="masih_hidup" id="f-masih-hidup" value="1" checked>
                    Masih hidup
                </label>
            </div>

            <div class="form-group" id="wrap-tahun-wafat" style="display:none;">
                <label>Tahun Wafat</label>
                <input type="number" name="tahun_wafat" id="f-tahun-wafat" min="1800" max="2100">
            </div>

            <div class="form-row form-row-2">
                <div class="form-group">
                    <label>Ayah</label>
                    <select name="id_ayah" id="f-id-ayah">
                        <option value="">-- Tidak diketahui / tidak ada dalam data --</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Ibu</label>
                    <select name="id_ibu" id="f-id-ibu">
                        <option value="">-- Tidak diketahui / tidak ada dalam data --</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label>Alamat</label>
                <textarea name="alamat" id="f-alamat" rows="2"></textarea>
            </div>

            <div class="form-group">
                <label>Foto</label>
                <input type="file" name="foto" id="f-foto" accept="image/jpeg,image/png,image/webp">
                <div id="foto-preview-wrap" style="display:none;">
                    <img id="foto-preview" src="" alt="Foto saat ini">
                    <button type="button" class="btn btn-danger btn-sm" id="btn-hapus-foto">Hapus foto</button>
                </div>
                <small class="hint">Format JPG/PNG/WEBP, maksimal 2MB.</small>
            </div>

            <div class="form-group">
                <label>Catatan</label>
                <textarea name="catatan" id="f-catatan" rows="2"></textarea>
            </div>

            <div id="form-orang-error" class="form-error"></div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="modal-orang">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================== MODAL: FORM PERNIKAHAN ===================== -->
<div class="modal-overlay" id="modal-pernikahan">
    <div class="modal-box">
        <div class="modal-header">
            <h2 id="modal-pernikahan-title">Tambah Pernikahan</h2>
            <button class="modal-close" data-close="modal-pernikahan">&times;</button>
        </div>
        <form id="form-pernikahan">
            <input type="hidden" name="id" id="p-id">

            <div class="form-group">
                <label>Suami <span class="req">*</span></label>
                <select name="id_suami" id="p-id-suami" required>
                    <option value="">-- Pilih --</option>
                </select>
            </div>

            <div class="form-group">
                <label>Istri <span class="req">*</span></label>
                <select name="id_istri" id="p-id-istri" required>
                    <option value="">-- Pilih --</option>
                </select>
            </div>

            <div class="form-group">
                <label>Tahun Menikah</label>
                <input type="number" name="tahun_menikah" id="p-tahun-menikah" min="1800" max="2100">
            </div>

            <div class="form-group">
                <label>Catatan</label>
                <textarea name="catatan" id="p-catatan" rows="2"></textarea>
            </div>

            <div id="form-pernikahan-error" class="form-error"></div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close="modal-pernikahan">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan</button>
            </div>
        </form>
    </div>
</div>

<!-- ===================== MODAL: DETAIL ORANG (dari klik kartu di bagan) ===================== -->
<div class="modal-overlay" id="modal-detail">
    <div class="modal-box modal-box-sm">
        <div class="modal-header">
            <h2>Detail</h2>
            <button class="modal-close" data-close="modal-detail">&times;</button>
        </div>
        <div id="detail-content" class="detail-content"></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close="modal-detail">Tutup</button>
            <button type="button" class="btn btn-primary" id="btn-edit-dari-detail">Edit Data Ini</button>
        </div>
    </div>
</div>

<div class="toast" id="toast"></div>

<script src="assets/js/app.js"></script>
</body>
</html>
