<?php

namespace App\Console\Commands;

use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Console\Command;
use App\Services\Plugin\PluginManager;

class XboardUpdate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'xboard:update';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'xboard 更新';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->info('正在导入数据库请稍等...');
        try {
            $status = $this->call('migrate', ['--force' => true]);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            $status = self::FAILURE;
        }
        if ($status !== self::SUCCESS) {
            $this->error('数据库迁移失败，已停止本次更新。请检查迁移状态和上方错误。');
            // The Docker entrypoint must not serve requests against a partially migrated schema.
            return 20;
        }
        $this->info('正在检查并安装默认插件...');
        PluginManager::installDefaultPlugins();
        $this->info('默认插件检查完成');
        $updateService = new UpdateService();
        $updateService->updateVersionCache();
        $themeService = app(ThemeService::class);
        $themeService->refreshCurrentTheme();
        if (config('queue.default') === 'sync') {
            $this->info('本次更新使用同步队列，已跳过 Horizon 重启请求。');
        } else {
            try {
                if ($this->call('horizon:terminate') !== self::SUCCESS) {
                    $this->warn('未能通知 Horizon，请检查队列守护进程。');
                } else {
                    $this->info('已执行 Horizon 退出命令，请确认守护进程已重新拉起队列。');
                }
            } catch (\Throwable $e) {
                $this->warn('未能通知 Horizon，请检查队列守护进程。' . $e->getMessage());
            }
        }
        $this->info('面板更新命令已完成。请核对队列、定时任务和常驻服务状态。');
        return self::SUCCESS;
    }
}
