<?php

namespace Tests\Unit\Jobs;

use App\Jobs\TrafficFetchJob;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use PDO;
use Tests\TestCase;

class TrafficFetchJobTest extends TestCase
{
    public function test_it_batches_user_traffic_updates_with_upload_and_download_bindings_in_order(): void
    {
        $connection = new MySqlConnection(new PDO('sqlite::memory:'));

        DB::shouldReceive('transaction')
            ->once()
            ->withArgs(fn ($callback, int $attempts): bool => is_callable($callback) && $attempts === 3)
            ->andReturnUsing(fn ($callback) => $callback());
        DB::shouldReceive('getDriverName')->twice()->andReturn('mysql');
        DB::shouldReceive('connection')->once()->andReturn($connection);
        DB::shouldReceive('update')
            ->once()
            ->withArgs(function (string $query, array $bindings): bool {
                $this->assertStringContainsString('UPDATE `v2_user`', $query);
                $this->assertStringContainsString('`u` = `u` + CASE `id`', $query);
                $this->assertStringContainsString('`d` = `d` + CASE `id`', $query);
                $this->assertStringContainsString('`t` = ?', $query);
                $this->assertStringContainsString('`updated_at` = ?', $query);
                $this->assertStringContainsString('WHERE `id` IN (?,?)', $query);

                $this->assertSame([
                    5, 100, 9, 300,
                    5, 200, 9, 400,
                ], array_slice($bindings, 0, 8));
                $this->assertIsInt($bindings[8]);
                $this->assertSame($bindings[8], $bindings[9]);
                $this->assertSame([5, 9], array_slice($bindings, 10));

                return true;
            });

        Redis::shouldReceive('sadd')
            ->once()
            ->with('traffic:pending_check', 9, 5);

        (new TrafficFetchJob(
            ['rate' => 2],
            [9 => [150, 200], 5 => [50, 100]],
            'test',
            0
        ))->handle();
    }

    public function test_it_sorts_ids_and_splits_large_updates_into_hundred_user_chunks(): void
    {
        $connection = new MySqlConnection(new PDO('sqlite::memory:'));
        $traffic = [];
        for ($userId = 205; $userId >= 1; $userId--) {
            $traffic[$userId] = [1, 2];
        }

        DB::shouldReceive('transaction')
            ->once()
            ->andReturnUsing(fn ($callback) => $callback());
        DB::shouldReceive('getDriverName')->twice()->andReturn('mysql');
        DB::shouldReceive('connection')->once()->andReturn($connection);
        DB::shouldReceive('update')
            ->times(3)
            ->withArgs(function (string $query, array $bindings): bool {
                static $firstExpectedId = 1;
                $chunkSize = (int) ((count($bindings) - 2) / 5);
                $ids = array_slice($bindings, 4 * $chunkSize + 2);

                $this->assertContains($chunkSize, [100, 5]);
                $this->assertSame(range($firstExpectedId, $firstExpectedId + $chunkSize - 1), $ids);
                $firstExpectedId += $chunkSize;

                return true;
            });
        Redis::shouldReceive('sadd')->once();

        (new TrafficFetchJob(['rate' => 1], $traffic, 'test', 0))->handle();
    }
}
