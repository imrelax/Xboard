<?php


namespace App\Jobs;

use App\Models\StatServer;
use App\Support\StatUpsert;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatServerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Create a new job instance.
     */
    public function __construct(array $server, array $data, $protocol, string $recordType = 'd')
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
    }

    public function handle(): void
    {
        $recordAt = $this->recordType === 'm'
            ? strtotime(date('Y-m-01'))
            : strtotime(date('Y-m-d'));

        $u = $d = 0;
        foreach ($this->data as $traffic) {
            $u += $traffic[0];
            $d += $traffic[1];
        }

        try {
            // 统计写入 + v2_server 累计更新合并单事务，消除长期漂移。
            // 事务内只保留两步写操作，锁持有时间压到最短。
            DB::transaction(function () use ($u, $d, $recordAt) {
                $this->processServerStat($u, $d, $recordAt);
                $this->updateServerTraffic($u, $d);
            }, 3);
        } catch (\Exception $e) {
            Log::error('StatServerJob failed for server ' . $this->server['id'] . ': ' . $e->getMessage());
            throw $e;
        }
    }

    protected function updateServerTraffic(int $u, int $d): void
    {
        DB::table('v2_server')
            ->where('id', $this->server['id'])
            ->incrementEach(
                ['u' => $u, 'd' => $d],
                ['updated_at' => Carbon::now()]
            );
    }

    protected function processServerStat(int $u, int $d, int $recordAt): void
    {
        $now = time();

        $rows = [[
            'record_at' => $recordAt,
            'server_id' => $this->server['id'],
            'server_type' => $this->protocol,
            'record_type' => $this->recordType,
            'u' => $u,
            'd' => $d,
            'created_at' => $now,
            'updated_at' => $now,
        ]];

        $uniqueBy = ['server_id', 'server_type', 'record_at', 'record_type'];

        $table = (new StatServer())->getTable();
        StatUpsert::batch($table, $rows, $uniqueBy);
    }
}
