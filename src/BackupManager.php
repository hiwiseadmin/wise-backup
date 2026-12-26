<?php

namespace wise\backup;

use wise\support\context\ContextualLogger;
use think\facade\Event;
use wise\backup\driver\MysqldumpDriver;
use wise\backup\driver\PdoDriver;
use wise\backup\event\AfterBackup;
use wise\backup\event\AfterRestore;
use wise\backup\event\AfterTableBackup;
use wise\backup\event\BeforeBackup;
use wise\backup\event\BeforeRestore;
use wise\backup\exception\BackupException;
use wise\backup\exception\RestoreException;
use wise\backup\exception\RemoteTransferException;
use wise\backup\helper\Compressor;
use wise\backup\storage\StorageManager;

/**
 * 备份管理器 — 核心编排器
 *
 * 协调驱动、存储、压缩等组件完成备份/还原/清理/迁移操作
 */
class BackupManager
{
    /** @var array 完整配置 */
    private array $config;

    /** @var BackupDriverInterface 数据库驱动 */
    private BackupDriverInterface $driver;

    /** @var StorageManager 存储管理器 */
    private StorageManager $storage;

    /** @var bool 驱动是否已初始化 */
    private bool $driverInitialized = false;

    /**
     * 构造函数
     *
     * @param array $config 完整备份配置
     */
    public function __construct(array $config)
    {
        $this->config = $config;

        $disksConfig = $config['disks'] ?? [];
        $this->storage = new StorageManager($disksConfig);
    }

    /**
     * 解析并初始化数据库驱动
     *
     * 优先尝试 mysqldump，不可用（未安装、exec 被禁用、连接失败）时降级为 PDO
     *
     * @return BackupDriverInterface
     */
    public function resolveDriver(): BackupDriverInterface
    {
        if ($this->driverInitialized && isset($this->driver)) {
            return $this->driver;
        }

        $connection = $this->config['connection'] ?? 'mysql';
        $dbConfig = $this->getDatabaseConfig($connection);

        $binaryPath = '';
        try {
            $mysqldumpDriver = new MysqldumpDriver($dbConfig);
            $binaryPath = $mysqldumpDriver->detectMysqldump();
        } catch (\Throwable $e) {
            ContextualLogger::channel('backup')->warning(
                'mysqldump detection failed: ' . $e->getMessage() . ', falling back to PdoDriver'
            );
            $mysqldumpDriver = null;
            $binaryPath = '';
        }

        if (!empty($binaryPath) && $mysqldumpDriver instanceof MysqldumpDriver) {
            try {
                $mysqldumpDriver->connect($dbConfig);
                $this->driver = $mysqldumpDriver;
                ContextualLogger::channel('backup')->info("Using mysqldump driver (binary: {$binaryPath})");
            } catch (\Throwable $e) {
                ContextualLogger::channel('backup')->warning(
                    "MysqldumpDriver connect failed: " . $e->getMessage() . ", falling back to PdoDriver"
                );
                $this->driver = $this->createPdoDriver($dbConfig);
            }
        } else {
            ContextualLogger::channel('backup')->warning('mysqldump binary not found or unavailable, falling back to PdoDriver');
            $this->driver = $this->createPdoDriver($dbConfig);
        }

        $this->driverInitialized = true;
        return $this->driver;
    }

    /**
     * 创建 PDO 驱动
     *
     * @param array $dbConfig
     * @return PdoDriver
     */
    private function createPdoDriver(array $dbConfig): PdoDriver
    {
        $driver = new PdoDriver($dbConfig);
        $driver->connect($dbConfig);
        $driver->setChunkSize((int) ($this->config['chunk_size'] ?? 10000));
        ContextualLogger::channel('backup')->info("Using PdoDriver");
        return $driver;
    }

    /**
     * 设置驱动
     *
     * @param BackupDriverInterface $driver
     */
    public function setDriver(BackupDriverInterface $driver): void
    {
        $this->driver = $driver;
        $this->driverInitialized = true;
    }

    /**
     * 获取当前驱动
     *
     * @return BackupDriverInterface
     */
    public function getDriver(): BackupDriverInterface
    {
        if (!$this->driverInitialized) {
            $this->resolveDriver();
        }
        return $this->driver;
    }

