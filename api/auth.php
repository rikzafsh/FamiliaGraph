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
            unset($_SESSION['uid'], $_SESSION['uname'], $_SESSION['csrf']);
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
        'csrf'        => csrfToken(),
        'public_read' => (bool) PUBLIC_READ,
        'app_name'    => APP_NAME,
    ];
}

function doLogin(): void
{
    // Pembatasan percobaan sederhana: 5 kali gagal -> tunggu 60 detik
    $lockUntil = (int) ($_SESSION['lock_until'] ?? 0);
    if ($lockUntil > time()) {
        fail('Terlalu banyak percobaan gagal. Coba lagi dalam ' . ($lockUntil - time()) . ' detik.', 429);
    }

    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    if ($username === '' || $password === '') {
        fail('Nama pengguna dan kata sandi wajib diisi.');
    }

    $stmt = db()->prepare('SELECT id, username, password_hash FROM pengguna WHERE username = ?');
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        $_SESSION['fails'] = (int) ($_SESSION['fails'] ?? 0) + 1;
        if ($_SESSION['fails'] >= 5) {
            $_SESSION['lock_until'] = time() + 60;
            $_SESSION['fails']      = 0;
        }
        if (!defined('FG_SELFTEST')) {
            usleep(400000); // memperlambat tebak-tebakan kata sandi
        }
        fail('Nama pengguna atau kata sandi salah.', 401);
    }

    if (!defined('FG_SELFTEST')) {
        session_regenerate_id(true);
    }
    $_SESSION['uid']   = (int) $user['id'];
    $_SESSION['uname'] = $user['username'];
    $_SESSION['fails'] = 0;
    unset($_SESSION['lock_until'], $_SESSION['csrf']); // token baru setelah login

    jsonResponse(statusPayload());
}
