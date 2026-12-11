<?php

declare(strict_types=1);

namespace app\fizzpay\service;

/** 订单手续费展示（金额 + 费率文案）。 */
final class OrderFee
{
    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function annotateListingRows(Team $team, array $rows): array
    {
        foreach ($rows as &$row) {
            $info = self::resolve($team, $row, (string) ($row['detail_extra'] ?? ''));
            $row['fee_label'] = $info['feeDisplay'];
            $row['fee_rate_label'] = $info['rateLabel'];
        }
        unset($row);

        return $rows;
    }

    /** @return array{feeMinor:int,feeDisplay:string,rateLabel:string} */
    public static function resolve(Team $team, array $order, string $detailExtra = ''): array
    {
        $currency = (string) ($order['currency'] ?? '');
        $feeMinor = (int) ($order['fee'] ?? 0);
        $amount = (int) ($order['amount'] ?? 0);
        $snapshot = self::pricingFromExtra($detailExtra);
        if ($snapshot === null) {
            $snapshot = self::lookupHistorical($team, $order);
        }
        $rateLabel = $snapshot !== null
            ? PaymentConfiguration::formatMerchantFeeRateBody($snapshot)
            : self::inferRateLabel($amount, $feeMinor);

        return [
            'feeMinor' => $feeMinor,
            'feeDisplay' => Money::display($feeMinor, $currency),
            'rateLabel' => $rateLabel,
        ];
    }

    /** @return ?array{bps:int,fixed_minor:int,fixed_currency:string,currency:string} */
    public static function pricingFromExtra(string $json): ?array
    {
        if ($json === '') {
            return null;
        }
        $extra = json_decode($json, true);
        if (!is_array($extra) || !is_array($extra['feePricing'] ?? null)) {
            return null;
        }
        $p = $extra['feePricing'];

        return [
            'bps' => (int) ($p['bps'] ?? 0),
            'fixed_minor' => (int) ($p['fixed_minor'] ?? 0),
            'fixed_currency' => (string) ($p['fixed_currency'] ?? ''),
            'currency' => (string) ($p['currency'] ?? ''),
        ];
    }

    /** @return ?array{bps:int,fixed_minor:int,fixed_currency:string} */
    public static function lookupHistorical(Team $team, array $order): ?array
    {
        $shop = (int) ($order['shop_id'] ?? 0);
        $methodCode = (string) ($order['method'] ?? '');
        $channelCode = (string) ($order['channel'] ?? '');
        $currency = (string) ($order['currency'] ?? '');
        $asOf = (string) ($order['created_at'] ?? '');
        if ($shop <= 0 || $methodCode === '' || $currency === '') {
            return null;
        }
        $method = $team->one('SELECT id FROM fizzpay_payment_method WHERE code=? LIMIT 1', [$methodCode]);
        if (!$method) {
            return null;
        }
        $channelId = 0;
        if ($channelCode !== '') {
            $channel = $team->one('SELECT id FROM fizzpay_channel WHERE code=? LIMIT 1', [$channelCode]);
            $channelId = (int) ($channel['id'] ?? 0);
        }

        return (new PaymentConfiguration($team))->feeRowAt(
            $shop,
            (int) $method['id'],
            $channelId,
            $currency,
            $asOf !== '' ? $asOf : null,
        );
    }

    private static function inferRateLabel(int $amount, int $fee): string
    {
        if ($fee <= 0) {
            return '免费';
        }
        if ($amount <= 0) {
            return '—';
        }
        $bps = intdiv($fee * 10000 + intdiv($amount, 2), $amount);

        return PaymentConfiguration::formatMerchantFeeRateBody([
            'bps' => $bps,
            'fixed_minor' => 0,
            'fixed_currency' => '',
        ]) . '（折合）';
    }
}