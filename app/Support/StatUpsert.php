<?php

namespace App\Support;

use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * 统计表的批量 upsert 工具。
 *
 * 背景：统计 Job 原先每行一条 UPSERT，在 PostgreSQL 下每条语句独立提交，
 * 产生大量 WAL 与 fsync。本工具把「多行累加写入」收敛为一次框架原生多行
 * upsert()，并按驱动生成正确的累加表达式：
 *   - PostgreSQL / SQLite：u = u + "excluded"."u"
 *   - MySQL：u = u + VALUES(u)
 *
 * 约定：
 *   - $values 为「待插入的行」数组，每行须含全部唯一键列与 u/d 等累加列；
 *   - $uniqueBy 为唯一键列名数组，用于 upsert 的冲突目标；
 *   - $incrementColumns 为需要「累加」的列（默认 u/d），其余列按「覆盖」处理。
 */
class StatUpsert
{
    /**
     * 批量 upsert，按驱动生成累加表达式。
     *
     * @param string $table 表名
     * @param array<int, array<string, mixed>> $values 待写入行（含唯一键列）
     * @param array<int, string> $uniqueBy 唯一键列名
     * @param array<int, string> $incrementColumns 需要累加的列，默认 ['u', 'd']
     * @return int 受影响行数
     */
    public static function batch(string $table, array $values, array $uniqueBy, array $incrementColumns = ['u', 'd']): int
    {
        if ($values === []) {
            return 0;
        }

        $driver = DB::getDriverName();

        $update = [];
        foreach ($incrementColumns as $column) {
            $update[$column] = new Expression(self::incrementExpression($driver, $column, $table));
        }
        // updated_at 统一覆盖为最新时间戳，保证累加后时间戳一致
        if (array_key_exists('updated_at', $values[0])) {
            $update['updated_at'] = $values[0]['updated_at'];
        }

        return DB::table($table)->upsert($values, $uniqueBy, $update);
    }

    /**
     * 在内存中按键列合并重复行（把相同唯一键的行累加为一行）。
     *
     * 多行 upsert 要求同一批内不能有重复的唯一键，否则 PostgreSQL 会报
     * 「ON CONFLICT DO UPDATE command cannot affect row a second time」。
     * 调用方传入的数据可能在业务上已去重，但为稳妥起见，写入前统一在此合并。
     *
     * @param array<int, array<string, mixed>> $values 待写入行
     * @param array<int, string> $uniqueBy 唯一键列名
     * @param array<int, string> $incrementColumns 需要累加的列
     * @return array<int, array<string, mixed>> 合并后的行
     */
    public static function dedupe(array $values, array $uniqueBy, array $incrementColumns = ['u', 'd']): array
    {
        $merged = [];
        foreach ($values as $row) {
            $keyParts = [];
            foreach ($uniqueBy as $column) {
                $keyParts[] = $column . '=' . (string) $row[$column];
            }
            $key = implode('|', $keyParts);

            if (!isset($merged[$key])) {
                $merged[$key] = $row;
                continue;
            }

            foreach ($incrementColumns as $column) {
                if (array_key_exists($column, $row)) {
                    $merged[$key][$column] = ($merged[$key][$column] ?? 0) + $row[$column];
                }
            }
            // 后写行的时间戳更新为最新
            if (array_key_exists('updated_at', $row)) {
                $merged[$key]['updated_at'] = $row['updated_at'];
            }
        }

        return array_values($merged);
    }

    /**
     * 生成「列累加」表达式片段。
     *
     * PostgreSQL 18 起，ON CONFLICT DO UPDATE 的 SET 表达式里**裸列名会产生歧义**
     * （目标表与 excluded 同时对 u/d 可见），必须显式限定：
     *   ERROR: column reference "u" is ambiguous
     * 因此 pgsql 走 "表名"."列" + "excluded"."列"；SQLite / MySQL 保持原写法。
     */
    protected static function incrementExpression(string $driver, string $column, string $table): string
    {
        return match ($driver) {
            'mysql', 'mariadb' => "{$column} + VALUES({$column})",
            'pgsql' => self::quoteIdentifier($table) . '.' . self::quoteIdentifier($column)
                . ' + "excluded".' . self::quoteIdentifier($column),
            default => "{$column} + \"excluded\".\"{$column}\"",
        };
    }

    /**
     * 安全添加双引号（兼容带特殊字符的标识符）。
     */
    protected static function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
