<?php

class AdminRestoreController extends Controller
{
    use AuthorizeTrait;

    public function __construct(Database $db)
    {
        parent::__construct($db);
    }

    public function index(): void
    {
        $this->checkAccess('index');

        $this->render('admin/restore', [
            'title' => 'Відновлення бази даних',
            'activePage' => 'adminRestore',
        ]);
    }

    public function doRestore(): void
    {
        $this->checkAccess('doRestore');

        if (!$this->isPost() || empty($_FILES['backup_file'])) {
            $this->flash('error', 'Файл не вибрано');
            $this->redirect('adminRestore');
            return;
        }

        $file = $_FILES['backup_file'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $this->flash('error', 'Помилка завантаження файлу');
            $this->redirect('adminRestore');
            return;
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['sql', 'zip'], true)) {
            $this->flash('error', 'Підтримуються тільки .sql або .zip файли');
            $this->redirect('adminRestore');
            return;
        }

        if (!function_exists('exec')) {
            $this->flash('error', 'Функція exec() вимкнена на сервері');
            $this->redirect('adminRestore');
            return;
        }

        $tmpDir = sys_get_temp_dir();
        $sqlFile = $tmpDir . '/restore_' . uniqid('', true) . '.sql';

        if ($ext === 'zip') {
            $zip = new ZipArchive();
            if ($zip->open($file['tmp_name']) !== true) {
                $this->flash('error', 'Не вдалося відкрити ZIP архів');
                $this->redirect('adminRestore');
                return;
            }

            $sqlEntry = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (strtolower(pathinfo($entryName, PATHINFO_EXTENSION)) === 'sql') {
                    $sqlEntry = $entryName;
                    break;
                }
            }

            if ($sqlEntry === null) {
                $zip->close();
                $this->flash('error', 'У ZIP архіві не знайдено .sql файлу');
                $this->redirect('adminRestore');
                return;
            }

            $inStream = $zip->getStream($sqlEntry);
            $outStream = @fopen($sqlFile, 'wb');
            if (!$inStream || !$outStream) {
                if ($inStream) fclose($inStream);
                if ($outStream) fclose($outStream);
                $zip->close();
                @unlink($sqlFile);
                $this->flash('error', 'Не вдалося розпакувати .sql файл');
                $this->redirect('adminRestore');
                return;
            }
            stream_copy_to_stream($inStream, $outStream);
            fclose($inStream);
            fclose($outStream);
            $zip->close();
        } else {
            if (!@copy($file['tmp_name'], $sqlFile)) {
                $this->flash('error', 'Не вдалося підготувати .sql файл для відновлення');
                $this->redirect('adminRestore');
                return;
            }
        }

        $config = $this->resolveDbConfig();
        if (empty($config['name']) || empty($config['host']) || empty($config['user'])) {
            @unlink($sqlFile);
            $this->flash('error', 'Не вдалося отримати конфігурацію бази даних');
            $this->redirect('adminRestore');
            return;
        }

        $mysqlBin = $this->findMysqlBinary();
        $cmd = sprintf(
            '%s --host=%s --user=%s --password=%s %s < %s 2>&1',
            escapeshellarg($mysqlBin),
            escapeshellarg($config['host']),
            escapeshellarg($config['user']),
            escapeshellarg($config['pass'] ?? ''),
            escapeshellarg($config['name']),
            escapeshellarg($sqlFile)
        );

        exec($cmd, $output, $returnCode);
        @unlink($sqlFile);

        if ($returnCode !== 0) {
            $errText = trim(implode("\n", $output));
            error_log('AdminRestoreController mysql failed: ' . $errText);
            $this->flash('error', 'Помилка відновлення: ' . ($errText !== '' ? $errText : 'код ' . $returnCode));
        } else {
            $this->flash('success', 'Базу даних успішно відновлено');
        }

        $this->redirect('adminRestore');
    }

private function resolveDbConfig(): array
{
    if (class_exists(Database::class) && method_exists(Database::class, 'getConfig')) {
        try {
            $ref = new \ReflectionMethod(Database::class, 'getConfig');
            if ($ref->isStatic()) {
                $ref->setAccessible(true);
                $cfg = $ref->invoke(null);
                if (is_array($cfg)) {
                    return $cfg;
                }
            } elseif ($this->db instanceof Database) {
                $ref->setAccessible(true);
                $cfg = $ref->invoke($this->db);
                if (is_array($cfg)) {
                    return $cfg;
                }
            }
        } catch (\ReflectionException $e) {
            error_log('AdminBackupController resolveDbConfig reflection error: ' . $e->getMessage());
        }
    }

    return [
        'host' => defined('DB_HOST') ? DB_HOST : ($_SESSION['nc_db_host'] ?? 'localhost'),
        'name' => defined('DB_NAME') ? DB_NAME : ($_SESSION['nc_db_name'] ?? ''),
        'user' => defined('DB_USER') ? DB_USER : ($_SESSION['nc_db_user'] ?? ''),
        'pass' => defined('DB_PASS') ? DB_PASS : ($_SESSION['nc_db_pass'] ?? ''),
    ];
}

    private function findMysqlBinary(): string
    {
        foreach (['/usr/bin/mysql', '/usr/local/bin/mysql', '/bin/mysql'] as $bin) {
            if (is_file($bin) && is_executable($bin)) {
                return $bin;
            }
        }
        return 'mysql';
    }
}
