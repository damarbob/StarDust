<?php

namespace StarDust\Database;

use CodeIgniter\Database\BaseConnection;

/**
 * Puts a caller's string into SQL text that StarDust writes itself.
 *
 * CodeIgniter before 4.7 replaces a `:key:` placeholder anywhere in a query,
 * inside quotes too, with the value bound to that key. The methods for queries
 * that carry bound values therefore never let a caller's text form one.
 *
 * @internal
 */
final class SqlEscape
{
    /**
     * A string literal, for a query that may also carry bound values.
     */
    public static function literal(BaseConnection $db, string $value): string
    {
        return self::splitColons("'" . $db->escapeString($value) . "'");
    }

    /**
     * The pattern part of `LIKE`, matching the value anywhere and taking `%` and `_` in it literally.
     */
    public static function likeContains(BaseConnection $db, string $value): string
    {
        return self::splitColons("'%" . $db->escapeLikeString($value) . "%'")
            . sprintf($db->likeEscapeStr, $db->likeEscapeChar);
    }

    /**
     * A quoted column or index name. Any character is allowed inside it.
     */
    public static function identifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * A quoted column name for a query that may also carry bound values.
     *
     * A name cannot be split the way a literal can, so one that could hold a placeholder is refused.
     *
     * @throws \InvalidArgumentException
     */
    public static function column(string $name): string
    {
        if (substr_count($name, ':') > 1 || str_contains($name, "\0")) {
            throw new \InvalidArgumentException(lang('StarDust.unsupportedColumnName'));
        }

        return self::identifier($name);
    }

    /**
     * Adjacent literals are joined by MySQL and MariaDB, so `'a:' 'b'` is `a:b`.
     */
    private static function splitColons(string $literal): string
    {
        return str_replace(':', ":' '", $literal);
    }
}
