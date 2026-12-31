<?php
/**
 * Складський облік — Точка входу (DEBUG)
 */

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header('Content-Security-Policy: frame-ancestors *');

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

date_default_timezone_set('Europe/Kyiv');

session_start();
define('ROOT_PATH', __DIR__);
define('BASE_PATH', $scriptDir === '/' ? '' : $scriptDir);

$reqId = substr(bin2hex(random_bytes(4)), 0, 8);
$dbg = function (string $msg) use ($reqId): void {
    $sid = substr(session_id(), 0, 8);
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    error_log("[sklad dbg #{$reqId} sid={$sid}] {$msg} | uri={$uri} | ref={$ref}");
};

$dbg('start auth=' . (!empty($_SESSION['nc_user']) ? $_SESSION['nc_user'] : 'guest')
    . ' db_group=' . ($_SESSION['nc_db_group'] ?? '-')
    . ' groups=' . implode(',', $_SESSION['nc_groups'] ?? [])
    . ' cookies=' . json_encode(array_keys($_COOKIE)));

spl_autoload_register(function ($class) {
    $dirs = ['core', 'models', 'controllers', 'controllers/traits', 'helpers'];
    foreach ($dirs as $dir) {
        $file = ROOT_PATH . '/' . $dir . '/' . $class . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

require_once ROOT_PATH . '/config/database.php';

// =============================================
// Авторизація (Nextcloud або локальна)
// =============================================

$ncUser = $_GET['nc_user'] ?? null;
$ncGroups = $_GET['nc_groups'] ?? null;
$ncName = $_GET['nc_name'] ?? null;
$ncTs = $_GET['nc_ts'] ?? null;
$ncSig = $_GET['nc_sig'] ?? null;

if ($ncUser !== null && $ncSig !== null) {
    $authConfig = [];
    $authFile = ROOT_PATH . '/config/nc_auth.php';
    if (file_exists($authFile)) {
        $authConfig = require $authFile;
    }
    $secret = (string)($authConfig['secret'] ?? '');
    $maxAge = (int)($authConfig['max_age'] ?? 18000);
    $tsInt = (int)$ncTs;

    $payload = $ncUser . '|' . ($ncGroups ?? '') . '|' . $ncTs;
    $expectedSig = $secret !== '' ? hash_hmac('sha256', $payload, $secret) : '';

    $sigValid = ($secret !== '' && hash_equals($expectedSig, (string)$ncSig));
    $tsValid = ($tsInt > 0 && abs(time() - $tsInt) < $maxAge);

    $dbg('nc_auth user=' . $ncUser . ' groups_raw=' . ($ncGroups ?? '')
        . ' sig_ok=' . ($sigValid ? 1 : 0)
        . ' ts_ok=' . ($tsValid ? 1 : 0)
        . ' age=' . (time() - $tsInt) . 's max_age=' . $maxAge
        . ' secret_set=' . ($secret !== '' ? 1 : 0));

    if (!$sigValid || !$tsValid) {
        session_unset();
        session_destroy();
        $reason = !$sigValid ? 'Невірний підпис Nextcloud (перевірте config/nc_auth.php)' : 'Час дії підпису Nextcloud вичерпано';
        $dbg('redirect login: ' . $reason);
        header('Location: ' . BASE_PATH . '/login.php?error=' . urlencode($reason));
        exit;
    }

    $groupsArr = ($ncGroups !== null && $ncGroups !== '')
        ? array_values(array_filter(array_map('trim', explode(',', (string)$ncGroups))))
        : [];

    $dbConfigFile = ROOT_PATH . '/config/databases.php';
    if (!file_exists($dbConfigFile)) {
        $dbg('missing config/databases.php');
        session_unset();
        session_destroy();
        header('Location: ' . BASE_PATH . '/login.php?error=' . urlencode('Файл конфігурації баз даних не знайдено'));
        exit;
    }

    $databases = require $dbConfigFile;
    $matchedGroup = null;
    foreach ($groupsArr as $group) {
        if (isset($databases[$group])) {
            $matchedGroup = $group;
            break;
        }
    }

    if ($matchedGroup === null && isset($databases['default'])) {
        $matchedGroup = 'default';
    }

    if ($matchedGroup === null) {
        $dbg('no db group matched; keys=' . implode(',', array_keys($databases)));
        session_unset();
        session_destroy();
        header('Location: ' . BASE_PATH . '/login.php?error=' . urlencode('Ваша група не має доступу до жодної бази даних'));
        exit;
    }

    session_regenerate_id(true);
    $_SESSION['nc_user'] = (string)$ncUser;
    $_SESSION['nc_display_name'] = (string)($ncName ?? $ncUser);
    $_SESSION['nc_groups'] = $groupsArr;
    $_SESSION['nc_db_group'] = $matchedGroup;
    if (empty($_SESSION['last_login'])) {
        $_SESSION['last_login'] = date('Y-m-d H:i:s');
    }
    $dbg('nc_auth ok -> db_group=' . $matchedGroup);
} elseif (empty($_SESSION['nc_user'])) {
    $dbg('no session user -> redirect login.php');
    header('Location: ' . BASE_PATH . '/login.php');
    exit;
}

define('NC_USER', $_SESSION['nc_user'] ?? '');
define('NC_DISPLAY_NAME', $_SESSION['nc_display_name'] ?? '');
define('NC_GROUPS', $_SESSION['nc_groups'] ?? []);
define('NC_DB_GROUP', $_SESSION['nc_db_group'] ?? '');

if (empty(NC_DB_GROUP) || !isDatabaseInstalledByGroup(NC_DB_GROUP, $dbg)) {
    $dbg('db not installed for group=' . NC_DB_GROUP);
    session_unset();
    session_destroy();
    header('Location: ' . BASE_PATH . '/login.php?error=' . urlencode('База даних не встановлена або не існує'));
    exit;
}

try {
    Database::resetInstance();
    $db = Database::getInstance(NC_DB_GROUP);
} catch (Exception $e) {
    $dbg('db connect exception: ' . $e->getMessage());
    $error = 'Помилка підключення до бази даних: ' . $e->getMessage();
    session_unset();
    session_destroy();
    header('Location: ' . BASE_PATH . '/login.php?error=' . urlencode($error));
    exit;
}

$permManager = PermissionManager::getInstance($db);
if (!empty(NC_USER)) {
    $permManager->syncCurrentUser();
}

// =============================================
// Визначення маршруту
// =============================================
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$route = (string)parse_url($requestUri, PHP_URL_PATH);
if (BASE_PATH !== '' && strpos($route, BASE_PATH) === 0) {
    $route = substr($route, strlen(BASE_PATH));
}
$route = trim($route, '/');

if ($route === '') {
    $dbg('empty route -> /dashboard');
    header('Location: ' . BASE_PATH . '/dashboard');
    exit;
}

if ($route === 'logout') {
    $dbg('logout');
    session_unset();
    session_destroy();
    header('Location: ' . BASE_PATH . '/login.php');
    exit;
}

$parts = explode('/', $route);
$baseController = $parts[0] ?? 'dashboard';
$controllerName = ucfirst($baseController) . 'Controller';
$action = $parts[1] ?? 'index';
$id = $parts[2] ?? null;

if ($controllerName === 'MovementsController') {
    if ($action === 'import') {
        $controllerName = 'MovementsImportController';
        $id = null;
    } elseif ($action === 'export') {
        $controllerName = 'MovementsExportController';
        $id = null;
    }
}

if ($controllerName === 'ResourcesController' && $action === 'export') {
    $controllerName = 'ResourceExportController';
    $id = null;
}

$controllerFile = ROOT_PATH . '/controllers/' . $controllerName . '.php';
if (!file_exists($controllerFile)) {
    $dbg('404 controller missing: ' . $controllerName);
    http_response_code(404);
    require ROOT_PATH . '/views/errors/404.php';
    exit;
}

if (
    $baseController === 'dashboard'
    || ($baseController === 'settings' && in_array($action, ['dates', 'preset'], true))
) {
    $skipAccessCheck = true;
} else {
    $menuItem = $db->query(
        "SELECT id FROM menu_items WHERE LOWER(controller) = LOWER(?) LIMIT 1",
        [$baseController]
    )->fetch();
    $skipAccessCheck = !$menuItem;
}

$can = true;
if (!empty(NC_USER) && !$skipAccessCheck) {
    $can = $permManager->canAccess(NC_USER, $baseController, $action);
}
$dbg('route=' . $route . ' ctrl=' . $controllerName . ' action=' . $action
    . ' skip=' . ($skipAccessCheck ? 1 : 0) . ' can=' . ($can ? 1 : 0));

if (!empty(NC_USER) && !$skipAccessCheck && !$can) {
    if (PermissionManager::isAjax()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Доступ заборонено'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $_SESSION['flash_messages'] = [['type' => 'error', 'message' => 'Доступ заборонено']];
    $dbg('denied -> redirect /dashboard');
    header('Location: ' . BASE_PATH . '/dashboard');
    exit;
}

try {
    $controller = new $controllerName($db);

    if (!method_exists($controller, $action)) {
        $dbg('404 method missing: ' . $controllerName . '::' . $action);
        http_response_code(404);
        require ROOT_PATH . '/views/errors/404.php';
        exit;
    }

    if ($id !== null) {
        $controller->$action($id);
    } else {
        $controller->$action();
    }
} catch (Throwable $e) {
    $dbg('THROWABLE ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo '<h1>Помилка сервера</h1><p>' . htmlspecialchars($e->getMessage()) . '</p>';
}

function isDatabaseInstalledByGroup(string $group, callable $dbg): bool
{
    $lockFile = ROOT_PATH . '/config/installed_' . $group . '.lock';
    if (!file_exists($lockFile)) {
        $dbg('lock missing: ' . $lockFile);
        return false;
    }

    $databases = require ROOT_PATH . '/config/databases.php';
    if (!isset($databases[$group])) {
        $dbg('group not in databases.php: ' . $group);
        return false;
    }

    $config = $databases[$group];
    try {
        $dsn = "mysql:host={$config['host']};dbname={$config['name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $config['user'], $config['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->query("SELECT 1 FROM user_roles LIMIT 1");
        return true;
    } catch (Exception $e) {
        $dbg('installed check failed: ' . $e->getMessage());
        return false;
    }
}