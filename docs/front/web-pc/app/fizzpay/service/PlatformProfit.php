<?php

declare(strict_types=1);

namespace app\fizzpay\service;

/** 平台手续费收入与渠道成本、毛利汇总（运营工作台）。 */
final class PlatformProfit
{
    private const ORDER_FILTER = "
FROM fizzpay_order o
WHERE o.fee > 0
  AND (
    (o.direction = 'payin' AND o.captured > 0)
    OR (o.direction = 'payout' AND o.state NOT IN ('FAILED', 'CANCELED'))
  )";

    public function __construct(private Team $team)
    {
    }

    /**
     * @return array{
     *     summary: array{
     *         today: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>,
     *         month: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>,
     *         all: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>
     *     },
     *     rollup: array{
     *         orders_today: int,
     *         orders_month: int,
     *         orders_all: int,
     *         currencies: list<string>
     *     },
     *     series: array{
     *         days: list<string>,
     *         currencies: list<string>,
     *         merchant_fee: array<string, list<int>>,
     *         channel_fee: array<string, list<int>>,
     *         profit: array<string, list<int>>
     *     }
     * }
     */
    public function dashboard(int $seriesDays = 30): array
    {
        $summary = $this->summary();

        $series = $this->dailySeries($seriesDays);
        $this->attachDailyVolume($series, $seriesDays);

        return [
            'summary' => $summary,
            'rollup' => $this->rollup($summary),
            'series' => $series,
            'chart' => $this->chartPayload($series, 14),
        ];
    }

    /**
     * @param array{days:list<string>,currencies:list<string>,merchant_fee:array<string,list<int>>,channel_fee:array<string,list<int>>,profit:array<string,list<int>>} $series
     * @return array{days:list<string>,labels:list<string>,currencies:list<string>,merchant_fee:array<string,list<float>>,volume:array<string,list<float>>}
     */
    private function chartPayload(array $series, int $windowDays): array
    {
        $windowDays = max(7, min(30, $windowDays));
        $total = count($series['days']);
        $start = max(0, $total - $windowDays);
        $days = array_slice($series['days'], $start);
        $labels = array_map(static fn (string $d): string => substr($d, 5), $days);

        $toMajor = static function (array $values, string $currency) use ($start): array {
            $slice = array_slice($values, $start);
            $scale = Money::minorUnitScale($currency) ? 100.0 : 1.0;

            return array_map(static fn (int $v): float => round($v / $scale, $scale > 1 ? 2 : 0), $slice);
        };

        $merchant = [];
        $volume = [];
        foreach ($series['currencies'] as $currency) {
            $merchant[$currency] = $toMajor($series['merchant_fee'][$currency] ?? [], $currency);
            $volume[$currency] = $toMajor($series['volume'][$currency] ?? [], $currency);
        }

        return [
            'days' => $days,
            'labels' => $labels,
            'currencies' => $series['currencies'],
            'merchant_fee' => $merchant,
            'volume' => $volume,
        ];
    }

    /**
     * @return array{
     *     today: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>,
     *     month: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>,
     *     all: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>
     * }
     */
    public function summary(): array
    {
        return [
            'today' => $this->aggregateSince(gmdate('Y-m-d 00:00:00')),
            'month' => $this->aggregateSince(gmdate('Y-m-d 00:00:00', strtotime('-30 days UTC'))),
            'all' => $this->aggregateSince(null),
        ];
    }

    /**
     * @param array{
     *     today: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>,
     *     month: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>,
     *     all: list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>
     * } $summary
     * @return array{orders_today:int,orders_month:int,orders_all:int,currencies:list<string>}
     */
    private function rollup(array $summary): array
    {
        $sumOrders = static function (array $rows): int {
            $n = 0;
            foreach ($rows as $row) {
                $n += (int) $row['orders'];
            }

            return $n;
        };
        $currencies = [];
        foreach ($summary['all'] as $row) {
            $currencies[] = $row['currency'];
        }

        return [
            'orders_today' => $sumOrders($summary['today']),
            'orders_month' => $sumOrders($summary['month']),
            'orders_all' => $sumOrders($summary['all']),
            'currencies' => $currencies,
        ];
    }

