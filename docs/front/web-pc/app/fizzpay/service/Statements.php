<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DateTimeImmutable;
use DateTimeZone;

final class Statements
{
    public const CYCLES = ['DAILY' => '日账单', 'MONTHLY' => '月账单', 'CUSTOM' => '自定义周期'];

    public function __construct(private Team $data) {}

    public function normalize(string $cycle, string $start, string $end): array
    {
        $zone = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $zone);
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $start, $zone);
        Team::check(isset(self::CYCLES[$cycle]) && $from && $from->format('Y-m-d') === $start && $from <= $today, '请填写有效的账单周期及开始日期');
        if ($cycle === 'MONTHLY') {
            $from = $from->modify('first day of this month');
        }
        $to = match ($cycle) {
            'DAILY' => $from,
            'MONTHLY' => $from->modify('last day of this month'),
            'CUSTOM' => DateTimeImmutable::createFromFormat('!Y-m-d', $end, $zone),
        };
        Team::check($to && ($cycle !== 'CUSTOM' || $to->format('Y-m-d') === $end) && $from <= $to && $from->diff($to)->days <= 365, '请输入有效的账单结束日期，最多 366 天');
        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }

    public function generate(int $shop, string $currency, string $cycle, string $start, string $end, bool $newVersion = false): int
    {
        [$start, $end] = $this->normalize($cycle, $start, $end);
        return $this->data->tx(function () use ($shop, $currency, $cycle, $start, $end, $newVersion): int {
            $this->data->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE', [$shop]);
            $previous = $this->data->one('SELECT id,version,status FROM fizzpay_statement WHERE shop_id=? AND currency=? AND cycle=? AND starts=? AND ends=? ORDER BY version DESC LIMIT 1 FOR UPDATE', [$shop, $currency, $cycle, $start, $end]);
            $now = gmdate('Y-m-d H:i:s');
            $cutoff = min($now, $end . ' 23:59:59');
            $status = $end < substr($now, 0, 10) ? 'FINAL' : 'PROVISIONAL';
            if ($previous && !$newVersion && $previous['status'] === $status) {
                return (int) $previous['id'];
            }
            $openings = $this->data->rows('SELECT component,after_amount FROM (SELECT component,after_amount,ROW_NUMBER() OVER (PARTITION BY component ORDER BY created_at DESC,id DESC) AS rank_in_component FROM fizzpay_ledger_entry WHERE shop_id=? AND currency=? AND created_at<?) ranked WHERE rank_in_component=1', [$shop, $currency, $start]);
            $before = array_column($openings, 'after_amount', 'component');
            $entries = $this->data->rows('SELECT reference,event,component,delta,before_amount,after_amount,created_at FROM fizzpay_ledger_entry WHERE shop_id=? AND currency=? AND created_at>=? AND created_at<=? ORDER BY created_at,id', [$shop, $currency, $start, $cutoff]);
            $coverage = $this->data->one('SELECT coverage_start FROM fizzpay_balance WHERE shop_id=? AND currency=?', [$shop, $currency])['coverage_start'] ?? null;
            $totals = $references = [];
            foreach (Finance::COMPONENTS as $component => $label) {
                $opening = (int) ($before[$component] ?? 0);
                $totals[$component] = ['opening' => $opening, 'increase' => 0, 'decrease' => 0, 'closing' => $opening, 'consistent' => true];
            }
            foreach ($entries as $entry) {
                $total = &$totals[$entry['component']];
                $delta = (int) $entry['delta'];
                $after = (int) $entry['after_amount'];
                $total['consistent'] = $total['consistent'] && $total['closing'] === (int) $entry['before_amount'] && $total['closing'] + $delta === $after;
                $total['increase'] += max($delta, 0);
                $total['decrease'] += max(-$delta, 0);
                $total['closing'] = $after;
                unset($total);
                if ($entry['component'] === 'available') {
                    $references[$entry['reference']] = ($references[$entry['reference']] ?? 0) + $delta;
                }
            }
            $snapshot = compact('totals', 'entries', 'references', 'coverage');
            $version = (int) ($previous['version'] ?? 0) + 1;
            $this->data->rows('INSERT INTO fizzpay_statement(shop_id,currency,cycle,starts,ends,version,status,cutoff,snapshot) VALUES(?,?,?,?,?,?,?,?,?)', [$shop, $currency, $cycle, $start, $end, $version, $status, $cutoff, json_encode($snapshot, JSON_THROW_ON_ERROR)]);
            return (int) $this->data->db->lastInsertId();
        });
    }

    public function versions(int $shop, string $currency): array
    {
        return $this->data->rows('SELECT id,cycle,starts,ends,version,status FROM fizzpay_statement WHERE shop_id=? AND currency=? ORDER BY ends DESC,version DESC,id DESC LIMIT 100', [$shop, $currency]);
    }

    public function latestForPeriod(int $shop, string $currency, string $cycle, string $start, string $end): ?array
    {
        return $this->data->one(
            'SELECT id,version,status FROM fizzpay_statement WHERE shop_id=? AND currency=? AND cycle=? AND starts=? AND ends=? ORDER BY version DESC LIMIT 1',
            [$shop, $currency, $cycle, $start, $end],
        ) ?: null;
    }

    public function open(int $shop, int $id): array
    {
        $row = $this->data->one('SELECT * FROM fizzpay_statement WHERE shop_id=? AND id=?', [$shop, $id]);
        if ($row) {
            $row['data'] = json_decode($row['snapshot'], true, 512, JSON_THROW_ON_ERROR);
        }
        return $row;
    }

    /** @param array<string, mixed> $data */
    public static function formatDataForApi(array $data, string $currency): array
    {
        if (isset($data['totals']) && is_array($data['totals'])) {
            foreach ($data['totals'] as $comp => $total) {
                if (!is_array($total)) {
                    continue;
                }
                foreach (['opening', 'increase', 'decrease', 'closing'] as $field) {
                    if (isset($total[$field])) {
                        $data['totals'][$comp][$field] = Money::toApiValue((int) $total[$field], $currency);
                    }
                }
            }
        }
        if (isset($data['entries']) && is_array($data['entries'])) {
            foreach ($data['entries'] as $i => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                foreach (['delta', 'before_amount', 'after_amount'] as $field) {
                    if (isset($entry[$field])) {
                        $data['entries'][$i][$field] = Money::toApiValue((int) $entry[$field], $currency);
                    }
                }
            }
        }
        return $data;
    }

    public function csv(array $statement): string
    {
        $file = fopen('php://temp', 'w+b');
        fputcsv($file, ['币种', '账单版本', '截止时间 UTC'], escape: '');
        fputcsv($file, [$statement['currency'], $statement['version'], $statement['cutoff']], escape: '');
        $code = $statement['currency'];
        $major = static fn (int $minor): string => Money::majorPlain($minor, $code);
        fputcsv($file, ['余额类别', '期初', '增加', '减少', '期末'], escape: '');
        foreach ($statement['data']['totals'] as $comp => $total) {
            fputcsv($file, [Finance::COMPONENTS[$comp], $major((int) $total['opening']), $major((int) $total['increase']), $major((int) $total['decrease']), $major((int) $total['closing'])], escape: '');
        }
        fputcsv($file, ['时间 UTC', '业务参考号', '余额类别', '操作', '变动前', '变动', '变动后'], escape: '');
        $safe = static fn (string $value): string => preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
        foreach ($statement['data']['entries'] as $entry) {
            fputcsv($file, [$entry['created_at'], $safe($entry['reference']), $entry['component'], $safe($entry['event']), $major((int) $entry['before_amount']), $major((int) $entry['delta']), $major((int) $entry['after_amount'])], escape: '');
        }
        rewind($file);
        $csv = stream_get_contents($file);
        fclose($file);
        return "\xEF\xBB\xBF" . $csv;
    }
}
