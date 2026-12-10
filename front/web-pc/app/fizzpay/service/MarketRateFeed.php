<?php

declare(strict_types=1);

namespace app\fizzpay\service;

/** 第三方市场汇率拉取与入库（Exchange It，免费层）。 */
final class MarketRateFeed
{
    public const SOURCE = 'exchangeit';

    public const BASE = 'USD';

    private const API = 'https://api.exchangeit.app/v3/rates/latest';

    /** 入库时 API 基准（交叉换算在展示层完成） */
    public const STORAGE_BASE = 'USD';

    /** @return list<string> 平台支持且在页面上展示的币种 */
    public static function syncCurrencies(): array
    {
        return array_keys(Money::SYMBOLS);
    }

    /** Exchange It 暂不提供的币种（仍展示，标记暂无数据） */
    private const API_SKIP = ['MATIC'];

    /** @return list<string> */
    public static function apiSyncCurrencies(): array
    {
        return array_values(array_filter(
            self::syncCurrencies(),
            static fn (string $c): bool => !in_array($c, self::API_SKIP, true),
        ));
    }

    public function __construct(private Team $team)
    {
    }

    /** @return array{ok:bool,pairs:int,message:string} */
    public function sync(): array
    {
        $started = gmdate('Y-m-d H:i:s');
        $syncId = $this->beginSync($started);
        try {
            $payload = $this->fetchLatest();
            $base = strtoupper((string) ($payload['base'] ?? self::BASE));
            $updatedAt = (string) ($payload['updatedAt'] ?? '');
            $rates = $payload['rates'] ?? [];
            if (!is_array($rates) || $rates === []) {
                throw new \RuntimeException('接口未返回汇率数据');
            }
            $count = 0;
            $fetchedAt = gmdate('Y-m-d H:i:s');
            foreach (self::syncCurrencies() as $quote) {
                if ($quote === $base) {
                    continue;
                }
                $apiId = self::apiSymbol($quote);
                if (!isset($rates[$apiId]) && !isset($rates[strtoupper($apiId)])) {
                    continue;
                }
                $row = $rates[$apiId] ?? $rates[strtoupper($apiId)];
                if (!is_array($row) || !isset($row['rate'])) {
                    continue;
                }
                $rate = (float) $row['rate'];
                if ($rate <= 0) {
                    continue;
                }
                $observed = (string) ($row['observedAt'] ?? $row['date'] ?? $updatedAt);
                $observedAt = $this->normalizeUtc($observed) ?? $fetchedAt;
                $prev = isset($row['previousClose']) ? (float) $row['previousClose'] : null;
                $chg = isset($row['changePercent']) ? (float) $row['changePercent'] : null;
                $this->team->rows(
                    'INSERT INTO fizzpay_market_rate(base_currency,quote_currency,rate,previous_close,change_percent,source,observed_at,fetched_at)
                     VALUES(?,?,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE rate=VALUES(rate),previous_close=VALUES(previous_close),change_percent=VALUES(change_percent),
                     source=VALUES(source),observed_at=VALUES(observed_at),fetched_at=VALUES(fetched_at)',
                    [$base, $quote, $rate, $prev, $chg, self::SOURCE, $observedAt, $fetchedAt],
                );
                $count++;
            }
            $this->finishSync($syncId, 'ok', 'pairs=' . $count, $count);

            return ['ok' => true, 'pairs' => $count, 'message' => 'ok'];
        } catch (\Throwable $e) {
            $this->finishSync($syncId, 'error', mb_substr($e->getMessage(), 0, 500), 0);

            return ['ok' => false, 'pairs' => 0, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return list<array{
     *   quote_currency:string,
     *   rate:?string,
     *   previous_close:?string,
     *   change_percent:?string,
     *   observed_at:?string,
     *   fetched_at:?string,
     *   inverse:?string,
     *   missing:bool
     * }>
     */
    public function dashboardRows(string $displayBase = self::BASE): array
    {
        $displayBase = strtoupper($displayBase);
        if (!isset(Money::SYMBOLS[$displayBase])) {
            $displayBase = self::BASE;
        }
        $currencies = self::syncCurrencies();
        $placeholders = implode(',', array_fill(0, count($currencies), '?'));
        $args = array_merge([self::STORAGE_BASE], $currencies);
        $stored = $this->team->rows(
            "SELECT quote_currency, rate, previous_close, change_percent, observed_at, fetched_at
             FROM fizzpay_market_rate
             WHERE base_currency=? AND quote_currency IN ($placeholders)",
            $args,
        );
        /** @var array<string, array{rate:float,previous_close:?float,change_percent:?float,observed_at:string,fetched_at:string}> */
        $usdLeg = [];
        foreach ($stored as $row) {
            $code = (string) $row['quote_currency'];
            $usdLeg[$code] = [
                'rate' => (float) $row['rate'],
                'previous_close' => $row['previous_close'] !== null ? (float) $row['previous_close'] : null,
                'change_percent' => $row['change_percent'] !== null ? (float) $row['change_percent'] : null,
                'observed_at' => (string) $row['observed_at'],
                'fetched_at' => (string) $row['fetched_at'],
            ];
        }
        $usdPerUsd = 1.0;
        $fallbackObserved = $stored !== [] ? (string) $stored[0]['observed_at'] : '';
        $fallbackFetched = $stored !== [] ? (string) $stored[0]['fetched_at'] : '';
        $usdLeg[self::STORAGE_BASE] = [
            'rate' => $usdPerUsd,
            'previous_close' => $usdPerUsd,
            'change_percent' => 0.0,
            'observed_at' => $fallbackObserved,
            'fetched_at' => $fallbackFetched,
        ];

        $out = [];
        foreach ($currencies as $quote) {
            if ($quote === $displayBase) {
                $out[] = [
                    'quote_currency' => $quote,
                    'rate' => '1',
                    'previous_close' => '1',
                    'change_percent' => '0',
                    'observed_at' => null,
                    'fetched_at' => null,
                    'inverse' => '1',
                    'missing' => false,
                ];
                continue;
            }
            if (!isset($usdLeg[$displayBase], $usdLeg[$quote])) {
                $out[] = [
                    'quote_currency' => $quote,
                    'rate' => null,
                    'previous_close' => null,
                    'change_percent' => null,
                    'observed_at' => null,
                    'fetched_at' => null,
                    'inverse' => null,
                    'missing' => true,
                ];
                continue;
            }
            $legBase = $usdLeg[$displayBase]['rate'];
            $legQuote = $usdLeg[$quote]['rate'];
            if ($legBase <= 0 || $legQuote <= 0) {
                $out[] = [
                    'quote_currency' => $quote,
                    'rate' => null,
                    'previous_close' => null,
                    'change_percent' => null,
                    'observed_at' => null,
                    'fetched_at' => null,
                    'inverse' => null,
                    'missing' => true,
                ];
                continue;
            }
            $rate = $legQuote / $legBase;
            $inverse = $legBase / $legQuote;
            $prevClose = null;
            $chg = null;
            $prevBase = $usdLeg[$displayBase]['previous_close'];
            $prevQuote = $usdLeg[$quote]['previous_close'];
            if ($prevBase !== null && $prevBase > 0 && $prevQuote !== null && $prevQuote > 0) {
                $prevRate = $prevQuote / $prevBase;
                $prevClose = $prevRate;
                if ($prevRate > 0) {
                    $chg = (($rate - $prevRate) / $prevRate) * 100;
                }
            } elseif ($displayBase === self::STORAGE_BASE) {
                $prevClose = $usdLeg[$quote]['previous_close'];
                $chg = $usdLeg[$quote]['change_percent'];
            }
            $observed = max($usdLeg[$displayBase]['observed_at'], $usdLeg[$quote]['observed_at']);
            $fetched = max($usdLeg[$displayBase]['fetched_at'], $usdLeg[$quote]['fetched_at']);
            $out[] = [
                'quote_currency' => $quote,
                'rate' => (string) $rate,
                'previous_close' => $prevClose !== null ? (string) $prevClose : null,
                'change_percent' => $chg !== null ? (string) $chg : null,
                'observed_at' => $observed,
                'fetched_at' => $fetched,
                'inverse' => (string) $inverse,
                'missing' => false,
            ];
        }

        return $out;
    }

    /** @return array{started_at:string,finished_at:?string,status:string,message:string,pairs_count:int}|null */
    public function lastSync(): ?array
    {
        $row = $this->team->one('SELECT started_at,finished_at,status,message,pairs_count FROM fizzpay_market_rate_sync ORDER BY id DESC LIMIT 1');

        return $row ? [
            'started_at' => (string) $row['started_at'],
            'finished_at' => $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
            'status' => (string) $row['status'],
            'message' => (string) $row['message'],
            'pairs_count' => (int) $row['pairs_count'],
        ] : null;
    }

    public static function apiSymbol(string $currency): string
    {
        return Money::isCrypto($currency) ? strtolower($currency) : strtoupper($currency);
    }

    /** @return array<string, mixed> */
    private function fetchLatest(): array
    {
        $symbols = array_values(array_filter(
            array_map(self::apiSymbol(...), self::apiSyncCurrencies()),
            static fn (string $s): bool => strtoupper($s) !== self::BASE,
        ));
        $query = http_build_query([
            'base' => self::BASE,
            'symbols' => implode(',', $symbols),
        ]);
        $url = self::API . '?' . $query;
        $context = stream_context_create([
            'http' => [
                'timeout' => 25,
                'header' => "User-Agent: FizzPay-MarketRates/1.0\r\nAccept: application/json\r\n",
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            throw new \RuntimeException('无法连接 Exchange It 汇率接口');
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new \RuntimeException('汇率接口返回非 JSON');
        }

        return $data;
    }

    private function beginSync(string $startedAt): int
    {
        $this->team->rows(
            'INSERT INTO fizzpay_market_rate_sync(started_at,status) VALUES(?,?)',
            [$startedAt, 'running'],
        );

        return (int) $this->team->db->lastInsertId();
    }

    private function finishSync(int $id, string $status, string $message, int $pairs): void
    {
        $this->team->rows(
            'UPDATE fizzpay_market_rate_sync SET finished_at=UTC_TIMESTAMP(),status=?,message=?,pairs_count=? WHERE id=?',
            [$status, $message, $pairs, $id],
        );
    }

    private function normalizeUtc(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            $dt = new \DateTimeImmutable($value);

            return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return null;
        }
    }
}