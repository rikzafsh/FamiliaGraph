<?php
/**
 * pengguna.php — Pengelolaan akun admin (khusus pengguna yang sudah masuk).
 *   GET  ?action=list         : daftar akun
 *   POST ?action=sandi        : ganti kata sandi sendiri       (sandi_lama, password, confirm)
 *   POST ?action=keluar_lain  : keluarkan semua sesi lain akun ini
 *   POST ?action=tambah       : tambah akun admin              (username, password, confirm, sandi_saya)
 *   POST ?action=reset        : atur ulang sandi akun lain     (id, password, confirm, sandi_saya)
 *   POST ?action=hapus        : hapus akun lain                (id, sandi_saya)
 *
 * Tindakan atas akun lain mewajibkan kata sandi pengguna yang sedang masuk, agar sesi yang tertinggal terbuka
 * di komputer bersama tidak bisa dipakai untuk mengambil alih aplikasi. Kata sandi tidak pernah dicatat di riwayat.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

function penggunaDispatch(): void
{
    requireLogin();
    $action = $_GET['action'] ?? 'list';

    switch ($action) {
        case 'list':
            penggunaList();
            break;
        case 'sandi':
            requireWrite();
            penggunaGantiSandi();
            break;
        case 'keluar_lain':
            requireWrite();
            penggunaKeluarLain();
            break;
        case 'tambah':
            requireWrite();
            requirePengelola();
            penggunaTambah();
            break;
        case 'reset':
            requireWrite();
            requirePengelola();
            penggunaReset();
            break;
        case 'hapus':
            requireWrite();
            requirePengelola();
            penggunaHapus();
            break;
        default:
            fail('Aksi tidak dikenal', 400);
    }
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    penggunaDispatch();
}

/** Baris akun berdasarkan id, atau null. */
function penggunaRow(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT id, username, password_hash, sesi_versi FROM pengguna WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

/** Ambil & periksa kata sandi baru dari POST (password + confirm). */
function penggunaNewPassword(string $username): string
{
    $password = (string) ($_POST['password'] ?? '');
    $confirm  = (string) ($_POST['confirm'] ?? '');
    $problem  = passwordProblem($password, $username);
    if ($problem !== null) {
        fail($problem, 422, ['field' => 'password']);
    }
    if (!hash_equals($password, $confirm)) {
        fail('Konfirmasi kata sandi tidak sama.', 422, ['field' => 'confirm']);
    }
    return $password;
}

function penggunaList(): void
{
    $me   = currentUser();
    $rows = db()->query('SELECT id, username, created_at, terakhir_masuk, pengelola FROM pengguna ORDER BY username ASC')->fetchAll();
    $out  = [];
    $full = !empty($me['pengelola']); // selain pengelola: hanya nama pengguna (untuk berbagi dokumen)
    foreach ($rows as $r) {
        $item = [
            'id'        => (int) $r['id'],
            'username'  => $r['username'],
            'pengelola' => (int) $r['pengelola'] === 1,
            'saya'      => $me !== null && (int) $r['id'] === $me['id'],
        ];
        if ($full) {
            $item['dibuat']         = $r['created_at'];
            $item['terakhir_masuk'] = $r['terakhir_masuk'];
        }
        $out[] = $item;
    }
    jsonResponse(['success' => true, 'items' => $out, 'saya_pengelola' => $full]);
}

function penggunaGantiSandi(): void
{
    $pdo = db();
    $row = verifySelfPassword($pdo, (string) ($_POST['sandi_lama'] ?? ''), 'Kata sandi lama');
    $new = penggunaNewPassword($row['username']);
    if (password_verify($new, $row['password_hash'])) {
        fail('Kata sandi baru harus berbeda dari kata sandi lama.', 422, ['field' => 'password']);
    }

    // sesi_versi dinaikkan: semua sesi lain akun ini (perangkat lain) otomatis keluar, sesi ini tetap masuk.
    $pdo->prepare('UPDATE pengguna SET password_hash = ?, sesi_versi = sesi_versi + 1 WHERE id = ?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), (int) $row['id']]);
    penggunaRefreshOwnSession($pdo, (int) $row['id']);
    auditLog($pdo, 'akun', 'sistem', null, 'Mengganti kata sandi akun ' . $row['username'], null, null);
    jsonResponse(['success' => true, 'message' => 'Kata sandi berhasil diganti. Perangkat lain yang memakai akun ini otomatis keluar.']);
}

function penggunaKeluarLain(): void
{
    $pdo = db();
    $me  = currentUser();
    $pdo->prepare('UPDATE pengguna SET sesi_versi = sesi_versi + 1 WHERE id = ?')->execute([$me['id']]);
    penggunaRefreshOwnSession($pdo, $me['id']);
    auditLog($pdo, 'akun', 'sistem', null, 'Mengeluarkan sesi lain akun ' . $me['username'], null, null);
    jsonResponse(['success' => true, 'message' => 'Semua perangkat lain yang memakai akun ini sudah dikeluarkan.']);
}

/** Simpan sesi_versi terbaru ke sesi ini agar pengguna tetap masuk, dan ganti id sesi. */
function penggunaRefreshOwnSession(PDO $pdo, int $id): void
{
    $row = penggunaRow($pdo, $id);
    if (!defined('FG_SELFTEST')) {
        session_regenerate_id(true);
    }
    sessionLogin($row);
}

function penggunaTambah(): void
{
    $pdo      = db();
    $username = trim((string) ($_POST['username'] ?? ''));
    $problem  = usernameProblem($username);
    if ($problem !== null) {
        fail($problem, 422, ['field' => 'username']);
    }
    $password = penggunaNewPassword($username);
    $me       = verifySelfPassword($pdo, (string) ($_POST['sandi_saya'] ?? ''));

    $st = $pdo->prepare('SELECT COUNT(*) FROM pengguna WHERE username = ?');
    $st->execute([$username]);
    if ((int) $st->fetchColumn() > 0) {
        fail('Nama pengguna "' . $username . '" sudah dipakai.', 409, ['field' => 'username']);
    }
    $pengelola = (($_POST['pengelola'] ?? '0') === '1') ? 1 : 0;
    $pdo->prepare('INSERT INTO pengguna (username, password_hash, pengelola) VALUES (?, ?, ?)')
        ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $pengelola]);
    $id = (int) $pdo->lastInsertId();
    auditLog($pdo, 'akun', 'sistem', null, 'Menambah akun ' . $username . ($pengelola ? ' (pengelola akun)' : '') . ' (oleh ' . $me['username'] . ')', null, null);
    jsonResponse(['success' => true, 'message' => 'Akun "' . $username . '" berhasil dibuat.', 'id' => $id]);
}

