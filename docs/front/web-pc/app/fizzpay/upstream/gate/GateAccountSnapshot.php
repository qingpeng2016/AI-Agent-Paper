<?php

declare(strict_types=1);

namespace app\fizzpay\upstream\gate;

/**
 * 用渠道已保存的 Gate 凭证读取支付账户余额、流水、收款订单、退款流水和提现记录。
 */
final class GateAccountSnapshot
{
    private const PAGE_SIZE = 20;

    /** @var array<string, string> */
    private const FINANCIAL = [
        'receipt_fi' => '收款',
        'giftCard_fi' => '礼品卡',
        'gift_voided' => '礼品卡作废',
        'reward_fi' => '奖励',
        'distribution_fi' => '下发',
        'refund_fi' => '退款',
        'refund_to_merchant_fi' => '退款到商户',
        'transfer_fi' => '划转',
        'convert_buy_fi' => '闪兑买入',
        'convert_sell_fi' => '闪兑卖出',
        'convert_refund_fi' => '闪兑退款',
        'otcRecharge_add_fi' => '法币充值',
        'fiatRecharge_add_fi' => '法币充值',
        'otcWithdraw_fi' => '法币提现',
        'disburse_fi' => '下发',
        'refund_disburse_failed_fi' => '下发失败退回',
        'dividend' => '理财派息',
        'agent_fee_fi' => '收益分成',
        'crypto_recharge_fi' => '加密充值',
        'fiat_pay' => '法币支付',
        'main_account_fee' => '主账户手续费',
        'main_account_refund_fee' => '主账户退手续费',
        'refund_fee_fi' => '手续费',
        'refund_fee_return_fi' => '退还手续费',
        'others_fi' => '其他',
    ];

    /**
     * @param array<string, mixed> $channel
     *
     * @return array{
     *     start: string,
     *     end: string,
     *     page: int,
     *     merchantId: string,
     *     balance: array{ok: bool, error: string, rows: list<array{currency: string, available: string, frozen: string, total: string}>},
     *     lists: array<string, array{ok: bool, error: string, total: string, rows: list<array<string, string>>}>
     * }
     */
    public function load(array $channel, string $startRaw, string $endRaw, int $page): array
    {
        [$start, $end, $startMs, $endMs] = $this->range($startRaw, $endRaw);
        $page = max(1, min(200, $page));
        $emptyList = static fn (): array => ['ok' => true, 'error' => '', 'total' => '', 'rows' => []];
        $out = [
            'start' => $start,
            'end' => $end,
            'page' => $page,
            'merchantId' => '',
            'balance' => ['ok' => true, 'error' => '', 'rows' => []],
            'lists' => [
                'ledger' => $emptyList(),
                'orders' => $emptyList(),
                'refunds' => $emptyList(),
                'withdrawals' => $emptyList(),
            ],
        ];
        if (trim((string) ($channel['public_client'] ?? '')) === '' || trim((string) ($channel['secret'] ?? '')) === '') {
            $message = '请先在渠道详情保存 Client ID 和 Payment API Secret。';
            $out['balance'] = ['ok' => false, 'error' => $message, 'rows' => []];
            foreach ($out['lists'] as $key => $list) {
                $out['lists'][$key] = ['ok' => false, 'error' => $message, 'total' => '', 'rows' => []];
            }

            return $out;
        }

        $client = new GateHttpClient(
            GateHttpClient::resolveBaseUrl((string) ($channel['api_base_url'] ?? ''), (string) ($channel['upstream_env'] ?? 'sandbox')),
            (string) $channel['public_client'],
            (string) $channel['secret'],
        );
        $window = [
            'startTime' => (string) $startMs,
            'endTime' => (string) $endMs,
            'page' => (string) $page,
            'count' => (string) self::PAGE_SIZE,
        ];

        $balance = $this->call($client, 'v1/pay/balance/query', []);
        $out['balance'] = [
            'ok' => $balance['ok'],
            'error' => $balance['error'],
            'rows' => $balance['ok'] ? $this->balances($balance['data']) : [],
        ];

        $ledger = $this->call($client, 'v1/pay/bill/orderlist', $window + ['sortType' => 'pay_time_desc']);
        $out['lists']['ledger'] = $this->billList($ledger, false);
        $out['merchantId'] = $this->merchantId($ledger['data']);

        $refunds = $this->call($client, 'v1/pay/bill/orderlist', $window + [
            'financialType' => 'refund_fi',
            'sortType' => 'pay_time_desc',
        ]);
        $out['lists']['refunds'] = $this->billList($refunds, true);

        $orders = $this->call($client, 'payment/open/v1/pay/order/list', [
            'startTime' => (string) $startMs,
            'endTime' => (string) $endMs,
            'page' => (string) $page,
            'count' => (string) self::PAGE_SIZE,
        ]);
        $out['lists']['orders'] = $this->orderList($orders);

        $from = (int) floor($startMs / 1000);
        $to = (int) floor($endMs / 1000);
        $withdrawals = $this->call($client, 'v1/pay/wallet/withdrawals', [
            'from' => (string) $from,
            'to' => (string) $to,
            'limit' => (string) self::PAGE_SIZE,
            'offset' => (string) (($page - 1) * self::PAGE_SIZE),
        ]);
        $out['lists']['withdrawals'] = $this->withdrawalList($withdrawals);

        return $out;
    }

