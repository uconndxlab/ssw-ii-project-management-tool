<?php

namespace App\Support;

use Illuminate\Database\Query\Expression;

/**
 * Text sorts that ignore capitalization, so "alpha" lands before "Beta" (Postgres compares raw bytes here).
 */
class TextSort
{
    /**
     * @param  literal-string  $column
     * @return Expression<literal-string&non-falsy-string>
     */
    public static function lower(string $column): Expression
    {
        return new Expression('LOWER('.$column.')');
    }
}
