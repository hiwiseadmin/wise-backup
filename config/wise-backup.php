<?php

return [
    // 数据库连接名称（对应 config/database.php 中的 connections）
    'connection'     => 'mysql',

    // 忽略的表（支持 glob 模式，如 'cache_*'；默认忽略缓存表与迁移记录表）
    'ignore_tables'  => ['cache_*', 'migrations', 'ws_migrations'],

    // ZIP 压缩级别（1-9，越大压缩率越高但越慢；CLI --compress 未指定时使用此值）
    'compress_level' => 6,

    // 备份目标 disk 列表（唯一来源）：
    // - 'local' 表示保留本地副本（存放在下方 disks.local.root）
    // - 其余为远程 disk 名（必须在下方 disks 中配置）
    // - 仅配置远程 disk 时，本地 ZIP 只作为临时 staging，复制成功后自动删除
    // 旧配置键 destination 已废弃，如仍保留则仅作为 destinations 为空时的兜底
    'destinations'   => ['local'],

    // 存储 disk 配置：disk 名 => 驱动配置
    // 本地驱动：driver=local，root 留空默认使用 runtime_path() . 'backup'
    // SFTP 驱动（需安装 league/flysystem-sftp-v3）：
    //   driver=sftp, host, port(22), username, password 或 privateKey/passphrase,
    //   root('/'), hostFingerprint（可选，建议配置以校验主机密钥）
    // S3 兼容驱动（需安装 league/flysystem-aws-s3-v3，支持 AWS S3 / 阿里云 OSS / 腾讯云 COS）：
    //   driver=s3, key(或 access_key), secret(或 secret_key), region, bucket,
    //   endpoint（可选，OSS/COS 自定义地址）, use_path_style（默认 true）
    // FTP 驱动（需安装 league/flysystem-ftp）：
    //   driver=ftp, host, port(21), username, password, root('/'), ssl(false), passive(true)
    'disks'          => [
        'local' => [
            'driver' => 'local',
            'root'   => '',
        ],
    ],

    // 保留策略：
    // - daily：最近 N 天内的备份全部保留
    // - weekly：超过 daily 且最近 N 周内的备份，每周保留最新一份
    // - monthly：超过 weekly 窗口的备份，最近 N 个月内每月保留最新一份；更早的删除
    'retention'      => [
        'daily'   => 7,
        'weekly'  => 4,
        'monthly' => 6,
    ],

    // 超时时间（秒，用于 set_time_limit）
    'timeout'        => 3600,

    // 分块大小（每次导出行数，PDO 驱动与 mysqldump 驱动分块导出使用）
    'chunk_size'     => 10000,
];
