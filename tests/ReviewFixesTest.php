<?php

namespace wise\backup\tests;

use PHPUnit\Framework\TestCase;
use think\facade\Event;
use wise\backup\BackupDriverInterface;
use wise\backup\BackupManager;
use wise\backup\CleanupEngine;
use wise\backup\driver\MysqldumpDriver;
use wise\backup\event\AfterRestore;
use wise\backup\exception\RestoreException;
use wise\backup\helper\Compressor;
use wise\backup\storage\StorageManager;

/**
 * 发布前审核修复项回归测试（不依赖真实 MySQL / 远程存储）
 */
class ReviewFixesTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wise_backup_review_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testBuildCommandDoesNotDoubleQuoteBinaryAndPlacesDefaultsFileFirst(): void
    {
        $driver = new MysqldumpDriver([
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'app',
            'username' => 'root',
            'password' => 'secret',
        ]);

        $ref = new \ReflectionClass($driver);
        $ref->getProperty('binaryPath')->setAccessible(true);
        $ref->getProperty('binaryPath')->setValue($driver, '/usr/bin/mysqldump');
        $ref->getProperty('clientVersion')->setAccessible(true);
        $ref->getProperty('clientVersion')->setValue($driver, '8.0.30');
        $ref->getProperty('clientVersionRaw')->setAccessible(true);
        $ref->getProperty('clientVersionRaw')->setValue($driver, 'mysqldump  Ver 8.0.30');

        $cmd = $driver->buildCommand('export', [], '/tmp/wise_pass.cnf');

        $this->assertStringStartsWith(escapeshellarg('/usr/bin/mysqldump'), $cmd);
        $this->assertStringContainsString(
            '--defaults-extra-file=' . escapeshellarg('/tmp/wise_pass.cnf'),
            $cmd
        );
        $this->assertStringNotContainsString('"' . escapeshellarg('/usr/bin/mysqldump') . '"', $cmd);
        $this->assertStringContainsString('--column-statistics=0', $cmd);
    }

    public function testBuildCommandSkipsColumnStatisticsForMariaDbClient(): void
    {
        $driver = new MysqldumpDriver(['username' => 'root']);
        $ref = new \ReflectionClass($driver);
        $ref->getProperty('binaryPath')->setAccessible(true);
        $ref->getProperty('binaryPath')->setValue($driver, '/usr/bin/mysqldump');
        $ref->getProperty('clientVersion')->setAccessible(true);
        $ref->getProperty('clientVersion')->setValue($driver, '10.5.19');
        $ref->getProperty('clientVersionRaw')->setAccessible(true);
        $ref->getProperty('clientVersionRaw')->setValue($driver, 'mysqldump  Ver 10.5.19-MariaDB');

        $cmd = $driver->buildCommand('export');

        $this->assertStringNotContainsString('--column-statistics=0', $cmd);
    }

    public function testWriteTempDefaultsFileQuotesAndEscapesPassword(): void
    {
        $password = 'p#ss"word\\';
        $driver = new MysqldumpDriver(['password' => $password]);
        $ref = new \ReflectionMethod(MysqldumpDriver::class, 'writeTempDefaultsFile');
        $ref->setAccessible(true);

        $tmpFile = $ref->invoke($driver);
        $this->assertIsString($tmpFile);
        $this->assertFileExists($tmpFile);

        $content = (string) file_get_contents($tmpFile);
        @unlink($tmpFile);

        $this->assertStringContainsString('password="p#ss\\"word\\\\"', $content);
    }

    public function testExportWherePutsOrderByBeforeLimitAndNoOrderByPrimaryFlag(): void
    {
        $driver = new MysqldumpDriver([]);
        $method = new \ReflectionMethod(MysqldumpDriver::class, 'buildExportWhere');
        $method->setAccessible(true);

        $where = $method->invoke($driver, '`id`, `tenant_id`', 0, 100);
        $this->assertSame('1=1 ORDER BY `id`, `tenant_id` LIMIT 0,100', $where);

        $source = (string) file_get_contents(dirname(__DIR__) . '/src/driver/MysqldumpDriver.php');
        $this->assertStringNotContainsString("' --order-by-primary'", $source);
        $this->assertStringContainsString('--where=', $source);
    }

    public function testCountInsertRowsHandlesMultipleInsertStatements(): void
    {
        $manager = new BackupManager([]);
        $method = new \ReflectionMethod(BackupManager::class, 'countInsertRows');
        $method->setAccessible(true);

        $data = "INSERT INTO `t` (`id`) VALUES\n(1),\n(2),\n(3);\n"
            . "INSERT INTO `t` (`id`) VALUES\n(4),\n(5),\n(6);\n";

        $this->assertSame(6, $method->invoke($manager, $data));
    }

    public function testAfterRestoreNotTriggeredWhenRestoreFails(): void
    {
        $sqlFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test_table.sql';
        file_put_contents($sqlFile, "CREATE TABLE `test_table` (id int);\n");

        $zipFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'backup.zip';
        $zip = new \ZipArchive();
        $zip->open($zipFile, \ZipArchive::CREATE);
        $zip->addFile($sqlFile, 'test_table.sql');
        $zip->close();

        $fired = false;
        Event::listen(AfterRestore::class, static function () use (&$fired): void {
            $fired = true;
        });

        $manager = new BackupManager([
            'disks' => ['local' => ['driver' => 'local', 'root' => $this->tmpDir]],
            'retention' => ['daily' => 7, 'weekly' => 4, 'monthly' => 6],
        ]);

        $mockDriver = $this->createMock(BackupDriverInterface::class);
        $mockDriver->method('disableForeignKeys');
        $mockDriver->method('enableForeignKeys');
        $mockDriver->method('getTables')->willReturn([]);
        $mockDriver->method('importFile')->willThrowException(new \RuntimeException('import boom'));
        $manager->setDriver($mockDriver);

        try {
            $manager->restore($zipFile, ['timeout' => 60]);
            $this->fail('restore should throw RestoreException');
        } catch (RestoreException $e) {
            $this->assertStringContainsString('Failed to restore table test_table', $e->getMessage());
        }

        $this->assertFalse($fired, 'AfterRestore must not fire when restore fails');
    }

    public function testCompressorExtractRejectsZipSlipEntries(): void
    {
        $goodFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'good.sql';
        file_put_contents($goodFile, 'SELECT 1;');

        $zipFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'slip.zip';
        $zip = new \ZipArchive();
        $zip->open($zipFile, \ZipArchive::CREATE);
        $zip->addFromString('../evil.sql', 'SELECT 2;');
        $zip->addFile($goodFile, 'good.sql');
        $zip->close();

        $extractDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'out';
        $files = Compressor::extract($zipFile, $extractDir);

        $this->assertCount(1, $files);
        $this->assertSame('good.sql', basename($files[0]));
        $this->assertFileDoesNotExist($this->tmpDir . DIRECTORY_SEPARATOR . 'evil.sql');
    }

    public function testClassifyByDateUsesRetentionCutoffs(): void
    {
        $storage = $this->createMock(StorageManager::class);
        $engine = new CleanupEngine($storage, ['daily' => 7, 'weekly' => 4, 'monthly' => 6]);

        $now = time();
        $files = [
            ['path' => 'a.zip', 'timestamp' => $now - 1 * 86400],
            ['path' => 'b.zip', 'timestamp' => $now - 14 * 86400],
            ['path' => 'c.zip', 'timestamp' => $now - 29 * 86400],
        ];

        $classified = $engine->classifyByDate($files);

        $this->assertCount(1, $classified['daily']);
        $this->assertCount(1, $classified['weekly']);
        $this->assertCount(1, $classified['monthly']);
        $this->assertSame('c.zip', $classified['monthly'][0]['path']);
    }

    public function testListContentsRethrowsOnFailure(): void
    {
        $storage = new StorageManager([
            'local' => ['driver' => 'local', 'root' => $this->tmpDir],
        ]);

        $this->expectException(\wise\backup\exception\RemoteTransferException::class);
        $storage->listContents('nonexistent', '');
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getRealPath());
            } else {
                @unlink($item->getRealPath());
            }
        }
        @rmdir($dir);
    }
}
