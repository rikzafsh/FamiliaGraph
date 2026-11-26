# Petunjuk pembaruan FamiliaGraph v3 (aman untuk data yang sudah ada)

Paket ini hanya berisi berkas yang BARU atau BERUBAH. `config.php` Anda tidak ikut sehingga pengaturan Anda tidak tertimpa.

## Langkah

1. **(Disarankan) cadangkan database**: phpMyAdmin → pilih database → *Ekspor*. Ini lapisan pengaman tambahan;
   aplikasi juga membuat cadangan JSON otomatis di langkah 3.
2. **Salin isi zip ini ke folder aplikasi** (mis. `C:\xampp\htdocs\FamiliaGraph\`) dan pilih *timpa* bila ditanya.
3. **Buka aplikasi di browser** (Ctrl+F5). Saat pertama dibuka, database dimigrasi otomatis: hanya MENAMBAH kolom/tabel
   (`hubungan_ayah`, `hubungan_ibu`, `status`, `tahun_cerai`, tabel `riwayat` dan `pengaturan`). Tidak ada data yang dihapus atau diubah.
   Sebelumnya dibuat cadangan di folder `backups\` bernama `pra-migrasi-AAAAMMDD-JJMMDD-xxxx.json`.
4. **Jalankan pengujian di server Anda** (membuat database SEMENTARA, lalu menghapusnya; data Anda tidak disentuh):
   ```
   cd C:\xampp\htdocs\FamiliaGraph
   C:\xampp\php\php.exe tools\selftest.php
   ```
   Hasil yang diharapkan: baris terakhir `... lulus, 0 gagal`. Jika ada `[GAGAL]`, kirimkan seluruh keluarannya.
5. Menu baru untuk admin: tombol **🕘 Riwayat** di bar atas (riwayat, Urungkan, cadangan, impor).

## Jika ada masalah
- Kolom baru tidak mengganggu versi lama: Anda dapat mengembalikan berkas lama dan data tetap utuh.
- Untuk memulihkan data sepenuhnya: impor ulang database dari ekspor phpMyAdmin langkah 1, atau pakai
  *Impor → Ganti seluruh data* dengan berkas di `backups\`.
- Jika halaman menampilkan "Migrasi database gagal", pastikan pengguna database punya hak `ALTER` dan `CREATE`
  (root di XAMPP punya), lalu jalankan `C:\xampp\php\php.exe tools\migrate.php` untuk melihat detailnya.

## Berkas dalam paket
`includes/` (response, bootstrap, schema, backup, migrate, audit, importer) · `api/` (orang, pernikahan, graph, seed, auth, export,
import, riwayat, backup) · `tools/` (migrate, selftest) · `index.php` · `assets/js/` (app, graph) · `assets/css/style.css` ·
`sql/schema.sql` · `tests/graph.test.js` · `backups/` (penjaga akses) · `README.md`
