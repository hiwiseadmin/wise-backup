<?php

namespace wise\backup\driver;

use wise\backup\BackupDriverInterface;
use wise\backup\exception\BackupException;
use wise\support\context\ContextualLogger;

/**
 * mysqldump 二进制驱动
 *
 * 通过调用系统的 mysqldump / mysql 命令执行备份/还原操作
 */
class MysqldumpDriver implements BackupDriverInterface
{
    /** @var string mysqldump 二进制文件路径 */
    private string $binaryPath = 'mysqldump';

    /** @var bool 是否已执行过 mysqldump 路径检测 */
    private bool $binaryDetected = false;

    /** @var array 数据库连接配置 */
    private array $dbConfig = [];

    /** @var string MySQL 服务端版本号 */
    private string $mysqlVersion = '';

    /** @var string mysqldump 客户端版本号 */
    private string $clientVersion = '';

    /** @var string mysqldump 客户端 --version 原始输出（用于识别 MariaDB） */
    private string $clientVersionRaw = '';

    /** @var ?\PDO PDO 连接（用于执行非导出 SQL） */
    private ?\PDO $pdo = null;

    /** @var array<string, array> 主键列缓存（空数组表示无主键） */
    private array $primaryKeyCache = [];

    /** @var array<string, string> 首列缓存（无主键表排序用） */
    private array $firstColumnCache = [];

    /** @var array 已告警过的无主键表 */
    private array $noPrimaryKeyWarned = [];

    /**
     * 构造函数
     *
     * @param array $dbConfig 数据库配置 [host, port, database, username, password, charset]
     */
    public function __construct(array $dbConfig = [])
    {
        $this->dbConfig = $dbConfig;
    }

    /**
     * 检测 mysqldump 二进制文件路径
     *
     * @return string 找到的路径或空字符串
     */
    public function detectMysqldump(): string
    {
        $this->binaryDetected = true;

        $path = $this->detectExecutable('mysqldump', [
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
            '/usr/local/mysql/bin/mysqldump',
            '/opt/homebrew/bin/mysqldump',
            'C:\mysql\bin\mysqldump.exe',
            'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysqldump.exe',
        ]);

        if ($path !== '') {
            $this->binaryPath = $path;
            return $path;
        }

        return '';
    }

