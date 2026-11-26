<?php
require_once __DIR__ . '/migrate.php';
/**
 * schema.php — Definisi tabel. Semua pernyataan memakai IF NOT EXISTS sehingga aman
 * dijalankan pada database lama (data orang/pernikahan yang sudah ada tidak disentuh).
 * Catatan: ini adalah skema DASAR (versi 1). Kolom/tabel yang lebih baru ditambahkan oleh includes/migrate.php.
 * sql/schema.sql memuat skema lengkap terbaru untuk pemasangan manual.
 */
function schemaStatements(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS orang (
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
            created_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_orang_ayah FOREIGN KEY (id_ayah) REFERENCES orang(id) ON DELETE SET NULL,
            CONSTRAINT fk_orang_ibu  FOREIGN KEY (id_ibu)  REFERENCES orang(id) ON DELETE SET NULL,
            INDEX idx_nama (nama_lengkap),
            INDEX idx_ayah (id_ayah),
            INDEX idx_ibu (id_ibu)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS pernikahan (
            id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            id_suami       INT UNSIGNED NOT NULL,
            id_istri       INT UNSIGNED NOT NULL,
            tahun_menikah  SMALLINT UNSIGNED NULL,
            catatan        TEXT NULL,
            created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_pernikahan_suami FOREIGN KEY (id_suami) REFERENCES orang(id) ON DELETE CASCADE,
            CONSTRAINT fk_pernikahan_istri FOREIGN KEY (id_istri) REFERENCES orang(id) ON DELETE CASCADE,
            UNIQUE KEY uniq_pasangan (id_suami, id_istri)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS pengguna (
            id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username       VARCHAR(50)  NOT NULL,
            password_hash  VARCHAR(255) NOT NULL,
            created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

/**
 * Pasang skema: tabel dasar (IF NOT EXISTS, aman untuk database lama), lalu migrasi ke versi terbaru.
 * Tidak pernah menghapus atau mengubah data yang sudah ada.
 */
function installSchema(PDO $pdo): void
{
    foreach (schemaStatements() as $sql) {
        $pdo->exec($sql);
    }
    migrateSchema($pdo, true);
}
