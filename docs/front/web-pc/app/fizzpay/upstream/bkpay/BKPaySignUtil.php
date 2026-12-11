<?php

declare(strict_types=1);

namespace app\fizzpay\upstream\bkpay;

final class BKPaySignUtil
{
    /**
     * @param array<string, mixed> $params
     */
    public static function sign(array $params, string $secretKey): string
    {
        $parts = [];
        foreach ($params as $k => $v) {
            if ($k === 'sign' || $v === null || (string) $v === '') {
                continue;
            }
            $parts[] = $k . '=' . $v . '&';
        }
        usort($parts, static fn (string $a, string $b): int => strcasecmp($a, $b));
        $stringSignTemp = implode('', $parts) . 'key=' . trim($secretKey);

        return strtoupper(md5($stringSignTemp));
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function verify(array $params, string $secretKey): bool
    {
        $received = (string) ($params['sign'] ?? '');
        if ($received === '') {
            return false;
        }

        return strcasecmp(self::sign($params, $secretKey), $received) === 0;
    }
}