<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DateTimeImmutable;
use DateTimeZone;

final class Trades
{
    public const STATE = [
        'REQUIRES_PAYMENT_METHOD' => '待支付方式', 'REQUIRES_CONFIRMATION' => '待确认',
        'REQUIRES_ACTION' => '待付款人操作', 'PROCESSING' => '处理中', 'REQUIRES_CAPTURE' => '待捕获',
        'SUCCEEDED' => '已成功', 'CANCELED' => '已取消', 'PAYMENT_FAILED' => '支付失败', 'FAILED' => '失败',
    ];

    public const REFUND_STATE = [
        'processing' => '处理中',
        'succeeded' => '已成功',
        'failed' => '失败',
    ];

    public static function stateLabel(string $state): string
    {
        $state = strtoupper(trim($state));

        return self::STATE[$state] ?? $state;
    }

    public static function refundStateLabel(string $state): string
    {
        $state = strtolower(trim($state));

        return self::REFUND_STATE[$state] ?? $state;
    }

    public function __construct(private Team $data) {}

    /** @return list<array<string, mixed>> */
    public function refundsForOrder(int $orderId): array
    {
        return $this->data->rows(
            'SELECT reference, upstream_reference, amount, reason, state, created_at FROM fizzpay_refund WHERE order_id=? ORDER BY id DESC',
            [$orderId],
        );
    }

    /** @return array{rows: list<array<string, mixed>>, total: int, page: int} */
    public function refundListing(?int $shop, array $filters): array
    {
        $where = ["o.direction='payin'"];
        $arguments = [];
        if ($shop !== null) {
            $where[] = 'o.shop_id=?';
            $arguments[] = $shop;
        }
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = addcslashes($search, '%_\\');
            $where[] = '(r.reference LIKE ? OR o.trade_no LIKE ? OR o.merchant_reference LIKE ? OR r.upstream_reference LIKE ?)';
            array_push($arguments, $like . '%', $like . '%', '%' . $like . '%', '%' . $like . '%');
        }
        if (!empty($filters['state'])) {
            $where[] = 'r.state=?';
            $arguments[] = (string) $filters['state'];
        }
        if (!empty($filters['currency'])) {
            $where[] = 'o.currency=?';
            $arguments[] = Money::currency((string) $filters['currency']);
        }
        $period = (int) ($filters['period'] ?? 30);
        if (in_array($period, [7, 30, 90], true)) {
            $where[] = 'r.created_at>=?';
            $arguments[] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify("-$period days")->format('Y-m-d H:i:s');
        }
        $page = max(1, min((int) ($filters['number'] ?? 1), 10000));
        $offset = ($page - 1) * 25;
        $from = ' FROM fizzpay_refund r JOIN fizzpay_order o ON o.id=r.order_id JOIN team_shop s ON s.id=o.shop_id WHERE ' . implode(' AND ', $where);

