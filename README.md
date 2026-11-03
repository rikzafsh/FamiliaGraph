# Sistem Silsilah Keluarga

Aplikasi CRUD data keluarga + bagan silsilah interaktif.
Stack: **HTML, PHP native (PDO), JavaScript vanilla, CSS** — tanpa framework, tanpa dependency eksternal.

## Struktur Folder

```
silsilah-app/
├── config.php              # Konfigurasi koneksi database
├── index.php                # Halaman utama (SPA sederhana: 3 tab)
├── sql/schema.sql            # Skema database (import ini duluan)
├── api/
│   ├── orang.php             # CRUD data orang + upload foto
│   ├── pernikahan.php        # CRUD data pernikahan
│   └── tree.php               # Membentuk struktur JSON untuk bagan silsilah
├── includes/
│   └── response.php          # Helper response JSON
├── assets/
│   ├── css/style.css
│   └── js/app.js
└── uploads/                   # Foto yang diupload disimpan di sini
```

## Instalasi

1. **Siapkan server**: XAMPP/Laragon/MAMP (PHP ≥ 7.4, MySQL/MariaDB) atau server PHP apa pun.
2. **Buat database**: import `sql/schema.sql` melalui phpMyAdmin atau CLI:
   ```bash
   mysql -u root -p < sql/schema.sql
   ```
   Ini otomatis membuat database `silsilah_keluarga` beserta tabel `orang` dan `pernikahan`.
3. **Atur koneksi**: buka `config.php`, sesuaikan `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` jika berbeda dari default.
4. **Letakkan folder** `silsilah-app` ke dalam `htdocs` (XAMPP) atau document root server Anda.
5. **Pastikan folder `uploads/` dapat ditulis** oleh web server (permission 755/775).
6. Buka di browser: `http://localhost/silsilah-app/`

## Fitur

### Data Orang
- Tambah / edit / hapus data orang lengkap dengan validasi.
- Upload foto (JPG/PNG/WEBP, maks 2MB), preview & opsi hapus foto.
- Pilih ayah (harus laki-laki) dan ibu (harus perempuan) dari data yang sudah ada — mencegah memilih diri sendiri.
- Checkbox "masih hidup" otomatis menyembunyikan/menampilkan field tahun wafat.
- Pencarian nama secara real-time.
- Penghapusan diblokir jika data masih direferensikan sebagai ayah/ibu/pasangan pada data lain (menjaga integritas silsilah).

### Data Pernikahan
- Hubungkan dua orang (suami harus laki-laki, istri harus perempuan) dengan tahun menikah opsional.
- Validasi mencegah duplikasi pasangan yang sama.

### Bagan Silsilah
- Dibangun otomatis dari relasi `id_ayah` / `id_ibu` (untuk anak) dan tabel `pernikahan` (untuk pasangan).
- Pilih titik awal (root) tertentu dari dropdown, atau biarkan kosong untuk menampilkan seluruh "hutan" keturunan mulai dari leluhur teratas (orang tanpa data ayah & ibu).
- Ditampilkan sebagai bagan pohon (org-chart) dengan garis penghubung CSS murni — tidak memerlukan library JS eksternal.
- Klik kartu orang untuk melihat detail, lalu bisa langsung masuk ke form edit.
- Anak diurutkan berdasarkan field `anak_ke`, lalu tahun lahir.

## Catatan Pengembangan Lanjutan

Skema dapat dikembangkan, misalnya:
- Tambah tabel `keluarga`/`marga` jika ingin mengelompokkan beberapa silsilah besar.
- Tambah field `agama`, `pekerjaan`, `tempat_lahir`, dll pada tabel `orang`.
- Tambah level akses/login admin (saat ini API terbuka tanpa autentikasi — **tambahkan session/login sebelum digunakan secara publik/produksi**).
- Ekspor bagan ke gambar (misalnya dengan library `html2canvas` di sisi klien) atau ke PDF.

## Keamanan

Versi ini fokus pada fungsionalitas CRUD dan bagan silsilah sesuai permintaan awal. Sebelum dipakai di lingkungan publik/produksi, sebaiknya tambahkan:
- Autentikasi/login untuk membatasi siapa yang bisa mengubah data.
- CSRF token pada form.
- Rate limiting pada endpoint API.
