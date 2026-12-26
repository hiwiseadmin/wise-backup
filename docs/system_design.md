# wise-backup 系统设计

> 更新：2026-12-17
> 说明：本文为当前实现的设计摘要。早期 2025-07-07 的代码审计报告中的问题已在本轮发布前审核中逐项核对并修复/收口（恢复非原子仍为已文档化的接受风险），旧文件结构描述不再适用。

## 目标与范围

- 数据库：MySQL / MariaDB（`mysqldump` 二进制驱动优先，不可用时降级为纯 PHP PDO 驱动）
- 存储：本地 + 基于 `league/flysystem` v3 的 SFTP / S3（兼容 OSS/COS）/ FTP
- 入口：4 个 CLI 命令（`wise:backup:run` / `restore` / `clean` / `migrate`）、门面 `wise\backup\facade\Backup`、DI 注入 `BackupManager`
- 事件：`BeforeBackup` / `AfterTableBackup` / `AfterBackup` / `BeforeRestore` / `AfterRestore` / `BeforeClean` / `AfterClean`

## 组件

| 组件 | 职责 |
|:---|:---|
| `BackupManager` | 编排备份/还原/清理/迁移；解析驱动；处理 destinations、事件、临时目录与结果返回 |
| `BackupDriverInterface` | 驱动契约：连接、表列表、建表/数据导出、SQL 导入、外键开关、单表备份/还原、版本信息 |
| `MysqldumpDriver` | 调用 `mysqldump` / `mysql` 客户端；凭据通过 0600 临时文件 + `--defaults-extra-file` 传递；按主键/首列排序分块导出 |
| `PdoDriver` | 纯 PHP 导出/导入；单列主键使用 keyset 分页，复合/无主键使用有序 LIMIT 分页；二进制列以 `0x...` 导出 |
| `StorageManager` | 多 disk 懒加载封装；流式 `copyToLocal` / `writeStream`；列举失败抛 `RemoteTransferException` |
| `AdapterFactory` | 按 driver 创建 Flysystem 适配器；远程驱动缺失时给出安装提示；SFTP 支持 `hostFingerprint` |
| `Compressor` | ZIP 打包/解压/校验；拒绝非根目录条目（Zip Slip）；限制条目数与解压总大小；校验失败清理半成品 |
| `CleanupEngine` | 按 daily / weekly / monthly 保留策略清理；分类边界与截止点统一 |
| `BackupServiceProvider` | 合并配置、绑定 `BackupManager` 工厂、注册 CLI 命令 |
| `facade\Backup` | 门面；`alwaysNewInstance = true`，每次调用创建新实例 |

## 备份流程

1. 解析 `destinations`（兼容旧 `destination` 兜底），归一化选项与压缩级别（1-9）。
2. `resolveDriver()`：尝试探测 `mysqldump`（`exec` 被禁用/探测失败/连接失败均降级 PDO）。
3. 过滤表（`ignore_tables` / `--tables` / `--exclude`），触发 `BeforeBackup`，禁用外键检查。
4. 逐表流式写入临时 `.sql`：`exportCreateTable()` + 循环 `exportData(offset, chunkSize)`，块内无 `INSERT INTO` 即结束。
5. 合并为 ZIP（本地临时生成，权限 0600），按 `destinations` 复制到远程 disk；任一远程目标失败抛 `RemoteTransferException`。
6. 若 `destinations` 不含 `local`，删除本地 staging 并返回 `disk://文件名`；否则返回本地路径。
7. 触发 `AfterBackup`，清理临时目录；异常时恢复外键检查并清理临时目录。

## 还原流程

1. 远程来源（`sftp://` / `s3://` / `ftp://`，前缀为 disk 名）流式下载到临时目录；否则使用本地路径。
2. `Compressor::verify()` 校验归档一致性，触发 `BeforeRestore`。
3. 解压到临时目录，仅处理根目录 `.sql` 文件；`--tables` 过滤表；解析驱动并禁用外键检查。
4. `--drop-tables` 先删表；`--force` 先备份现有表（备份失败立即中止），导入失败尝试从 `.bak.sql` 回滚当前表。
5. 成功后启用外键检查、触发 `AfterRestore`、清理临时目录；失败不触发 `AfterRestore`，同样清理临时目录。
6. 恢复不保证原子性：中途失败时已恢复的表保持新状态（已在方法文档与 README 说明）。

## 清理与迁移

- 清理：`CleanupEngine::execute()` 遍历全部 disk，按文件名 `backup_YYYYMMDD_HHMMSS[_n].zip` 解析时间戳并分类；`BackupManager::cleanWithResult()` 返回 `deleted` 与 `errors`，CLI 有错误时退出码 1。
- 迁移：下载 → `restore()` → 成功后移入本地备份根目录（规范命名为 `backup_*.zip` 并去重）→ 清理临时目录；失败时清理临时目录。

## 多运行时与安全

- 无请求级 static 状态；`BackupManager` 工厂每次创建新实例（门面 `alwaysNewInstance`，命令直接 `new`）。
- `putenv` 未使用；MySQL 凭据仅写入 0600 临时文件并在结束后删除。
- `exec` / `shell_exec` / `proc_open` 均有 `function_exists` 守卫；备份/还原建议在 CLI 或队列执行，避免阻塞 HTTP worker。
- 标识符统一反引号转义；ZIP 条目限制根目录普通文件并做 realpath 复核；解压有大小/条目数上限。
