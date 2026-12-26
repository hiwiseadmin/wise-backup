# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.4] - 2026-12-26

### 修复
- 修复 mysqldump 驱动命令拼接双重引号导致命令不可执行的问题，凭据文件改为在可执行文件后显式传入 `--defaults-extra-file`；修复凭据临时文件中密码特殊字符（`#`、引号、控制字符）转义不完整的问题。
- 修复 mysqldump 分块导出 `--where LIMIT` 与 `--order-by-primary` 组合生成非法 SQL 的问题，改为按主键/首列排序并写入 `--where`。
- `mysqldump` 检测在 `exec`/`shell_exec` 被禁用时安全降级到 PDO；支持 MariaDB 客户端选项兼容与 `mysql` 客户端路径探测。
- 修复服务提供者容器绑定传入无效第三参数导致实例被容器单例缓存的问题，门面改为每次创建新实例；修复 `wise:backup:run --compress` 默认值覆盖配置 `compress_level` 的问题。
- 远程复制失败不再静默返回成功；`destinations` 不含 `local` 时不再保留本地 ZIP；恢复 `--force` 在备份表现失败时中止。
- 修复 `AfterRestore` 在还原失败时仍触发的问题；恢复/迁移失败时清理临时目录；迁移成功后的备份移入本地备份根目录并纳入保留策略。
- ZIP 解压增加大小/条目数限制与一致性校验；PDO 驱动支持二进制列导出、仅基表导出与可配置分块大小；`wise:backup:clean` 在磁盘清理失败时返回非 0。

### 变更
- 补充运行时依赖 `wiseadmin/wise-support`、`league/flysystem`（^3.0）、`ext-zip`；默认忽略表新增 `ws_migrations`。

## [1.0.3] - 2026-11-25

### Added
- Initial release

[1.0.3]: https://github.com/hiwiseadmin/wise-backup/releases/tag/v1.0.3

[Unreleased]: https://github.com/hiwiseadmin/wise-backup/compare/v1.0.4...HEAD
[1.0.4]: https://github.com/hiwiseadmin/wise-backup/releases/tag/v1.0.4
