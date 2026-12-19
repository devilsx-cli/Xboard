<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class TrafficStatWriter
{
    /**
     * Called inside the reporting transaction. A duplicate primary key is not
     * evidence that the row belongs to this user/server, rate and period.
     */
    public static function increment(string $table, array $key, int $u, int $d, ?bool $exists = null): void
    {
        $row = DB::table($table)->where($key);
        $now = time();
        // User jobs supply this hint in bulk. Server jobs have one key per report.
        $exists ??= $row->exists();
        if ($exists && self::incrementExisting($row, $u, $d, $now)) {
            return;
        }

        $values = $key + ['u' => $u, 'd' => $d, 'created_at' => $now, 'updated_at' => $now];
        try {
            // A failed insert on PostgreSQL needs a savepoint before retrying.
            if (DB::getDriverName() === 'pgsql') {
                DB::transaction(fn () => $row->insert($values));
            } else {
                $row->insert($values);
            }
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent first report may have created the exact same row.
            // Never redirect an exhausted AUTO_INCREMENT to an unrelated row.
            if (!self::incrementExisting($row, $u, $d, $now)) {
                throw $e;
            }
        }
    }

    private static function incrementExisting(Builder $row, int $u, int $d, int $now): bool
    {
        if ($row->incrementEach(['u' => $u, 'd' => $d], ['updated_at' => $now]) > 0) {
            return true;
        }

        // A zero-rate report in the same second can match without changing a byte.
        return $u === 0 && $d === 0 && (clone $row)->lockForUpdate()->first(['id']) !== null;
    }
}
