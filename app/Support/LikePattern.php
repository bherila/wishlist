<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Literal text inside a SQL LIKE pattern, the same on SQLite and MariaDB.
 *
 * SQLite has no default escape character, so `_` and `%` in user input would act as wildcards
 * unless the pattern names one; and a backslash escape would have to be written differently in
 * MariaDB string literals, where it is itself an escape. `!` reads the same in every dialect.
 */
final class LikePattern
{
    public const ESCAPE = '!';

    /** Make `%`, `_` and the escape character match themselves. */
    public static function escape(string $value): string
    {
        return strtr($value, [
            self::ESCAPE => self::ESCAPE.self::ESCAPE,
            '%' => self::ESCAPE.'%',
            '_' => self::ESCAPE.'_',
        ]);
    }

    /**
     * `<expression> like ? escape '!'`, for whereRaw with one escaped binding.
     *
     * @param  literal-string  $expression
     * @return literal-string
     */
    public static function clause(string $expression): string
    {
        return $expression." like ? escape '".self::ESCAPE."'";
    }
}
