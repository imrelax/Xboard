<?php


namespace App\Jobs;

use App\Models\StatUser;
use App\Support\StatUpsert;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;

    /**
     * 单条多行 upsert 的行数上限（参数数 8×200=1600，远低于 65535 上限）。
     */
    public const BATCH_SIZE = 200;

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
    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd')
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

        $now = time();
        $rate = $this->server['rate'];

        $rows = [];
        foreach ($this->data as $uid => $v) {
            $rows[] = [
                'user_id' => (int) $uid,
                'server_rate' => $rate,
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => intval($v[0] * $rate),
                'd' => intval($v[1] * $rate),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $uniqueBy = ['user_id', 'server_rate', 'record_at', 'record_type'];

        try {
            $this->processBatch($rows, $uniqueBy);
        } catch (\Exception $e) {
            Log::error('StatUserJob failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * 按批次批量 upsert：先内存去重，再分块写入。
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, string> $uniqueBy
     */
    protected function processBatch(array $rows, array $uniqueBy): void
    {
        $table = (new StatUser())->getTable();

        foreach (array_chunk($rows, self::BATCH_SIZE) as $chunk) {
            $deduped = StatUpsert::dedupe($chunk, $uniqueBy);
            StatUpsert::batch($table, $deduped, $uniqueBy);
        }
    }
}
