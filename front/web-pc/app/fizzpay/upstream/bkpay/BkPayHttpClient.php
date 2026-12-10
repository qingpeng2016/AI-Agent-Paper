<?php

declare(strict_types=1);

namespace app\fizzpay\upstream\bkpay;

use DomainException;

final class BkPayHttpClient
{
    public const BASE_URL_PRODUCTION = 'https://prod.bkpay888.com/api';

    public static function resolveBaseUrl(string $apiBase, string $upstreamEnv): string
    {
        $base = rtrim(trim($apiBase), '/');
        if ($base === '') {
            return self::BASE_URL_PRODUCTION;
        }

        return $base;
    }

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $merchantId,
        private readonly string $secretKey,
        private readonly string $payinNotifyUrl,
        private readonly string $payoutNotifyUrl,
    ) {
    }

    /**
     * @param array<string, string> $params
     *
     * @return array{http_status: int, raw: string, json: mixed}
     */
    public function post(string $path, array $params): array
    {
        $params['merchantId'] = $this->merchantId;
        $params['sign'] = BKPaySignUtil::sign($params, $this->secretKey);

        return $this->request('POST', $path, $params);
    }

    /**
     * @param array<string, string> $params
     *
     * @return array{http_status: int, raw: string, json: mixed}
     */
    public function get(string $path, array $params): array
    {
        $params['merchantId'] = $this->merchantId;
        $params['sign'] = BKPaySignUtil::sign($params, $this->secretKey);

        return $this->request('GET', $path . '?' . http_build_query($params), []);
    }

    public function payinNotifyUrl(): string
    {
        return $this->payinNotifyUrl;
    }

    public function payoutNotifyUrl(): string
    {
        return $this->payoutNotifyUrl;
    }

    public static function minorToAmountString(int $minor, string $currency): string
    {
        if (strtoupper($currency) === 'JPY') {
            return number_format($minor, 2, '.', '');
        }

        return number_format($minor / 100, 2, '.', '');
    }

  /**
     * @param array<string, string> $params
     *
     * @return array{http_status: int, raw: string, json: mixed}
     */
    private function request(string $method, string $path, array $params): array
    {
        $url = rtrim($this->baseUrl, '/') . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new DomainException('curl_init failed');
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($params);
            $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false) {
            throw new DomainException('BKPay HTTP 请求失败');
        }
        $json = json_decode($raw, true);

        return ['http_status' => $status, 'raw' => (string) $raw, 'json' => $json];
    }
}