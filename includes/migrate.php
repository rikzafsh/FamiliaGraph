<?php
/**
 * migrate.php — Migrasi skema database yang AMAN untuk data yang sudah ada.
 *
 * Prinsip:
 *  - Hanya MENAMBAH (tabel/kolom baru dengan nilai bawaan). Tidak ada DROP, TRUNCATE, atau perubahan tipe kolom lama.
 *  - Idempoten: boleh dijalankan berulang kali; yang sudah ada dilewati (dicek lewat information_schema,
 *    sehingga juga jalan di MySQL yang tidak mendukung "ADD COLUMN IF NOT EXISTS").
 *  - Sebelum mengubah apa pun pada database yang berisi data, dibuat cadangan JSON di folder backups/.
 *  - Versi skema disimpan di tabel pengaturan (kunci "skema").
 *
 * Versi 1: tabel orang, pernikahan, pengguna (skema awal).
 * Versi 2: hubungan anak (kandung/angkat/tiri), status pernikahan (menikah/cerai), riwayat perubahan.
 * Versi 3: tabel login_gagal (pembatasan percobaan login yang tidak bisa dihindari dengan membuang cookie).
 * Versi 4: pengguna.sesi_versi (sesi lama tidak berlaku setelah sandi diganti/akun dihapus) dan pengguna.terakhir_masuk.
 * Versi 5: tanggal lengkap (bulan/hari, boleh sebagian), tempat, dan tanda perkiraan untuk lahir & wafat.
 */
require_once __DIR__ . '/backup.php';

const FG_SCHEMA_VERSION = 5;

function dbHasTable(PDO $pdo, string $table): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $st->execute([$table]);
    return (int) $st->fetchColumn() > 0;
}

function dbHasColumn(PDO $pdo, string $table, string $column): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);
    return (int) $st->fetchColumn() > 0;
}

/** Tambah kolom hanya jika belum ada. $table/$column/$definition berasal dari kode ini, bukan dari input pengguna. */
function addColumnIfMissing(PDO $pdo, string $table, string $column, string $definition): void
{
    if (!dbHasColumn($pdo, $table, $column)) {
        $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
    }
}

/** Versi skema saat ini (1 jika belum tercatat). */
function currentSchemaVersion(PDO $pdo): int
{
    try {
        $st = $pdo->prepare('SELECT nilai FROM pengaturan WHERE kunci = ?');
        $st->execute(['skema']);
        $v = $st->fetchColumn();
        return $v === false ? 1 : (int) $v;
    } catch (Throwable $e) {
        return 1; // tabel pengaturan belum ada
    }
}

function setSchemaVersion(PDO $pdo, int $version): void
{
    $pdo->prepare('INSERT INTO pengaturan (kunci, nilai) VALUES (?, ?) ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)')
        ->execute(['skema', (string) $version]);
}

