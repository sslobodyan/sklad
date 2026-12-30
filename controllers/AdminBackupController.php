<?php

class AdminBackupController extends Controller
{
    use AuthorizeTrait;

    public function __construct(Database $db)
    {
        parent::__construct($db);
    }

    public function index(): void
    {
        $this->checkAccess('index');

        $this->render('admin/backup', [
            'title' => 'Бекап бази даних',
            'activePage' => 'adminBackup',
        ]);
    }

    public function doBackup(): void
    {
        $this->checkAccess('doBackup');

        if (!$this->isPost()) {
            $this->redirect('adminBackup');
            return;
        }

        if (!function_exists('exec')) {
            $this->flash('error', 'Функція exec() вимкнена на сервері');
            $this->redirect('adminBackup');
            return;
        }

        $config = $this->resolveDbConfig();
        if (empty($config['name']) || empty($config['host']) || empty($config['user'])) {
            $this->flash('error', 'Не вдалося отримати конфігурацію бази даних');
            $this->redirect('adminBackup');
            return;
        }

        $timestamp = date('Y-m-d_H-i-s');
        $filename = 'sklad_backup_' . $timestamp . '_' . $config['name'] . '.sql';
        $zipFilename = str_replace('.sql', '.zip', $filename);

        $tmpDir = sys_get_temp_dir();
        $sqlFile = $tmpDir . '/' . $filename;
        $zipFile = $tmpDir . '/' . $zipFilename;

        $mysqldump = $this->findMysqldumpBinary();
        if ($mysqldump === null) {
            $this->flash('error', 'Утиліту mysqldump не знайдено на сервері');
            $this->redirect('adminBackup');
            return;
        }

        $cmd = sprintf(
            '%s --host=%s --user=%s --password=%s %s --routines --triggers --single-transaction --default-character-set=utf8mb4 --result-file=%s 2>&1',
            escapeshellarg($mysqldump),
            escapeshellarg($config['host']),
            escapeshellarg($config['user']),
            escapeshellarg($config['pass'] ?? ''),
            escapeshellarg($config['name']),
            escapeshellarg($sqlFile)
        );

        exec($cmd, $output, $returnCode);

        if ($returnCode !== 0 || !is_file($sqlFile) || filesize($sqlFile) === 0) {
            if (is_file($sqlFile)) {
                @unlink($sqlFile);
            }
            $errText = trim(implode("\n", $output));
            error_log('AdminBackupController mysqldump failed: ' . $errText);
            $this->flash('error', 'Помилка створення бекапу: ' . ($errText !== '' ? $errText : 'порожній дамп'));
            $this->redirect('adminBackup');
            return;
        }

        $zip = new ZipArchive();
        if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($sqlFile);
            $this->flash('error', 'Не вдалося створити ZIP архів');
            $this->redirect('adminBackup');
            return;
        }

        $zip->addFile($sqlFile, $filename);
        $zip->close();
        @unlink($sqlFile);

        if (!is_file($zipFile)) {
            $this->flash('error', 'ZIP архів не знайдено після створення');
            $this->redirect('adminBackup');
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($zipFilename) . '"');
        header('Content-Length: ' . filesize($zipFile));
        header('Cache-Control: max-age=0');
        readfile($zipFile);
        @unlink($zipFile);
        exit;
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

    private function findMysqldumpBinary(): ?string
    {
        $candidates = [
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
            '/bin/mysqldump',
            'mysqldump',
        ];

        foreach ($candidates as $bin) {
            if ($bin === 'mysqldump') {
                return $bin;
            }
            if (is_file($bin) && is_executable($bin)) {
                return $bin;
            }
        }

        return null;
    }
}
