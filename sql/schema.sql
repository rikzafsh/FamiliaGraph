-- =====================================================
-- FamiliaGraph — Skema Database LENGKAP (versi 5)
-- Opsional: aplikasi membuat dan memigrasi semua ini otomatis (install.php / saat pertama dibuka).
-- Aman untuk database lama: hanya CREATE ... IF NOT EXISTS, tidak ada DROP/TRUNCATE.
-- Pada database yang SUDAH berisi data, tidak perlu menjalankan berkas ini: cukup buka aplikasi
-- (atau `php tools/migrate.php`) dan kolom/tabel baru ditambahkan otomatis setelah cadangan dibuat.
-- =====================================================

CREATE DATABASE IF NOT EXISTS silsilah_keluarga
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_unicode_ci;

USE silsilah_keluarga;

CREATE TABLE IF NOT EXISTS orang (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nama_lengkap    VARCHAR(150)      NOT NULL,
  nama_panggilan  VARCHAR(50)       NULL,
  tahun_lahir     SMALLINT UNSIGNED NULL,
  tahun_wafat     SMALLINT UNSIGNED NULL,
  masih_hidup     TINYINT(1)        NOT NULL DEFAULT 1,
  gelar_depan     VARCHAR(50)       NULL,
  gelar_belakang  VARCHAR(50)       NULL,
  alamat          TEXT              NULL,
  id_ayah         INT UNSIGNED      NULL,
  id_ibu          INT UNSIGNED      NULL,
  foto            VARCHAR(255)      NULL,
  catatan         TEXT              NULL,
  anak_ke         TINYINT UNSIGNED  NULL,
  jenis_kelamin   ENUM('L','P')     NOT NULL,
  hubungan_ayah   ENUM('kandung','angkat','tiri') NOT NULL DEFAULT 'kandung',
  hubungan_ibu    ENUM('kandung','angkat','tiri') NOT NULL DEFAULT 'kandung',
  bulan_lahir     TINYINT UNSIGNED  NULL,
  hari_lahir      TINYINT UNSIGNED  NULL,
  tempat_lahir    VARCHAR(150)      NULL,
  lahir_kira      TINYINT(1)        NOT NULL DEFAULT 0,
  bulan_wafat     TINYINT UNSIGNED  NULL,
  hari_wafat      TINYINT UNSIGNED  NULL,
  tempat_wafat    VARCHAR(150)      NULL,
  wafat_kira      TINYINT(1)        NOT NULL DEFAULT 0,
  created_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_orang_ayah FOREIGN KEY (id_ayah) REFERENCES orang(id) ON DELETE SET NULL,
  CONSTRAINT fk_orang_ibu  FOREIGN KEY (id_ibu)  REFERENCES orang(id) ON DELETE SET NULL,
  INDEX idx_nama (nama_lengkap),
  INDEX idx_ayah (id_ayah),
  INDEX idx_ibu (id_ibu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pernikahan (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  id_suami       INT UNSIGNED NOT NULL,
  id_istri       INT UNSIGNED NOT NULL,
  tahun_menikah  SMALLINT UNSIGNED NULL,
  catatan        TEXT NULL,
  status         ENUM('menikah','cerai') NOT NULL DEFAULT 'menikah',
  tahun_cerai    SMALLINT UNSIGNED NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pernikahan_suami FOREIGN KEY (id_suami) REFERENCES orang(id) ON DELETE CASCADE,
  CONSTRAINT fk_pernikahan_istri FOREIGN KEY (id_istri) REFERENCES orang(id) ON DELETE CASCADE,
  UNIQUE KEY uniq_pasangan (id_suami, id_istri)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Akun login (baru di FamiliaGraph). Akun pertama dibuat oleh install.php
CREATE TABLE IF NOT EXISTS pengguna (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username       VARCHAR(50)  NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,
  sesi_versi     INT UNSIGNED NOT NULL DEFAULT 0,
  terakhir_masuk TIMESTAMP NULL DEFAULT NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengaturan internal (versi skema dicatat otomatis oleh aplikasi; jangan diisi manual)
CREATE TABLE IF NOT EXISTS pengaturan (
  kunci VARCHAR(50) NOT NULL PRIMARY KEY,
  nilai TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Riwayat perubahan (untuk Urungkan)
CREATE TABLE IF NOT EXISTS riwayat (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  waktu       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  kelompok    VARCHAR(40) NOT NULL,
  pengguna    VARCHAR(50) NULL,
  aksi        VARCHAR(20) NOT NULL,
  entitas     VARCHAR(20) NOT NULL,
  id_entitas  INT UNSIGNED NULL,
  ringkasan   VARCHAR(255) NOT NULL,
  sebelum     MEDIUMTEXT NULL,
  sesudah     MEDIUMTEXT NULL,
  diurungkan  TINYINT NOT NULL DEFAULT 0,
  INDEX idx_riwayat_kelompok (kelompok),
  INDEX idx_riwayat_waktu (waktu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pembatasan percobaan login (kunci berupa hash nama pengguna / alamat IP; waktu dalam detik Unix)
CREATE TABLE IF NOT EXISTS login_gagal (
  kunci         VARCHAR(80)  NOT NULL PRIMARY KEY,
  gagal         INT UNSIGNED NOT NULL DEFAULT 0,
  terakhir      INT UNSIGNED NOT NULL DEFAULT 0,
  kunci_sampai  INT UNSIGNED NOT NULL DEFAULT 0,
  INDEX idx_login_gagal_terakhir (terakhir)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
