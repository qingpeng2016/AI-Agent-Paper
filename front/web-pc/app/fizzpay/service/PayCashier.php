<?php

declare(strict_types=1);

namespace app\fizzpay\service;

/** 收银台展示用付款信息（沙盒 mock）。 */
final class PayCashier
{
    public static function isCrypto(string $currency): bool
    {
        $currency = Money::currency($currency);

        return isset(Money::CRYPTO_SYMBOLS[$currency]);
    }

    /** 仅部分链上充值/转账需要 Memo、Tag 或 Destination Tag。 */
    public static function chainRequiresMemo(string $chain): bool
    {
        $chain = strtoupper(trim($chain));

        return in_array($chain, ['XRP', 'XLM', 'EOS', 'ATOM', 'TON', 'BNB'], true);
    }

    /**
     * @return array<string, mixed>
     */
    public static function mockPaymentInfo(string $currency, int $amountMinor, string $chain, string $trade): array
    {
        $currency = Money::currency($currency);
        $chain = strtoupper(trim($chain));

        return self::isCrypto($currency)
            ? self::mockCrypto($currency, $amountMinor, $chain, $trade)
            : self::mockFiat($currency, $amountMinor, $trade);
    }

    /**
     * @return array<string, mixed>
     */
    private static function mockCrypto(string $currency, int $amountMinor, string $chain, string $trade): array
    {
        if ($chain === '') {
            $chains = PaymentConfiguration::depositChainsForCurrency($currency);
            $chain = $chains[0] ?? ($currency === 'BTC' ? 'BTC' : 'TRX');
        }
        $digest = hash('sha256', $trade . '|' . $currency . '|' . $chain);
        $address = match ($chain) {
            'BTC' => 'bc1q' . substr($digest, 0, 38),
            'ETH', 'BSC', 'POLYGON' => '0x' . substr($digest, 0, 40),
            'TRX' => 'T' . substr(strtoupper($digest), 0, 33),
            default => 'mock' . substr($digest, 0, 32),
        };
        $amountDisplay = Money::display($amountMinor, $currency);
        $qrContent = $chain . ':' . $address . '?amount=' . rawurlencode(Money::majorPlain($amountMinor, $currency)) . '&token=' . rawurlencode($currency);
        $info = [
            'type' => 'crypto',
            'chain' => $chain,
            'currency' => $currency,
            'amount' => Money::toApiValue($amountMinor, $currency),
            'amountDisplay' => $amountDisplay,
            'address' => $address,
            'qrContent' => $qrContent,
            'networkLabel' => self::networkLabel($chain),
        ];
        if (self::chainRequiresMemo($chain)) {
            $memo = strtoupper(substr(str_replace(['PI-', '-'], '', $trade), -8));
            $info['memo'] = $memo;
            $info['qrContent'] = $qrContent . '&memo=' . rawurlencode($memo);
        }

        return $info;
    }

    /**
     * @param array<string, mixed> $paymentInfo
     *
     * @return array<string, mixed>
     */
    public static function normalizePaymentInfo(array $paymentInfo): array
    {
        $chain = strtoupper(trim((string) ($paymentInfo['chain'] ?? '')));
        if (!self::chainRequiresMemo($chain)) {
            unset($paymentInfo['memo']);
        }

        return $paymentInfo;
    }

    /**
     * @return array<string, mixed>
     */
    private static function mockFiat(string $currency, int $amountMinor, string $trade): array
    {
        $amountDisplay = Money::display($amountMinor, $currency);
        $ref = strtoupper(substr(str_replace(['PI-', '-'], '', $trade), 0, 12));
        $digest = hash('sha256', $trade . $currency);

        return match ($currency) {
            'BRL' => [
                'type' => 'fiat',
                'method' => 'PIX',
                'methodLabel' => 'PIX 即时支付',
                'currency' => $currency,
                'amount' => Money::toApiValue($amountMinor, $currency),
                'amountDisplay' => $amountDisplay,
                'payee' => 'FizzPay Sandbox LTDA',
                'pixKey' => 'sandbox-' . substr($digest, 0, 16) . '@fizzpay.mock',
                'reference' => $ref,
                'qrContent' => '00020126580014br.gov.bcb.pix0136' . $digest . '5204000053039865802BR5925FizzPay Sandbox6009SAO PAULO62070503***6304' . strtoupper(substr($digest, 0, 4)),
                'instructions' => '请使用银行 App 扫描右侧二维码，或使用 Pix Copia e Cola 完成付款。',
            ],
            'MXN' => [
                'type' => 'fiat',
                'method' => 'SPEI',
                'methodLabel' => 'SPEI 转账',
                'currency' => $currency,
                'amount' => Money::toApiValue($amountMinor, $currency),
                'amountDisplay' => $amountDisplay,
                'bankName' => 'Banco FizzPay Sandbox',
                'clabe' => '6461801570' . substr(preg_replace('/\D/', '', $digest), 0, 10),
                'reference' => $ref,
                'qrContent' => 'spei://sandbox.fizzpay/' . $ref . '/' . $amountMinor,
                'instructions' => '通过网银或钱包向 CLABE 转账，务必填写参考号。',
            ],
            default => [
                'type' => 'fiat',
                'method' => 'BANK_TRANSFER',
                'methodLabel' => '银行转账',
                'currency' => $currency,
                'amount' => Money::toApiValue($amountMinor, $currency),
                'amountDisplay' => $amountDisplay,
                'bankName' => 'FizzPay Sandbox Bank',
                'accountName' => 'FizzPay Demo Collections',
                'accountNumber' => 'SANDBOX-' . strtoupper(substr($digest, 0, 12)),
                'swift' => 'FIZZUS33',
                'reference' => $ref,
                'qrContent' => 'fizzpay://bank/' . $currency . '/' . $ref . '/' . $amountMinor,
                'instructions' => '请在转账备注中填写参考号，以便自动对账。',
            ],
        };
    }

    private static function networkLabel(string $chain): string
    {
        return match ($chain) {
            'TRX' => 'TRON (TRC20)',
            'ETH' => 'Ethereum (ERC20)',
            'BSC' => 'BNB Smart Chain (BEP20)',
            'POLYGON' => 'Polygon (PoS)',
            'BTC' => 'Bitcoin',
            default => $chain,
        };
    }

    /**
     * @param array<string, mixed> $paymentInfo
     */
    public static function qrPayload(array $paymentInfo): string
    {
        $qr = trim((string) ($paymentInfo['qrContent'] ?? ''));
        if ($qr !== '') {
            return $qr;
        }
        if (($paymentInfo['type'] ?? '') === 'crypto' && !empty($paymentInfo['address'])) {
            return (string) $paymentInfo['address'];
        }
        if (!empty($paymentInfo['pixKey'])) {
            return (string) $paymentInfo['pixKey'];
        }

        return (string) ($paymentInfo['reference'] ?? '');
    }
}