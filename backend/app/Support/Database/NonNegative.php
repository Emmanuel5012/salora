<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Database-level guard that a numeric column can never go below zero (e.g. stock balances), so even code that
 * bypasses the application's atomic "decrement only if enough" update cannot oversell stock.
 */
final class NonNegative
{
    public static function protect(string $table, string $column): void
    {
        $driver = DB::getDriverName();
        foreach (['insert' => 'INSERT', 'update' => 'UPDATE'] as $key => $op) {
            $name = "{$table}_{$column}_nonneg_{$key}";
            if ($driver === 'mysql') {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$op} ON {$table} FOR EACH ROW BEGIN IF NEW.{$column} < 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table}.{$column} cannot be negative'; END IF; END");
            } elseif ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$op} ON {$table} WHEN NEW.{$column} < 0 BEGIN SELECT RAISE(ABORT, '{$table}.{$column} cannot be negative'); END");
            }
        }
    }

    public static function unprotect(string $table, string $column): void
    {
        foreach (['insert', 'update'] as $key) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_{$column}_nonneg_{$key}");
        }
    }
}