    /**
     * 执行数据库备份
     *
     * @param array $options 备份选项（覆盖配置）
     * @return string 备份位置（保留本地副本时为本地 ZIP 路径；仅远程目标时为 `disk://文件名`）
     * @throws BackupException
     */
    public function backup(array $options = []): string
    {
        $startTime = microtime(true);

        $destinations = $options['destinations'] ?? $this->config['destinations'] ?? [];
        if (empty($destinations)) {
            $single = $options['destination'] ?? $this->config['destination'] ?? null;
            $destinations = !empty($single) ? [$single] : ['local'];
        }
        $destinations = array_values(array_unique(array_map('strval', (array) $destinations)));
        $destination = $destinations[0] ?? 'local';
        $compressLevel = max(1, min(9, (int) ($options['compress_level'] ?? $this->config['compress_level'] ?? 6)));
        $chunkSize = max(1, (int) ($options['chunk_size'] ?? $this->config['chunk_size'] ?? 10000));
        $ignoreTables = $options['ignore_tables'] ?? $this->config['ignore_tables'] ?? [];
        $timeout = $options['timeout'] ?? $this->config['timeout'] ?? 3600;

        set_time_limit((int) $timeout);

        $driver = $this->resolveDriver();
        $allTables = $driver->getTables($ignoreTables);

        if (!empty($options['tables'])) {
            $requestedTables = is_array($options['tables'])
                ? $options['tables']
                : explode(',', (string) $options['tables']);
            $allTables = array_intersect($allTables, $requestedTables);
        }

        if (!empty($options['exclude'])) {
            $excludePatterns = is_array($options['exclude'])
                ? $options['exclude']
                : explode(',', (string) $options['exclude']);
            $allTables = array_filter($allTables, function ($table) use ($excludePatterns) {
                foreach ($excludePatterns as $pattern) {
                    if (fnmatch(trim((string) $pattern), $table)) {
                        return false;
                    }
                }
                return true;
            });
        }

        $allTables = array_values($allTables);

        if (empty($allTables)) {
            throw new BackupException("No tables found to backup");
        }

        Event::trigger(new BeforeBackup($allTables, $destination));

        ContextualLogger::channel('backup')->info("Starting backup of " . count($allTables) . " tables");

        $driver->disableForeignKeys();

        $tmpDir = runtime_path() . 'backup' . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . uniqid('backup_', true);
        if (!is_dir($tmpDir)) {
            if (!mkdir($tmpDir, 0755, true)) {
                $driver->enableForeignKeys();
                throw new BackupException("Failed to create temporary directory: {$tmpDir}");
            }
        }

        $tempFiles = [];
        $zipFilePath = null;

        try {
            foreach ($allTables as $table) {
                ContextualLogger::channel('backup')->info("Backing up table: {$table}");

                $tableFile = $tmpDir . DIRECTORY_SEPARATOR . $table . '.sql';

                $handle = fopen($tableFile, 'wb');
                if ($handle === false) {
                    throw new BackupException("Failed to open temporary file for table {$table}");
                }

                $offset = 0;
                $totalRows = 0;

                try {
                    if (fwrite($handle, $driver->exportCreateTable($table)) === false) {
                        throw new BackupException("Failed to write temporary file for table {$table}");
                    }

                    while (true) {
                        $data = $driver->exportData($table, $offset, $chunkSize);

                        if (stripos($data, 'INSERT INTO') === false) {
                            break;
                        }

                        if (fwrite($handle, $data) === false) {
                            throw new BackupException("Failed to write temporary file for table {$table}");
                        }

                        $totalRows += $this->countInsertRows($data);
                        $offset += $chunkSize;
                    }
                } finally {
                    fclose($handle);
                }

                $tempFiles[$table . '.sql'] = $tableFile;

                Event::trigger(new AfterTableBackup($table, $tableFile, $totalRows));

                ContextualLogger::channel('backup')->info("Table {$table} backed up: {$totalRows} rows");
            }

            $driver->enableForeignKeys();

            $localRoot = $this->resolveLocalRoot();
            $zipFileName = $this->uniqueBackupFileName($localRoot);
            $zipFilePath = $localRoot . DIRECTORY_SEPARATOR . $zipFileName;

            Compressor::compress($tempFiles, $zipFilePath, $compressLevel, true);
            @chmod($zipFilePath, 0600);

            ContextualLogger::channel('backup')->info("ZIP file created: {$zipFilePath}");

            $remoteResults = $this->storage->copyToAll($zipFilePath, $zipFileName, $destinations);
            $failedDisks = [];
            foreach ($remoteResults as $diskName => $success) {
                if ($success) {
                    ContextualLogger::channel('backup')->info("Backup copied to remote disk '{$diskName}'");
                } else {
                    $failedDisks[] = $diskName;
                    ContextualLogger::channel('backup')->error("Failed to copy backup to remote disk '{$diskName}'");
                }
            }
            if (!empty($failedDisks)) {
                throw new RemoteTransferException(
                    'Failed to copy backup to remote disk(s): ' . implode(', ', $failedDisks)
                );
            }

            $keepLocal = in_array('local', $destinations, true);
            if ($keepLocal) {
                $resultPath = $zipFilePath;
            } else {
                $resultPath = $destination . '://' . $zipFileName;
                if (is_file($zipFilePath)) {
                    @unlink($zipFilePath);
                }
            }

            $duration = round(microtime(true) - $startTime, 2);
            Event::trigger(new AfterBackup($resultPath, $allTables, $duration));

            ContextualLogger::channel('backup')->info("Backup completed in {$duration}s");

            return $resultPath;
        } catch (\Throwable $e) {
            try {
                $driver->enableForeignKeys();
            } catch (\Throwable $fkException) {
            }

            ContextualLogger::channel('backup')->error("Backup failed: " . $e->getMessage());

            if (!in_array('local', $destinations, true) && $zipFilePath !== null && is_file($zipFilePath)) {
                @unlink($zipFilePath);
            }

            if ($e instanceof BackupException) {
                throw $e;
            }
            throw new BackupException("Backup failed: " . $e->getMessage(), 0, $e);
        } finally {
            $this->cleanupTempDir($tmpDir);
        }
    }

