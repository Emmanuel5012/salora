<?php

namespace App\Support\Database;

/**
 * For records that are written once and never changed: their time is set here, from the application's clock. Left to the column's default it would be the
 * database server's, which can stand in another time zone than every other time on the same record.
 *
 * The column is `created_at` unless the model names another in `STAMPED`.
 */
trait StampsCreation
{
    protected static function bootStampsCreation(): void
    {
        static::creating(function ($record) {
            $column = defined(static::class.'::STAMPED') ? constant(static::class.'::STAMPED') : 'created_at';
            if ($record->getAttribute($column) === null) {
                $record->setAttribute($column, $record->freshTimestampString());
            }
        });
    }
}
