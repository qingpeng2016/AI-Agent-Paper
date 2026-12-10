<?php

declare(strict_types=1);

namespace app\fizzpay\upstream\bkpay;

use app\fizzpay\service\Money;
use app\fizzpay\upstream\UpstreamProbeInterface;
use DomainException;

final class BkPayUpstreamProbe implements UpstreamProbeInterface
{
    public function provider(): string
    {
        return 'bkpay';
    }

    public function operations(): array
    {
        return [
            [
                'id' => 'query_payin',
                'label' => '代收查单',
                'method' => 'GET',
                'path' => '/order/query',
                'desc' => '按 merchantPayNo（FizzPay trade_no）查询代收状态',
                'fields' => [
                    ['name' => 'merchantPayNo', 'label' => '商户代收单号', 'required' => true, 'placeholder' => 'PI-…'],
                ],
            ],
            [
                'id' => 'create_payin',
                'label' => '代收下单（探测）',
                'method' => 'POST',
                'path' => '/order/create',
                'desc' => 'QRIS 探测单，cashier=false 返回二维码串',
                'fields' => [
                    ['name' => 'currency', 'label' => '币种', 'required' => true, 'placeholder' => 'IDR', 'default' => 'IDR'],
                    ['name' => 'amount', 'label' => '金额（面额）', 'required' => true, 'placeholder' => '10000', 'default' => '10000'],
                    ['name' => 'tradeType', 'label' => 'tradeType', 'required' => false, 'placeholder' => 'QRIS', 'default' => 'QRIS'],
                    ['name' => 'goodsName', 'label' => '商品名', 'required' => false, 'placeholder' => 'FizzPay 联调', 'default' => 'FizzPay 联调'],
                ],
            ],
            [
                'id' => 'query_balance',
                'label' => '代付余额',
                'method' => 'GET',
                'path' => '/order/withdraw/queryBalance',
                'desc' => '查询 BKPay 商户余额',
                'fields' => [
                    ['name' => 'currency', 'label' => '币种', 'required' => false, 'placeholder' => 'IDR', 'default' => 'IDR'],
                ],
            ],
            [
                'id' => 'query_payout',
                'label' => '代付查单',
                'method' => 'GET',
                'path' => '/order/withdraw/query',
                'desc' => '按 merchantOrderNo 查代付',
                'fields' => [
                    ['name' => 'merchantOrderNo', 'label' => '商户代付单号', 'required' => true, 'placeholder' => 'PO-…'],
                ],
            ],
        ];
    }

    public function curlPreview(array $channel, string $operationId, array $params): array
    {
        $resolved = $this->resolve($operationId, $params, $channel);
        $curl = $this->formatCurl($resolved);

        return ['curl' => $curl, 'effectiveParams' => $resolved['effectiveParams']];
    }

