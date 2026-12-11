<?php

declare(strict_types=1);

namespace app\fizzpay\upstream\gate;

use app\fizzpay\service\Money;
use app\fizzpay\upstream\UpstreamProbeInterface;
use DomainException;

final class GateUpstreamProbe implements UpstreamProbeInterface
{
    public function provider(): string
    {
        return 'gate';
    }

    public function operations(): array
    {
        return [
            [
                'id' => 'query_order',
                'label' => '查询支付单',
                'method' => 'POST',
                'path' => '/v1/pay/order/query',
                'desc' => '按商户订单号或 prepayId 查单（只读）',
                'fields' => [
                    ['name' => 'merchantTradeNo', 'label' => '商户订单号', 'required' => false, 'placeholder' => 'PROBE-…'],
                    ['name' => 'prepayId', 'label' => 'prepayId', 'required' => false, 'placeholder' => ''],
                ],
            ],
            [
                'id' => 'create_checkout',
                'label' => '托管收银台开单（探测）',
                'method' => 'POST',
                'path' => '/v1/pay/checkout/order',
                'desc' => '在 Gate 沙盒创建真实测试单，用于验证 Client ID / Secret',
                'fields' => [
                    ['name' => 'currency', 'label' => '币种', 'required' => true, 'placeholder' => 'USDT', 'default' => 'USDT'],
                    ['name' => 'amount', 'label' => '金额（面额）', 'required' => true, 'placeholder' => '10', 'default' => '10'],
                    ['name' => 'goodsName', 'label' => '商品名', 'required' => false, 'placeholder' => '联调测试单', 'default' => 'FizzPay 联调测试'],
                ],
            ],
            [
                'id' => 'create_native',
                'label' => 'Native 扫码开单（探测）',
                'method' => 'POST',
                'path' => '/v1/pay/transactions/native',
                'desc' => 'payment_info 无 chain 时走的接口',
                'fields' => [
                    ['name' => 'currency', 'label' => '币种', 'required' => true, 'placeholder' => 'USDT', 'default' => 'USDT'],
                    ['name' => 'amount', 'label' => '金额（面额）', 'required' => true, 'placeholder' => '10', 'default' => '10'],
                    ['name' => 'goodsName', 'label' => '商品名', 'required' => false, 'placeholder' => '联调测试单', 'default' => 'FizzPay 联调测试'],
                ],
            ],
            [
                'id' => 'create_address',
                'label' => '链上地址开单（探测）',
                'method' => 'POST',
                'path' => '/v1/pay/address/create',
                'desc' => 'Web3 直付地址单。必填 chain；fullCurrType 留空时按文档填写（币种与链相同用币种本身，否则为 币种_链，如 USDT_TRX）',
                'fields' => [
                    ['name' => 'currency', 'label' => '币种', 'required' => true, 'placeholder' => 'USDT', 'default' => 'USDT'],
                    ['name' => 'amount', 'label' => '金额（面额）', 'required' => true, 'placeholder' => '10', 'default' => '10'],
                    ['name' => 'chain', 'label' => '链', 'required' => true, 'placeholder' => 'TRX（波场）', 'default' => 'TRX'],
                    ['name' => 'fullCurrType', 'label' => 'fullCurrType', 'required' => false, 'placeholder' => '留空自动填写，如 USDT_TRX'],
                    ['name' => 'merchantUserId', 'label' => '付款人 ID', 'required' => true, 'placeholder' => '10001', 'default' => '10001'],
                    ['name' => 'goodsName', 'label' => '商品名', 'required' => false, 'placeholder' => '联调测试单', 'default' => 'FizzPay 联调测试'],
                ],
            ],
            [
                'id' => 'query_address',
                'label' => '查询地址支付单',
                'method' => 'GET',
                'path' => '/v1/pay/address/query',
                'desc' => '按商户订单号或 prepayId 查询链上地址单',
                'fields' => [
                    ['name' => 'merchantTradeNo', 'label' => '商户订单号', 'required' => false, 'placeholder' => ''],
                    ['name' => 'prepayId', 'label' => 'prepayId', 'required' => false, 'placeholder' => ''],
                ],
            ],
        ];
    }

    public function curlPreview(array $channel, string $operationId, array $params): array
    {
        $resolved = $this->resolveRequest($operationId, $params);
        $curl = $this->client($channel)->curlCommand(
            $resolved['method'],
            $resolved['path'],
            $resolved['signBody'],
            $resolved['includeCallback'],
        );

        return [
            'curl' => $curl,
            'effectiveParams' => $resolved['effectiveParams'],
        ];
    }

