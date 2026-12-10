<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 为 v2_user.token 建立唯一索引，修复订阅接口认证的 Seq Scan。
 *
 * 背景（A4）：
 *   - 客户真实 API 入口是订阅接口，认证在 app/Http/Middleware/Client.php 里执行
 *     `User::where('token', $token)->first()`，而 v2_user.token 上没有任何索引。
 *   - 线上 EXPLAIN ANALYZE 实测：Seq Scan，Rows Removed by Filter 18294，Execution 20.55 ms。
 *     每次订阅请求都要全表扫描一次，是订阅链路上最确定的性能损耗点。
 *   - token 是 character(32) NOT NULL，业务上由系统生成且必须全局唯一（用于按 token 反查用户），
 *     因此这里直接建 UNIQUE 索引：既获得等值查找的 Index Scan，也顺手把「token 重复」变成硬约束。
 *   - v2_user 万级行，普通 CREATE UNIQUE INDEX 的锁表时间可忽略；不能用 CONCURRENTLY ——
 *     Laravel migration 默认在事务内执行，而 CONCURRENTLY 不能在事务块里跑（SQLSTATE 25001）。
 *
 * 注意：建唯一索引前先做重复值预检，存在重复 token 时直接失败并给出可操作的错误信息，
 * 避免未来从 MySQL 重新导入数据时，错误只表现为一句无上下文的 "could not create unique index"。
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_user')) {
            return;
        }

        // 幂等：索引已存在时直接跳过（不要在已建索引的库上重复做全表重复扫描）
        if ($this->hasTokenUniqueIndex()) {
            return;
        }

        // 建唯一索引前预检重复值：有重复则明确报错，不静默继续
        $this->assertNoDuplicateTokens();

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            // PostgreSQL：token 为 bpchar，其等值比较忽略尾部空格，与唯一索引的语义一致。
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS v2_user_token_unique ON "v2_user" ("token")');
        } else {
            // MySQL / SQLite / SQL Server：走 Schema 迁移
            Schema::table('v2_user', function (Blueprint $table) {
                $table->unique(['token'], 'v2_user_token_unique');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_user')) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS v2_user_token_unique');
        } else {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->dropUnique(['token'], 'v2_user_token_unique');
            });
        }
    }

    /**
     * 判断 token 上的唯一索引是否已存在。幂等判断用。
     */
    private function hasTokenUniqueIndex(): bool
    {
        if (DB::getDriverName() === 'pgsql') {
            // 按「表 + 单列 token + 唯一」判断，避免索引改名后重复创建同一份约束
            return (bool) DB::selectOne(
                "SELECT 1
                   FROM pg_index i
                   JOIN pg_class c ON c.oid = i.indexrelid
                   JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
                  WHERE i.indrelid = 'v2_user'::regclass
                    AND i.indisunique
                    AND i.indnatts = 1
                    AND a.attname = 'token'"
            );
        }

        return Schema::hasIndex('v2_user', 'v2_user_token_unique');
    }

    /**
     * 统计 token 重复的行数，有重复则抛出异常。
     *
     * 用 GROUP BY token 而非 COUNT(DISTINCT token)：前者与唯一索引的判定口径完全一致，
     * 且能直接给出「多少个 token 出现了重复」这一可操作的信息。
     */
    private function assertNoDuplicateTokens(): void
    {
        // 列名交给查询构造器加引号，避免 MySQL（双引号是字符串字面量）/PG（双引号是标识符）的口径差异
        $duplicates = DB::table('v2_user')
            ->select('token')
            ->selectRaw('COUNT(*) AS repeats')
            ->groupBy('token')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isEmpty()) {
            return;
        }

        $affectedRows = $duplicates->sum('repeats');
        $sample = $duplicates->take(5)->map(fn ($row) => trim((string) $row->token) . '(x' . $row->repeats . ')')->implode(', ');

        throw new RuntimeException(
            "Cannot create unique index v2_user_token_unique: found {$duplicates->count()} duplicated token(s) "
            . "covering {$affectedRows} rows in v2_user (e.g. {$sample}). "
            . "存在 {$duplicates->count()} 个重复 token（共 {$affectedRows} 行），需先人工去重后再执行本迁移。"
        );
    }
};
