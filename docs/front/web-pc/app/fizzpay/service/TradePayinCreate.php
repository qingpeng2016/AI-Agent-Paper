<?php

declare(strict_types=1);

namespace app\fizzpay\service;

/** 商户后台手动开立收款单（站内接口，不经商户 OpenAPI 凭证）。 */
final class TradePayinCreate
{
    /**
     * @return array{ready:bool,error:string,channels:list<array<string, mixed>>}
     */
    public static function prepare(Team $team, int $shop): array
    {
        $channels = (new Finance($team))->depositPayinChannels($shop);
        $error = '';
        $ready = false;
        if ($channels === []) {
            $error = '当前商户暂无可路由的收款渠道，请在运营后台配置支付方式与路由。';
        } else {
            $ready = true;
        }

        return ['ready' => $ready, 'error' => $error, 'channels' => $channels];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function create(Team $team, int $shop, array $data, string $panelReturnBase): array
    {
        $requestKey = (string) ($data['request_key'] ?? '');
        Team::check(preg_match('/^[a-f0-9]{32}$/D', $requestKey) === 1, '请求参数无效');
        $flow = trim((string) ($data['flow'] ?? ''));
        $currency = Money::currency($data['currency'] ?? null);
        $amount = Money::parse($data['amount'] ?? null, $currency);
        $country = strtoupper(trim((string) ($data['country'] ?? '')));
        $chain = strtoupper(trim((string) ($data['chain'] ?? '')));

        $finance = new Finance($team);
        $channel = null;
        foreach ($finance->depositPayinChannels($shop) as $candidate) {
            if ($candidate['flow'] === $flow) {
                $channel = $candidate;
                break;
            }
        }
        Team::check((bool) $channel, '当前没有可用的收款渠道');
        Team::check(in_array($currency, $channel['currencies'], true), '该渠道不支持所选币种');
        $min = (int) ($channel['amountMin'] ?? 1);
        Team::check($amount >= max(1, $min), '金额低于渠道最小限额');
        if (!($channel['amountMaxOpen'] ?? false) && isset($channel['amountMax']) && $channel['amountMax'] !== null) {
            Team::check($amount <= (int) $channel['amountMax'], '金额超过渠道最大限额');
        }
        if (!$channel['countryOpen']) {
            Team::check($country !== '' && in_array($country, $channel['countries'], true), '请选择该渠道支持的国家代码');
        } elseif ($country !== '' && $channel['countries'] !== [] && !in_array($country, $channel['countries'], true)) {
            Team::check(false, '国家代码不在渠道支持范围内');
        }
        if ($flow === PaymentConfiguration::FLOW_PAYMENT_INFO && $chain !== '') {
            Team::check(in_array($chain, $channel['chains'], true), '所选网络不支持');
        }

        $merchantReference = trim((string) ($data['merchant_reference'] ?? ''));
        if ($merchantReference === '') {
            $merchantReference = 'MR-' . strtoupper(bin2hex(random_bytes(8)));
        }
        Team::check(strlen($merchantReference) <= 64, '商户订单号过长');

        $goodsName = trim((string) ($data['goods_name'] ?? '')) ?: '收款订单';
        $goodsDetail = trim((string) ($data['goods_detail'] ?? '')) ?: $merchantReference;

        $payload = $data;
        $payload['merchant_reference'] = $merchantReference;
        $payload['goods_name'] = $goodsName;
        $payload['goods_detail'] = $goodsDetail;
        if ($flow === PaymentConfiguration::FLOW_HOSTED_CHECKOUT) {
            $success = trim((string) ($data['success_url'] ?? ''));
            $cancel = trim((string) ($data['cancel_url'] ?? ''));
            $base = rtrim($panelReturnBase, '/');
            $listReturn = $base . '/fizzpay/trade/index.html?' . http_build_query(['panel' => '1', 'page' => 'payin', 'merchant' => '1']);
            $payload['success_url'] = $success !== '' ? $success : $listReturn . '&payin_created=1';
            $payload['cancel_url'] = $cancel !== '' ? $cancel : $listReturn;
        }

        return (new PortalPayinOrder($team))->create($shop, $payload, $panelReturnBase);
    }
}