<?php
require_once __DIR__ . '/../includes/bootstrap.php';

function authDispatch(): void
{
    $action = $_GET['action'] ?? 'status';

    switch ($action) {
        case 'status':
            jsonResponse(statusPayload());
            break;

        case 'login':
            requirePost();
            doLogin();
            break;

        case 'logout':
            requirePost();
            unset($_SESSION['uid'], $_SESSION['uname'], $_SESSION['sv'], $_SESSION['csrf']);
            if (!defined('FG_SELFTEST')) {
                session_regenerate_id(true);
            }
            jsonResponse(statusPayload());
            break;

        default:
            fail('Aksi tidak dikenal', 400);
    }
}

if (!defined('FG_SELFTEST')) {
    apiBoot();
    authDispatch();
}

function statusPayload(): array
{
    $user = currentUser();
    return [
        'success'     => true,
        'logged_in'   => $user !== null,
        'username'    => $user['username'] ?? null,
        'pengelola'   => !empty($user['pengelola']),
        'csrf'        => csrfToken(),
        'public_read' => false, // data keluarga hanya untuk pengguna yang sudah masuk (lihat includes/dokumen.php)
        'app_name'    => APP_NAME,
    ];
}

function doLogin(): void
{
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    if ($username === '' || $password === '') {
        fail('Nama pengguna dan kata sandi wajib diisi.');
    }

    // Pembatasan percobaan disimpan di database (lihat includes/ratelimit.php), bukan di sesi,
    // sehingga tidak bisa dihindari dengan membuang cookie.
    $pdo  = db();
    $wait = loginLockedFor($pdo, $username);
    if ($wait > 0) {
        $menit = (int) ceil($wait / 60);
        fail('Terlalu banyak percobaan gagal. Coba lagi dalam '
            . ($wait < 60 ? $wait . ' detik' : $menit . ' menit') . '.', 429, ['retry_after' => $wait]);
    }

    $stmt = $pdo->prepare('SELECT id, username, password_hash, sesi_versi FROM pengguna WHERE username = ?');
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    // Bila nama pengguna tidak ada, tetap jalankan password_verify agar waktu respons sama
    // (mencegah menebak nama pengguna yang terdaftar dari lamanya respons).
    $hash  = $user ? (string) $user['password_hash'] : '$2y$10$cnFsKz/73J/JSDwGKyxm4u5CSnVaEcb6PwPNJ0MZgowa0lXX385zK';
    $valid = password_verify($password, $hash) && $user;

    if (!$valid) {
        loginRecordFailure($pdo, $username);
        if (!defined('FG_SELFTEST')) {
            usleep(400000); // memperlambat tebak-tebakan kata sandi
        }
        fail('Nama pengguna atau kata sandi salah.', 401);
    }

    loginRecordSuccess($pdo, $username);
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) { // algoritme/biaya hash diperbarui PHP
        $pdo->prepare('UPDATE pengguna SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
    }
    try {
        $pdo->prepare('UPDATE pengguna SET terakhir_masuk = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int) $user['id']]);
    } catch (Throwable $e) {
        error_log('[FamiliaGraph] Waktu masuk tidak dapat dicatat: ' . $e->getMessage());
    }
    if (!defined('FG_SELFTEST')) {
        session_regenerate_id(true);
    }
    sessionLogin($user);
    unset($_SESSION['fails'], $_SESSION['lock_until'], $_SESSION['csrf']); // token baru setelah login

    jsonResponse(statusPayload());
}