    /**
     * @return array{0: string, 1: string, 2: int, 3: int}
     */
    private function range(string $startRaw, string $endRaw): array
    {
        $today = gmdate('Y-m-d');
        $end = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endRaw) ? $endRaw : $today;
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startRaw) ? $startRaw : gmdate('Y-m-d', strtotime($end . ' UTC -6 days'));
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }
        $startTs = strtotime($start . ' 00:00:00 UTC');
        $endTs = strtotime($end . ' 23:59:59 UTC');
        if ($startTs === false || $endTs === false) {
            $endTs = strtotime($today . ' 23:59:59 UTC') ?: time();
            $startTs = $endTs - 6 * 86400;
            $start = gmdate('Y-m-d', $startTs);
            $end = gmdate('Y-m-d', $endTs);
        }
        if ($endTs - $startTs > 31 * 86400) {
            $startTs = $endTs - 30 * 86400;
            $start = gmdate('Y-m-d', $startTs);
        }

        return [$start, $end, $startTs * 1000, ($endTs * 1000) + 999];
    }

    /**
     * @param array<string, string> $query
     *
     * @return array{ok: bool, error: string, data: mixed}
     */
    private function call(GateHttpClient $client, string $path, array $query): array
    {
        try {
            return $this->interpret($client->get($path, $query));
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'data' => null];
        }
    }

    /**
     * @param array{http_status: int, raw: string, json: mixed} $res
     *
     * @return array{ok: bool, error: string, data: mixed}
     */
    private function interpret(array $res): array
    {
        $json = $res['json'];
        if (!is_array($json)) {
            $snippet = trim(substr((string) $res['raw'], 0, 180));

            return ['ok' => false, 'error' => $snippet !== '' ? $snippet : '上游返回无法解析', 'data' => null];
        }
        if (array_is_list($json)) {
            if ($res['http_status'] >= 400) {
                return ['ok' => false, 'error' => 'HTTP ' . $res['http_status'], 'data' => null];
            }

            return ['ok' => true, 'error' => '', 'data' => $json];
        }
        $status = strtoupper((string) ($json['status'] ?? ''));
        $code = (string) ($json['code'] ?? '');
        $failed = $res['http_status'] >= 400
            || ($status !== '' && $status !== 'SUCCESS')
            || ($code !== '' && !in_array($code, ['000000', 'SUCCESS', '200'], true));
        if ($failed) {
            $message = trim((string) ($json['errorMessage'] ?? $json['message'] ?? $json['label'] ?? ''));
            if ($message === '') {
                $message = 'HTTP ' . $res['http_status'] . ($code !== '' ? ' · ' . $code : '');
            }

            return ['ok' => false, 'error' => $message, 'data' => $json['data'] ?? null];
        }

        return ['ok' => true, 'error' => '', 'data' => $json['data'] ?? $json];
    }

    /**
     * @return list<array{currency: string, available: string, frozen: string, total: string}>
     */
    private function balances(mixed $data): array
    {
        $items = [];
        if (is_array($data) && isset($data['balance_list']) && is_array($data['balance_list'])) {
            $items = $data['balance_list'];
        } elseif (is_array($data) && array_is_list($data)) {
            $items = $data;
        } elseif (is_array($data)) {
            foreach ($data as $currency => $amount) {
                if (is_string($currency) && (is_string($amount) || is_numeric($amount))) {
                    $items[] = ['currency' => $currency, 'available' => (string) $amount];
                }
            }
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $currency = strtoupper(trim((string) ($item['currency'] ?? '')));
            if ($currency === '') {
                continue;
            }
            $available = $this->text($item['available'] ?? $item['avail'] ?? '');
            $frozen = $this->text($item['hold'] ?? $item['frozen'] ?? $item['locked'] ?? $item['freeze'] ?? '');
            $total = $this->text($item['total'] ?? '');
            if ($total === '' && $available !== '' && $frozen !== '' && is_numeric($available) && is_numeric($frozen)) {
                $total = $this->text((float) $available + (float) $frozen);
            }
            $rows[] = [
                'currency' => $currency,
                'available' => $available !== '' ? $available : '—',
                'frozen' => $frozen !== '' ? $frozen : '—',
                'total' => $total !== '' ? $total : ($available !== '' ? $available : '—'),
            ];
        }

        return $rows;
    }

    /**
     * @param array{ok: bool, error: string, data: mixed} $result
     *
     * @return array{ok: bool, error: string, total: string, rows: list<array<string, string>>}
     */
    private function billList(array $result, bool $refund): array
    {
        if (!$result['ok']) {
            return ['ok' => false, 'error' => $result['error'], 'total' => '', 'rows' => []];
        }
        $data = is_array($result['data']) ? $result['data'] : [];
        $items = $data['balance_history_item_list'] ?? $data['list'] ?? [];
        if (!is_array($items)) {
            $items = [];
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = (string) ($item['financialType'] ?? $item['financial_type'] ?? '');
            $rows[] = [
                'time' => $this->timeText($item['transactTime'] ?? $item['transact_time'] ?? 0),
                'type' => self::FINANCIAL[$type] ?? ($type !== '' ? $type : '—'),
                'amount' => $this->text($item['payAmount'] ?? $item['pay_amount'] ?? ''),
                'currency' => strtoupper($this->text($item['currency'] ?? '')),
                'balance' => $this->text($item['balance'] ?? $item['Balance'] ?? ''),
                'balanceCurrency' => strtoupper($this->text($item['balanceCurrency'] ?? $item['BalanceCurrency'] ?? '')),
                'merchantTradeNo' => $this->text($item['merchantTradeNo'] ?? ''),
                'orderId' => $this->text($item['orderId'] ?? ''),
                'refundId' => $this->text($item['refund_gate_id'] ?? $item['refundGateId'] ?? ''),
                'status' => $this->text($item['status'] ?? ''),
                'payer' => $this->text($item['buyer'] ?? '') !== '' ? $this->text($item['buyer']) : $this->text($item['payer'] ?? ''),
                'chain' => $this->text($item['fullChain'] ?? $item['full_chain'] ?? ''),
                'hash' => $this->text($item['hash'] ?? ''),
                'address' => $this->text($item['address'] ?? ''),
            ];
        }
        $total = isset($data['total']) ? (string) $data['total'] : (string) count($rows);
        if ($refund && $total === '0') {
            $total = (string) count($rows);
        }

        return ['ok' => true, 'error' => '', 'total' => $total, 'rows' => $rows];
    }

    /**
     * @param array{ok: bool, error: string, data: mixed} $result
     *
     * @return array{ok: bool, error: string, total: string, rows: list<array<string, string>>}
     */
    private function orderList(array $result): array
    {
        if (!$result['ok']) {
            return ['ok' => false, 'error' => $result['error'], 'total' => '', 'rows' => []];
        }
        $data = is_array($result['data']) ? $result['data'] : [];
        $items = $data['orderList'] ?? $data['order_list'] ?? [];
        if (!is_array($items)) {
            $items = [];
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $status = $this->text($item['generalizedStatus'] ?? $item['status'] ?? '');
            $rows[] = [
                'time' => $this->timeText($item['create_time'] ?? $item['orderTime'] ?? 0),
                'merchantTradeNo' => $this->text($item['merchantTradeNo'] ?? ''),
                'orderId' => $this->text($item['orderId'] ?? ''),
                'status' => $status !== '' ? $status : '—',
                'orderAmount' => $this->text($item['orderAmount'] ?? ''),
                'orderCurrency' => strtoupper($this->text($item['orderCurrency'] ?? '')),
                'payAmount' => $this->text($item['payAmount'] ?? ''),
                'payCurrency' => strtoupper($this->text($item['payCurrency'] ?? '')),
                'receiveAmount' => $this->text($item['merchantSettleAmount'] ?? $item['receiveAmount'] ?? ''),
                'channel' => $this->text($item['payChannel'] ?? $item['newPayType'] ?? ''),
                'chain' => $this->text($item['chain'] ?? ''),
                'address' => $this->text($item['address'] ?? ''),
                'refundAmount' => $this->text($item['refund_amount'] ?? ''),
            ];
        }
        $total = (string) ($data['Total'] ?? $data['total'] ?? count($rows));

        return ['ok' => true, 'error' => '', 'total' => $total, 'rows' => $rows];
    }

    /**
     * @param array{ok: bool, error: string, data: mixed} $result
     *
     * @return array{ok: bool, error: string, total: string, rows: list<array<string, string>>}
     */
    private function withdrawalList(array $result): array
    {
        if (!$result['ok']) {
            return ['ok' => false, 'error' => $result['error'], 'total' => '', 'rows' => []];
        }
        $data = $result['data'];
        $items = [];
        if (is_array($data) && array_is_list($data)) {
            $items = $data;
        } elseif (is_array($data)) {
            $items = $data['list'] ?? $data['withdrawals'] ?? [];
        }
        if (!is_array($items)) {
            $items = [];
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rows[] = [
                'time' => $this->timeText($item['timestamp'] ?? $item['timestamp2'] ?? 0, true),
                'id' => $this->text($item['id'] ?? $item['withdraw_id'] ?? ''),
                'orderId' => $this->text($item['withdraw_order_id'] ?? ''),
                'currency' => strtoupper($this->text($item['currency'] ?? '')),
                'amount' => $this->text($item['amount'] ?? ''),
                'fee' => $this->text($item['fee'] ?? ''),
                'chain' => $this->text($item['chain'] ?? ''),
                'address' => $this->text($item['address'] ?? ''),
                'status' => $this->text($item['status'] ?? ''),
                'txid' => $this->text($item['txid'] ?? $item['tx_id'] ?? ''),
            ];
        }

        return ['ok' => true, 'error' => '', 'total' => (string) count($rows), 'rows' => $rows];
    }

    private function merchantId(mixed $data): string
    {
        if (!is_array($data)) {
            return '';
        }

        return $this->text($data['merchant_id'] ?? $data['merchantId'] ?? '');
    }

    private function text(mixed $value): string
    {
        if (is_bool($value) || $value === null) {
            return '';
        }
        if (is_array($value)) {
            return '';
        }
        $text = trim((string) $value);

        return $text === 'null' ? '' : $text;
    }

    private function timeText(mixed $value, bool $seconds = false): string
    {
        if (!is_numeric($value)) {
            return '—';
        }
        $n = (int) $value;
        if ($n <= 0) {
            return '—';
        }
        if (!$seconds && $n > 100000000000) {
            $n = (int) floor($n / 1000);
        }

        return gmdate('Y-m-d H:i:s', $n);
    }
}
