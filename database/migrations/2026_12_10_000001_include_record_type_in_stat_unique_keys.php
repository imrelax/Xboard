<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 把 record_type 纳入 v2_stat_user / v2_stat_server 的唯一键。
 *
 * 背景（A3）：
 *   - 旧唯一键不含 record_type，而月统计（record_type='m'）的 record_at 是当月 1 日 00:00，
 *     与月首日的日统计（record_type='d'）时间戳完全相同，两者会写进同一行且无法反推拆分。
 *   - 本迁移的 up() 把新键（旧键 + record_type）作为旧键的超集重建，旧库不可能存在冲突行，
 *     因此索引创建本身是安全的；仍保留显式重复校验，以便在异常库上尽早失败。
 *   - 必须与「统计 Job 批量 UPSERT（A2）」同批发布：A2 已把冲突目标改成四列，
 *     若本迁移未先行，PostgreSQL 会报「没有匹配的唯一索引」。
 */
return new class extends Migration {
    public function up(): void
    {
        $this->rebuildUnique(
            table: 'v2_stat_user',
            oldUniqueName: 'server_rate_user_id_record_at',
            oldColumns: ['server_rate', 'user_id', 'record_at'],
            newColumns: ['server_rate', 'user_id', 'record_at', 'record_type'],
            newUniqueName: 'server_rate_user_id_record_at_record_type'
        );

        $this->rebuildUnique(
            table: 'v2_stat_server',
            oldUniqueName: 'server_id_server_type_record_at',
            oldColumns: ['server_id', 'server_type', 'record_at'],
            newColumns: ['server_id', 'server_type', 'record_at', 'record_type'],
            newUniqueName: 'server_id_server_type_record_at_record_type'
        );
    }

    public function down(): void
    {
        // 回滚前必须确认「日/月统计是否已合并成同一行」：若已合并，恢复旧键会违反唯一约束，
        // 此时明确拒绝回滚，避免静默丢数据。
        $this->assertNoDayMonthCollisions('v2_stat_user', ['server_rate', 'user_id', 'record_at']);
        $this->assertNoDayMonthCollisions('v2_stat_server', ['server_id', 'server_type', 'record_at']);

        $this->rebuildUnique(
            table: 'v2_stat_user',
            oldUniqueName: 'server_rate_user_id_record_at_record_type',
            oldColumns: ['server_rate', 'user_id', 'record_at', 'record_type'],
            newColumns: ['server_rate', 'user_id', 'record_at'],
            newUniqueName: 'server_rate_user_id_record_at'
        );

        $this->rebuildUnique(
            table: 'v2_stat_server',
            oldUniqueName: 'server_id_server_type_record_at_record_type',
            oldColumns: ['server_id', 'server_type', 'record_at', 'record_type'],
            newColumns: ['server_id', 'server_type', 'record_at'],
            newUniqueName: 'server_id_server_type_record_at'
        );
    }

    /**
     * 删除旧唯一索引并重建为包含 record_type 的新唯一索引。
     *
     * @param string $table 表名
     * @param string $oldUniqueName 旧唯一索引名
     * @param array<int, string> $oldColumns 旧唯一键列
     * @param array<int, string> $newColumns 新唯一键列
     * @param string $newUniqueName 新唯一索引名
     */
    private function rebuildUnique(string $table, string $oldUniqueName, array $oldColumns, array $newColumns, string $newUniqueName): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            // PostgreSQL：Laravel 的 $table->unique() 生成的是 UNIQUE CONSTRAINT（contype='u'），
            // 而非独立索引，因此必须用 ALTER TABLE ... DROP CONSTRAINT / ADD CONSTRAINT 操作，
            // 不能用 DROP INDEX（会报 "constraint ... requires it"）。
            // 注意：ADD CONSTRAINT 无法 CONCURRENTLY，会短暂锁表；统计表行数可控，可接受。
            $this->dropPgConstraint($table, $oldUniqueName);
            $this->addPgUniqueConstraint($table, $newUniqueName, $newColumns);
            return;
        }

        // MySQL / SQLite / SQL Server：走 Schema 迁移（新键是旧键超集，旧库无冲突，创建安全）。
        Schema::table($table, function (Blueprint $table) use ($oldUniqueName, $oldColumns, $newColumns, $newUniqueName) {
            $table->dropUnique($oldColumns, $oldUniqueName);
            $table->unique($newColumns, $newUniqueName);
        });
    }

    /**
     * 删除 PostgreSQL 上的唯一约束（若存在）。幂等：约束不存在时静默跳过。
     */
    private function dropPgConstraint(string $table, string $constraintName): void
    {
        $exists = DB::selectOne(
            'SELECT 1 FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass',
            [$constraintName, $table]
        );

        if ($exists) {
            DB::statement('ALTER TABLE "' . $table . '" DROP CONSTRAINT "' . $constraintName . '"');
        }
    }

    /**
     * 在 PostgreSQL 上添加唯一约束。幂等：约束已存在时静默跳过。
     *
     * @param array<int, string> $columns
     */
    private function addPgUniqueConstraint(string $table, string $constraintName, array $columns): void
    {
        $exists = DB::selectOne(
            'SELECT 1 FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass',
            [$constraintName, $table]
        );

        if ($exists) {
            return;
        }

        $columnList = implode(', ', array_map(fn ($c) => '"' . $c . '"', $columns));
        DB::statement(
            'ALTER TABLE "' . $table . '" ADD CONSTRAINT "' . $constraintName . '" UNIQUE (' . $columnList . ')'
        );
    }

    /**
     * 检查指定列集合是否已存在「日/月统计」合并行（即去掉 record_type 后出现重复键）。
     *
     * @param string $table 表名
     * @param array<int, string> $columns 不含 record_type 的唯一键列
     */
    private function assertNoDayMonthCollisions(string $table, array $columns): void
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        $columnList = implode(', ', array_map(fn ($c) => '"' . $c . '"', $columns));
        $hasCollision = DB::table($table)
            ->selectRaw('1')
            ->groupByRaw($columnList)
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasCollision) {
            throw new RuntimeException(
                "Cannot roll back the {$table} unique key: day/month statistics have already merged into the same row."
            );
        }
    }
};
