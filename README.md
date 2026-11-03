# 🌳 FamiliaGraph

Aplikasi web silsilah keluarga: kelola anggota & pernikahan, lihat bagan keluarga interaktif,
dan cek hubungan kekerabatan (sepupu, paman, ipar, kakek buyut, dst.).

**Stack:** PHP ≥ 7.4 (PDO) · MySQL/MariaDB · JavaScript vanilla · CSS — tanpa framework & tanpa library eksternal.

## Pasang dalam 3 langkah

1. **Salin** folder ini ke `htdocs` (XAMPP) / `www` (Laragon) / document root server Anda.
2. **Cek `config.php`** — yang paling sering perlu diubah: `DB_PORT` (bawaan di sini **3307**; XAMPP/Laragon umumnya **3306**), `DB_USER`, `DB_PASS`.
   Lebih aman: buat `config.local.php` berisi `<?php define('DB_PORT', 3306);` dst. (file ini menimpa nilai bawaan dan tidak ikut ter-update).
3. **Buka** `http://localhost/familiagraph/` — Anda otomatis diarahkan ke halaman pemasangan yang akan:
   memeriksa sistem → membuat database & tabel → membuat akun admin → (opsional) mengisi contoh keluarga 4 generasi.

> Sudah punya database lama (`silsilah_keluarga`)? Aman. Pemasangan hanya **menambah** tabel `pengguna`; data `orang` & `pernikahan` Anda tidak disentuh.

## Yang baru dibanding versi awal

**Ramah pengguna**
- Beranda dengan statistik, daftar "perlu dilengkapi", dan panduan awal untuk database kosong.
- Bagan: **zoom, geser (tarik / pinch), cari nama lalu otomatis menyorot, ringkas/buka cabang, mode Keturunan ↑ Leluhur, cetak**.
- **Cek hubungan** dua orang dengan istilah bahasa Indonesia (kakak/adik, paman/bibi, sepupu, mertua, ipar, menantu, ayah/ibu tiri, …).
- Dari kartu detail: **+ Anak** / **+ Pasangan** (form langsung terisi), lompat ke bagan, cek hubungan.
- Saran otomatis "anak ke-N", pratinjau foto, validasi langsung, konfirmasi hapus yang menjelaskan dampaknya.
- Daftar anggota: cari, filter (hidup/wafat, L/P), urutkan; menjadi kartu di HP. Menu bawah ala aplikasi seluler.
- Mode terang/gelap, keyboard & pembaca layar didukung, URL tiap halaman bisa dibagikan (`#/silsilah?root=5`).
- Ekspor cadangan **JSON** dan daftar anggota **CSV** (dibuka di Excel).

**Lebih andal & aman**
- Login admin. Pengunjung hanya bisa **melihat** (alamat & catatan disembunyikan; atur di `config.php`). Proteksi CSRF, sesi aman, pembatasan percobaan login.
- Validasi konsistensi silsilah: tidak boleh jadi orang tua dari leluhur sendiri (siklus), orang tua harus lahir lebih awal, jenis kelamin
  tidak bisa diubah bila merusak relasi, pernikahan orang tua–anak ditolak.
- Menghapus orang kini membersihkan relasinya (anak dilepas, pernikahan dihapus) alih-alih diblokir.

**Bug yang diperbaiki**
| Masalah di versi awal | Akibat | Perbaikan |
|---|---|---|
| Parameter `:q` dipakai dua kali dengan `EMULATE_PREPARES=false` | Pencarian error (HY093) di MySQL | Pencarian dilakukan di browser |
| Anak yang hanya tercatat punya ibu, sementara ibu tampil sebagai kartu pasangan | Anak **hilang** dari bagan | Algoritma bagan ditulis ulang & diuji |
| Pasangan yang sama-sama punya orang tua | Keluarga tampil ganda / anak hilang di salah satu | Pernikahan ditampilkan di satu keluarga + penanda ⚭ |
| Nama berisi tanda kutip dimasukkan ke atribut `onclick` | Tombol Hapus rusak & celah XSS | Delegasi event, tanpa `onclick` inline |
| Port 3307 tertanam di kode | Gagal konek di server lain | Konstanta `DB_PORT` |
| Tanpa login | Siapa pun bisa mengubah/menghapus data | Login + CSRF |

## Struktur

```
index.php          halaman aplikasi (otomatis ke install.php jika belum terpasang)
install.php        wizard pemasangan (terkunci setelah ada admin)
config.php         pengaturan (timpa lewat config.local.php)
api/               auth · graph · orang · pernikahan · export · seed  (semua JSON)
includes/          bootstrap (DB, sesi, CSRF) · schema · seed · response
assets/js/graph.js logika silsilah murni (bagan, hubungan, statistik) — diuji
assets/js/app.js   antarmuka
assets/css/        style.css (terang/gelap, responsif, cetak)
sql/schema.sql     skema manual (opsional)
tests/             tes logika:  node tests/graph.test.js
tools/             reset_password.php (CLI)
uploads/           foto anggota (harus dapat ditulis server)
```

## Pengaturan penting (`config.php`)

| Konstanta | Fungsi |
|---|---|
| `PUBLIC_READ` | `true`: pengunjung boleh melihat · `false`: wajib login untuk melihat |
| `HIDE_PRIVATE_FOR_VISITORS` | sembunyikan alamat & catatan dari yang belum login |
| `DEBUG` | `true` menampilkan detail error teknis (hanya untuk pengembangan) |

## Pemecahan masalah

- **"Koneksi database gagal" / halaman pemasangan gagal** → pastikan MySQL menyala, lalu cocokkan `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`. Port 3306 vs 3307 adalah penyebab paling umum.
- **Foto gagal diunggah** → beri izin tulis pada folder `uploads/`; periksa `upload_max_filesize` di php.ini (≥ 2M).
- **Lupa kata sandi** → `php tools/reset_password.php admin KataSandiBaru123`
- **Mengganti server / pindah komputer** → unduh cadangan JSON dari Beranda; salin juga folder `uploads/`.

## Batasan saat ini
- Satu peran (admin). Belum ada multi-pengguna dengan hak berbeda atau impor dari JSON/GEDCOM.
- Hubungan kekerabatan mencakup sedarah, pasangan, dan ipar/mertua/menantu; relasi berlapis (mis. ipar dari ipar) dinyatakan "belum ditemukan".
