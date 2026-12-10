<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class OrderRef
{
    public const ACTION_PI = 'PI';
    public const ACTION_PO = 'PO';
    public const ACTION_RF = 'RF';

    public static function newBody(): string
    {
        return strtoupper(bin2hex(random_bytes(9)));
    }

    public static function platformTradeNo(string $action, string $body = ''): string
    {
        $action = strtoupper(trim($action));
        $body = strtoupper(trim($body !== '' ? $body : self::newBody()));

        return 'FPIN-' . $action . '-' . $body;
    }

    public static function channelRequestNo(string $action, string $body = ''): string
    {
        $action = strtoupper(trim($action));
        $body = strtoupper(trim($body !== '' ? $body : self::newBody()));

        return 'FPOUT-' . $action . '-' . $body;
    }

    /** @return array{0:string,1:string,2:string} platform, channelRequest, body */
    public static function newPayinRefs(): array
    {
        $body = self::newBody();

        return [self::platformTradeNo(self::ACTION_PI, $body), self::channelRequestNo(self::ACTION_PI, $body), $body];
    }

    public static function normalizePlatformTradeNo(string $id): string
    {
        $id = strtoupper(trim($id));
        if (preg_match('/^(?:FPIN-)?(PI|PO|RF)-([A-F0-9]{18})$/D', $id, $m)) {
            return 'FPIN-' . $m[1] . '-' . $m[2];
        }

        return $id;
    }

    public static function legacyPlatformTradeNo(string $canonical): string
    {
        $canonical = self::normalizePlatformTradeNo($canonical);
        if (preg_match('/^FPIN-(PI|PO|RF)-([A-F0-9]{18})$/D', $canonical, $m)) {
            return $m[1] . '-' . $m[2];
        }

        return '';
    }

    /** @return array{0:string,1:string} canonical, legacy */
    public static function platformTradePair(string $input): array
    {
        $canonical = self::normalizePlatformTradeNo($input);
        $legacy = self::legacyPlatformTradeNo($canonical);
        if ($legacy === '' || $legacy === $canonical) {
            $legacy = $canonical;
        }

        return [$canonical, $legacy];
    }

    public static function sandboxChannelReceiptNo(string $body): string
    {
        $body = strtoupper(trim($body !== '' ? $body : self::newBody()));

        return 'SANDBOX-RCPT-' . $body;
    }

    public static function refBodyFromPlatformTrade(string $platformTrade): string
    {
        $platformTrade = self::normalizePlatformTradeNo($platformTrade);
        if (preg_match('/^FPIN-(PI|PO|RF)-([A-F0-9]{18})$/D', $platformTrade, $m)) {
            return $m[2];
        }

        return '';
    }
}