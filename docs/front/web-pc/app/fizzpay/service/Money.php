<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class Money
{
    /** @var array<string, string> ISO 法币展示符号 */
    public const FIAT_SYMBOLS = ['BRL' => 'R$', 'CNY' => '¥', 'USD' => 'US$', 'EUR' => '€', 'GBP' => '£', 'HKD' => 'HK$', 'JPY' => '¥', 'SGD' => 'S$', 'AUD' => 'A$', 'MXN' => 'MX$'];

    /** @var array<string, string> 链上资产（非 ISO 4217，单独配置） */
    public const CRYPTO_SYMBOLS = [
        'USDT' => 'USDT',
        'USDC' => 'USDC',
        'BTC' => 'BTC',
        'ETH' => 'ETH',
        'TRX' => 'TRX',
        'MATIC' => 'MATIC',
        'DOGE' => 'DOGE',
    ];

    public const SYMBOLS = self::FIAT_SYMBOLS + self::CRYPTO_SYMBOLS;

    /** 账户概览币种展示顺序（其余有余额的币种排在后面） */
    public const ACCOUNT_OVERVIEW_CURRENCIES = ['USDT', 'USD', 'CNY', 'BRL'];

    /** @param list<string> $balanceKeys */
    public static function accountOverviewCurrencies(array $balanceKeys): array
    {
        $ordered = [];
        foreach (self::ACCOUNT_OVERVIEW_CURRENCIES as $code) {
            if (in_array($code, $balanceKeys, true)) {
                $ordered[] = $code;
            }
        }
        foreach ($balanceKeys as $code) {
            if (!in_array($code, self::ACCOUNT_OVERVIEW_CURRENCIES, true)) {
                $ordered[] = $code;
            }
        }

        return $ordered;
    }

    /** @return array<string, string> */
    public static function currencyLabels(array $symbols): array
    {
        $labels = [];
        foreach ($symbols as $code => $symbol) {
            $labels[$code] = $code . ' · ' . $symbol;
        }

        return $labels;
    }

    public static function currency(mixed $value): string
    {
        Team::check(is_string($value) && isset(self::SYMBOLS[$value]), '请选择支持的币种');
        return $value;
    }

    public static function parse(mixed $value, string $currency): int
    {
        $precision = self::minorUnitScale($currency);
        $pattern = $precision ? '/^([0-9]{1,12})(?:\.([0-9]{1,2}))?$/D' : '/^([0-9]{1,12})$/D';
        Team::check(is_string($value) && preg_match($pattern, trim($value), $parts) === 1, '请输入符合币种精度的金额');
        $amount = (int) $parts[1] * (10 ** $precision) + (int) str_pad($parts[2] ?? '', $precision, '0');
        Team::check($amount > 0, '金额必须大于零');
        return $amount;
    }

    /** 校验金额格式；超过 $maxMinor 时提示超额，而不是精度错误。 */
    public static function parseWithin(mixed $value, string $currency, int $maxMinor): int
    {
        Team::check(is_string($value), '请输入提现金额');
        $raw = trim($value);
        Team::check($raw !== '', '请输入提现金额');
        $precision = self::minorUnitScale($currency);
        if ($precision > 0) {
            Team::check(preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $raw) === 1, '请输入符合币种精度的金额');
            Team::check(preg_match('/^[0-9]+(?:\.[0-9]{1,' . $precision . '})?$/D', $raw) === 1, '请输入符合币种精度的金额');
        } else {
            Team::check(preg_match('/^[0-9]+$/D', $raw) === 1, '请输入符合币种精度的金额');
        }
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        $minorDigits = $whole . str_pad($fraction, $precision, '0');
        $minorDigits = ltrim($minorDigits, '0');
        Team::check($minorDigits !== '', '金额必须大于零');
        $maxDigits = (string) max(0, $maxMinor);
        if (strlen($minorDigits) > strlen($maxDigits) || (strlen($minorDigits) === strlen($maxDigits) && $minorDigits > $maxDigits)) {
            Team::check(false, '提现金额超过可兑换数量');
        }

        return (int) $minorDigits;
    }

    public static function display(int $amount, string $currency): string
    {
        $sign = $amount < 0 ? '-' : '';
        $symbol = self::SYMBOLS[$currency] ?? $currency;

        return $sign . $symbol . ' ' . self::formatMajor(abs($amount), $currency);
    }

    /** 不带币种/符号的主币面额（千分位），供展示拼接或导出。 */
    public static function formatMajor(int $absoluteMinor, string $currency): string
    {
        $precision = self::minorUnitScale($currency);
        $whole = $precision ? intdiv($absoluteMinor, 100) : $absoluteMinor;
        $grouped = preg_replace('/\B(?=(?:\d{3})+(?!\d))/', ',', (string) $whole);
        $fraction = $precision ? '.' . str_pad((string) ($absoluteMinor % 100), 2, '0', STR_PAD_LEFT) : '';

        return $grouped . $fraction;
    }

    /** 链上 URI / API 用纯数字面额（无千分位、无符号）。 */
    public static function majorPlain(int $amountMinor, string $currency): string
    {
        $precision = self::minorUnitScale($currency);
        if (!$precision) {
            return (string) abs($amountMinor);
        }
        $absolute = abs($amountMinor);

        return number_format($absolute / 100, 2, '.', '');
    }

    public static function isCrypto(string $currency): bool
    {
        return isset(self::CRYPTO_SYMBOLS[$currency]);
    }

    public static function minorUnitScale(string $currency): int
    {
        return $currency === 'JPY' ? 0 : 2;
    }

    /** OpenAPI 面额 → 库内最小单位（10 / 10.5 / "10.00"）。 */
    public static function fromApiValue(mixed $value, string $currency): int
    {
        $scale = self::minorUnitScale($currency);
        if (is_int($value)) {
            $major = (string) $value;
        } elseif (is_float($value)) {
            $major = rtrim(rtrim(sprintf('%.' . $scale . 'F', $value), '0'), '.');
            if ($major === '' || $major === '-') {
                $major = '0';
            }
        } elseif (is_string($value)) {
            $major = trim($value);
        } else {
            Team::check(false, 'INVALID_AMOUNT_OR_REFERENCE');
            return 0;
        }
        Team::check($major !== '', 'INVALID_AMOUNT_OR_REFERENCE');
        return self::parse($major, $currency);
    }

    /** 库内最小单位 → OpenAPI 面额（JSON number）。 */
    public static function toApiValue(int $minor, string $currency): float|int
    {
        $scale = self::minorUnitScale($currency);
        if ($scale === 0) {
            return $minor;
        }
        return round($minor / (10 ** $scale), $scale);
    }

    /** @return array{value: float|int, currency: string} */
    public static function apiAmountPair(int $minor, string $currency): array
    {
        return ['value' => self::toApiValue($minor, $currency), 'currency' => $currency];
    }
}