    /**
     * 还原数据库备份
     *
     * @param string $file    备份 ZIP 文件路径（支持 `sftp://` / `s3://` / `ftp://` 前缀，前缀为配置的 disk 名，后为 disk 内路径）
     * @param array  $options 还原选项
     * @return bool
     * @throws RestoreException|BackupException
     * @warning 恢复操作不保证原子性。如果中途失败，已恢复的表保持新状态，未恢复的表保持原状态。
     *          建议在生产环境恢复前先手动备份当前数据库。
     */
    public function restore(string $file, array $options = []): bool
    {
        $startTime = microtime(true);
        $dropTables = (bool) ($options['drop_tables'] ?? false);
        $force = (bool) ($options['force'] ?? false);
        $timeout = $options['timeout'] ?? $this->config['timeout'] ?? 3600;
        $onlyTables = $this->normalizeTableOption($options['tables'] ?? []);

        set_time_limit((int) $timeout);

        $localFile = $file;
        $tmpZipDir = null;
        $extractDir = null;

        try {
            if (preg_match('#^(sftp|s3|ftp)://(.+)#', $file, $matches)) {
                $protocol = $matches[1];
                $remotePath = $matches[2];

                $tmpZipDir = runtime_path() . 'backup' . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . uniqid('restore_', true);
                if (!is_dir($tmpZipDir) && !mkdir($tmpZipDir, 0755, true) && !is_dir($tmpZipDir)) {
                    throw new RestoreException("Failed to create temporary directory: {$tmpZipDir}");
                }

                $localFile = $tmpZipDir . DIRECTORY_SEPARATOR . basename($remotePath);

                try {
                    $this->storage->copyToLocal($protocol, $remotePath, $localFile);
                } catch (\Throwable $e) {
                    throw new RemoteTransferException("Failed to download backup from remote: " . $e->getMessage(), 0, $e);
                }
            }

            if (!file_exists($localFile)) {
                throw new RestoreException("Backup file not found: {$localFile}");
            }

            if (!Compressor::verify($localFile)) {
                throw new RestoreException("Invalid or corrupted backup archive: {$localFile}");
            }

            Event::trigger(new BeforeRestore($localFile, $dropTables));

            $extractDir = runtime_path() . 'backup' . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . uniqid('extract_', true);
            if (!is_dir($extractDir) && !mkdir($extractDir, 0755, true) && !is_dir($extractDir)) {
                throw new RestoreException("Failed to create extract directory: {$extractDir}");
            }

            $tablesRestored = [];
            $driver = null;

            try {
                $extractedFiles = Compressor::extract($localFile, $extractDir);

                $extractedFiles = array_values(array_filter(
                    $extractedFiles,
                    static fn (string $sqlFile): bool => strtolower(pathinfo($sqlFile, PATHINFO_EXTENSION)) === 'sql'
                ));

                if (empty($extractedFiles)) {
                    throw new RestoreException("No .sql file found in backup archive: {$localFile}");
                }

                if (!empty($onlyTables)) {
                    $extractedFiles = array_values(array_filter(
                        $extractedFiles,
                        static fn (string $sqlFile): bool => in_array(basename($sqlFile, '.sql'), $onlyTables, true)
                    ));

                    if (empty($extractedFiles)) {
                        throw new RestoreException(
                            "None of the requested tables exist in backup archive: " . implode(', ', $onlyTables)
                        );
                    }
                }

                $driver = $this->resolveDriver();
                $driver->disableForeignKeys();

                if ($dropTables) {
                    foreach ($extractedFiles as $sqlFile) {
                        $tableName = basename($sqlFile, '.sql');
                        try {
                            $driver->importSql("DROP TABLE IF EXISTS " . $this->quoteIdentifier($tableName));
                            ContextualLogger::channel('backup')->info("Dropped table: {$tableName}");
                        } catch (\Throwable $e) {
                            ContextualLogger::channel('backup')->warning("Failed to drop table {$tableName}: " . $e->getMessage());
                        }
                    }
                }

                foreach ($extractedFiles as $sqlFile) {
                    $tableName = basename($sqlFile, '.sql');

                    if ($force) {
                        $tables = $driver->getTables();
                        if (in_array($tableName, $tables, true)) {
                            $bakFile = $extractDir . DIRECTORY_SEPARATOR . $tableName . '.bak.sql';
                            try {
                                $driver->backupTable($tableName, $bakFile);
                            } catch (\Throwable $e) {
                                throw new RestoreException(
                                    "Failed to backup existing table {$tableName} before restore: " . $e->getMessage(),
                                    0,
                                    $e
                                );
                            }
                            ContextualLogger::channel('backup')->info("Existing table {$tableName} backed up before restore");

                            try {
                                $driver->importSql("DROP TABLE IF EXISTS " . $this->quoteIdentifier($tableName));
                            } catch (\Throwable $e) {
                                throw new RestoreException(
                                    "Failed to drop table {$tableName} before restore: " . $e->getMessage(),
                                    0,
                                    $e
                                );
                            }
                        }
                    }

                    try {
                        $driver->importFile($sqlFile);
                        $tablesRestored[] = $tableName;
                        ContextualLogger::channel('backup')->info("Table restored: {$tableName}");
                    } catch (\Throwable $e) {
                        $bakFile = $extractDir . DIRECTORY_SEPARATOR . $tableName . '.bak.sql';
                        if (file_exists($bakFile)) {
                            try {
                                $driver->importFile($bakFile);
                                ContextualLogger::channel('backup')->info("Table {$tableName} rolled back from .bak");
                            } catch (\Throwable $rollbackException) {
                                ContextualLogger::channel('backup')->error("Failed to rollback table {$tableName}: " . $rollbackException->getMessage());
                            }
                        }
                        throw new RestoreException("Failed to restore table {$tableName}: " . $e->getMessage(), 0, $e);
                    }
                }

                $driver->enableForeignKeys();

                ContextualLogger::channel('backup')->info("Restore completed, tables: " . implode(', ', $tablesRestored));

                $duration = round(microtime(true) - $startTime, 2);
                Event::trigger(new AfterRestore($localFile, $tablesRestored, $duration));

                return true;
            } catch (\Throwable $e) {
                try {
                    if ($driver instanceof BackupDriverInterface) {
                        $driver->enableForeignKeys();
                    }
                } catch (\Throwable $fkException) {
                }

                ContextualLogger::channel('backup')->error("Restore failed: " . $e->getMessage());

                if ($e instanceof RestoreException || $e instanceof BackupException) {
                    throw $e;
                }
                throw new RestoreException("Restore failed: " . $e->getMessage(), 0, $e);
            }
        } finally {
            if ($extractDir !== null) {
                $this->cleanupTempDir($extractDir);
            }
            if ($tmpZipDir !== null) {
                $this->cleanupTempDir($tmpZipDir);
            }
        }
    }

