<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Makes a table append-only at the DATABASE level (UPDATE and DELETE are rejected), so clinical history
 * cannot be rewritten even by code that bypasses the application layer. Works on MySQL and SQLite.
 */
final class AppendOnly
{
    public static function protect(string $table, bool $blockUpdate = true): void
    {
        $driver = DB::getDriverName();
        $ops = $blockUpdate ? ['update', 'delete'] : ['delete'];

        foreach ($ops as $op) {
            $name = "{$table}_no_{$op}";
            if ($driver === 'mysql') {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE ".strtoupper($op)." ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} is append-only'");
            } elseif ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE ".strtoupper($op)." ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} is append-only'); END");
            }
        }
    }

    public static function unprotect(string $table): void
    {
        foreach (['update', 'delete'] as $op) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_{$op}");
        }
    }
}
