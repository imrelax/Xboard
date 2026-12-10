<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 删除 v2_user 上「对读无用、对写有害」的 6 列复合索引，并按需替换为 group_id 索引。
 *
 * 背景（A1）：
 *   - 旧复合索引 `(u, d, expired_at, group_id, banned, transfer_enable)` 的前导列是 u/d（高基数、每 60s 批量更新），
 *     任何查询都无法 sargable 使用它（真实谓词是 `u + d < transfer_enable` 这种表达式比较），
 *     却让每次流量上报都在索引里「删旧 + 插新」，是流量链路最大的写放大来源。
 *   - 删除前按「先建后删」顺序：先建 (group_id) 索引并验证，再删旧索引，避免节点同步查询退化为顺序扫描。
 *
 * 注意：本迁移依赖线上 schema 已核对（索引名与列序），执行前建议先跑：
 *   SELECT indexname FROM pg_indexes WHERE tablename = 'v2_user';
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_user')) {
            return;
        }

        $driver = DB::getDriverName();

        // ① 先建 group_id 索引（按驱动分支）
        if ($driver === 'pgsql') {
            // PG：部分索引 WHERE banned = false，覆盖「可用用户按组过滤」的常见形态。
            // 注意：banned 是 boolean，PG 下必须写 false，不能用 0（boolean = integer 无操作符）。
            DB::statement(
                'CREATE INDEX IF NOT EXISTS v2_user_group_id_index ON "v2_user" ("group_id") WHERE "banned" = false'
            );
        } else {
            // MySQL 无部分索引，退化为 (group_id, banned) 复合索引
            Schema::table('v2_user', function (Blueprint $table) {
                $table->index(['group_id', 'banned'], 'v2_user_group_id_index');
            });
        }

        // ② 再删旧的 6 列复合索引
        // 注意：不能用 DROP INDEX CONCURRENTLY —— Laravel migration 默认在事务内执行，
        // 而 CONCURRENTLY 不能在事务块里跑（SQLSTATE 25001）。v2_user 万级行，普通 DROP INDEX 锁表时间可忽略。
        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS v2_user_u_d_expired_at_group_id_banned_transfer_enable_index');
        } else {
            Schema::table('v2_user', function (Blueprint $table) {
                $columns = ['u', 'd', 'expired_at', 'group_id', 'banned', 'transfer_enable'];
                $table->dropIndex($columns, 'v2_user_u_d_expired_at_group_id_banned_transfer_enable_index');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_user')) {
            return;
        }

        $driver = DB::getDriverName();

        // 重建旧复合索引
        if ($driver === 'pgsql') {
            DB::statement(
                'CREATE INDEX IF NOT EXISTS v2_user_u_d_expired_at_group_id_banned_transfer_enable_index ' .
                'ON "v2_user" ("u", "d", "expired_at", "group_id", "banned", "transfer_enable")'
            );
        } else {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->index(
                    ['u', 'd', 'expired_at', 'group_id', 'banned', 'transfer_enable'],
                    'v2_user_u_d_expired_at_group_id_banned_transfer_enable_index'
                );
            });
        }

        // 删除替换索引
        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS v2_user_group_id_index');
        } else {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->dropIndex(['group_id', 'banned'], 'v2_user_group_id_index');
            });
        }
    }

};