    /**
     * 清理过期备份文件
     *
     * @return int 删除的文件数量
     */
    public function clean(): int
    {
        return $this->cleanWithResult()['deleted'];
    }

    /**
     * 清理过期备份文件并返回详细结果
     *
     * @return array{deleted: int, errors: array<string, string>}
     */
    public function cleanWithResult(): array
    {
        $retention = $this->config['retention'] ?? [
            'daily'   => 7,
            'weekly'  => 4,
            'monthly' => 6,
        ];

        $disks = $this->storage->allDisks();

        $cleanupEngine = new CleanupEngine($this->storage, $retention);
        $result = $cleanupEngine->execute($disks);

        $deletedCount = (int) ($result['deleted'] ?? 0);
        $errors = (array) ($result['errors'] ?? []);

        if (!empty($errors)) {
            foreach ($errors as $disk => $msg) {
                ContextualLogger::channel('backup')->error("Cleanup failed on disk '{$disk}': {$msg}");
            }
        }

        ContextualLogger::channel('backup')->info(
            "Cleanup completed: {$deletedCount} files deleted, " . count($errors) . " errors"
        );

        return [
            'deleted' => $deletedCount,
            'errors'  => $errors,
        ];
    }

    /**
     * 从远程源迁移备份
     *
     * @param string $source  远程源路径
     * @param array  $options 选项
     * @return string 本地 ZIP 路径（保存在本地备份目录，遵循保留策略）
     */
    public function migrate(string $source, array $options = []): string
    {
        ContextualLogger::channel('backup')->info("Starting migration from source: {$source}");

        $tmpDir = runtime_path() . 'backup' . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . uniqid('migrate_', true);
        if (!is_dir($tmpDir) && !mkdir($tmpDir, 0755, true) && !is_dir($tmpDir)) {
            throw new BackupException("Failed to create temporary directory: {$tmpDir}");
        }

        $zipFileName = basename($source);
        if (empty($zipFileName)) {
            $zipFileName = 'migrated_' . date('Ymd_His') . '.zip';
        }

        $localZipPath = $tmpDir . DIRECTORY_SEPARATOR . $zipFileName;

        try {
            if (preg_match('#^(sftp|s3|ftp)://(.+)#', $source, $matches)) {
                $protocol = $matches[1];
                $remotePath = $matches[2];
                $this->storage->copyToLocal($protocol, $remotePath, $localZipPath);
            } else {
                if (!is_file($source) || !copy($source, $localZipPath)) {
                    throw new RemoteTransferException("Failed to copy file from {$source} to {$localZipPath}");
                }
            }

            $result = $this->restore($localZipPath, $options);
            if (!$result) {
                throw new BackupException("Migration restore failed for: {$source}");
            }

            $localRoot = $this->resolveLocalRoot();
            $targetName = basename($localZipPath);
            if (!preg_match('/^backup_\d{8}_\d{6}(?:_\d+)?\.zip$/', $targetName)) {
                $targetName = 'backup_' . date('Ymd_His') . '.zip';
            }
            $targetPath = $this->uniqueBackupFileName($localRoot, $targetName);
            $targetPath = $localRoot . DIRECTORY_SEPARATOR . $targetPath;

            if (!@rename($localZipPath, $targetPath)) {
                if (!@copy($localZipPath, $targetPath)) {
                    throw new BackupException("Failed to move migrated backup to local backup directory: {$targetPath}");
                }
                @unlink($localZipPath);
            }
            @chmod($targetPath, 0600);

            $this->cleanupTempDir($tmpDir);

            ContextualLogger::channel('backup')->info("Migration completed: {$targetPath}");

            return $targetPath;
        } catch (\Throwable $e) {
            ContextualLogger::channel('backup')->error("Migration failed: " . $e->getMessage());
            $this->cleanupTempDir($tmpDir);
            throw new BackupException("Migration failed: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * 归一化表名选项（支持数组或逗号分隔字符串）
     *
     * @param mixed $tables
     * @return array 去空去重后的表名列表
     */
    private function normalizeTableOption($tables): array
    {
        if (is_string($tables)) {
            $tables = explode(',', $tables);
        }

        if (!is_array($tables)) {
            return [];
        }

        $normalized = [];
        foreach ($tables as $table) {
            $table = trim((string) $table);
            if ($table !== '') {
                $normalized[$table] = true;
            }
        }

        return array_keys($normalized);
    }

    /**
     * 解析本地备份根目录并确保存在
     *
     * @return string
     * @throws BackupException
     */
    private function resolveLocalRoot(): string
    {
        $localRoot = $this->config['disks']['local']['root'] ?? '';
        if (empty($localRoot)) {
            $localRoot = runtime_path() . 'backup';
        }

        if (!is_dir($localRoot) && !@mkdir($localRoot, 0755, true) && !is_dir($localRoot)) {
            throw new BackupException("Failed to create local backup directory: {$localRoot}");
        }

        return $localRoot;
    }

    /**
     * 生成本地唯一的备份文件名（同秒内并发时追加序号）
     *
     * @param string      $localRoot 备份根目录
     * @param string|null $preferred 期望文件名（默认按当前时间生成）
     * @return string 文件名
     */
    private function uniqueBackupFileName(string $localRoot, ?string $preferred = null): string
    {
        $fileName = $preferred ?? ('backup_' . date('Ymd_His') . '.zip');
        $baseName = preg_replace('/\.zip$/i', '', $fileName) ?: 'backup_' . date('Ymd_His');

        for ($seq = 1; file_exists($localRoot . DIRECTORY_SEPARATOR . $fileName); $seq++) {
            $fileName = $baseName . '_' . $seq . '.zip';
        }

        return $fileName;
    }

    /**
     * 统计单块导出数据中的行数（兼容多语句 INSERT）
     *
     * @param string $data INSERT 语句块
     * @return int
     */
    private function countInsertRows(string $data): int
    {
        $insertStatements = preg_match_all('/INSERT\s+INTO\b/i', $data);
        $tupleSeparators = preg_match_all('/\)\s*,\s*\(/m', $data);

        return (int) $insertStatements + (int) $tupleSeparators;
    }

    /**
     * 转义 SQL 标识符（反引号）
     *
     * @param string $name 标识符
     * @return string
     */
    private function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * 获取数据库连接配置
     *
     * @param string $connection 连接名称
     * @return array
     */
    private function getDatabaseConfig(string $connection): array
    {
        $dbConfig = config('database.connections.' . $connection, []);

        if (empty($dbConfig)) {
            $dbConfig = config('database.connections.mysql', []);
        }

        return [
            'host'     => $dbConfig['hostname'] ?? $dbConfig['host'] ?? '127.0.0.1',
            'port'     => $dbConfig['hostport'] ?? $dbConfig['port'] ?? 3306,
            'database' => $dbConfig['database'] ?? '',
            'username' => $dbConfig['username'] ?? 'root',
            'password' => $dbConfig['password'] ?? '',
            'charset'  => $dbConfig['charset'] ?? 'utf8mb4',
        ];
    }

    /**
     * 清理临时目录
     *
     * @param string $dir 目录路径
     */
    private function cleanupTempDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                @rmdir($file->getRealPath());
            } else {
                @unlink($file->getRealPath());
            }
        }

        @rmdir($dir);
    }
}
