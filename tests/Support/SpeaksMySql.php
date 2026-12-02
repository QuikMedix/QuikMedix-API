<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;

/**
 * Lets the pages written in MySQL's dialect run on the tests' SQLite database: the few
 * MySQL-only spellings are rewritten as each query is run, and MySQL's functions are stood in
 * for. It checks the PHP around the queries and the pages they feed, not MySQL itself.
 */
trait SpeaksMySql
{
    /** Call before the first query of a test, so the connection is made with the rewriting. */
    protected function speakMySql(): void
    {
        Connection::resolverFor('sqlite', fn ($pdo, $database, $prefix, $config) => new class($pdo, $database, $prefix, $config) extends SQLiteConnection
        {
            protected function run($query, $bindings, \Closure $callback)
            {
                return parent::run(SpeaksMySqlRewrite::query($query), $bindings, $callback);
            }
        });
        DB::purge();
        $pdo = DB::connection()->getPdo();
        $now = fn (): string => now()->toDateTimeString();
        foreach ([
            'now' => [$now, 0], 'curdate' => [fn (): string => today()->toDateString(), 0], 'curtime' => [fn (): string => now()->toTimeString(), 0],
            'concat' => [fn (...$parts): string => implode('', $parts), -1],
            'if' => [fn ($test, $yes, $no) => $test ? $yes : $no, 3],
            'year' => [fn ($value): int => (int) substr((string) $value, 0, 4), 1], 'month' => [fn ($value): int => (int) substr((string) $value, 5, 2), 1],
            'datediff' => [fn ($a, $b): int => (int) floor((strtotime((string) $a) - strtotime((string) $b)) / 86400), 2],
            'timestampdiff' => [fn ($unit, $a, $b): int => (int) floor((strtotime((string) $b) - strtotime((string) $a)) / (['SECOND' => 1, 'MINUTE' => 60, 'HOUR' => 3600, 'DAY' => 86400][strtoupper((string) $unit)] ?? 1)), 3],
            'date_format' => [fn ($value, $format) => $value, 2],
            'date_sub' => [fn ($value, $interval): string => date('Y-m-d H:i:s', strtotime((string) $value.' -'.$interval)), 2],
            'date_add' => [fn ($value, $interval): string => date('Y-m-d H:i:s', strtotime((string) $value.' +'.$interval)), 2],
            'st_astext' => [fn ($value) => $value, 1], 'st_contains' => [fn (): int => 0, 2], 'point' => [fn (): string => '', 2], 'st_geomfromtext' => [fn ($value) => $value, 1],
            'unix_timestamp' => [fn ($value = null): int => $value === null ? now()->timestamp : (int) strtotime((string) $value), -1],
            'find_in_set' => [fn ($needle, $list): int => (int) array_search((string) $needle, explode(',', (string) $list), true) + (in_array((string) $needle, explode(',', (string) $list), true) ? 1 : 0), 2],
        ] as $name => [$function, $arguments]) {
            $pdo->sqliteCreateFunction($name, $function, $arguments);
        }
    }

    /** Call when the test ends, so later tests get the plain connection back. */
    protected function stopSpeakingMySql(): void
    {
        Connection::resolverFor('sqlite', fn ($pdo, $database, $prefix, $config) => new SQLiteConnection($pdo, $database, $prefix, $config));
    }
}