    public function run(array $channel, string $operationId, array $params): array
    {
        $resolved = $this->resolve($operationId, $params, $channel);
        $client = $this->client($channel);
        $request = [
            'method' => $resolved['method'],
            'path' => $resolved['path'],
            'params' => $resolved['effectiveParams'],
        ];
        try {
            $http = $resolved['method'] === 'POST'
                ? $client->post($resolved['path'], $resolved['form'])
                : $client->get($resolved['path'], $resolved['form']);
            $ok = $http['http_status'] >= 200 && $http['http_status'] < 300;
            $data = is_array($http['json']) ? ($http['json']['data'] ?? null) : null;
            if ($ok && is_array($data) && !BKPaySignUtil::verify($data, (string) ($channel['secret'] ?? ''))) {
                $ok = false;
            }

            return array_filter([
                'ok' => $ok,
                'operation' => $operationId,
                'request' => $request,
                'response' => [
                    'httpStatus' => $http['http_status'],
                    'body' => $http['json'],
                    'raw' => $http['raw'],
                ],
                'error' => $ok ? null : 'HTTP ' . $http['http_status'],
            ], static fn ($v) => $v !== null);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'operation' => $operationId,
                'request' => $request,
                'response' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{method: string, path: string, form: array<string, string>, effectiveParams: array<string, string>}
     */
    private function resolve(string $operationId, array $params, array $channel): array
    {
        $client = $this->client($channel);
        $clientNotify = $client->payinNotifyUrl() !== '' ? $client->payinNotifyUrl() : 'https://example.com/notify';
        return match ($operationId) {
            'query_payin' => [
                'method' => 'GET',
                'path' => '/order/query',
                'form' => [
                    'merchantPayNo' => trim((string) ($params['merchantPayNo'] ?? '')),
                ],
                'effectiveParams' => [
                    'merchantPayNo' => trim((string) ($params['merchantPayNo'] ?? '')),
                ],
            ],
            'create_payin' => $this->resolveCreatePayin($params, $clientNotify),
            'query_balance' => [
                'method' => 'GET',
                'path' => '/order/withdraw/queryBalance',
                'form' => array_filter([
                    'currency' => strtoupper(trim((string) ($params['currency'] ?? 'IDR'))),
                ]),
                'effectiveParams' => array_filter([
                    'currency' => strtoupper(trim((string) ($params['currency'] ?? 'IDR'))),
                ]),
            ],
            'query_payout' => [
                'method' => 'GET',
                'path' => '/order/withdraw/query',
                'form' => [
                    'merchantOrderNo' => trim((string) ($params['merchantOrderNo'] ?? '')),
                ],
                'effectiveParams' => [
                    'merchantOrderNo' => trim((string) ($params['merchantOrderNo'] ?? '')),
                ],
            ],
            default => throw new DomainException('未知联调操作：' . $operationId),
        };
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{method: string, path: string, form: array<string, string>, effectiveParams: array<string, string>}
     */
    private function resolveCreatePayin(array $params, string $notifyPlaceholder): array
    {
        $currency = strtoupper(trim((string) ($params['currency'] ?? 'IDR')));
        $minor = Money::fromApiValue($params['amount'] ?? '10000', $currency);
        if ($minor <= 0) {
            throw new DomainException('金额须为正数');
        }
        $ref = 'PROBE-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
        $tradeType = strtoupper(trim((string) ($params['tradeType'] ?? 'QRIS')));
        $form = [
            'merchantPayNo' => $ref,
            'tradeType' => $tradeType,
            'amt' => BkPayHttpClient::minorToAmountString($minor, $currency),
            'currency' => $currency,
            'notifyUrl' => $notifyPlaceholder,
            'goodsName' => trim((string) ($params['goodsName'] ?? 'FizzPay 联调')),
            'payUserName' => 'John Doe',
            'payUserPhone' => '81234567890',
            'payUserEmail' => 'user@gmail.com',
            'cashier' => 'false',
        ];

        return [
            'method' => 'POST',
            'path' => '/order/create',
            'form' => $form,
            'effectiveParams' => [
                'merchantPayNo' => $ref,
                'currency' => $currency,
                'amount' => (string) Money::toApiValue($minor, $currency),
                'tradeType' => $tradeType,
            ],
        ];
    }

    /**
     * @param array{method: string, path: string, form: array<string, string>} $resolved
     */
    private function formatCurl(array $resolved): string
    {
        $base = 'https://prod.bkpay888.com/api';
        $url = rtrim($base, '/') . $resolved['path'];
        if ($resolved['method'] === 'GET') {
            $q = $resolved['form'];
            $q['merchantId'] = '{merchantId}';
            $q['sign'] = '{sign}';

            return 'curl -G ' . escapeshellarg($url . '?' . http_build_query($q));
        }

        return 'curl -X POST ' . escapeshellarg($url)
            . ' -H ' . escapeshellarg('Content-Type: application/x-www-form-urlencoded')
            . ' --data ' . escapeshellarg(http_build_query($resolved['form']));
    }

    private function client(array $channel): BkPayHttpClient
    {
        $env = (string) ($channel['upstream_env'] ?? 'production');
        $base = BkPayHttpClient::resolveBaseUrl((string) ($channel['api_base_url'] ?? ''), $env);
        $cb = rtrim(trim((string) ($channel['callback_url'] ?? '')), '/');
        $payin = $cb !== '' ? $cb . '/payin' : '';
        $payout = $cb !== '' ? $cb . '/payout' : '';

        return new BkPayHttpClient(
            $base,
            (string) ($channel['public_client'] ?? ''),
            (string) ($channel['secret'] ?? ''),
            $payin,
            $payout,
        );
    }
}