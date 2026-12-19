# Tes antarmuka (Playwright)

Tes ini membuka FamiliaGraph di browser Chromium sungguhan dan menjalankan alur utama secara berurutan:
pemasangan → header keamanan → tampilan pengunjung → login → bagan → cek hubungan → tambah anggota →
riwayat & urungkan → peringatan folder cadangan → pengelolaan akun (tambah, atur ulang sandi, ganti sandi, hapus).
Tes terakhir gagal bila ada galat JavaScript atau pelanggaran Content-Security-Policy di halaman mana pun.

Tes dijalankan otomatis oleh GitHub Actions (job **e2e** di `.github/workflows/ci.yml`).

## Menjalankan di komputer sendiri

Tes membutuhkan **database kosong**, karena dimulai dari wizard pemasangan. Jangan arahkan ke database yang berisi data asli.

1. Buat `config.local.php` yang memakai database uji terpisah, mis.:
   ```php
   <?php
   define('DB_NAME', 'familiagraph_e2e');
   ```
2. Jalankan aplikasi dari folder aplikasi: `php -S 127.0.0.1:8080`
3. Di folder ini:
   ```
   npm install
   npx playwright install chromium
   npx playwright test
   ```
4. Untuk mengulang, hapus database uji (`DROP DATABASE familiagraph_e2e;`) lalu jalankan lagi.

Variabel lingkungan:
- `E2E_BASE_URL` — alamat aplikasi (bawaan `http://127.0.0.1:8080/`).
- `E2E_EXPECT_BACKUP_EXPOSED=0` — pakai ini bila aplikasi dijalankan di Apache: `.htaccess` melindungi folder
  `backups/`, sehingga peringatan "folder cadangan dapat dibuka" memang tidak boleh muncul. Server bawaan PHP
  (`php -S`) tidak membaca `.htaccess`, jadi di sana peringatan itu harus muncul.