/** Langkah migrasi berurutan. Setiap langkah harus idempoten. */
function migrationSteps(): array
{
    return [
        [
            'version' => 2,
            'name'    => 'Hubungan anak, status pernikahan, dan riwayat perubahan',
            'run'     => function (PDO $pdo) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS pengaturan (
                    kunci VARCHAR(50) NOT NULL PRIMARY KEY,
                    nilai TEXT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                // Hubungan anak dengan ayah/ibunya. Data lama otomatis 'kandung'.
                addColumnIfMissing($pdo, 'orang', 'hubungan_ayah', "ENUM('kandung','angkat','tiri') NOT NULL DEFAULT 'kandung'");
                addColumnIfMissing($pdo, 'orang', 'hubungan_ibu', "ENUM('kandung','angkat','tiri') NOT NULL DEFAULT 'kandung'");

                // Status pernikahan. Data lama otomatis 'menikah'.
                addColumnIfMissing($pdo, 'pernikahan', 'status', "ENUM('menikah','cerai') NOT NULL DEFAULT 'menikah'");
                addColumnIfMissing($pdo, 'pernikahan', 'tahun_cerai', 'SMALLINT UNSIGNED NULL');

                // Riwayat perubahan (untuk melihat siapa mengubah apa, dan mengurungkannya)
                $pdo->exec("CREATE TABLE IF NOT EXISTS riwayat (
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
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],
        [
            'version' => 3,
            'name'    => 'Pembatasan percobaan login di database',
            'run'     => function (PDO $pdo) {
                // kunci = hash nama pengguna atau alamat IP; waktu dalam detik Unix (bebas zona waktu)
                $pdo->exec("CREATE TABLE IF NOT EXISTS login_gagal (
                    kunci         VARCHAR(80)  NOT NULL PRIMARY KEY,
                    gagal         INT UNSIGNED NOT NULL DEFAULT 0,
                    terakhir      INT UNSIGNED NOT NULL DEFAULT 0,
                    kunci_sampai  INT UNSIGNED NOT NULL DEFAULT 0,
                    INDEX idx_login_gagal_terakhir (terakhir)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            },
        ],
        [
            'version' => 4,
            'name'    => 'Pengelolaan akun: versi sesi dan waktu terakhir masuk',
            'run'     => function (PDO $pdo) {
                // Dinaikkan setiap kali kata sandi diganti atau "keluar dari perangkat lain" dipakai;
                // sesi yang menyimpan versi lama otomatis dianggap keluar.
                addColumnIfMissing($pdo, 'pengguna', 'sesi_versi', 'INT UNSIGNED NOT NULL DEFAULT 0');
                addColumnIfMissing($pdo, 'pengguna', 'terakhir_masuk', 'TIMESTAMP NULL DEFAULT NULL');
            },
        ],
        [
            'version' => 5,
            'name'    => 'Tanggal, tempat, dan perkiraan untuk lahir & wafat',
            'run'     => function (PDO $pdo) {
                // Semua kolom baru boleh kosong: data lama tetap hanya bertahun, tanpa perubahan.
                foreach (['lahir', 'wafat'] as $e) {
                    addColumnIfMissing($pdo, 'orang', 'bulan_' . $e, 'TINYINT UNSIGNED NULL');
                    addColumnIfMissing($pdo, 'orang', 'hari_' . $e, 'TINYINT UNSIGNED NULL');
                    addColumnIfMissing($pdo, 'orang', 'tempat_' . $e, 'VARCHAR(150) NULL');
                    addColumnIfMissing($pdo, 'orang', $e . '_kira', 'TINYINT(1) NOT NULL DEFAULT 0');
                }
            },
        ],
    ];
}

/**
 * Jalankan migrasi yang belum diterapkan. Mengembalikan daftar nama langkah yang diterapkan.
 * $backupFirst: buat cadangan JSON lebih dulu bila database sudah berisi orang.
 */
function migrateSchema(PDO $pdo, bool $backupFirst): array
{
    $applied = [];
    $locked  = false;
    try {
        $locked = (bool) $pdo->query("SELECT GET_LOCK('familiagraph_migrate', 20)")->fetchColumn();

        // Setelah memperoleh kunci, periksa ulang: permintaan lain mungkin sudah menyelesaikan migrasi.
        $from = currentSchemaVersion($pdo);
        if ($from >= FG_SCHEMA_VERSION) {
            return $applied;
        }

        if ($backupFirst && dbHasTable($pdo, 'orang') && (int) $pdo->query('SELECT COUNT(*) FROM orang')->fetchColumn() > 0) {
            try {
                writeBackupFile($pdo, 'pra-migrasi');
            } catch (Throwable $e) {
                error_log('[FamiliaGraph] Cadangan pra-migrasi gagal dibuat: ' . $e->getMessage());
            }
        }

        foreach (migrationSteps() as $step) {
            if ($step['version'] > $from) {
                $step['run']($pdo);
                setSchemaVersion($pdo, $step['version']);
                $applied[] = $step['name'];
            }
        }
    } finally {
        if ($locked) {
            $pdo->query("SELECT RELEASE_LOCK('familiagraph_migrate')")->fetchColumn();
        }
    }
    return $applied;
}

/**
 * Dipanggil otomatis saat koneksi database dibuka (lihat db()).
 * Satu query ringan per request; migrasi hanya berjalan jika skema masih lama.
 */
function ensureSchema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    if (currentSchemaVersion($pdo) >= FG_SCHEMA_VERSION) {
        return;
    }
    if (!dbHasTable($pdo, 'orang') || !dbHasTable($pdo, 'pernikahan')) {
        return; // database belum dipasang: ditangani oleh install.php
    }
    try {
        migrateSchema($pdo, true);
    } catch (Throwable $e) {
        error_log('[FamiliaGraph] Migrasi database gagal: ' . $e->getMessage());
        $GLOBALS['fg_migration_error'] = 'Migrasi database gagal: ' . $e->getMessage()
            . ' — pastikan pengguna database memiliki hak ALTER dan CREATE. Data Anda tidak diubah oleh langkah yang gagal.';
    }
}
