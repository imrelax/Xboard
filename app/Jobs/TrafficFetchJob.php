<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    public $tries = 1;
    public $timeout = 20;

    /**
     * Keep the generated CASE expressions small while reducing per-user writes.
     */
    private const UPDATE_CHUNK_SIZE = 200;

    public function __construct(array $server, array $data, $protocol, int $timestamp)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
    }

    public function handle(): void
    {
        $userIds = array_keys($this->data);
        $rate = (float) $this->server['rate'];
        $updatedAt = time();

        foreach (array_chunk($this->data, self::UPDATE_CHUNK_SIZE, true) as $chunk) {
            $ids = array_map('intval', array_keys($chunk));
            $uploadCases = [];
            $downloadCases = [];
            $uploadBindings = [];
            $downloadBindings = [];

            foreach ($chunk as $uid => $traffic) {
                $uploadCases[] = 'WHEN ? THEN ?';
                $uploadBindings[] = (int) $uid;
                $uploadBindings[] = (int) ($traffic[0] * $rate);

                $downloadCases[] = 'WHEN ? THEN ?';
                $downloadBindings[] = (int) $uid;
                $downloadBindings[] = (int) ($traffic[1] * $rate);
            }

            $idPlaceholders = implode(',', array_fill(0, count($ids), '?'));
            $bindings = array_merge($uploadBindings, $downloadBindings, [$updatedAt], $ids);

            DB::update(
                'UPDATE ' . (new User())->getTable() . ' '
                . 'SET u = u + CASE id ' . implode(' ', $uploadCases) . ' ELSE 0 END, '
                . 'd = d + CASE id ' . implode(' ', $downloadCases) . ' ELSE 0 END, '
                . 't = ? '
                . 'WHERE id IN (' . $idPlaceholders . ')',
                $bindings
            );
        }

        if (!empty($userIds)) {
            Redis::sadd('traffic:pending_check', ...$userIds);
        }
    }
}
