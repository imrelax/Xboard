<?php

namespace Tests\Unit\Jobs;

use App\Jobs\TrafficFetchJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class TrafficFetchJobTest extends TestCase
{
    public function test_it_batches_user_traffic_updates_with_upload_and_download_bindings_in_order(): void
    {
        DB::shouldReceive('update')
            ->once()
            ->withArgs(function (string $query, array $bindings): bool {
                $this->assertStringContainsString('UPDATE v2_user', $query);
                $this->assertStringContainsString('u = u + CASE id', $query);
                $this->assertStringContainsString('d = d + CASE id', $query);
                $this->assertStringContainsString('WHERE id IN (?,?)', $query);

                $this->assertSame([
                    5, 100, 9, 300,
                    5, 200, 9, 400,
                ], array_slice($bindings, 0, 8));
                $this->assertIsInt($bindings[8]);
                $this->assertSame([5, 9], array_slice($bindings, 9));

                return true;
            });

        Redis::shouldReceive('sadd')
            ->once()
            ->with('traffic:pending_check', 5, 9);

        (new TrafficFetchJob(
            ['rate' => 2],
            [5 => [50, 100], 9 => [150, 200]],
            'test',
            0
        ))->handle();
    }
}