    public function run(array $channel, string $operationId, array $params): array
    {
        $operationId = trim($operationId);
        $ops = array_column($this->operations(), null, 'id');
        if (!isset($ops[$operationId])) {
            throw new DomainException('未知联调操作：' . $operationId);
        }
        $meta = $ops[$operationId];
        $client = $this->client($channel);
        $resolved = $this->resolveRequest($operationId, $params);

        return $this->wrap($operationId, $meta, $resolved, function () use ($client, $resolved): array {
            return $client->executeResolved($resolved);
        });
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{
     *     method: string,
     *     path: string,
     *     signBody: string,
     *     includeCallback: bool,
     *     effectiveParams: array<string, string>
     * }
     */
    private function resolveRequest(string $operationId, array $params): array
    {
        return match ($operationId) {
            'query_order' => $this->resolveQueryOrder($params, false),
            'create_checkout' => $this->resolveCreateOrderPost('/v1/pay/checkout/order', $params, 'WEB', true),
            'create_native' => $this->resolveCreateOrderPost('/v1/pay/transactions/native', $params, 'APP', true),
            'create_address' => $this->resolveAddressCreate($params),
            'query_address' => $this->resolveQueryOrder($params, true),
            default => throw new DomainException('未实现的联调操作'),
        };
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{method: string, path: string, signBody: string, includeCallback: bool, effectiveParams: array<string, string>}
     */
    private function resolveQueryOrder(array $params, bool $addressQuery): array
    {
        $merchantTradeNo = trim((string) ($params['merchantTradeNo'] ?? ''));
        $prepayId = trim((string) ($params['prepayId'] ?? ''));
        if ($merchantTradeNo === '' && $prepayId === '') {
            throw new DomainException('请填写商户订单号或 prepayId');
        }
        $effective = array_filter([
            'merchantTradeNo' => $merchantTradeNo,
            'prepayId' => $prepayId,
        ], static fn ($v) => $v !== '');
        if ($addressQuery) {
            $path = 'v1/pay/address/query';
            if ($effective !== []) {
                $path .= '?' . http_build_query($effective);
            }

            return [
                'method' => 'GET',
                'path' => $path,
                'signBody' => '',
                'includeCallback' => false,
                'effectiveParams' => array_map('strval', $effective),
            ];
        }
        $body = $effective;

        return $this->resolveCreatePost('/v1/pay/order/query', $body, false, $effective);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $effectiveParams
     *
     * @return array{method: string, path: string, signBody: string, includeCallback: bool, effectiveParams: array<string, string>}
     */
    private function resolveCreatePost(string $path, array $body, bool $includeCallback, array $effectiveParams): array
    {
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

        return [
            'method' => 'POST',
            'path' => ltrim($path, '/'),
            'signBody' => $json,
            'includeCallback' => $includeCallback,
            'effectiveParams' => $effectiveParams,
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{method: string, path: string, signBody: string, includeCallback: bool, effectiveParams: array<string, string>}
     */
    private function resolveCreateOrderPost(string $path, array $params, string $terminal, bool $includeCallback): array
    {
        $built = $this->createOrderBody($params, $terminal);

        return $this->resolveCreatePost($path, $built['body'], $includeCallback, $built['effectiveParams']);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{method: string, path: string, signBody: string, includeCallback: bool, effectiveParams: array<string, string>}
     */
    private function resolveAddressCreate(array $params): array
    {
        $built = $this->createOrderBody($params, 'WEB');
        $body = $built['body'];
        $effective = $built['effectiveParams'];
        $currency = strtoupper(trim((string) ($body['currency'] ?? '')));
        $chain = strtoupper(trim((string) ($params['chain'] ?? '')));
        if ($chain === '') {
            $chain = $currency;
        }
        if ($chain === '') {
            throw new DomainException('请填写 chain');
        }
        $fullCurrType = self::addressFullCurrType($currency, $chain, (string) ($params['fullCurrType'] ?? ''));
        $merchantUserId = self::addressMerchantUserId($params['merchantUserId'] ?? null);
        $orderExpireTime = (int) round(microtime(true) * 1000) + 3600_000;
        $body['chain'] = $chain;
        $body['fullCurrType'] = $fullCurrType;
        $body['merchantUserId'] = $merchantUserId;
        $body['orderExpireTime'] = $orderExpireTime;
        $effective['chain'] = $chain;
        $effective['currency'] = $currency;
        $effective['fullCurrType'] = $fullCurrType;
        $effective['merchantUserId'] = (string) $merchantUserId;
        $effective['orderExpireTime'] = (string) $orderExpireTime;

        return $this->resolveCreatePost('/v1/pay/address/create', $body, true, $effective);
    }

    /** 直付地址单的链上币种：与 chains 接口示例一致，主链用币种本身，其他链用「币种_链」。 */
    public static function addressFullCurrType(string $currency, string $chain, string $given): string
    {
        $given = trim($given);
        if ($given !== '') {
            return $given;
        }
        $currency = strtoupper(trim($currency));
        $chain = strtoupper(trim($chain));
        if ($chain === '' || $chain === $currency) {
            return $currency;
        }

        return $currency . '_' . $chain;
    }

    /** Gate 要求 merchantUserId 为 int64。 */
    public static function addressMerchantUserId(mixed $raw): int
    {
        $text = trim((string) ($raw ?? ''));
        if ($text === '') {
            $text = '10001';
        }
        if (!preg_match('/^[1-9]\d*$/D', $text)) {
            throw new DomainException('付款人 ID 须为正整数');
        }

        return (int) $text;
    }

    private function client(array $channel): GateHttpClient
    {
        $env = (string) ($channel['upstream_env'] ?? 'sandbox');
        $base = GateHttpClient::resolveBaseUrl((string) ($channel['api_base_url'] ?? ''), $env);

        return new GateHttpClient(
            $base,
            (string) ($channel['public_client'] ?? ''),
            (string) ($channel['secret'] ?? ''),
            (string) ($channel['callback_url'] ?? ''),
        );
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{body: array<string, mixed>, effectiveParams: array<string, string>}
     */
    private function createOrderBody(array $params, string $terminal): array
    {
        $currency = strtoupper(trim((string) ($params['currency'] ?? 'USDT')));
        $minor = Money::fromApiValue($params['amount'] ?? '10', (string) ($params['currency'] ?? 'USDT'));
        if ($minor <= 0) {
            throw new DomainException('金额须为正整数（最小单位）');
        }
        $goodsName = trim((string) ($params['goodsName'] ?? 'FizzPay 联调测试'));
        if ($goodsName === '') {
            $goodsName = 'FizzPay 联调测试';
        }
        $ref = trim((string) ($params['merchantTradeNo'] ?? ''));
        if ($ref === '') {
            $ref = 'PROBE-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
        }

        return [
            'body' => [
                'merchantTradeNo' => $ref,
                'currency' => $currency,
                'orderAmount' => GateHttpClient::minorToAmountString($minor, $currency),
                'returnUrl' => 'https://example.com/ok',
                'cancelUrl' => 'https://example.com/cancel',
                'goods' => ['goodsName' => $goodsName, 'goodsDetail' => 'ops-admin-probe'],
                'env' => ['terminalType' => $terminal],
            ],
            'effectiveParams' => [
                'merchantTradeNo' => $ref,
                'currency' => $currency,
                'amount' => (string) Money::toApiValue($minor, (string) ($params['currency'] ?? 'USDT')),
                'goodsName' => $goodsName,
            ],
        ];
    }

    /**
     * @param array{
     *     method: string,
     *     path: string,
     *     signBody: string,
     *     includeCallback: bool,
     *     effectiveParams: array<string, string>
     * } $resolved
     * @param callable(): array{http_status: int, raw: string, json: mixed} $call
     *
     * @return array{ok: bool, operation: string, request: array, response: mixed, error?: string}
     */
    private function wrap(string $operationId, array $meta, array $resolved, callable $call): array
    {
        $request = [
            'method' => $resolved['method'],
            'path' => '/' . ltrim(explode('?', $resolved['path'], 2)[0], '/'),
            'params' => $resolved['effectiveParams'],
            'signBody' => rtrim($resolved['signBody'], "\n"),
        ];
        try {
            $http = $call();
            $ok = $http['http_status'] >= 200 && $http['http_status'] < 300;
            $error = $ok ? null : $this->formatGateError($http);

            return array_filter([
                'ok' => $ok,
                'operation' => $operationId,
                'request' => $request,
                'response' => [
                    'httpStatus' => $http['http_status'],
                    'body' => $http['json'],
                    'raw' => $http['raw'],
                ],
                'error' => $error,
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
     * @param array{http_status: int, raw: string, json: mixed} $http
     */
    private function formatGateError(array $http): string
    {
        $j = $http['json'];
        if (is_array($j)) {
            $code = $j['code'] ?? $j['label'] ?? '';
            $msg = $j['errorMessage'] ?? $j['message'] ?? $j['detail'] ?? '';

            return trim('HTTP ' . $http['http_status'] . ' · ' . $code . ' ' . (is_string($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_UNICODE)));
        }

        return 'HTTP ' . $http['http_status'];
    }
}