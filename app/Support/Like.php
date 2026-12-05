<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * A search term made safe for LIKE: "%" and "_" typed by a person match themselves, not "anything".
 * SQL Server (production) has no escape character by default, so it uses brackets; the others a backslash.
 */
final class Like
{
    public static function escape(string $term): string
    {
        return self::escapeFor(DB::connection()->getDriverName(), $term);
    }

    public static function escapeFor(string $driver, string $term): string
    {
        return $driver === 'sqlsrv'
            ? str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $term)
            : addcslashes($term, '%_\\');
    }

    public static function contains(string $term): string
    {
        return '%'.self::escape($term).'%';
    }
}
