<?php

namespace wise\backup\helper;

use wise\backup\exception\BackupException;
use ZipArchive;

/**
 * ZIP 压缩/解压工具类
 */
class Compressor
{
    /** 单个归档允许的最大条目数（防 Zip bomb） */
    private const MAX_ENTRIES = 10000;

    /** 单个归档允许的最大解压总字节数（防 Zip bomb） */
    private const MAX_TOTAL_SIZE = 2147483648;

    /**
     * 将多个文件打包为 ZIP
     *
     * @param array  $files       文件映射 ['内部路径' => '磁盘路径', ...]
     * @param string $output      ZIP 输出路径
     * @param int    $level       压缩级别（1-9），默认 6
     * @param bool   $deleteSource 是否在压缩后删除源文件，默认 false
     * @return string ZIP 文件完整路径
     * @throws BackupException
     */
    public static function compress(array $files, string $output, int $level = 6, bool $deleteSource = false): string
    {
        $level = max(1, min(9, $level));
        $zip = new \ZipArchive();
        $flags = \ZipArchive::CREATE | \ZipArchive::OVERWRITE;

        $result = $zip->open($output, $flags);
        if ($result !== true) {
            throw new BackupException("Failed to create ZIP file: {$output} (error code: {$result})");
        }

        try {
            foreach ($files as $internalPath => $diskPath) {
                if (!is_readable($diskPath)) {
                    throw new BackupException("File not readable for compression: {$diskPath}");
                }

                if (!$zip->addFile($diskPath, $internalPath)) {
                    throw new BackupException("Failed to add file to ZIP: {$diskPath}");
                }

                if (!$zip->setCompressionName($internalPath, \ZipArchive::CM_DEFLATE, $level)) {
                    throw new BackupException("Failed to set compression for {$internalPath}");
                }
            }

            if (!$zip->close()) {
                throw new BackupException("Failed to finalize ZIP file: {$output}");
            }
        } catch (\Throwable $e) {
            @$zip->close();
            if (is_file($output)) {
                @unlink($output);
            }
            throw $e;
        }

        if ($deleteSource) {
            foreach ($files as $internalPath => $diskPath) {
                if (file_exists($diskPath)) {
                    @unlink($diskPath);
                }
            }
        }

        return $output;
    }

    /**
     * 解压 ZIP 文件到目标目录
     *
     * @param string $zipFile   ZIP 文件路径
     * @param string $targetDir 目标目录
     * @return array 解压出的文件路径数组
     * @throws BackupException
     */
    public static function extract(string $zipFile, string $targetDir): array
    {
        if (!file_exists($zipFile)) {
            throw new BackupException("ZIP file not found: {$zipFile}");
        }

        if (!is_dir($targetDir)) {
            if (!mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
                throw new BackupException("Failed to create target directory: {$targetDir}");
            }
        }

        $zip = new \ZipArchive();
        $result = $zip->open($zipFile);
        if ($result !== true) {
            throw new BackupException("Failed to open ZIP file: {$zipFile} (error code: {$result})");
        }

        try {
            $safeEntries = [];
            $totalSize = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = (string) $zip->getNameIndex($i);

                if ($entry === '' || !self::isSafeRootEntry($entry)) {
                    continue;
                }

                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new BackupException("Failed to read ZIP entry metadata: {$entry}");
                }
                $totalSize += (int) ($stat['size'] ?? 0);

                if (count($safeEntries) + 1 > self::MAX_ENTRIES || $totalSize > self::MAX_TOTAL_SIZE) {
                    throw new BackupException("ZIP archive exceeds safety limits: {$zipFile}");
                }

                $safeEntries[] = $entry;
            }

            if (empty($safeEntries)) {
                throw new BackupException("No valid file entry found in ZIP file: {$zipFile}");
            }

            if ($zip->extractTo($targetDir, $safeEntries) !== true) {
                throw new BackupException("Failed to extract ZIP file: {$zipFile} to {$targetDir}");
            }

            $targetPrefix = rtrim(realpath($targetDir) ?: $targetDir, '\\/') . DIRECTORY_SEPARATOR;
            $extractedFiles = [];

            foreach ($safeEntries as $entry) {
                $realPath = realpath($targetDir . DIRECTORY_SEPARATOR . $entry);
                if ($realPath === false || strpos($realPath, $targetPrefix) !== 0) {
                    continue;
                }
                $extractedFiles[] = $realPath;
            }

            return $extractedFiles;
        } finally {
            $zip->close();
        }
    }

    /**
     * 判断 ZIP 条目是否是「根目录下的普通文件」
     *
     * @param string $entry ZIP 条目名
     * @return bool
     */
    private static function isSafeRootEntry(string $entry): bool
    {
        if (str_ends_with($entry, '/') || str_ends_with($entry, '\\')) {
            return false;
        }

        return strpbrk($entry, "/\\") === false && $entry !== '.' && $entry !== '..';
    }

    /**
     * 校验 ZIP 文件完整性
     *
     * @param string $zipFile ZIP 文件路径
     * @return bool
     */
    public static function verify(string $zipFile): bool
    {
        if (!file_exists($zipFile)) {
            return false;
        }

        $zip = new \ZipArchive();
        $result = $zip->open($zipFile, \ZipArchive::CHECKCONS);
        if ($result !== true) {
            return false;
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $filename = $zip->getNameIndex($i);
            $stat = $zip->statName($filename);
            if ($stat === false) {
                $zip->close();
                return false;
            }
        }

        $zip->close();
        return true;
    }
}