    /**
     * @return array{
     *     days: list<string>,
     *     currencies: list<string>,
     *     merchant_fee: array<string, list<int>>,
     *     channel_fee: array<string, list<int>>,
     *     profit: array<string, list<int>>
     * }
     */
    private function dailySeries(int $days): array
    {
        $days = max(7, min(90, $days));
        $startDay = gmdate('Y-m-d', strtotime('-' . ($days - 1) . ' days UTC'));
        $sql = "
SELECT DATE(o.created_at) AS day,
       o.currency,
       SUM(o.fee) AS merchant_fee,
       SUM(o.channel_fee) AS channel_fee,
       SUM(o.fee - o.channel_fee) AS profit
" . self::ORDER_FILTER . ' AND o.created_at >= ? GROUP BY day, o.currency ORDER BY day, o.currency';
        $raw = $this->team->rows($sql, [$startDay . ' 00:00:00']);

        $dayList = [];
        for ($i = $days - 1; $i >= 0; --$i) {
            $dayList[] = gmdate('Y-m-d', strtotime('-' . $i . ' days UTC'));
        }

        $currencies = [];
        $bucket = [];
        foreach ($raw as $row) {
            $currency = (string) $row['currency'];
            $day = (string) $row['day'];
            if (!in_array($currency, $currencies, true)) {
                $currencies[] = $currency;
            }
            $bucket[$currency][$day] = [
                'merchant_fee' => (int) $row['merchant_fee'],
                'channel_fee' => (int) $row['channel_fee'],
                'profit' => (int) $row['profit'],
            ];
        }
        sort($currencies);

        $merchantFee = [];
        $channelFee = [];
        $profit = [];
        foreach ($currencies as $currency) {
            $merchantFee[$currency] = [];
            $channelFee[$currency] = [];
            $profit[$currency] = [];
            foreach ($dayList as $day) {
                $cell = $bucket[$currency][$day] ?? ['merchant_fee' => 0, 'channel_fee' => 0, 'profit' => 0];
                $merchantFee[$currency][] = $cell['merchant_fee'];
                $channelFee[$currency][] = $cell['channel_fee'];
                $profit[$currency][] = $cell['profit'];
            }
        }

        return [
            'days' => $dayList,
            'currencies' => $currencies,
            'merchant_fee' => $merchantFee,
            'channel_fee' => $channelFee,
            'profit' => $profit,
            'volume' => [],
        ];
    }

    /**
     * @param array{days:list<string>,currencies:list<string>,volume:array<string,list<int>>} $series
     */
    private function attachDailyVolume(array &$series, int $days): void
    {
        $days = max(7, min(90, $days));
        $startDay = gmdate('Y-m-d', strtotime('-' . ($days - 1) . ' days UTC'));
        $sql = "
SELECT DATE(o.created_at) AS day,
       o.currency,
       SUM(CASE WHEN o.direction = 'payin' THEN o.captured ELSE o.amount END) AS volume
FROM fizzpay_order o
WHERE (
    (o.direction = 'payin' AND o.captured > 0)
    OR (o.direction = 'payout' AND o.state NOT IN ('FAILED', 'CANCELED'))
  )
  AND o.created_at >= ?
GROUP BY day, o.currency
ORDER BY day, o.currency";
        $raw = $this->team->rows($sql, [$startDay . ' 00:00:00']);

        $bucket = [];
        $volumeCurrencies = [];
        foreach ($raw as $row) {
            $currency = (string) $row['currency'];
            $day = (string) $row['day'];
            if (!in_array($currency, $volumeCurrencies, true)) {
                $volumeCurrencies[] = $currency;
            }
            $bucket[$currency][$day] = (int) $row['volume'];
        }

        $currencies = $series['currencies'];
        foreach ($volumeCurrencies as $currency) {
            if (!in_array($currency, $currencies, true)) {
                $currencies[] = $currency;
            }
        }
        sort($currencies);
        $series['currencies'] = $currencies;

        $volume = [];
        foreach ($currencies as $currency) {
            $volume[$currency] = [];
            foreach ($series['days'] as $day) {
                $volume[$currency][] = $bucket[$currency][$day] ?? 0;
            }
            if (!isset($series['merchant_fee'][$currency])) {
                $series['merchant_fee'][$currency] = array_fill(0, count($series['days']), 0);
                $series['channel_fee'][$currency] = array_fill(0, count($series['days']), 0);
                $series['profit'][$currency] = array_fill(0, count($series['days']), 0);
            }
        }
        $series['volume'] = $volume;
    }

    /** @return list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}> */
    private function aggregateSince(?string $sinceUtc): array
    {
        $sql = '
SELECT o.currency,
       SUM(o.fee) AS merchant_fee,
       SUM(o.channel_fee) AS channel_fee,
       SUM(o.fee - o.channel_fee) AS profit,
       COUNT(*) AS orders
' . self::ORDER_FILTER;
        $args = [];
        if ($sinceUtc !== null) {
            $sql .= ' AND o.created_at >= ?';
            $args[] = $sinceUtc;
        }
        $sql .= ' GROUP BY o.currency ORDER BY o.currency';
        $rows = $this->team->rows($sql, $args);
        foreach ($rows as &$row) {
            $row['merchant_fee'] = (int) $row['merchant_fee'];
            $row['channel_fee'] = (int) $row['channel_fee'];
            $row['profit'] = (int) $row['profit'];
            $row['orders'] = (int) $row['orders'];
        }
        unset($row);

        return $rows;
    }

    /**
     * @param list<array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}> $rows
     * @return array<string, array{currency:string,merchant_fee:int,channel_fee:int,profit:int,orders:int}>
     */
    public static function indexByCurrency(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            $map[$row['currency']] = $row;
        }

        return $map;
    }
}