        return [
            'rows' => $this->data->rows(
                'SELECT r.reference, r.upstream_reference, r.amount, r.reason, r.state, r.created_at, o.trade_no, o.merchant_reference, o.currency, s.code AS shop_code, s.name AS shop_name'
                . $from . " ORDER BY r.created_at DESC,r.id DESC LIMIT 25 OFFSET $offset",
                $arguments,
            ),
            'total' => (int) $this->data->one('SELECT COUNT(*) AS total' . $from, $arguments)['total'],
            'page' => $page,
        ];
    }

    public function listing(string $direction, ?int $shop, array $filters): array
    {
        $where = ['o.direction=?'];
        $arguments = [$direction];
        if ($shop !== null) {
            $where[] = 'o.shop_id=?';
            $arguments[] = $shop;
        }
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = addcslashes($search, '%_\\');
            $where[] = '(o.trade_no LIKE ? OR o.merchant_reference LIKE ? OR d.payment_reference LIKE ?)';
            array_push($arguments, $like . '%', '%' . $like . '%', '%' . $like . '%');
        }
        foreach (['state' => 'o.state', 'currency' => 'o.currency', 'method' => 'o.method', 'channel' => 'd.channel'] as $field => $column) {
            if (!empty($filters[$field])) {
                $where[] = $column . '=?';
                $arguments[] = (string) $filters[$field];
            }
        }
        if (!empty($filters['amount'])) {
            Team::check(!empty($filters['currency']), '筛选金额前请选择币种');
            $where[] = 'o.amount=?';
            $arguments[] = Money::parse((string) $filters['amount'], Money::currency($filters['currency']));
        }
        $period = (int) ($filters['period'] ?? 30);
        if (in_array($period, [7, 30, 90], true)) {
            $where[] = 'o.created_at>=?';
            $arguments[] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify("-$period days")->format('Y-m-d H:i:s');
        }
        $page = max(1, min((int) ($filters['number'] ?? 1), 10000));
        $offset = ($page - 1) * 25;
        $from = ' FROM fizzpay_order o JOIN team_shop s ON s.id=o.shop_id LEFT JOIN fizzpay_order_detail d ON d.order_id=o.id WHERE ' . implode(' AND ', $where);
        return [
            'rows' => $this->data->rows(
                'SELECT o.*,s.code AS shop_code,s.name AS shop_name,d.channel,d.extra AS detail_extra,'
                . "(SELECT c.token FROM fizzpay_checkout_session c WHERE c.order_id=o.id ORDER BY c.id DESC LIMIT 1) AS pay_token"
                . $from . " ORDER BY o.created_at DESC,o.id DESC LIMIT 25 OFFSET $offset",
                $arguments,
            ),
            'total' => (int) $this->data->one('SELECT COUNT(*) AS total' . $from, $arguments)['total'],
            'page' => $page,
        ];
    }

    public function detail(string $direction, ?int $shop, string $trade): array
    {
        $from = "SELECT o.*,s.code AS shop_code,s.name AS shop_name,d.payment_reference,d.channel_request_reference,d.country,d.channel,d.extra,d.party_hint,(SELECT COALESCE(SUM(amount),0) FROM fizzpay_dispute x WHERE x.order_id=o.id AND x.state IN ('PENDING','OPEN','EVIDENCE')) AS disputed FROM fizzpay_order o JOIN team_shop s ON s.id=o.shop_id LEFT JOIN fizzpay_order_detail d ON d.order_id=o.id";
        [$canonical, $legacy] = OrderRef::platformTradePair($trade);

        return $shop === null
            ? $this->data->one($from . ' WHERE o.direction=? AND o.trade_no IN (?, ?)', [$direction, $canonical, $legacy])
            : $this->data->one($from . ' WHERE o.direction=? AND o.shop_id=? AND o.trade_no IN (?, ?)', [$direction, $shop, $canonical, $legacy]);
    }

    public function events(int $order): array
    {
        return $this->data->rows('SELECT event_code,label,note,occurred_at FROM fizzpay_order_event WHERE order_id=? ORDER BY occurred_at,id', [$order]);
    }

    public function attempts(int $order): array
    {
        return $this->data->rows(
            'SELECT a.id,a.order_id,a.sequence_no,a.provider,a.product,a.channel_reference,a.state,a.evidence,a.created_at,COALESCE(c.name,a.channel) AS channel FROM fizzpay_channel_attempt a LEFT JOIN fizzpay_channel c ON c.code=a.channel WHERE a.order_id=? ORDER BY a.sequence_no',
            [$order]
        );
    }

    public function disclose(array $order, int $actor): string
    {
        $party = $this->data->one('SELECT party_name FROM fizzpay_order_detail WHERE order_id=?', [$order['id']]);
        $name = $party['party_name'] ?? '';
        $this->data->audit($actor, (int) $order['shop_id'], '订单当事人读取', $order['trade_no'] . ($name !== '' ? ' · 已读取' : ' · 暂无资料'));
        return $name;
    }
}
