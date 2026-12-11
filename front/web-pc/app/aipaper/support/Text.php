<?php

declare(strict_types=1);

namespace app\aipaper\support;

/**
 * UTF-8 stored as Latin-1 bytes then re-encoded to UTF-8 (e.g. 毕设 → æ¯•è®¾).
 */
final class Text
{
    public static function repairUtf8Mojibake(string $s): string
    {
        if ($s === '') {
            return $s;
        }
        if (!preg_match('/[\x{C2}-\x{DF}][\x{80}-\x{BF}]/u', $s)) {
            return $s;
        }
        $raw = mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return $s;
        }
        if (preg_match('/\p{Han}/u', $raw) || mb_strlen($raw, 'UTF-8') < mb_strlen($s, 'UTF-8')) {
            return $raw;
        }

        return $s;
    }
}