    /**
     * 检测 mysql 客户端路径（优先与 mysqldump 同目录）
     *
     * @return string
     */
    public function detectMysqlClient(): string
    {
        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
        $exe = $isWindows ? 'mysql.exe' : 'mysql';

        if ($this->binaryPath !== ''
            && (str_contains($this->binaryPath, '/') || str_contains($this->binaryPath, '\\'))
        ) {
            $candidate = dirname($this->binaryPath) . DIRECTORY_SEPARATOR . $exe;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        $found = $this->detectExecutable('mysql', [
            '/usr/bin/mysql',
            '/usr/local/bin/mysql',
            '/usr/local/mysql/bin/mysql',
            '/opt/homebrew/bin/mysql',
            'C:\mysql\bin\mysql.exe',
            'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe',
        ]);

        return $found !== '' ? $found : 'mysql';
    }

    /**
     * 通过 PATH / 常见路径探测可执行文件
     *
     * @param string $name        可执行文件名
     * @param array  $commonPaths 常见绝对路径
     * @return string
     */
    private function detectExecutable(string $name, array $commonPaths): string
    {
        $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';

        if (function_exists('exec')) {
            $output = [];
            $returnVar = 0;
            try {
                $lookup = $isWindows
                    ? 'where ' . $name . ' 2>NUL'
                    : 'which ' . escapeshellarg($name) . ' 2>/dev/null';
                @exec($lookup, $output, $returnVar);
            } catch (\Throwable $e) {
                $output = [];
                $returnVar = 1;
            }

            if ($returnVar === 0 && !empty($output)) {
                $candidate = trim((string) $output[0]);
                if ($candidate !== '' && is_file($candidate)) {
                    return $candidate;
                }
            }
        }

        foreach ($commonPaths as $path) {
            if (is_file($path) && ($isWindows || is_executable($path))) {
                return $path;
            }
        }

        return '';
    }

    /**
     * 连接数据库
     *
     * @param array $config 数据库连接配置
     */
    public function connect(array $config): void
    {
        $this->dbConfig = array_merge($this->dbConfig, $config);

        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $this->dbConfig['host'] ?? '127.0.0.1',
                $this->dbConfig['port'] ?? 3306,
                $this->dbConfig['database'] ?? '',
                $this->dbConfig['charset'] ?? 'utf8mb4'
            );
            $this->pdo = new \PDO(
                $dsn,
                $this->dbConfig['username'] ?? 'root',
                $this->dbConfig['password'] ?? '',
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                ]
            );
        } catch (\PDOException $e) {
            throw new BackupException("PDO connection failed: " . $e->getMessage(), 0, $e);
        }

        if (!$this->binaryDetected) {
            $found = $this->detectMysqldump();
            if (empty($found)) {
                ContextualLogger::channel('backup')->warning('mysqldump binary not found, will fallback to PdoDriver');
            } else {
                ContextualLogger::channel('backup')->info("mysqldump binary found: {$found}");
            }
        } else {
            ContextualLogger::channel('backup')->info("mysqldump binary: {$this->binaryPath}");
        }

        $this->getMysqlVersion();
    }

    /**
     * 获取 MySQL 版本号
     *
     * @return string
     */
    public function getMysqlVersion(): string
    {
        if (!empty($this->mysqlVersion)) {
            return $this->mysqlVersion;
        }

        if ($this->pdo !== null) {
            try {
                $version = $this->pdo->query('SELECT VERSION()')->fetchColumn();
                $this->mysqlVersion = (string) $version;
                return $this->mysqlVersion;
            } catch (\PDOException $e) {
            }
        }

        if (!empty($this->binaryPath) && function_exists('shell_exec')) {
            try {
                $command = sprintf('%s --version 2>&1', escapeshellarg($this->binaryPath));
                $output = @shell_exec($command);
                if (is_string($output) && preg_match('/(\d+\.\d+\.\d+)/', $output, $matches)) {
                    $this->mysqlVersion = $matches[1];
                    return $this->mysqlVersion;
                }
            } catch (\Throwable $e) {
            }
        }

        $this->mysqlVersion = '0.0.0';
        return $this->mysqlVersion;
    }

    /**
     * 获取 mysqldump 客户端版本号
     *
     * @return string
     */
    public function getClientVersion(): string
    {
        if ($this->clientVersion !== '') {
            return $this->clientVersion;
        }

        if (!empty($this->binaryPath) && function_exists('shell_exec')) {
            try {
                $command = sprintf('%s --version 2>&1', escapeshellarg($this->binaryPath));
                $output = @shell_exec($command);
                if (is_string($output) && preg_match('/(\d+\.\d+\.\d+)/', $output, $matches)) {
                    $this->clientVersionRaw = $output;
                    return $this->clientVersion = $matches[1];
                }
            } catch (\Throwable $e) {
            }
        }

        return $this->clientVersion = '0.0.0';
    }

    /**
     * 将密码写入临时 MySQL 配置文件，通过 --defaults-extra-file 传递
     *
     * @return string|null 临时配置文件路径，失败（如无密码）返回 null
     */
    private function writeTempDefaultsFile(): ?string
    {
        $password = $this->dbConfig['password'] ?? '';
        if ($password === '') {
            return null;
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'wise_backup_mysql_');
        if ($tmpFile === false) {
            return null;
        }

        $escapedPassword = str_replace(
            ['\\', '"', "\n", "\r", "\t"],
            ['\\\\', '\\"', '\\n', '\\r', '\\t'],
            $password
        );
        $content = "[client]\npassword=\"" . $escapedPassword . "\"\n";
        if (file_put_contents($tmpFile, $content, LOCK_EX) === false) {
            @unlink($tmpFile);
            return null;
        }

        @chmod($tmpFile, 0600);

        return $tmpFile;
    }

    /**
     * 创建临时凭据文件并在回调结束后清理
     *
     * @param callable $callback 接收临时文件路径（无密码时为 null）
     * @return mixed
     * @throws BackupException
     */
    private function withDefaultsFile(callable $callback): mixed
    {
        $tmpFile = $this->writeTempDefaultsFile();

        if ($tmpFile === null && ($this->dbConfig['password'] ?? '') !== '') {
            throw new BackupException('无法创建 MySQL 临时凭据文件，已中止以避免密码泄露');
        }

        try {
            return $callback($tmpFile);
        } finally {
            if ($tmpFile !== null) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * 执行外部命令并返回输出与退出码
     *
     * @param string $command 完整命令
     * @return array{0: array, 1: int}
     * @throws BackupException
     */
    private function execCommand(string $command): array
    {
        if (!function_exists('exec')) {
            throw new BackupException('mysqldump 需要 exec() 函数，当前环境已禁用，请改用 PdoDriver');
        }

        $output = [];
        $returnVar = 0;
        @exec($command . ' 2>&1', $output, $returnVar);

        return [$output, $returnVar];
    }

    /**
     * 通过 --defaults-extra-file 安全传递密码执行命令
     *
     * @param callable $commandBuilder 接收临时凭据文件路径并返回完整命令
     * @return array{0: array, 1: int} [output, returnVar]
     * @throws BackupException
     */
    private function execWithPassword(callable $commandBuilder): array
    {
        return $this->withDefaultsFile(function (?string $tmpFile) use ($commandBuilder): array {
            $command = (string) $commandBuilder($tmpFile);
            [$output, $returnVar] = $this->execCommand($command);

            if ($returnVar !== 0) {
                foreach (['--column-statistics=0', '--no-tablespaces'] as $option) {
                    $error = implode("\n", $output);
                    $optionName = strstr($option, '=', true) ?: $option;
                    if (stripos($error, 'unknown option') !== false
                        && stripos($error, $optionName) !== false
                        && str_contains($command, $option)
                    ) {
                        $newCommand = preg_replace(
                            '/\s+' . preg_quote($option, '/') . '(?=\s|$)/',
                            '',
                            $command,
                            1
                        );
                        if (is_string($newCommand) && $newCommand !== $command) {
                            $command = $newCommand;
                            [$output, $returnVar] = $this->execCommand($command);
                        }
                    }
                }
            }

            return [$output, $returnVar];
        });
    }

    /**
     * 构建 mysqldump 命令行（密码通过 --defaults-extra-file 传入，不写入命令行）
     *
     * @param string      $action        操作类型
     * @param array       $params        额外参数
     * @param string|null $defaultsFile  临时凭据文件路径
     * @return string
     */
    public function buildCommand(string $action, array $params = [], ?string $defaultsFile = null): string
    {
        $host = $this->dbConfig['host'] ?? '127.0.0.1';
        $port = $this->dbConfig['port'] ?? 3306;
        $username = $this->dbConfig['username'] ?? 'root';
        $database = $this->dbConfig['database'] ?? '';
        $charset = $this->dbConfig['charset'] ?? 'utf8mb4';

        $command = escapeshellarg($this->binaryPath);
        if ($defaultsFile !== null && $defaultsFile !== '') {
            $command .= ' --defaults-extra-file=' . escapeshellarg($defaultsFile);
        }

        $command .= sprintf(
            ' --host=%s --port=%d -u%s',
            escapeshellarg($host),
            (int) $port,
            escapeshellarg($username)
        );

        $clientVersion = $this->getClientVersion();
        $isMariaDb = stripos($this->clientVersionRaw, 'MariaDB') !== false;
        if (!$isMariaDb && version_compare($clientVersion, '8.0.0', '>=')) {
            $command .= ' --column-statistics=0';
        }
        if (version_compare($clientVersion, '5.7.31', '>=')) {
            $command .= ' --no-tablespaces';
        }

        $command .= ' --default-character-set=' . escapeshellarg($charset);

        if (!empty($database)) {
            $command .= ' ' . escapeshellarg($database);
        }

        return $command;
    }

    /**
     * 获取表列表（仅基表，不含视图）
     *
     * @param array $ignoreTables 忽略的表（glob 模式）
     * @return array
     */
    public function getTables(array $ignoreTables = []): array
    {
        if ($this->pdo === null) {
            throw new BackupException("Not connected to database");
        }

        $stmt = $this->pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        $tables = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_COLUMN, 0) : [];

        if (empty($ignoreTables)) {
            return $tables;
        }

        $filtered = [];
        foreach ($tables as $table) {
            $ignored = false;
            foreach ($ignoreTables as $pattern) {
                if (fnmatch($pattern, $table)) {
                    $ignored = true;
                    break;
                }
            }
            if (!$ignored) {
                $filtered[] = $table;
            }
        }

        return $filtered;
    }

    /**
     * 导出建表语句
     *
     * @param string $table 表名
     * @return string
     */
    public function exportCreateTable(string $table): string
    {
        [$output, $returnVar] = $this->execWithPassword(
            fn (?string $tmpFile): string => $this->buildCommand('exportCreateTable', [], $tmpFile)
                . ' --no-data --skip-triggers --skip-add-drop-table ' . escapeshellarg($table)
        );

        if ($returnVar !== 0) {
            $errorMsg = implode("\n", $output);
            throw new BackupException("mysqldump failed to export CREATE TABLE for {$table}: {$errorMsg}");
        }

        return implode("\n", $output);
    }

    /**
     * 分块导出数据
     *
     * @param string $table     表名
     * @param int    $offset    偏移量
     * @param int    $chunkSize 分块大小
     * @return string
     */
    public function exportData(string $table, int $offset, int $chunkSize): string
    {
        $orderBy = $this->exportOrderBy($table);
        $where = $this->buildExportWhere($orderBy, $offset, $chunkSize);

        [$output, $returnVar] = $this->execWithPassword(
            fn (?string $tmpFile): string => $this->buildCommand('exportData', [], $tmpFile)
                . ' --no-create-info --skip-triggers --skip-add-drop-table'
                . ' --skip-add-locks --skip-comments'
                . ' --where=' . escapeshellarg($where)
                . ' ' . escapeshellarg($table)
        );

        if ($returnVar !== 0) {
            $errorMsg = implode("\n", $output);
            throw new BackupException("mysqldump failed to export data for {$table}: {$errorMsg}");
        }

        return implode("\n", $output);
    }

    /**
     * 构造分块导出的 WHERE 条件（ORDER BY + LIMIT 需位于同一位置）
     *
     * @param string $orderBy   排序表达式（已加引号的列列表）
     * @param int    $offset    偏移量
     * @param int    $chunkSize 分块大小
     * @return string
     */
    private function buildExportWhere(string $orderBy, int $offset, int $chunkSize): string
    {
        $where = '1=1';
        if ($orderBy !== '') {
            $where .= ' ORDER BY ' . $orderBy;
        }
        $where .= sprintf(' LIMIT %d,%d', max(0, (int) $offset), max(1, (int) $chunkSize));

        return $where;
    }

    /**
     * 构造稳定排序表达式（主键列；无主键时退化为首列并告警）
     *
     * @param string $table 表名
     * @return string
     */
    private function exportOrderBy(string $table): string
    {
        $primaryKeyColumns = $this->primaryKeyColumns($table);

        if ($primaryKeyColumns === []) {
            if (!isset($this->noPrimaryKeyWarned[$table])) {
                $this->noPrimaryKeyWarned[$table] = true;
                ContextualLogger::channel('backup')->warning(
                    "Table '{$table}' has no primary key, chunked export may be inconsistent; consider adding one"
                );
            }

            $firstColumn = $this->firstColumn($table);
            return $firstColumn !== '' ? $this->quoteIdentifier($firstColumn) : '';
        }

        return implode(', ', array_map(
            fn (string $column): string => $this->quoteIdentifier($column),
            $primaryKeyColumns
        ));
    }

    /**
     * 取表主键列（按主键内顺序）
     *
     * @param string $table 表名
     * @return array
     */
    private function primaryKeyColumns(string $table): array
    {
        if (array_key_exists($table, $this->primaryKeyCache)) {
            return $this->primaryKeyCache[$table];
        }

        if ($this->pdo === null) {
            return $this->primaryKeyCache[$table] = [];
        }

        try {
            $stmt = $this->pdo->query(
                "SHOW KEYS FROM " . $this->quoteIdentifier($table) . " WHERE Key_name = 'PRIMARY'"
            );
            $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        } catch (\Throwable $e) {
            $rows = [];
        }

        usort($rows, static fn (array $a, array $b): int =>
            ((int) ($a['Seq_in_index'] ?? 0)) <=> ((int) ($b['Seq_in_index'] ?? 0)));

        $columns = [];
        foreach ($rows as $row) {
            if (!empty($row['Column_name'])) {
                $columns[] = (string) $row['Column_name'];
            }
        }

        return $this->primaryKeyCache[$table] = $columns;
    }

    /**
     * 取表首列（无主键表排序兜底）
     *
     * @param string $table 表名
     * @return string
     */
    private function firstColumn(string $table): string
    {
        if (array_key_exists($table, $this->firstColumnCache)) {
            return $this->firstColumnCache[$table];
        }

        if ($this->pdo === null) {
            return $this->firstColumnCache[$table] = '';
        }

        try {
            $stmt = $this->pdo->query("SHOW COLUMNS FROM " . $this->quoteIdentifier($table));
            $row = $stmt !== false ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;
            $column = is_array($row) && !empty($row['Field']) ? (string) $row['Field'] : '';
        } catch (\Throwable $e) {
            $column = '';
        }

        return $this->firstColumnCache[$table] = $column;
    }

    /**
     * 执行 SQL 语句
     *
     * @param string $sql SQL 语句
     */
    public function importSql(string $sql): void
    {
        if ($this->pdo === null) {
            throw new BackupException("Not connected to database");
        }

        try {
            $this->pdo->exec($sql);
        } catch (\PDOException $e) {
            throw new BackupException("Failed to execute SQL: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * 导入 SQL 文件
     *
     * @param string $filePath SQL 文件路径
     */
    public function importFile(string $filePath): void
    {
        if (!file_exists($filePath)) {
            throw new BackupException("SQL file not found: {$filePath}");
        }

        $mysqlBinary = $this->detectMysqlClient();

        [$output, $returnVar] = $this->execWithPassword(
            fn (?string $tmpFile): string => $this->buildMysqlImportCommand($mysqlBinary, $tmpFile, $filePath)
        );

        if ($returnVar !== 0) {
            $errorMsg = implode("\n", $output);
            throw new BackupException("Failed to import SQL file {$filePath}: {$errorMsg}");
        }
    }

    /**
     * 构建 mysql 客户端导入命令
     *
     * @param string      $mysqlBinary   mysql 可执行文件路径
     * @param string|null $defaultsFile  临时凭据文件路径
     * @param string      $filePath      SQL 文件路径
     * @return string
     */
    private function buildMysqlImportCommand(string $mysqlBinary, ?string $defaultsFile, string $filePath): string
    {
        $host = $this->dbConfig['host'] ?? '127.0.0.1';
        $port = $this->dbConfig['port'] ?? 3306;
        $username = $this->dbConfig['username'] ?? 'root';
        $database = $this->dbConfig['database'] ?? '';
        $charset = $this->dbConfig['charset'] ?? 'utf8mb4';

        $command = escapeshellarg($mysqlBinary);
        if ($defaultsFile !== null && $defaultsFile !== '') {
            $command .= ' --defaults-extra-file=' . escapeshellarg($defaultsFile);
        }
        $command .= sprintf(
            ' --host=%s --port=%d -u%s',
            escapeshellarg($host),
            (int) $port,
            escapeshellarg($username)
        );
        $command .= ' --default-character-set=' . escapeshellarg($charset);
        if (!empty($database)) {
            $command .= ' ' . escapeshellarg($database);
        }
        $command .= ' < ' . escapeshellarg($filePath);

        return $command;
    }

    /**
     * 禁用外键检查
     */
    public function disableForeignKeys(): void
    {
        if ($this->pdo !== null) {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        }
    }

    /**
     * 启用外键检查
     */
    public function enableForeignKeys(): void
    {
        if ($this->pdo !== null) {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
        }
    }

    /**
     * 备份单张表到临时文件（使用 proc_open 分离 stdout/stderr）
     *
     * @param string $table    表名
     * @param string $tempFile 临时文件路径
     */
    public function backupTable(string $table, string $tempFile): void
    {
        if (!function_exists('proc_open')) {
            throw new BackupException('mysqldump 需要 proc_open() 函数，当前环境已禁用，请改用 PdoDriver');
        }

        $this->withDefaultsFile(function (?string $tmpFile) use ($table, $tempFile): void {
            $command = $this->buildCommand('backupTable', [], $tmpFile) . ' ' . escapeshellarg($table);

            $descriptorspec = [
                0 => ['pipe', 'r'],
                1 => ['file', $tempFile, 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = @proc_open($command, $descriptorspec, $pipes);

            if (!is_resource($process)) {
                throw new BackupException("Failed to start mysqldump process for table {$table}");
            }

            fclose($pipes[0]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $returnVar = proc_close($process);

            if ($returnVar !== 0) {
                throw new BackupException("Failed to backup table {$table}: " . trim((string) $stderr));
            }
        });
    }

    /**
     * 从备份文件还原单张表
     *
     * @param string $table      表名
     * @param string $backupFile 备份文件路径
     */
    public function restoreTable(string $table, string $backupFile): void
    {
        if ($this->pdo !== null) {
            try {
                $this->pdo->exec("DROP TABLE IF EXISTS " . $this->quoteIdentifier($table));
            } catch (\PDOException $e) {
                throw new BackupException("Failed to drop table {$table}: " . $e->getMessage(), 0, $e);
            }
        }

        $this->importFile($backupFile);
    }

    /**
     * 转义标识符（反引号）
     *
     * @param string $name 标识符
     * @return string
     */
    private function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * 获取驱动名称
     *
     * @return string
     */
    public function getDriverName(): string
    {
        return 'mysqldump';
    }
}
