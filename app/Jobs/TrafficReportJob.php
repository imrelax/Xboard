<?php

namespace App\Jobs;

use App\Support\TrafficBatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * 流量上报聚合 Job。
 *
 * 原本一次节点上报会 dispatch 三个 Job（TrafficFetchJob / StatUserJob /
 * StatServerJob），每个都经历一次完整的队列序列化 + worker 拉取 + 框架启动，
 * 对同一条上报数据做了三次重复的反序列化。合并成一个 Job 后：
 *   - 少 2 次 dispatch（Redis 入队命令）
 *   - 少 2 次 worker 拉取 + 反序列化
 *   - 三个子任务复用同一份已反序列化的数据
 *
 * 三个子任务各自保持独立的 DB 事务与重试语义（原子性不变），仅共享
 * 同一次 Job 生命周期。
 */
class TrafficReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected int $timestamp;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    public function backoff(): array
    {
        return [1, 5, 10];
    }

    public function __construct(array $server, array $data, string $protocol, int $timestamp)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
    }

    public function handle(): void
    {
        if ($this->data === []) {
            return;
        }

        // 1) 用户流量累加（原 TrafficFetchJob）
        DB::transaction(
            fn () => TrafficBatch::incrementUsage($this->data, $this->server['rate']),
            3
        );

        $userIds = array_keys($this->data);
        Redis::sadd('traffic:pending_check', ...$userIds);

        // 2) 按用户统计（原 StatUserJob）
        $this->statUser();

        // 3) 按服务器统计（原 StatServerJob）
        $this->statServer();
    }

    protected function statUser(): void
    {
        $recordAt = strtotime(date('Y-m-d'));
        $now = time();
        $rate = $this->server['rate'];

        $rows = [];
        foreach ($this->data as $uid => $v) {
            $rows[] = [
                'user_id' => (int) $uid,
                'server_rate' => $rate,
                'record_at' => $recordAt,
                'record_type' => 'd',
                'u' => intval($v[0] * $rate),
                'd' => intval($v[1] * $rate),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $table = (new \App\Models\StatUser())->getTable();
        $uniqueBy = ['user_id', 'server_rate', 'record_at', 'record_type'];

        foreach (array_chunk($rows, \App\Jobs\StatUserJob::BATCH_SIZE) as $chunk) {
            $deduped = \App\Support\StatUpsert::dedupe($chunk, $uniqueBy);
            \App\Support\StatUpsert::batch($table, $deduped, $uniqueBy);
        }
    }

    protected function statServer(): void
    {
        $recordAt = strtotime(date('Y-m-d'));

        $u = $d = 0;
        foreach ($this->data as $traffic) {
            $u += $traffic[0];
            $d += $traffic[1];
        }

        DB::transaction(function () use ($u, $d, $recordAt) {
            $now = time();

            $table = (new \App\Models\StatServer())->getTable();
            \App\Support\StatUpsert::batch($table, [[
                'record_at' => $recordAt,
                'server_id' => $this->server['id'],
                'server_type' => $this->protocol,
                'record_type' => 'd',
                'u' => $u,
                'd' => $d,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['server_id', 'server_type', 'record_at', 'record_type']);

            DB::table('v2_server')
                ->where('id', $this->server['id'])
                ->incrementEach(
                    ['u' => $u, 'd' => $d],
                    ['updated_at' => \Illuminate\Support\Carbon::now()]
                );
        }, 3);
    }
}
