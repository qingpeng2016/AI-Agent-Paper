<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class CheckoutFlow
{
    public function __construct(private Team $team) {}

    public function orders(int $shop): array
    {
        return $this->team->rows("SELECT id,trade_no,merchant_reference,currency,amount,state,created_at FROM fizzpay_order WHERE shop_id=? AND direction='payin' AND method='mock' ORDER BY id DESC LIMIT 50", [$shop]);
    }

    public function sessions(int $shop): array
    {
        return $this->team->rows('SELECT c.token,c.state,c.expires_at,o.trade_no,o.merchant_reference FROM fizzpay_checkout_session c JOIN fizzpay_order o ON o.id=c.order_id WHERE o.shop_id=? ORDER BY c.id DESC LIMIT 30', [$shop]);
    }

    public function notifications(int $shop): array
    {
        return $this->team->rows('SELECT e.event_id,e.event_type,e.payload,e.state,e.attempts,e.created_at,c.public_id FROM fizzpay_webhook_event e JOIN fizzpay_credential c ON c.id=e.credential_id WHERE c.shop_id=? ORDER BY e.id DESC LIMIT 100', [$shop]);
    }

    public function createIntent(int $shop, array $identity, string $reference, string $currency, int $amount): string
    {
        Team::check($reference !== '' && mb_strlen($reference) <= 72 && $amount > 0,'请填写商户订单号和有效金额');
        return $this->team->tx(function () use ($shop,$identity,$reference,$currency,$amount): string {
            $this->actor($shop,$identity);
            $credential = $identity['api_credential'] ?? null;
            $existing = $this->team->one("SELECT trade_no,amount,currency,method,credential_id FROM fizzpay_order WHERE shop_id=? AND direction='payin' AND merchant_reference=? FOR UPDATE", [$shop,$reference]);
            if ($existing) {
                Team::check((int) $existing['amount'] === $amount && $existing['currency'] === $currency && $existing['method'] === 'mock' && (int) $existing['credential_id'] === (int) $credential,'商户订单号已用于不同请求');
                return $existing['trade_no'];
            }
            $method = $this->mockMethod($shop,$currency,$amount);
            $candidate = $this->choose($this->candidates($shop,(int) $method['id'],$currency,$amount));
            [$trade, $channelReq] = OrderRef::newPayinRefs();
            $config = new PaymentConfiguration($this->team);
            $methodId = (int) $method['id'];
            $channelId = (int) $candidate['channel_id'];
            $fee = $config->quoteFee($shop, $methodId, $channelId, $currency, $amount);
            $channelFee = $config->quoteChannelCost($channelId, $methodId, $currency, $amount);
            $feePricing = $config->feePricingSnapshot($shop, $methodId, $channelId, $currency);
            $this->team->rows("INSERT INTO fizzpay_order(shop_id,direction,trade_no,merchant_reference,currency,amount,fee,channel_fee,method,state,credential_id) VALUES(?,'payin',?,?,?,?,?,?,'mock','REQUIRES_CONFIRMATION',?)", [$shop,$trade,$reference,$currency,$amount,$fee,$channelFee,$credential]);
            $order = (int) $this->team->db->lastInsertId();
            $detailExtra = $feePricing !== null ? json_encode(['feePricing' => $feePricing], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : '{}';
            $this->team->rows('INSERT INTO fizzpay_order_detail(order_id,channel,channel_request_reference,extra) VALUES(?,?,?,?)', [$order, $candidate['code'], $channelReq, $detailExtra]);
            $this->event($order,'CREATED','创建收款');
            return $trade;
        });
    }

    public function openSession(int $shop, array $identity, array $data): string
    {
        $trade = trim((string) ($data['trade'] ?? ''));
        $success = self::returnUrl($data['success_url'] ?? '');
        $cancel = self::returnUrl($data['cancel_url'] ?? '');
        $locale = (string) ($data['locale'] ?? 'zh-CN');
        Team::check(in_array($locale,['zh-CN','en-US'],true),'不支持该语言');
        $credential = (int) ($data['credential'] ?? 0);
        return $this->team->tx(function () use ($shop,$identity,$trade,$success,$cancel,$locale,$credential): string {
            $this->actor($shop,$identity);
            $order = $this->team->one("SELECT * FROM fizzpay_order WHERE shop_id=? AND trade_no=? AND direction='payin' AND method='mock' FOR UPDATE", [$shop,$trade]);
            Team::check($order && in_array($order['state'],['REQUIRES_CONFIRMATION','REQUIRES_ACTION'],true),'当前收款订单无法创建会话');
            if (isset($identity['api_credential'])) {
                Team::check($credential === $identity['api_credential'] && $credential === (int) $order['credential_id'], '订单与凭证不匹配');
            }
            if ($credential) {
                Team::check((bool) $this->team->one("SELECT id FROM fizzpay_credential WHERE shop_id=? AND id=? AND state='ACTIVE' AND payin=1", [$shop,$credential]),'该凭证未开通收款');
            }
            $old = $this->team->one("SELECT token,success_url,cancel_url,locale,credential_id FROM fizzpay_checkout_session WHERE order_id=? AND state IN ('OPEN','CHALLENGE') AND expires_at>UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1 FOR UPDATE", [$order['id']]);
            if ($old && $old['success_url'] === $success && $old['cancel_url'] === $cancel && $old['locale'] === $locale && (int) $old['credential_id'] === $credential) return $old['token'];
            Team::check(!$old,'已有未结束的会话，请先关闭原会话');
            $brand = $this->team->one('SELECT display_name,color,support_email,support_url,logo,logo_mime FROM fizzpay_checkout_brand WHERE shop_id=?',[$shop]);
            Team::check((bool) $brand,'请在运营后台配置该商户的收银台品牌');
            $brand['logo'] = $brand['logo'] === null ? null : base64_encode($brand['logo']);
            $token = bin2hex(random_bytes(24));
            $this->team->rows('INSERT INTO fizzpay_checkout_session(token,submitted_csrf,order_id,credential_id,success_url,cancel_url,locale,brand_snapshot,expires_at) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 30 MINUTE)', [$token,bin2hex(random_bytes(16)),$order['id'],$credential ?: null,$success,$cancel,$locale,json_encode($brand,JSON_THROW_ON_ERROR)]);
            return $token;
        });
    }

    public function get(string $token): array
    {
        return $this->team->one('SELECT c.*,o.shop_id,o.trade_no,o.merchant_reference,o.currency,o.amount,o.state AS order_state,s.name AS shop_name FROM fizzpay_checkout_session c JOIN fizzpay_order o ON o.id=c.order_id JOIN team_shop s ON s.id=o.shop_id WHERE c.token=?', [$token]);
    }

    public function refunds(int $shop, array $actor, string $trade): array
    {
        $rows = $this->team->rows("SELECT r.reference AS id,r.amount,o.currency,r.reason,r.state AS status,r.created_at AS createdAt FROM fizzpay_refund r JOIN fizzpay_order o ON o.id=r.order_id WHERE o.shop_id=? AND o.credential_id=? AND o.trade_no=? ORDER BY r.id DESC LIMIT 100", [$shop,$actor['api_credential'],$trade]);
        foreach ($rows as &$row) {
            $row['amount'] = Money::toApiValue((int) $row['amount'], $row['currency']);
            unset($row['currency']);
        }
        return $rows;
    }

    public function refund(int $shop, array $actor, string $trade, ?int $requested, string $reason): array
    {
        Team::check($reason !== '' && mb_strlen($reason) <= 120, 'INVALID_REFUND_REASON');
        return $this->team->tx(function () use ($shop,$actor,$trade,$requested,$reason): array {
            $this->actor($shop,$actor);
            $order = $this->team->one("SELECT * FROM fizzpay_order WHERE shop_id=? AND credential_id=? AND trade_no=? AND direction='payin' AND method='mock' FOR UPDATE", [$shop,$actor['api_credential'],$trade]);
            Team::check($order && $order['state']==='SUCCEEDED','ORDER_NOT_CAPTURED');
            $cases = $this->team->one("SELECT COALESCE(SUM(amount),0) AS held FROM fizzpay_dispute WHERE order_id=? AND state NOT IN ('COMPLETED','ACCEPTED','VOIDED','WON','LOST')", [$order['id']]);
            $remaining = (int) $order['captured'] - (int) $order['refunded'] - (int) $cases['held'];
            $amount = $requested ?? $remaining;
            Team::check($amount > 0 && $amount <= $remaining,'REFUND_EXCEEDS_CAPTURED');
            $reference = 'RF-' . strtoupper(bin2hex(random_bytes(9)));
            $finance = new Finance($this->team);
            $finance->post($shop,$order['currency'],['available'=>-$amount],$reference,'PAYMENT_REFUND');
            $this->team->rows('UPDATE fizzpay_order SET refunded=refunded+? WHERE id=?', [$amount,$order['id']]);
            $this->team->rows("INSERT INTO fizzpay_refund(order_id,reference,amount,reason,state) VALUES(?,?,?,?,'succeeded')", [$order['id'],$reference,$amount,$reason]);
            $this->event((int) $order['id'],'REFUND-' . $reference,'模拟退款成功',Money::display($amount,$order['currency']));
            $this->webhook((int) $order['credential_id'],$order,'payment_intent.refund_succeeded',$reference,['refundId'=>$reference,'amount'=>Money::toApiValue($amount,$order['currency'])]);
            return ['id'=>$reference,'amount'=>Money::toApiValue($amount,$order['currency']),'status'=>'succeeded','reason'=>$reason];
        });
    }

    public function sandboxSimulatePayin(string $token, string $csrf): void
    {
        $scope = $this->get($token);
        Team::check($scope && hash_equals($scope['submitted_csrf'], $csrf), '会话无效，请刷新');
        $this->team->tx(function () use ($scope): void {
            $order = $this->team->one('SELECT * FROM fizzpay_order WHERE id=? FOR UPDATE', [$scope['order_id']]);
            Team::check((bool) $order && $order['direction'] === 'payin', '订单无效');
            $session = $this->team->one('SELECT * FROM fizzpay_checkout_session WHERE id=? FOR UPDATE', [$scope['id']]);
            Team::check((bool) $session, '支付会话无效');
            if ($order['state'] === 'SUCCEEDED') {
                return;
            }
            $this->capture($order, $session);
        });
    }

    public function advance(string $token, string $csrf, string $action, bool $challenge): void
    {
        $scope = $this->get($token);
        Team::check($scope && hash_equals($scope['submitted_csrf'],$csrf),'会话无效，请刷新');
        $this->team->tx(function () use ($scope,$action,$challenge): void {
            $shop = (int) $scope['shop_id'];
            $this->team->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE', [$shop]);
            $order = $this->team->one('SELECT * FROM fizzpay_order WHERE id=? FOR UPDATE', [$scope['order_id']]);
            $session = $this->team->one('SELECT * FROM fizzpay_checkout_session WHERE id=? FOR UPDATE', [$scope['id']]);
            $state = $session['state'];
            if (in_array($state,['SUCCEEDED','CANCELLED'],true)) return;
            $now = gmdate('Y-m-d H:i:s');
            if ($action === 'cancel') {
                Team::check(in_array($state,['OPEN','CHALLENGE'],true),'支付已提交，正在等待结果');
                $this->team->rows("UPDATE fizzpay_checkout_session SET state='CANCELLED' WHERE id=?", [$session['id']]);
                if ($state === 'CHALLENGE') $this->team->rows("UPDATE fizzpay_order SET state='REQUIRES_CONFIRMATION' WHERE id=? AND state='REQUIRES_ACTION'", [$order['id']]);
                return;
            }
            if ($action === 'settle') {
                Team::check($state==='PROCESSING' && $session['ready_at'] <= $now,'支付仍在处理中');
                $this->capture($order,$session);
                return;
            }
            Team::check($session['expires_at'] > $now,'支付会话已过期');
            if ($state === 'PROCESSING') return;
            Team::check(($action==='confirm' && $state==='OPEN') || ($action==='challenge' && $state==='CHALLENGE'),'当前支付状态暂不可执行该动作');
            $this->mockMethod($shop,$order['currency'],(int) $order['amount']);
            if ($action==='confirm' && $challenge) {
                $this->team->rows("UPDATE fizzpay_checkout_session SET state='CHALLENGE' WHERE id=?", [$session['id']]);
                $this->team->rows("UPDATE fizzpay_order SET state='REQUIRES_ACTION' WHERE id=?", [$order['id']]);
                $this->event((int) $order['id'],'CHALLENGE','待付款人完成模拟验证');
                return;
            }
            $this->team->rows("UPDATE fizzpay_checkout_session SET state='PROCESSING',ready_at=UTC_TIMESTAMP()+INTERVAL 2 SECOND WHERE id=?", [$session['id']]);
            $this->team->rows("UPDATE fizzpay_order SET state='PROCESSING' WHERE id=?", [$order['id']]);
            $this->event((int) $order['id'],'PROCESSING','支付处理中');
        });
    }

    private function capture(array $order, array $session): void
    {
        $shop = (int) $order['shop_id'];
        $id = (int) $order['id'];
        $currency = $order['currency'];
        $amount = (int) $order['amount'];
        if ($order['state'] !== 'SUCCEEDED') {
            $finance = new Finance($this->team);
            $balance = $finance->lockBalance($shop,$currency);
            $net = $amount - (int) $order['fee'];
            $debt = min($net, (int) $balance['receivable']);
            $finance->post($shop, $currency, ['receivable' => -$debt, 'available' => $amount - $debt], $order['trade_no'], 'PAYMENT_CAPTURE');
            if ($order['fee']) {
                $finance->post($shop, $currency, ['available' => -(int) $order['fee']], $order['trade_no'], 'PAYMENT_FEE');
            }
            $this->team->rows("UPDATE fizzpay_order SET state='SUCCEEDED',captured=? WHERE id=?", [$amount,$id]);
            $this->event($id,'PAYMENT_CAPTURE','已捕获',Money::display($amount,$currency));
            $detail = $this->team->one('SELECT channel FROM fizzpay_order_detail WHERE order_id=?', [$id]);
            $body = OrderRef::refBodyFromPlatformTrade((string) $order['trade_no']);
            $channelReq = OrderRef::channelRequestNo(OrderRef::ACTION_PI, $body);
            $receipt = OrderRef::sandboxChannelReceiptNo($body);
            $this->team->rows('UPDATE fizzpay_order_detail SET payment_reference=? WHERE order_id=?', [$receipt, $id]);
            $evidence = json_encode([
                'environment' => 'demo',
                'upstreamRequest' => ['channelRequestNo' => $channelReq],
                'upstreamResponse' => ['channelReceiptNo' => $receipt],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->team->rows(
                "INSERT INTO fizzpay_channel_attempt(order_id,sequence_no,channel,provider,product,channel_reference,state,evidence) VALUES(?,1,?,'mock','模拟支付',?,'COMPLETED',?) ON DUPLICATE KEY UPDATE state='COMPLETED',channel_reference=VALUES(channel_reference),evidence=VALUES(evidence)",
                [$id, $detail['channel'], $channelReq, $evidence],
            );
            if ($session['credential_id']) $this->webhook((int) $session['credential_id'],$order,'payment_intent.succeeded');
        }
        $this->team->rows("UPDATE fizzpay_checkout_session SET state='SUCCEEDED' WHERE id=?", [$session['id']]);
    }

    private function webhook(int $id, array $order, string $type, ?string $reference = null, array $details = []): void
    {
        $credential = $this->team->one("SELECT public_id,webhook_url,subscriptions,webhook_secret FROM fizzpay_credential WHERE id=? AND shop_id=? AND state='ACTIVE'", [$id,$order['shop_id']]);
        if (!$credential || !$credential['webhook_url'] || !$credential['webhook_secret'] || !in_array($type,json_decode($credential['subscriptions'],true),true)) return;
        $event = bin2hex(random_bytes(16));
        $data = $details + ['tradeNo'=>$order['trade_no'],'merchantOrderNo'=>$order['merchant_reference'],'currency'=>$order['currency'],'amount'=>Money::toApiValue((int) $order['amount'],$order['currency']),'status'=>'succeeded'];
        $payload = json_encode(['id'=>$event,'type'=>$type,'data'=>$data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256',$payload,Identity::decrypt($credential['webhook_secret']));
        $this->team->rows('INSERT INTO fizzpay_webhook_event(event_id,order_id,credential_id,event_type,source_reference,payload,signature,destination) VALUES(?,?,?,?,?,?,?,?)', [$event,$order['id'],$id,$type,$reference ?? $type,$payload,$signature,$credential['webhook_url']]);
    }

    private function event(int $order, string $code, string $label, string $note = ''): void
    {
        $this->team->rows('INSERT INTO fizzpay_order_event(order_id,event_code,label,note) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE event_code=event_code', [$order,$code,$label,$note]);
    }

    private function mockMethod(int $shop, string $currency, int $amount): array
    {
        foreach ((new PaymentConfiguration($this->team))->shopMethods($shop, true, true) as $method) {
            if ($method['kind']==='PAYIN' && $method['code']==='mock' && in_array($currency,json_decode($method['currencies'],true),true)) return $method;
        }
        Team::check(false,'本商户暂无此币种的可用模拟支付方式');
    }

    private function candidates(int $shop, int $method, string $currency, int $amount): array
    {
        $items = (new PaymentConfiguration($this->team))->simulate($shop,$method,'dev_mock',$currency,'',$amount);
        return array_values(array_filter($items,static fn (array $row): bool => $row['match']==='候选' && $row['provider']==='mock'));
    }

    private function choose(array $candidates): array
    {
        Team::check((bool) $candidates,'当前订单没有可用模拟渠道');
        $first = $candidates[0]['priority'];
        $tier = array_values(array_filter($candidates,static fn (array $row): bool => $row['priority']===$first));
        $draw = random_int(1,array_sum(array_column($tier,'weight')));
        foreach ($tier as $row) {
            $draw -= (int) $row['weight'];
            if ($draw <= 0) return $row;
        }
        throw new \LogicException('模拟候选权重无效');
    }

    private function actor(int $shop, array $actor): void
    {
        if (isset($actor['api_credential'])) {
            $this->team->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE', [$shop]);
            $key = $this->team->one("SELECT c.id FROM fizzpay_credential c JOIN fizzpay_key_version k ON k.credential_id=c.id WHERE c.shop_id=? AND c.id=? AND c.state='ACTIVE' AND c.payin=1 AND k.key_id=? AND k.state='ACTIVE' FOR UPDATE", [$shop,$actor['api_credential'],$actor['key_id']]);
            Team::check((bool) $key, '收款凭证已失效');
            return;
        }
        $this->team->lockMerchantRight($shop,(int) $actor['user_id'],(int) $actor['version'],'docs');
    }

    private static function returnUrl(mixed $value): string
    {
        Team::check(is_string($value) && strlen($value)<=700 && filter_var($value,FILTER_VALIDATE_URL),'请填写有效的绝对回跳地址');
        $url = parse_url($value);
        $host = strtolower($url['host'] ?? '');
        Team::check(!isset($url['user']) && !isset($url['pass']) && ($url['scheme']==='https' || ($url['scheme']==='http' && in_array($host,['localhost','127.0.0.1','[::1]'],true))), '回跳须使用 HTTPS，回环测试地址可使用 HTTP');
        return $value;
    }
}
