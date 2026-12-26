# wiseadmin/wise-backup

> 适用：WiseAdmin 1.0+ / PHP 8.1+ / ThinkPHP 8
> 状态：稳定
> 可独立使用：是 —— 依赖宿主数据库连接与 `wiseadmin/wise-support`；本地/远程存储基于 `league/flysystem`（^3.0），远程驱动按需安装
> 直接依赖：`topthink/framework`、`wiseadmin/wise-support`、`league/flysystem`（^3.0）、`ext-zip`
> 可选依赖：`league/flysystem-sftp-v3`、`league/flysystem-aws-s3-v3`、`league/flysystem-ftp`
> 生态入口：[WiseAdmin 框架](https://www.wiseadmin.top/) · [文档](https://docs.wiseadmin.top/) · Demo：`composer create-project wiseadmin/framework`

> ThinkPHP 8 数据库备份与恢复扩展包 — 一键备份、多地容灾、自动清理

[![PHP Version](https://img.shields.io/badge/PHP-%3E%3D8.1-blue)](https://www.php.net)
[![ThinkPHP](https://img.shields.io/badge/ThinkPHP-%5E8.0-green)](https://www.thinkphp.cn)
[![License](https://img.shields.io/badge/license-Apache%202.0-brightgreen)](LICENSE)
[![Packagist](https://img.shields.io/badge/packagist-wiseadmin%2Fwise--backup-orange)](https://packagist.org/packages/wiseadmin/wise-backup)

---

## ✨ 特性

- 🔧 **双驱动支持**：优先使用 `mysqldump` 二进制（性能更优），不可用（未安装、`exec` 被禁用、连接失败）时自动降级为纯 PHP PDO 驱动
- 📦 **智能压缩**：备份数据打包为 ZIP，支持自定义压缩级别（1-9）
- 🌍 **多地容灾**：集成 Flysystem，支持本地 / SFTP / S3（兼容阿里云 OSS、腾讯云 COS）/ FTP 存储
- 🧹 **自动清理**：按日/周/月保留策略自动清理过期备份文件
- 🔌 **事件驱动**：生命周期事件（BeforeBackup、AfterTableBackup、AfterBackup、BeforeRestore、AfterRestore、BeforeClean、AfterClean）
- 🖥️ **CLI 命令**：4 个命令（`wise:backup:run` / `restore` / `clean` / `migrate`）
- 🎭 **门面模式**：支持 `wise\backup\facade\Backup` 静态调用

> 仅支持 MySQL / MariaDB。备份与还原可能长时间运行，建议在 CLI 或队列中执行，不要在 HTTP 请求（尤其 Swoole 常驻 worker）中同步调用。

---

## 📦 安装

```bash
composer require wiseadmin/wise-backup
```

### 可选存储驱动

```bash
# SFTP 远程备份
composer require league/flysystem-sftp-v3

# S3 / 阿里云OSS / 腾讯云COS 远程备份
composer require league/flysystem-aws-s3-v3

# FTP 远程备份
composer require league/flysystem-ftp
```

---

## 5 分钟最小示例

> 前置：依赖宿主数据库连接；远程备份需安装对应 Flysystem 驱动并配置 `config/wise-backup.php`。

```bash
php think vendor:publish

# 备份指定表
php think wise:backup:run --tables=users

# 清理过期备份
php think wise:backup:clean
```

```php
use wise\backup\facade\Backup;

$zipFile = Backup::backup(['tables' => ['users']]);
echo 'Backup created: ' . $zipFile;
```

## 🚀 快速开始

### 初始化配置

```bash
php think vendor:publish
```

执行后会在项目 `config/wise-backup.php` 生成配置文件。

### CLI 命令

#### wise:backup:run — 执行备份

```bash
# 备份所有表
php think wise:backup:run

# 备份指定表
php think wise:backup:run --tables=users,orders,products

# 排除指定表
php think wise:backup:run --exclude=cache_*,logs_*,sessions*

# 指定压缩级别（1-9；未指定时使用配置 compress_level）
php think wise:backup:run --compress=9

# 备份到远程 S3（覆盖配置 destinations，多个目标用逗号分隔）
php think wise:backup:run --destination=s3
```

#### wise:backup:restore — 还原备份

```bash
# 从本地文件还原
php think wise:backup:restore /path/to/backup_20250101_120000.zip

# 从远程 SFTP 还原（前缀 sftp 为配置的 disk 名；先删除现有表）
php think wise:backup:restore sftp://backups/backup_20250101_120000.zip --drop-tables

# 只还原指定表
php think wise:backup:restore /path/to/backup.zip --tables=users,orders

# 强制还原（还原前先备份现有表，失败时尝试回滚）
php think wise:backup:restore /path/to/backup.zip --force
```

#### wise:backup:clean — 清理过期备份

```bash
php think wise:backup:clean
```

清理失败（例如某个磁盘不可用）时会输出错误并以非 0 状态退出。

#### wise:backup:migrate — 从远程源迁移

```bash
# 从 SFTP 迁移（sftp 为配置的 disk 名，路径相对于该 disk 的 root）
php think wise:backup:migrate --remote=sftp://backups/latest.zip

# 从 S3 迁移并指定表
php think wise:backup:migrate --remote=s3://backups/backup.zip --tables=users,orders

# 目标库已有同名表时使用 --drop-tables 或 --force
php think wise:backup:migrate --remote=s3://backups/backup.zip --drop-tables
```

迁移成功后，备份 ZIP 会保存到本地备份根目录（文件名符合 `backup_YYYYMMDD_HHMMSS.zip` 规则，纳入保留策略清理），并返回该本地路径。

### 编程接口

#### 门面方式

```php
use wise\backup\facade\Backup;

// 备份
$backupPath = Backup::backup(['tables' => ['users', 'orders']]);

// 还原
Backup::restore('/path/to/backup.zip', ['drop_tables' => true]);

// 清理
$deleted = Backup::clean();

// 迁移
$localFile = Backup::migrate('sftp://backups/latest.zip');
```

> 门面每次调用都会创建新的 `BackupManager` 实例，避免在常驻运行时复用数据库/远端连接。

#### 依赖注入方式

```php
use wise\backup\BackupManager;

class MyController
{
    public function backup(BackupManager $manager)
    {
        $zipFile = $manager->backup();
        return 'Backup created: ' . $zipFile;
    }
}
```

> 建议在 CLI 命令或队列 Job 中执行备份/还原；如在同一进程内多次执行并担心连接复用，可直接 `new BackupManager($config)`。

#### 备份位置与 destinations

- `destinations` 包含 `local` 时：ZIP 保留在本地备份根目录（`disks.local.root`，默认 `runtime/backup`），返回本地路径；
- `destinations` 仅包含远程 disk 时：本地 ZIP 只作为临时 staging，远程复制成功后删除，返回 `disk://文件名`（例如 `s3://backup_20250101_120000.zip`）；
- 任一远程目标复制失败会抛出 `RemoteTransferException`（不会静默返回成功）；若 `local` 不在目标中，失败时也会清理本地 staging 文件。

### 事件监听

扩展包在关键节点触发事件，可在项目 `app/event.php` 中注册监听：

```php
<?php
// app/event.php

return [
    \wise\backup\event\BeforeBackup::class => [
        \app\listener\BeforeBackupListener::class,
    ],
    \wise\backup\event\AfterBackup::class => [
        \app\listener\AfterBackupListener::class,
    ],
    \wise\backup\event\AfterRestore::class => [
        \app\listener\AfterRestoreListener::class,
    ],
];
```

可用事件：

| 事件类 | 触发时机 | 属性 |
|--------|---------|------|
| `BeforeBackup` | 备份开始前 | `$tables`, `$destination` |
| `AfterTableBackup` | 每张表备份完成 | `$table`, `$tempFile`, `$rowsExported` |
| `AfterBackup` | 全部备份完成 | `$zipFile`（本地路径或 `disk://文件名`）, `$tables`, `$duration` |
| `BeforeRestore` | 还原开始前 | `$backupFile`, `$dropTables` |
| `AfterRestore` | 还原成功后 | `$backupFile`, `$tablesRestored`, `$duration` |
| `BeforeClean` | 清理开始前 | `$disks`, `$retention` |
| `AfterClean` | 清理完成后 | `$deletedCount`, `$deletedFiles` |

---

## ⚙️ 配置

配置文件 `config/wise-backup.php`：

```php
return [
    // 数据库连接名称（对应 config/database.php 中的 connections）
    'connection'     => 'mysql',

    // 忽略的表（支持 glob 模式；默认忽略缓存表与迁移记录表）
    'ignore_tables'  => ['cache_*', 'migrations', 'ws_migrations'],

    // ZIP 压缩级别（1-9）
    'compress_level' => 6,

    // 备份目标 disk 列表（唯一来源；local 表示保留本地副本，其余为远程 disk）
    // 仅配置远程 disk 时，本地 ZIP 仅作临时 staging，复制成功后删除
    // 旧配置键 destination 已废弃，仅在 destinations 为空时作为兜底
    'destinations'   => ['local'],

    // 存储 disk 配置
    'disks'          => [
        'local' => [
            'driver' => 'local',
            'root'   => '',  // 留空默认用 runtime_path() . 'backup'
        ],
        // SFTP 远程存储示例（需安装 league/flysystem-sftp-v3）
        'sftp' => [
            'driver'          => 'sftp',
            'host'            => '192.168.1.100',
            'port'            => 22,
            'username'        => 'backup',
            'password'        => 'your_password',   // 或使用 privateKey
            // 'privateKey'   => '/path/to/id_rsa',
            // 'passphrase'   => '',
            'root'            => '/home/backup/',
            'hostFingerprint' => 'ssh-ed25519 AAAA...', // 可选，建议配置以校验主机密钥
        ],
        // S3 兼容存储示例（需安装 league/flysystem-aws-s3-v3）
        's3' => [
            'driver'    => 's3',
            'key'       => 'your-access-key',
            'secret'    => 'your-secret-key',
            'region'    => 'us-east-1',
            'bucket'    => 'my-backups',
            'endpoint'  => 'https://s3.amazonaws.com',  // OSS/COS 自定义 endpoint
            'use_path_style' => true,
        ],
        // FTP 存储示例（需安装 league/flysystem-ftp）
        'ftp' => [
            'driver'   => 'ftp',
            'host'     => 'ftp.example.com',
            'port'     => 21,
            'username' => 'backup',
            'password' => 'your_password',
            'root'     => '/backups/',
            'ssl'      => false,
            'passive'  => true,
        ],
    ],

    // 保留策略
    'retention'      => [
        'daily'   => 7,   // 日备份保留天数
        'weekly'  => 4,   // 周备份保留周数（每周保留最新一份）
        'monthly' => 6,   // 月备份保留月数（每月保留最新一份）
    ],

    // 超时时间（秒）
    'timeout'        => 3600,

    // 分块大小（每次导出行数）
    'chunk_size'     => 10000,
];
```

### 扩展存储驱动

如需支持其他存储驱动（阿里云 OSS、腾讯云 COS 等），可通过 S3 兼容模式配置：

```php
// Aliyun OSS
's3' => [
    'driver'      => 's3',
    'key'         => env('OSS_ACCESS_KEY'),
    'secret'      => env('OSS_SECRET_KEY'),
    'region'      => 'oss-cn-hangzhou',
    'bucket'      => 'my-backups',
    'endpoint'    => 'https://oss-cn-hangzhou.aliyuncs.com',
],

// Tencent COS
's3' => [
    'driver'      => 's3',
    'key'         => env('COS_SECRET_ID'),
    'secret'      => env('COS_SECRET_KEY'),
    'region'      => 'ap-guangzhou',
    'bucket'      => 'my-backups-1234567890',
    'endpoint'    => 'https://cos.ap-guangzhou.myqcloud.com',
],
```

### 远程路径写法

`sftp://`、`s3://`、`ftp://` 前缀中的协议名对应 `disks` 中配置的 disk 名，后面是相对于该 disk `root` 的路径：

```bash
# disk 名 = s3（bucket 已在 disk 配置中指定）
php think wise:backup:restore s3://backups/backup_20250101_120000.zip
```

---

## 📂 目录结构

```
src/
├── BackupDriverInterface.php    # 备份驱动接口
├── BackupManager.php            # 核心备份管理器
├── BackupServiceProvider.php    # 服务提供者
├── CleanupEngine.php            # 清理引擎
├── command/
│   ├── Clean.php                # wise:backup:clean
│   ├── Migrate.php              # wise:backup:migrate
│   ├── Restore.php              # wise:backup:restore
│   └── Run.php                  # wise:backup:run
├── driver/
│   ├── MysqldumpDriver.php      # mysqldump 二进制驱动
│   └── PdoDriver.php            # PHP PDO 驱动
├── event/
│   ├── AfterBackup.php
│   ├── AfterClean.php
│   ├── AfterRestore.php
│   ├── AfterTableBackup.php
│   ├── BeforeBackup.php
│   ├── BeforeClean.php
│   └── BeforeRestore.php
├── exception/
│   ├── BackupException.php
│   ├── CleanupException.php
│   ├── ErrorCode.php
│   ├── RemoteTransferException.php
│   └── RestoreException.php
├── facade/
│   └── Backup.php               # 门面类（wise\backup\facade\Backup）
├── helper/
│   ├── Compressor.php           # ZIP 压缩/解压工具
│   └── SqlSplitter.php          # SQL 分割工具
└── storage/
    ├── AdapterFactory.php       # 存储适配器工厂
    └── StorageManager.php       # 存储管理器
```

---

## 依赖关系

- **必需**：`topthink/framework`（^8.0）、`wiseadmin/wise-support`、`league/flysystem`（^3.0）、`ext-zip`
- **可选（suggest）**：`league/flysystem-sftp-v3`（SFTP）、`league/flysystem-aws-s3-v3`（S3/OSS/COS）、`league/flysystem-ftp`（FTP）远程备份存储

## 许可证

Apache License 2.0（见 `LICENSE`）
