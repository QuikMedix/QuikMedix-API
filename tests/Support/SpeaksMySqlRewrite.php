<?php

namespace Tests\Support;

/**
 * The MySQL spellings SQLite cannot parse, rewritten into ones it can.
 */
class SpeaksMySqlRewrite
{
    public static function query(string $query): string
    {
        // GROUP_CONCAT(DISTINCT x SEPARATOR ';') has no direct form: the values are joined with commas, which are then replaced.
        $query = preg_replace('/GROUP_CONCAT\(\s*DISTINCT\s*((?:[^()]|\((?:[^()]|\([^()]*\))*\))*?)\s+SEPARATOR\s+(\'[^\']*\'|"[^"]*")\s*\)/i', "REPLACE(GROUP_CONCAT(DISTINCT $1), ',', $2)", $query);

        return preg_replace([
            // GROUP_CONCAT(x SEPARATOR ',') is GROUP_CONCAT(x, ',').
            '/GROUP_CONCAT\(\s*((?:[^()]|\([^()]*\))*?)\s+SEPARATOR\s+(\'[^\']*\'|"[^"]*")\s*\)/i',
            // INTERVAL 7 DAY becomes the text '7 DAY' for the stand-in date functions.
            '/INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)/i',
            // TIMESTAMPDIFF(MINUTE, a, b) takes its unit as a bare word.
            '/TIMESTAMPDIFF\(\s*(SECOND|MINUTE|HOUR|DAY)\s*,/i',
            // COUNT(DISTINCT a, b) counts pairs.
            '/count\(\s*distinct\s+([^,()]+),\s*([^,()]+)\)/i',
        ], ['GROUP_CONCAT($1, $2)', "'$1 $2'", "TIMESTAMPDIFF('$1',", "count(distinct $1 || '|' || $2)"], $query);
    }
}
