<?php

declare(strict_types=1);

namespace app\fizzpay\service;

/** 商户后台站内开立收款单（直接落库，不经 OpenAPI / Go 网关）。 */
final class PortalPayinOrder
{
    /** @var list<string> */
    public const PAY_LINK_STATES = ['REQUIRES_CONFIRMATION', 'REQUIRES_ACTION', 'PROCESSING'];

    public function __construct(private Team $team) {}

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    public function hydratePayTokensForListing(int $shop, array $rows, string $panelReturnBase): array
    {
        foreach ($rows as &$row) {
            if (!in_array((string) ($row['state'] ?? ''), self::PAY_LINK_STATES, true)) {
                continue;
            }
            if (trim((string) ($row['pay_token'] ?? '')) !== '') {
                continue;
            }
            $token = $this->ensurePaySessionForTrade($shop, (string) ($row['trade_no'] ?? ''), $panelReturnBase, '', '', 'zh-CN');
            if ($token !== null) {
                $row['pay_token'] = $token;
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function create(int $shop, array $input, string $panelReturnBase): array
    {
        $flow = trim((string) ($input['flow'] ?? ''));
        $currency = Money::currency($input['currency'] ?? null);
        $amount = Money::parse($input['amount'] ?? null, $currency);
        $country = strtoupper(trim((string) ($input['country'] ?? '')));
        $chain = strtoupper(trim((string) ($input['chain'] ?? '')));
        $merchantReference = trim((string) ($input['merchant_reference'] ?? ''));
        $goodsName = trim((string) ($input['goods_name'] ?? '')) ?: '收款订单';
        $goodsDetail = trim((string) ($input['goods_detail'] ?? '')) ?: $merchantReference;
        $locale = 'zh-CN';
        $successUrl = trim((string) ($input['success_url'] ?? ''));
        $cancelUrl = trim((string) ($input['cancel_url'] ?? ''));

        return $this->team->tx(function () use (
            $shop,
            $flow,
            $currency,
            $amount,
            $country,
            $chain,
            $merchantReference,
            $goodsName,
            $goodsDetail,
            $locale,
            $successUrl,
            $cancelUrl,
            $panelReturnBase,
        ): array {
            $this->team->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE', [$shop]);

            $existing = $this->team->one(
                "SELECT trade_no,amount,currency,credential_id FROM fizzpay_order WHERE shop_id=? AND direction='payin' AND merchant_reference=? FOR UPDATE",
                [$shop, $merchantReference],
            );
            if ($existing) {
                $cred = $existing['credential_id'] ?? null;
                Team::check(
                    ($cred === null || (int) $cred === 0)
                        && (int) $existing['amount'] === $amount
                        && $existing['currency'] === $currency,
                    '商户订单号已用于不同请求',
                );

                $this->ensurePaySessionForTrade($shop, (string) $existing['trade_no'], $panelReturnBase, $successUrl, $cancelUrl, $locale);

                return $this->present((string) $existing['trade_no']);
            }

            $config = new PaymentConfiguration($this->team);
            $candidates = array_values(array_filter(
                $config->simulate($shop, 0, $flow, $currency, $country, $amount),
                static fn (array $row): bool => ($row['match'] ?? '') === '候选',
            ));
            Team::check($candidates !== [], '当前没有可用的收款渠道路由');
            $route = $this->choose($candidates);
            $methodId = (int) ($route['method_id'] ?? 0);
            Team::check($methodId > 0, '路由结果无效');
            $methodRow = $this->team->one('SELECT code FROM fizzpay_payment_method WHERE id=?', [$methodId]);
            Team::check((bool) $methodRow, '支付方式不存在');
            $methodCode = (string) $methodRow['code'];
            $channelId = (int) ($route['channel_id'] ?? $route['id'] ?? 0);
            $channelCode = (string) ($route['code'] ?? '');
            $provider = strtolower(trim((string) ($route['provider'] ?? '')));
            $fee = $config->quoteFee($shop, $methodId, $channelId, $currency, $amount);
            $channelFee = $config->quoteChannelCost($channelId, $methodId, $currency, $amount);
            $feePricing = $config->feePricingSnapshot($shop, $methodId, $channelId, $currency);
            [$trade, $channelReq] = OrderRef::newPayinRefs();

            $this->team->rows(
                "INSERT INTO fizzpay_order(shop_id,direction,trade_no,merchant_reference,currency,amount,fee,channel_fee,method,state,credential_id) VALUES(?,'payin',?,?,?,?,?,?,?,'REQUIRES_CONFIRMATION',NULL)",
                [$shop, $trade, $merchantReference, $currency, $amount, $fee, $channelFee, $methodCode],
            );
            $orderId = (int) $this->team->db->lastInsertId();
            $countryArg = $country !== '' ? $country : null;
            $extra = [
                'flow' => $flow,
                'provider' => $provider,
                'goods' => ['goodsName' => $goodsName, 'goodsDetail' => $goodsDetail],
                'locale' => $locale,
            ];
            if ($feePricing !== null) {
                $extra['feePricing'] = $feePricing;
            }

            if ($flow === PaymentConfiguration::FLOW_PAYMENT_INFO) {
                $extra += $this->paymentInfoExtras($currency, $amount, $chain, $trade, $provider);
            }

            [$success, $cancel] = $this->resolveReturnUrls($panelReturnBase, $successUrl, $cancelUrl);
            $token = $this->openCheckoutSession($shop, $orderId, $success, $cancel, $locale);
            $extra['payUrl'] = '/fizzpay/pay/index.html?token=' . $token;
            $extra['sessionId'] = $token;

            $this->team->rows(
                'INSERT INTO fizzpay_order_detail(order_id,country,channel,channel_request_reference,extra) VALUES(?,?,?,?,?)',
                [$orderId, $countryArg, $channelCode, $channelReq, json_encode($extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            );
            $this->team->rows(
                'INSERT INTO fizzpay_order_event(order_id,event_code,label,note) VALUES(?,?,?,?)',
                [$orderId, 'CREATED', '创建收款订单', Money::display($amount, $currency)],
            );

            return $this->present($trade);
        });
    }

    /**
     * @param list<array<string, mixed>> $candidates
     *
     * @return array<string, mixed>
     */
    private function choose(array $candidates): array
    {
        usort($candidates, static function (array $a, array $b): int {
            $pa = (int) ($a['priority'] ?? 0);
            $pb = (int) ($b['priority'] ?? 0);
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }

            return (int) ($a['channel_id'] ?? $a['id'] ?? 0) <=> (int) ($b['channel_id'] ?? $b['id'] ?? 0);
        });
        $first = (int) ($candidates[0]['priority'] ?? 0);
        $tier = array_values(array_filter($candidates, static fn (array $row): bool => (int) ($row['priority'] ?? 0) === $first));
        $draw = random_int(1, max(1, array_sum(array_map(static fn (array $row): int => max(1, (int) ($row['weight'] ?? 1)), $tier))));
        foreach ($tier as $row) {
            $draw -= max(1, (int) ($row['weight'] ?? 1));
            if ($draw <= 0) {
                return $row;
            }
        }

        return $tier[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentInfoExtras(string $currency, int $amount, string $chain, string $trade, string $provider): array
    {
        $chain = $chain !== '' ? $chain : $this->inferChain($currency);
        unset($provider);

        return [
            'paymentInfo' => PayCashier::mockPaymentInfo($currency, $amount, $chain, $trade),
        ];
    }

    private function inferChain(string $currency): string
    {
        $chains = PaymentConfiguration::depositChainsForCurrency($currency);

        return $chains[0] ?? '';
    }

    /**
     * @return array{0:string,1:string}
     */
    private function resolveReturnUrls(string $panelReturnBase, string $successUrl, string $cancelUrl): array
    {
        $base = rtrim($panelReturnBase, '/');
        $listReturn = $base . '/fizzpay/trade/index.html?' . http_build_query(['panel' => '1', 'page' => 'payin', 'merchant' => '1']);
        $success = $successUrl !== '' ? $successUrl : $listReturn . '&payin_created=1';
        $cancel = $cancelUrl !== '' ? $cancelUrl : $listReturn;

        return [$success, $cancel];
    }

    private function ensurePaySessionForTrade(
        int $shop,
        string $trade,
        string $panelReturnBase,
        string $successUrl,
        string $cancelUrl,
        string $locale,
    ): ?string {
        $row = $this->team->one(
            'SELECT o.id, d.extra FROM fizzpay_order o LEFT JOIN fizzpay_order_detail d ON d.order_id=o.id WHERE o.shop_id=? AND o.trade_no=? AND o.direction=\'payin\'',
            [$shop, $trade],
        );
        if (!$row) {
            return null;
        }
        $orderId = (int) $row['id'];
        $extra = is_string($row['extra'] ?? null) ? json_decode($row['extra'], true) : [];
        if (!is_array($extra)) {
            $extra = [];
        }
        $existing = $this->team->one(
            'SELECT token FROM fizzpay_checkout_session WHERE order_id=? ORDER BY id DESC LIMIT 1',
            [$orderId],
        );
        if ($existing) {
            $token = (string) $existing['token'];
            $this->syncExtraPaySession($orderId, $extra, $token);

            return $token;
        }
        $cached = trim((string) ($extra['sessionId'] ?? ''));
        if ($cached !== '' && $this->team->one('SELECT token FROM fizzpay_checkout_session WHERE token=?', [$cached])) {
            return $cached;
        }
        [$success, $cancel] = $this->resolveReturnUrls($panelReturnBase, $successUrl, $cancelUrl);
        $token = $this->openCheckoutSession($shop, $orderId, $success, $cancel, $locale);
        $this->syncExtraPaySession($orderId, $extra, $token);

        return $token;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function syncExtraPaySession(int $orderId, array $extra, string $token): void
    {
        if (($extra['sessionId'] ?? '') === $token && ($extra['payUrl'] ?? '') === '/fizzpay/pay/index.html?token=' . $token) {
            return;
        }
        $extra['sessionId'] = $token;
        $extra['payUrl'] = '/fizzpay/pay/index.html?token=' . $token;
        $this->team->rows(
            'UPDATE fizzpay_order_detail SET extra=? WHERE order_id=?',
            [json_encode($extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $orderId],
        );
    }

    private function openCheckoutSession(int $shop, int $orderId, string $success, string $cancel, string $locale): string
    {
        Team::check(in_array($locale, ['zh-CN', 'en-US'], true), '不支持该语言');
        $this->validateReturnUrl($success);
        $this->validateReturnUrl($cancel);
        $brand = $this->team->one('SELECT display_name,color,support_email,support_url,logo,logo_mime FROM fizzpay_checkout_brand WHERE shop_id=?', [$shop]);
        if (!$brand) {
            $shopRow = $this->team->one('SELECT name FROM team_shop WHERE id=?', [$shop]);
            $brand = [
                'display_name' => (string) ($shopRow['name'] ?? '商户'),
                'color' => '#176b57',
                'support_email' => null,
                'support_url' => null,
                'logo' => null,
                'logo_mime' => null,
            ];
        } else {
            $brand['logo'] = $brand['logo'] === null ? null : base64_encode((string) $brand['logo']);
        }
        $token = bin2hex(random_bytes(24));
        $this->team->rows(
            'INSERT INTO fizzpay_checkout_session(token,submitted_csrf,order_id,credential_id,success_url,cancel_url,locale,brand_snapshot,expires_at) VALUES(?,?,?,NULL,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 30 MINUTE)',
            [$token, bin2hex(random_bytes(16)), $orderId, $success, $cancel, $locale, json_encode($brand, JSON_THROW_ON_ERROR)],
        );

        return $token;
    }

    private function validateReturnUrl(string $value): void
    {
        Team::check(
            $value !== '' && strlen($value) <= 700 && filter_var($value, FILTER_VALIDATE_URL),
            '请填写有效的绝对回跳地址',
        );
        $url = parse_url($value);
        $host = strtolower($url['host'] ?? '');
        Team::check(
            !isset($url['user']) && !isset($url['pass'])
                && ($url['scheme'] === 'https' || ($url['scheme'] === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true))),
            '回跳须使用 HTTPS，回环测试地址可使用 HTTP',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(string $trade): array
    {
        $row = $this->team->one(
            "SELECT o.trade_no,o.merchant_reference,o.currency,o.amount,o.state,o.captured,o.refunded,o.fee,o.method,o.created_at,d.channel,d.extra
             FROM fizzpay_order o
             LEFT JOIN fizzpay_order_detail d ON d.order_id=o.id
             WHERE o.trade_no=? AND o.direction='payin' LIMIT 1",
            [$trade],
        );
        Team::check((bool) $row, '订单不存在');
        $currency = (string) $row['currency'];
        $out = [
            'id' => $row['trade_no'],
            'merchantReference' => $row['merchant_reference'],
            'amount' => Money::apiAmountPair((int) $row['amount'], $currency),
            'status' => strtolower((string) $row['state']),
            'method' => $row['method'],
            'captured' => Money::toApiValue((int) $row['captured'], $currency),
            'refunded' => Money::toApiValue((int) ($row['refunded'] ?? 0), $currency),
            'fee' => Money::toApiValue((int) $row['fee'], $currency),
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z', strtotime((string) $row['created_at'] . ' UTC')),
        ];
        if (!empty($row['channel'])) {
            $out['channel'] = $row['channel'];
        }
        $extra = is_string($row['extra'] ?? null) ? json_decode($row['extra'], true) : null;
        if (is_array($extra)) {
            foreach (['flow', 'payUrl', 'checkoutUrl', 'sessionId', 'expiresAt', 'paymentInfo', 'qrContent'] as $key) {
                if (!empty($extra[$key])) {
                    $out[$key] = $extra[$key];
                }
            }
            if (isset($extra['paymentInfo']['qrContent']) && empty($out['qrContent'])) {
                $out['qrContent'] = $extra['paymentInfo']['qrContent'];
            }
        }

        return $out;
    }
}