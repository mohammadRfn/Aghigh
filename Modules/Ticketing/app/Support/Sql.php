<?php

declare(strict_types=1);

namespace Modules\Ticketing\Support;

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class Sql
{
    /**
     * Statement with RETURNING, always on the write connection.
     *
     * @param  array<int, mixed>  $bindings
     */
    public static function returning(string $sql, array $bindings): ?object
    {
        $row = DB::connection()->selectOne($sql, $bindings, false);

        return is_object($row) ? $row : null;
    }

    public static function isUniqueViolation(Throwable $error): bool
    {
        if ($error instanceof UniqueConstraintViolationException) {
            return true;
        }

        return $error instanceof QueryException && (string) ($error->errorInfo[0] ?? $error->getCode()) === '23505';
    }

    /** Escapes % _ and \ so user text is matched literally by LIKE ... ESCAPE '\'. */
    public static function escapeLike(string $text): string
    {
        return addcslashes($text, '%_\\');
    }
}
