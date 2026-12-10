<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class Ledger
{
    /** @var array<string, string> */
    public const COMPONENTS = [
        'available' => '可用余额',
        'frozen' => '交易冻结',
        'receivable' => '应收欠款',
        'rolling' => '滚动保证金',
        'fixed_reserve' => '固定保证金',
    ];

    public function __construct(private Team $team) {}

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, limit: int}
     */
    public function listing(int $shop, string $currency, string $component, string $keyword, string $start, string $end, int $page): array
    {
        $where = [];
        $args = [];
        if ($shop > 0) {
            $where[] = 'e.shop_id=?';
            $args[] = $shop;
        }
        if ($currency !== '' && isset(Money::SYMBOLS[$currency])) {
            $where[] = 'e.currency=?';
            $args[] = $currency;
        }
        if ($component !== '' && isset(self::COMPONENTS[$component])) {
            $where[] = 'e.component=?';
            $args[] = $component;
        }
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $where[] = '(e.reference LIKE ? OR e.event LIKE ?)';
            $like = '%' . addcslashes($keyword, '%_\\') . '%';
            $args[] = $like;
            $args[] = $like;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $start)) {
            $where[] = 'e.created_at>=?';
            $args[] = $start . ' 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $end)) {
            $where[] = 'e.created_at<=?';
            $args[] = $end . ' 23:59:59';
        }
        $from = ' FROM fizzpay_ledger_entry e JOIN team_shop s ON s.id=e.shop_id' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $limit = 25;
        $page = max(1, min(10000, $page));
        $offset = ($page - 1) * $limit;
        $rows = $this->team->rows(
            'SELECT e.id, e.shop_id, s.name AS shop_name, s.code AS shop_code, e.currency, e.component, e.reference, e.event, e.delta, e.before_amount, e.after_amount, e.created_at'
            . $from . ' ORDER BY e.created_at DESC, e.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $args
        );
        $total = (int) ($this->team->one('SELECT COUNT(*) AS total' . $from, $args)['total'] ?? 0);

        return ['rows' => $rows, 'total' => $total, 'limit' => $limit];
    }
}
