<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\NullOutput;

/**
 * 每分钟聚合检查。
 *
 * 原本 check:order / check:commission / check:ticket / reset:traffic /
 * check:traffic-exceeded 五条 everyMinute 任务，每条都会独立启动一个
 * `php artisan` 进程 —— 也就是每分钟 5 次完整的 Laravel bootstrap
 * （约 5×1.2s CPU、5×70MB 瞬时峰值）。
 *
 * 合并成一个命令后，只有父命令启动一次框架，子命令通过 Artisan::call()
 * 复用同一个应用实例，不再重复 bootstrap。
 *
 * 顺序有意为之：
 *  - 前四个是轻量检查，先跑完，保证订单/工单/超额通知不被流量重置拖慢；
 *  - reset:traffic 放最后，因为它在大批量重置日可能耗时较久。
 */
class MinutelyCheck extends Command
{
    protected $signature = 'xboard:minutely-check';

    protected $description = '每分钟聚合检查（订单/返佣/工单/超额通知/流量重置）';

    /**
     * @var array<int, string>
     */
    protected array $tasks = [
        'check:order',
        'check:commission',
        'check:ticket',
        'check:traffic-exceeded',
        'reset:traffic',
    ];

    public function handle(): int
    {
        $silent = new NullOutput();
        $failed = [];
        $totalStart = microtime(true);

        foreach ($this->tasks as $task) {
            $start = microtime(true);
            $code = 0;

            try {
                $code = (int) $this->call($task, [], $silent);
            } catch (\Throwable $e) {
                $code = 1;
                Log::error("[minutely-check] {$task} 抛出异常: {$e->getMessage()}", [
                    'trace' => $e->getTraceAsString(),
                ]);
            }

            $ms = round((microtime(true) - $start) * 1000, 1);

            if ($code !== 0) {
                $failed[$task] = $ms;
                Log::warning("[minutely-check] {$task} 失败，返回码 {$code}，耗时 {$ms}ms");
            }
        }

        if ($failed !== []) {
            $this->error('失败任务: ' . implode(', ', array_keys($failed)));

            return self::FAILURE;
        }

        // 单行汇总，便于观察每分钟真实开销（不会写进日志，只有
        // 手动执行时才看得到）。
        $this->info(sprintf(
            'minutely-check 全部完成，总耗时 %.0fms',
            (microtime(true) - $totalStart) * 1000
        ));

        return self::SUCCESS;
    }
}