/** Akun lain yang menjadi sasaran reset/hapus (bukan diri sendiri). */
function penggunaTarget(PDO $pdo): array
{
    $id     = (int) ($_POST['id'] ?? 0);
    $target = penggunaRow($pdo, $id);
    if (!$target) {
        fail('Akun tidak ditemukan.', 404);
    }
    if ((int) $target['id'] === currentUser()['id']) {
        fail('Untuk akun Anda sendiri, gunakan "Ganti kata sandi".', 422);
    }
    return $target;
}

function penggunaReset(): void
{
    $pdo    = db();
    $target = penggunaTarget($pdo);
    $new    = penggunaNewPassword($target['username']);
    $me     = verifySelfPassword($pdo, (string) ($_POST['sandi_saya'] ?? ''));

    $pdo->prepare('UPDATE pengguna SET password_hash = ?, sesi_versi = sesi_versi + 1 WHERE id = ?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), (int) $target['id']]);
    loginRecordSuccess($pdo, $target['username']); // buka kunci login akun itu, bila sedang terkunci
    auditLog($pdo, 'akun', 'sistem', null, 'Mengatur ulang kata sandi akun ' . $target['username'] . ' (oleh ' . $me['username'] . ')', null, null);
    jsonResponse(['success' => true, 'message' => 'Kata sandi akun "' . $target['username'] . '" sudah diatur ulang. Sesi yang sedang terbuka pada akun itu otomatis keluar.']);
}

function penggunaHapus(): void
{
    $pdo    = db();
    $target = penggunaTarget($pdo);
    $me     = verifySelfPassword($pdo, (string) ($_POST['sandi_saya'] ?? ''));

    $pindah = [];
    $pdo->beginTransaction();
    try {
        // Kunci tabel pengguna agar dua admin yang saling menghapus bersamaan tidak membuat aplikasi tanpa admin.
        $jumlah = count($pdo->query('SELECT id FROM pengguna FOR UPDATE')->fetchAll());
        if ($jumlah <= 1) {
            throw new RuntimeException('Akun terakhir tidak dapat dihapus.');
        }
        // Dokumen milik akun ini dipindahkan ke pengelola yang menghapusnya: data keluarga tidak pernah ikut terhapus
        $stD = $pdo->prepare('SELECT id FROM dokumen WHERE id_pemilik = ?');
        $stD->execute([(int) $target['id']]);
        $pindah = $stD->fetchAll(PDO::FETCH_COLUMN);
        if ($pindah) {
            $in = implode(',', array_fill(0, count($pindah), '?'));
            $pdo->prepare("DELETE FROM dokumen_akses WHERE id_pengguna = ? AND id_dokumen IN ($in)")
                ->execute(array_merge([(int) $me['id']], $pindah));
            $pdo->prepare('UPDATE dokumen SET id_pemilik = ? WHERE id_pemilik = ?')->execute([(int) $me['id'], (int) $target['id']]);
        }
        $pdo->prepare('DELETE FROM pengguna WHERE id = ?')->execute([(int) $target['id']]);
        $pdo->commit();
    } catch (RuntimeException $e) {
        $pdo->rollBack();
        fail($e->getMessage(), 409);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    auditLog($pdo, 'akun', 'sistem', null, 'Menghapus akun ' . $target['username'] . ' (oleh ' . $me['username'] . ')'
        . ($pindah ? '; ' . count($pindah) . ' dokumennya dipindahkan ke ' . $me['username'] : ''), null, null);
    jsonResponse(['success' => true, 'message' => 'Akun "' . $target['username'] . '" sudah dihapus dan otomatis keluar dari semua perangkat.'
        . ($pindah ? ' ' . count($pindah) . ' dokumen miliknya kini menjadi milik Anda.' : ''), 'dokumen_dipindahkan' => count($pindah)]);
}
