<?php

declare(strict_types=1);

namespace app\fizzpay\upstream\gate;

use DomainException;

/**
 * Gate Pay OpenAPI 签名与请求（与 gatepay-sdk-go core/signature + Client 一致）。
 */
final class GateHttpClient
{
    public const BASE_URL_PRODUCTION = 'https://openplatform.gateapi.io';

    public const BASE_URL_SANDBOX = 'https://openplatform-sandbox.gateapi.io';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $clientId,
        private readonly string $secret,
        private readonly string $callbackUrl = '',
    ) {
    }

    public static function defaultBaseUrlForEnv(string $upstreamEnv = 'sandbox'): string
    {
        return strtolower(trim($upstreamEnv)) === 'production'
            ? self::BASE_URL_PRODUCTION
            : self::BASE_URL_SANDBOX;
    }

    /**
     * 按 upstream_env 解析 Gate Base URL（空值用官方默认；沙盒环境纠正误配的生产域名）。
     */
    public static function resolveBaseUrl(string $apiBase, string $upstreamEnv = 'sandbox'): string
    {
        $env = strtolower(trim($upstreamEnv));
        if ($env === '') {
            $env = 'sandbox';
        }
        $base = rtrim(trim($apiBase), '/');
        if ($base === '') {
            return self::defaultBaseUrlForEnv($env);
        }
        if ($env === 'sandbox' && $base === self::BASE_URL_PRODUCTION) {
            return self::BASE_URL_SANDBOX;
        }
        if ($env === 'production' && $base === self::BASE_URL_SANDBOX) {
            return self::BASE_URL_PRODUCTION;
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{http_status: int, raw: string, json: mixed}
     */
    public function post(string $path, array $body, bool $includeCallback = false): array
    {
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

        return $this->postRaw(ltrim($path, '/'), $json, $includeCallback);
    }

    public function postRaw(string $relativePath, string $signBody, bool $includeCallback = false): array
    {
        return $this->request('POST', $relativePath, $signBody, $includeCallback);
    }

    /**
     * 与 curlPreview 使用同一 resolved（path / signBody / 回调头），仅 Timestamp/Nonce/Signature 每次新生成。
     *
     * @param array{method: string, path: string, signBody: string, includeCallback: bool} $resolved
     *
     * @return array{http_status: int, raw: string, json: mixed}
     */
    public function executeResolved(array $resolved): array
    {
        $method = strtoupper(trim($resolved['method']));
        $path = (string) $resolved['path'];
        $signBody = (string) $resolved['signBody'];
        $includeCallback = (bool) $resolved['includeCallback'];

        if ($method === 'GET') {
            $parts = explode('?', $path, 2);
            $rel = $parts[0];
            $query = [];
            if (isset($parts[1])) {
                parse_str($parts[1], $parsed);
                if (is_array($parsed)) {
                    foreach ($parsed as $k => $v) {
                        if (is_string($k) && (is_string($v) || is_numeric($v))) {
                            $query[$k] = (string) $v;
                        }
                    }
                }
            }

            return $this->get($rel, $query);
        }

        return $this->postRaw($path, $signBody, $includeCallback);
    }

    /**
     * @param array<string, string> $query
     *
     * @return array{http_status: int, raw: string, json: mixed}
     */
    public function get(string $path, array $query = []): array
    {
        $rel = $this->relativePath($path, $query);

        return $this->request('GET', $rel, '', false);
    }

    public function curlCommand(string $method, string $relativePath, string $signBody, bool $includeCallback): string
    {
        $prepared = $this->prepare($method, $relativePath, $signBody, $includeCallback);
        $lines = ['curl -sS -X ' . $method . ' \\', '  ' . self::shellSingleQuoted($prepared['url']) . ' \\'];
        foreach ($prepared['headers'] as $header) {
            $lines[] = '  -H ' . self::shellSingleQuoted($header) . ' \\';
        }
        if ($method === 'POST' && $signBody !== '') {
            $payload = rtrim($signBody, "\n");
            $lines[] = '  -d ' . self::shellSingleQuoted($payload) . ' \\';
        }
        $lines[count($lines) - 1] = rtrim($lines[count($lines) - 1], ' \\');

        return implode("\n", $lines);
    }

    /**
     * @param array<string, string> $query
     */
    private function relativePath(string $path, array $query = []): string
    {
        $path = ltrim(trim($path, '/'), '/');
        if ($query !== []) {
            $path .= '?' . http_build_query($query);
        }

        return $path;
    }

    /**
     * @return array{url: string, headers: list<string>}
     */
    private function prepare(string $method, string $relativePath, string $signBody, bool $includeCallback): array
    {
        $clientId = trim($this->clientId);
        $secret = trim($this->secret);
        if ($clientId === '' || $secret === '') {
            throw new DomainException('Gate Client ID 或 Payment API Secret 未配置');
        }
        $base = rtrim(trim($this->baseUrl), '/');
        if ($base === '') {
            $base = self::BASE_URL_SANDBOX;
        }
        $url = $base . '/' . ltrim($relativePath, '/');

        $timestamp = (string) (int) floor(microtime(true) * 1000);
        $nonce = $this->nonce(9);
        $signature = $this->sign($timestamp, $nonce, $signBody);

        $headers = [
            'Accept: */*',
            'Content-Type: application/json',
            'X-GatePay-Certificate-ClientId: ' . $clientId,
            'X-GatePay-Timestamp: ' . $timestamp,
            'X-GatePay-Nonce: ' . $nonce,
            'X-GatePay-Signature: ' . $signature,
        ];
        if ($includeCallback && trim($this->callbackUrl) !== '') {
            $headers[] = 'X-GatePay-Callback-Url: ' . trim($this->callbackUrl);
        }

        return ['url' => $url, 'headers' => $headers];
    }

    private static function shellSingleQuoted(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /**
     * @return array{http_status: int, raw: string, json: mixed}
     */
    private function request(string $method, string $relativePath, string $signBody, bool $includeCallback): array
    {
        $prepared = $this->prepare($method, $relativePath, $signBody, $includeCallback);
        $url = $prepared['url'];
        $headers = $prepared['headers'];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_PROXY => '',
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $signBody !== '' ? $signBody : '');
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new DomainException('请求 Gate 失败：' . $err);
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $decoded = $raw;
        }

        return ['http_status' => $status, 'raw' => $raw, 'json' => $decoded];
    }

    private function sign(string $timestamp, string $nonce, string $body): string
    {
        $payload = $timestamp . "\n" . $nonce . "\n" . $body . "\n";

        return hash_hmac('sha512', $payload, $this->secret);
    }

    private function nonce(int $length): string
    {
        $letters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $out = '';
        $max = strlen($letters) - 1;
        for ($i = 0; $i < $length; ++$i) {
            $out .= $letters[random_int(0, $max)];
        }

        return $out;
    }

    public static function minorToAmountString(int $minor, string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if ($currency === 'JPY') {
            return (string) $minor;
        }

        return number_format($minor / 100, 2, '.', '');
    }
}