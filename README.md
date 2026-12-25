# FamiliaGraph

[![CI](https://github.com/rikzafsh/FamiliaGraph/actions/workflows/ci.yml/badge.svg)](https://github.com/rikzafsh/FamiliaGraph/actions/workflows/ci.yml)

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
- Bagan: **zoom, geser (tarik / pinch), cari nama lalu otomatis menyorot, ringkas/buka cabang, mode Keturunan ↑ Leluhur, cetak, layar penuh** (tombol di pojok bagan atau tombol **F**; keluar dengan tombol yang sama atau **Esc**).
- Dua gaya bagan (pilihan **Gaya** di atas bagan, diingat di browser):
  - **Poster** (bawaan): kotak datar berwarna dengan foto persegi di kiri, gelar di atas nama, garis tebal
    sewarna cabang, pita nama keluarga di puncak, latar krem berbingkai cokelat. **Warna** bisa *per cabang*
    (tiap anak dari generasi teratas membuka cabang berwarna; pasangan yang menikah masuk berwarna netral;
    anak angkat/tiri bergaris putus-putus) atau *jenis kelamin*. Huruf Alte Haas Grotesk dipakai bila terpasang
    di komputer; selain itu Helvetica/Arial.
  - **Klasik**: kartu bulat berbingkai biru/merah muda seperti sebelumnya.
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
api/               auth · pengguna · dokumen · graph · orang · pernikahan · export · import · riwayat · backup · seed  (semua JSON)
includes/          bootstrap (DB, sesi, CSRF) · schema · seed · response
assets/js/graph.js logika silsilah murni (bagan, hubungan, statistik) — diuji
assets/js/app.js   antarmuka
assets/css/        style.css (terang/gelap, responsif, cetak)
sql/schema.sql     skema manual (opsional)
tests/             tes logika:  node tests/graph.test.js  ·  tes antarmuka di browser: tests/e2e (Playwright)
                   keduanya dijalankan otomatis oleh GitHub Actions, lihat .github/workflows/ci.yml
tools/             reset_password.php · migrate.php · selftest.php · strip_exif.php (CLI)
uploads/           foto anggota (harus dapat ditulis server)
```

## Pengaturan penting (`config.php`)

| Konstanta | Fungsi |
|---|---|
| `PUBLIC_READ` | tidak berlaku lagi sejak fitur dokumen: silsilah selalu wajib login |
| `HIDE_PRIVATE_FOR_VISITORS` | lapisan pengaman tambahan: sembunyikan alamat, catatan, tanggal lahir lengkap dari yang belum login |
| `DEBUG` | `true` menampilkan detail error teknis (hanya untuk pengembangan) |

## Dokumen: beberapa silsilah terpisah

Satu **dokumen** berisi satu silsilah. Data antar-dokumen tidak pernah tercampur: orang tua, pasangan, riwayat,
dan impor selalu berada di dalam dokumen yang sama. Tombol **nama dokumen** (ikon map) di bar atas dipakai untuk berpindah
dokumen, membuat dokumen baru (kosong atau berisi contoh keluarga), dan mengelolanya.

| Peran | Dapat melakukan |
|---|---|
| **Pemilik** (pembuat dokumen) | semua: mengubah data, mengganti nama, membagikan, mengganti seluruh isi lewat impor, menghapus dokumen |
| **Editor** | melihat, menambah & mengubah data, mengimpor (mode tambah), mengekspor |
| **Pembaca** | melihat dan mengekspor saja |

- **Berbagi:** pemilik membagikan dokumen ke akun lain lewat nama penggunanya. Pengunjung yang belum masuk tidak dapat
  membuka dokumen apa pun.
- **Ekspor per dokumen:** JSON (dapat diimpor kembali ke dokumen mana pun), GEDCOM, dan CSV, dari jendela dokumen atau
  menu **Riwayat**. Nama berkas mengikuti nama dokumen.
- **Menghapus dokumen** meminta Anda mengetik nama dokumen dan kata sandi, lalu membuat cadangan seluruh database lebih
  dulu. Dokumen yang terhapus dapat dipulihkan dengan mengimpor cadangan itu (pilih dokumennya) ke dokumen baru.
- **Pengelola akun** (akun pertama, dan akun lain yang ditandai) dapat menambah, mengatur ulang sandi, dan menghapus
  akun, serta melihat cadangan seluruh database. Dokumen milik akun yang dihapus berpindah ke pengelola yang menghapusnya,
  jadi tidak pernah ikut terhapus. Karena pengelola dapat mengatur ulang sandi akun lain, berikan peran ini hanya
  kepada orang yang dipercaya.

### Memperbarui aplikasi yang sudah berisi data

Pembaruan ke fitur dokumen (skema v6) **tidak menghapus atau mengubah data apa pun**:
1. Sebelum struktur database diubah, cadangan JSON otomatis dibuat di folder `backups/`. Bila cadangan gagal dibuat,
   pembaruan **dibatalkan** dan data dibiarkan apa adanya (pesan galat menjelaskan penyebabnya).
2. Semua data lama (orang, pernikahan, riwayat) dipindahkan utuh ke dokumen **"Keluarga Saya"** milik akun pertama.
   Akun lain yang sudah ada tetap dapat mengubahnya (dibagikan sebagai editor), dan semua akun lama menjadi pengelola akun,
   sehingga tidak ada yang kehilangan akses.
3. Riwayat lama tetap dapat diurungkan, kata sandi tetap sama, foto tetap tampil.

Disarankan tetap mengunduh ekspor JSON (atau ekspor phpMyAdmin) sebelum memperbarui, lalu menjalankan
`php tools/selftest.php` di komputer yang sama (memakai database sementara, tidak menyentuh data Anda).

## Sebutan dalam bahasa daerah

Halaman **Hubungan** menampilkan sebutan dalam **bahasa Jawa** dan **bahasa Sunda** di bawah sebutan baku, misalnya
*paman* → Jawa **paklik**, Sunda **emang**. Sebutan yang bergantung pada urutan usia ditentukan otomatis:

| Hubungan | Jawa | Sunda |
|---|---|---|
| orang tua · kakek/nenek | bapak, ibu (simbok) · mbah kakung, mbah putri | bapa, indung · aki, nini |
| leluhur/keturunan ke-3 s.d. ke-10 | buyut, canggah, wareng, udheg-udheg, gantung siwur, gropak senthe, debog bosok, galih asem | buyut, bao, janggawaréng, udeg-udeg, gantung siwur, bau sinduk |
| cucu | putu | incu |
| kakak · adik | mas/mbak · adhi | lanceuk · adi |
| saudara orang tua yang lebih **tua** · lebih **muda** dari ayah/ibu penghubung | pakdhe/budhe · paklik/bulik | ua · emang/bibi |
| saudara kakek/nenek | mbah dhe / mbah lik | aki/nini ti gigir |
| keponakan · cucu keponakan | ponakan · – | alo · incu ti gigir |
| sepupu · sepupu dua kali | sedulur misanan · sedulur mindhoan | dulur misan (kapilanceuk / kapiadi menurut usia orang tua) · – |
| mertua · menantu | maratuwa · mantu | – |

Urutan usia dibandingkan dari tahun lahir, lalu dari "anak ke-" bila sekandung. Bila keduanya tidak diketahui, kedua
kemungkinan ditampilkan beserta penjelasannya. Hanya istilah yang tercatat di sumber (Bausastra Jawa, pancakaki Sunda)
yang dipakai; untuk relasi tanpa istilah yang pasti (ditandai – di atas), sebutan daerah tidak ditampilkan.
Sebutan daerah tidak dipakai untuk hubungan angkat/tiri maupun mantan pasangan. Penamaan dapat berbeda antardaerah;
masukan dan bahasa daerah lain sangat diterima.

## Tanggal dan tempat

Tanggal lahir dan wafat boleh **sebagian**: tahun saja, bulan + tahun, atau lengkap; masing-masing dengan tempat dan
tanda **perkiraan** (ditampilkan "± 1920" — untuk leluhur yang tanggalnya tidak pasti). Tahun tetap menjadi patokan untuk
usia, generasi, dan urutan. Tanggal yang tidak ada di kalender (mis. 30 Februari) ditolak.

Privasi: silsilah hanya dapat dibuka setelah masuk. Sebagai lapisan tambahan, data yang dikirim kepada yang belum masuk
tidak pernah memuat tanggal & bulan lahir orang yang masih hidup, alamat, maupun catatan.

## Pindah dari/ke aplikasi silsilah lain (GEDCOM)

**GEDCOM** adalah format standar yang dipahami hampir semua aplikasi silsilah (MyHeritage, FamilySearch, Ancestry,
Gramps, RootsMagic, dll.). Keduanya ada di menu **Riwayat**:
- **Unduh GEDCOM (.ged)**: semua anggota dan pernikahan dalam GEDCOM 5.5.1 (UTF-8).
- **Impor dari berkas…**: pilih berkas `.ged`. Isinya dipratinjau dulu (jumlah orang, yang tampak sudah ada, dan
  catatan konversi), lalu diimpor dengan cara yang sama seperti cadangan JSON: mode *tambah* (bisa diurungkan) atau *ganti*.

Yang perlu diketahui:
- Tanggal lahir/wafat beserta tempatnya ikut diimpor dan diekspor. Tanggal berupa rentang atau perkiraan
  (`ABT`, `BET … AND …`, `BEF`, kalender selain Masehi) disimpan sebagai **perkiraan** (±).
  Pekerjaan (OCCU) masuk ke catatan. Sumber (SOUR) dan media tidak diimpor.
- **Foto tidak ikut**, baik saat ekspor maupun impor: berkas gambar tidak tersimpan di dalam GEDCOM.
- Urutan anak serta hubungan angkat/tiri disimpan juga dalam tag khusus `_FG_…`, sehingga berkas GEDCOM dari
  FamiliaGraph dapat diimpor kembali tanpa kehilangan data. Aplikasi lain mengabaikan tag itu.
- Orang tanpa jenis kelamin di berkas asal diisi otomatis (dari perannya sebagai suami/istri) dan diberi catatan untuk diperiksa.
- Berkas berpengodean UTF-8, UTF-16, dan ANSI (Windows-1252) dibaca otomatis. ANSEL hanya didukung tanpa huruf khusus.

## Akun

Klik nama pengguna di bar atas untuk membuka jendela **Akun**:
- **Ganti kata sandi** (perlu kata sandi lama). Perangkat lain yang memakai akun itu otomatis keluar.
- **Keluarkan perangkat lain**, mis. bila lupa keluar di komputer bersama.
- Khusus **pengelola akun**: **tambah akun**, **atur ulang sandi**, atau **hapus** akun lain. Ketiganya meminta kata sandi
  Anda sendiri sebagai konfirmasi, dan dicatat di riwayat (tanpa kata sandinya). Akun terakhir tidak dapat dihapus.

Kata sandi minimal 8 karakter dan tidak boleh mudah ditebak. Hak atas data diatur per dokumen (lihat bagian Dokumen).

## Keamanan

- **Foto:** setiap foto yang diunggah dibersihkan dari metadata EXIF/XMP — termasuk **lokasi GPS** tempat foto diambil —
  sebelum disimpan. Dengan ekstensi GD, foto juga diputar sesuai arah ponsel dan diperkecil (sisi terpanjang `FOTO_MAX_DIM`,
  bawaan 1600 px). Foto yang diunggah **sebelum** pembaruan ini masih membawa metadata; bersihkan dengan
  `php tools/strip_exif.php --cek` (lihat saja) lalu `php tools/strip_exif.php` (bersihkan, tanpa mengubah kualitas gambar).
- **Login:** percobaan gagal dihitung di database per nama pengguna dan per alamat IP. Setelah 5 kali gagal untuk satu akun
  (atau 20 kali dari satu alamat IP), login ditunda 1 menit, lalu 2, 4, 8 … hingga 15 menit.
- **Header keamanan** (Content-Security-Policy, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`) dikirim otomatis.
- **Folder `backups/`, `includes/`, `tools/`, `sql/`** dilindungi `.htaccess`, dan `uploads/` hanya menyajikan berkas gambar.
  **`.htaccess` hanya dibaca Apache.** Di Nginx, tambahkan aturan berikut ke blok `server`, **sebelum** blok `location ~ \.php$`
  (sesuaikan awalan `/familiagraph/` dengan alamat aplikasi Anda):

  ```nginx
  location ~ ^/familiagraph/(backups|includes|tools|sql)/ { deny all; }
  location ~ ^/familiagraph/uploads/.*\.(php\d?|phtml|phar)$ { deny all; }
  location ~ ^/familiagraph/config(\.local)?\.php$ { deny all; }
  ```

  Lebih aman lagi: simpan cadangan di luar folder web dengan `define('BACKUP_DIR', '/path/di/luar/web/');` di `config.local.php`.
  Menu **Riwayat** menampilkan peringatan merah bila folder cadangan ternyata dapat dibuka dari browser.

## Pemecahan masalah

- **"Koneksi database gagal" / halaman pemasangan gagal** → halaman pemasangan kini menjelaskan galat yang umum beserta langkah perbaikannya (mis. galat 1932 *doesn't exist in engine* = tabel rusak di XAMPP). Selain itu: pastikan MySQL menyala, lalu cocokkan `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`. Port 3306 vs 3307 adalah penyebab paling umum.
- **Foto gagal diunggah** → beri izin tulis pada folder `uploads/`; periksa `upload_max_filesize` di php.ini (≥ 2M).
  Pesan "Foto tidak dapat diproses" berarti berkasnya rusak atau formatnya tidak dikenali: simpan ulang sebagai JPG/PNG.
- **Lupa kata sandi** → minta admin lain mengatur ulang lewat jendela Akun, atau dari terminal:
  `php tools/reset_password.php admin KataSandiBaru123` (sesi lama akun itu otomatis keluar).
- **Mengganti server / pindah komputer** → unduh cadangan JSON dari Beranda; salin juga folder `uploads/`.

## Batasan saat ini
- Belum ada peran kontributor yang perubahannya perlu disetujui pemilik dokumen (editor langsung mengubah).
- Orang tidak dapat ditautkan antar-dokumen; untuk menggabungkan dua silsilah, ekspor salah satunya lalu impor ke dokumen lain.
- Hubungan kekerabatan mencakup sedarah, pasangan, dan ipar/mertua/menantu; relasi berlapis (mis. ipar dari ipar) dinyatakan "belum ditemukan".


## Pembaruan v3: aman untuk data lama, riwayat, impor, dan model data yang lebih lengkap

**Database lama aman.** Saat pertama dibuka setelah pembaruan, aplikasi menambahkan kolom/tabel baru secara otomatis
(hanya MENAMBAH, tidak ada DROP/TRUNCATE/perubahan kolom lama) dan lebih dulu membuat cadangan JSON di folder `backups/`.
Data lama otomatis bernilai `kandung` (hubungan anak) dan `menikah` (status pernikahan). Perintah manual:
`php tools/migrate.php --cek` (lihat status), `php tools/migrate.php` (terapkan), `php tools/migrate.php --cadangan`.

**Riwayat & Urungkan** (tab **Riwayat**, khusus admin): semua perubahan dicatat; satu aksi (mis. tambah pasangan + tautkan anak)
menjadi satu kelompok yang diurungkan sekaligus. Urungkan hanya berjalan bila data masih sama seperti setelah perubahan itu,
sehingga tidak menimpa pekerjaan yang lebih baru. Berkas foto tidak dihapus saat orang dihapus/diganti agar bisa diurungkan;
bersihkan lewat tombol “Bersihkan…”.

**Impor cadangan:** mode *tambah* (tidak menimpa apa pun, melewati orang yang sudah ada, dapat diurungkan) dan mode *ganti*
(wajib mengetik GANTI; cadangan otomatis dibuat lebih dulu). Isi berkas divalidasi ulang di server.

**Model data:** pernikahan dapat berstatus *bercerai* (dengan tahun), pasangan sesama jenis diperbolehkan, orang tua sesama jenis
(slot ayah/ibu tidak lagi dibatasi jenis kelamin), dan hubungan anak *kandung / angkat / tiri*. Suksesi: anak angkat dihitung
(bawaan), anak tiri tidak — keduanya dapat diatur. Belum ada: jenis kelamin selain L/P.

**Pengujian di server Anda:** `php tools/selftest.php` — membuat database SEMENTARA (nama `familiagraph_selftest_xxxx`),
menguji migrasi dari skema lama beserta datanya dan semua endpoint API, lalu menghapus database sementara itu.
Data Anda yang sebenarnya tidak disentuh.

## Lisensi

FamiliaGraph dirilis dengan [Lisensi MIT](LICENSE): bebas dipakai, diubah, dan dibagikan ulang (termasuk untuk
keperluan komersial), asalkan pemberitahuan hak cipta dan lisensi tetap disertakan. Perangkat lunak ini diberikan
"apa adanya", tanpa jaminan.

Ikon antarmuka berasal dari [Lucide](https://lucide.dev) (lisensi ISC), ditambah beberapa ikon buatan sendiri
(logo, cincin menikah/bercerai). Rinciannya ada di [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md). Semua ikon
disimpan sebagai satu *sprite* SVG di `includes/icons.php`, jadi tidak ada berkas atau CDN tambahan. Untuk menambah
ikon: `npm install lucide-static`, tambahkan namanya di `tools/build-icons.php`, lalu jalankan
`php tools/build-icons.php node_modules/lucide-static`.
