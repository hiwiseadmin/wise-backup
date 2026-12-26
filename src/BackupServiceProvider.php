<?php

namespace wise\backup;

use wise\backup\command\Run;
use wise\backup\command\Restore;
use wise\backup\command\Clean;
use wise\backup\command\Migrate;
use wise\support\traits\ServiceTrait;

/**
 * ThinkPHP 服务提供者
 *
 * register() 合并包配置、绑定 BackupManager 工厂并注册 CLI 命令。
 * BackupManager 内部持有数据库连接与远端存储客户端，不应跨请求长期复用；
 * 门面已开启每次创建新实例，命令与需要瞬时实例的场景请直接 new BackupManager($config)。
 */
class BackupServiceProvider extends \think\Service
{
    use ServiceTrait;

    /**
     * 注册服务与命令
     */
    public function register(): void
    {
        $this->mergeConfig('wise-backup');

        $this->app->bind(BackupManager::class, function () {
            $config = $this->app->config->get('wise-backup', []);
            return new BackupManager($config);
        });

        $this->commands([
            Run::class,
            Restore::class,
            Clean::class,
            Migrate::class,
        ]);
    }
}
