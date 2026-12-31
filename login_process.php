<?php
$secure = (
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
);
$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$cookiePath = ($scriptDir === '' ? '' : $scriptDir) . '/';

session_set_cookie_params([
    'lifetime' => 86400 * 30,
    'path' => $cookiePath,
    'secure' => $secure,
    'httponly' => true,
    'samesite' => $secure ? 'None' : 'Lax',
]);

session_start();
define('ROOT_PATH', __DIR__);
define('BASE_PATH', $scriptDir === '/' ? '' : $scriptDir);

$reqId = substr(bin2hex(random_bytes(4)), 0, 8);
$dbg = function (string $msg) use ($reqId): void {
    $sid = substr(session_id(), 0, 8);
    error_log("[sklad login #{$reqId} sid={$sid}] {$msg}");
};

spl_autoload_register(function ($class) {
    $dirs = ['core', 'models', 'controllers', 'helpers'];
    foreach ($dirs as $dir) {
        $file = ROOT_PATH . '/' . $dir . '/' . $class . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

require_once ROOT_PATH . '/config/database.php';

$username = trim($_POST['username'] ?? '');
$password = $_POST['password'] ?? '';
$dbGroup = $_POST['db_group'] ?? null;

$dbg('attempt user=' . ($username !== '' ? $username : '-') . ' db_group=' . ($dbGroup ?? '-'));

$error = '';

if ($username === '' || $password === '') {
    $error = 'Заповніть всі поля';
    $dbg('fail: empty credentials');
} elseif (empty($dbGroup)) {
    $error = 'Виберіть базу даних';
    $dbg('fail: empty db_group');
} else {
    try {
        $lockFile = ROOT_PATH . '/config/installed_' . $dbGroup . '.lock';
        if (!file_exists($lockFile)) {
            $dbg('lock missing -> install_needed');
            header('Location: ' . BASE_PATH . '/login.php?install_needed=1&db_group=' . urlencode($dbGroup));
            exit;
        }

        Database::resetInstance();
        $db = Database::getInstance($dbGroup);

        // Спочатку шукаємо за логіном, а якщо не знайдено — за email (у порядку id ASC)
        $candidates = $db->query(
            "SELECT * FROM user_roles WHERE nc_user = ? ORDER BY id ASC",
            [$username]
        )->fetchAll();

        if (empty($candidates)) {
            $candidates = $db->query(
                "SELECT * FROM user_roles
                 WHERE email IS NOT NULL AND email != '' AND LOWER(email) = LOWER(?)
                 ORDER BY id ASC",
                [$username]
            )->fetchAll();
        }

        $matchedUser = null;
        foreach ($candidates as $idx => $candidate) {
            $hasHash = !empty($candidate['password_hash']);
            $hashOk = $hasHash && password_verify($password, $candidate['password_hash']);
            $dbg('candidate#' . $idx . ' id=' . ($candidate['id'] ?? '-')
                . ' nc_user=' . ($candidate['nc_user'] ?? '-')
                . ' role=' . ($candidate['role'] ?? '-')
                . ' hash_ok=' . ($hashOk ? 1 : 0));

            if ($hashOk) {
                $matchedUser = $candidate;
                break;
            }
        }

        if ($matchedUser !== null) {
            session_regenerate_id(true);
            $_SESSION['nc_user'] = $matchedUser['nc_user'];
            $_SESSION['nc_display_name'] = $matchedUser['display_name'] ?? $matchedUser['nc_user'];
            $_SESSION['nc_groups'] = (($matchedUser['role'] ?? '') === 'admin') ? ['admin'] : [];
            $_SESSION['nc_db_group'] = $dbGroup;
            $_SESSION['last_login'] = date('Y-m-d H:i:s');

            $dbg('ok nc_user=' . $matchedUser['nc_user'] . ' -> redirect /dashboard');
            header('Location: ' . BASE_PATH . '/dashboard');
            exit;
        }

        $error = 'Невірний логін або пароль';
    } catch (Throwable $e) {
        $dbg('exception ' . get_class($e) . ': ' . $e->getMessage());
        $error = 'Помилка підключення до бази даних: ' . $e->getMessage();
    }
}

$dbg('fail -> login.php error=' . $error);
header('Location: ' . BASE_PATH . '/login.php?error=' . urlencode($error));
exit;