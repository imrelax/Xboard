<?php

namespace Tests\Unit\Jobs;

use App\Jobs\TrafficReportJob;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PDO;
use Tests\TestCase;

class TrafficReportJobTest extends TestCase
{
    /**
     * 合并后的 TrafficReportJob 应在一个 handle 内依次触发三件事的入口：
     *   1) 用户流量累加（TrafficBatch::incrementUsage + Redis sadd）
     *   2) 按用户统计（写 v2_stat_user）
     *   3) 按服务器统计（写 v2_stat_server + v2_server 累加）
     */
    public function test_it_performs_all_three_operations_in_one_job(): void
    {
        $data = [9 => [150, 200], 5 => [50, 100]];
        $server = ['id' => 3, 'rate' => 2];

        // 1) 用户流量累加 + 3) 服务器统计，共两处 DB::transaction
        DB::shouldReceive('transaction')
            ->twice()
            ->andReturnUsing(fn ($callback, $attempts = 3) => $callback());

        // incrementUsage 内部：getDriverName + connection + update
        DB::shouldReceive('getDriverName')->andReturn('mysql');
        DB::shouldReceive('connection')->andReturn(new MySqlConnection(new PDO('sqlite::memory:')));
        DB::shouldReceive('update')->andReturn(1);

        Redis::shouldReceive('sadd')
            ->once()
            ->with('traffic:pending_check', 9, 5);

        // 2) + 3) StatUpsert::batch → DB::table($table)->upsert()
        // 以及 3) 的 v2_server 累加 → DB::table('v2_server')->where()->incrementEach()
        $upsertTables = [];
        $queryBuilder = Mockery::mock();
        $queryBuilder->shouldReceive('upsert')
            ->andReturnUsing(function (array $values, array $uniqueBy, array $update) use (&$upsertTables) {
                $upsertTables[] = [$values, $uniqueBy];
                return 1;
            });
        $queryBuilder->shouldReceive('where')->andReturnSelf();
        $queryBuilder->shouldReceive('incrementEach')->andReturn(1);

        DB::shouldReceive('table')
            ->andReturnUsing(function (string $table) use (&$upsertTables, $queryBuilder) {
                if ($table === 'v2_server') {
                    return $queryBuilder;
                }
                return $queryBuilder;
            });

        (new TrafficReportJob($server, $data, 'vmess', 0))->handle();

        // 两次 upsert 分别写入 v2_stat_user（2 行）与 v2_stat_server（1 行）
        $this->assertCount(2, $upsertTables);
        $this->assertCount(2, $upsertTables[0][0]);
        $this->assertSame(['user_id', 'server_rate', 'record_at', 'record_type'], $upsertTables[0][1]);
        $this->assertCount(1, $upsertTables[1][0]);
        $this->assertSame(['server_id', 'server_type', 'record_at', 'record_type'], $upsertTables[1][1]);
    }

    public function test_it_noops_on_empty_data(): void
    {
        DB::shouldReceive('transaction')->never();
        Redis::shouldReceive('sadd')->never();

        (new TrafficReportJob(['id' => 1, 'rate' => 1], [], 'vmess', 0))->handle();

        $this->assertTrue(true);
    }
}
