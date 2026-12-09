<?php

namespace App\Support;

use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Support\Facades\DB;

/** Atomic, bounded user traffic updates. */
final class TrafficBatch
{
    private const CHUNK_SIZE = 100;

    public static function incrementUsage(array $traffic, int|float|string $rate): void
    {
        $multiply = self::byteMultiplier($rate);
        $increments = [];

        foreach ($traffic as $userId => [$upload, $download]) {
            $increments[(int) $userId] = [$multiply($upload), $multiply($download)];
        }

        $now = time();
        self::increment((new User())->getTable(), $increments, [
            't' => $now,
            'updated_at' => $now,
        ]);
    }

    private static function byteMultiplier(int|float|string $rate): Closure
    {
        if (DB::getDriverName() !== 'pgsql') {
            return static fn ($bytes) => $bytes * $rate;
        }

        $decimalRate = BigDecimal::of(is_float($rate) ? json_encode($rate, JSON_THROW_ON_ERROR) : $rate);
        if ($decimalRate->isEqualTo(1)) {
            return static fn ($bytes) => $bytes;
        }

        return static function ($bytes) use ($decimalRate): int {
            $decimalBytes = is_float($bytes) ? json_encode($bytes, JSON_THROW_ON_ERROR) : $bytes;

            return $decimalRate
                ->multipliedBy($decimalBytes)
                ->toScale(0, RoundingMode::HalfUp)
                ->toInt();
        };
    }

    private static function increment(string $table, array $increments, array $touch): void
    {
        if ($increments === []) {
            return;
        }

        ksort($increments, SORT_NUMERIC);
        $grammar = DB::connection()->getQueryGrammar();
        $idColumn = $grammar->wrap('id');
        $zero = DB::getDriverName() === 'pgsql' ? 'CAST(0 AS BIGINT)' : '0';

        foreach (array_chunk($increments, self::CHUNK_SIZE, true) as $chunk) {
            $sets = [];
            $bindings = [];

            foreach (['u', 'd'] as $offset => $column) {
                $wrappedColumn = $grammar->wrap($column);
                $case = "{$wrappedColumn} = {$wrappedColumn} + CASE {$idColumn}";

                foreach ($chunk as $userId => $values) {
                    $case .= ' WHEN ? THEN ?';
                    array_push($bindings, (int) $userId, $values[$offset]);
                }

                $sets[] = $case . " ELSE {$zero} END";
            }

            foreach ($touch as $column => $value) {
                $sets[] = $grammar->wrap($column) . ' = ?';
                $bindings[] = $value;
            }

            $idPlaceholders = implode(',', array_fill(0, count($chunk), '?'));
            array_push($bindings, ...array_map('intval', array_keys($chunk)));

            DB::update(
                'UPDATE ' . $grammar->wrapTable($table) . ' SET ' . implode(', ', $sets)
                . " WHERE {$idColumn} IN ({$idPlaceholders})",
                $bindings
            );
        }
    }
}
