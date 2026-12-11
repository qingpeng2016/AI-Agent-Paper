<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDOException;

final class Finance
{
    public const COMPONENTS = ['available' => '可用余额', 'frozen' => '交易冻结中', 'receivable' => '应收欠款'];

    public function __construct(private Team $data) {}

    public function balances(int $shop): array
    {
        return array_column($this->data->rows('SELECT * FROM fizzpay_balance WHERE shop_id=? ORDER BY currency', [$shop]), null, 'currency');
    }

    /**
     * @param array<string, array<string, mixed>> $balances
     *
     * @return array{components: array<string, int>, partial: bool}
     */
    public function balancesInCurrency(array $balances, string $target, Treasury $treasury): array
    {
        $target = Money::currency($target);
        $totals = array_fill_keys(array_keys(self::COMPONENTS), 0);
        $partial = false;
        foreach ($balances as $currency => $row) {
            if (!is_string($currency) || !isset(Money::SYMBOLS[$currency])) {
                continue;
            }
            $hasBalance = false;
            foreach (array_keys(self::COMPONENTS) as $field) {
                if ((int) ($row[$field] ?? 0) !== 0) {
                    $hasBalance = true;
                    break;
                }
            }
            if (!$hasBalance) {
                continue;
            }
            $rate = $treasury->minorConversionRate($currency, $target);
            if ($rate === null) {
                $partial = true;
                continue;
            }
            foreach (array_keys(self::COMPONENTS) as $field) {
                $minor = (int) ($row[$field] ?? 0);
                if ($minor === 0) {
                    continue;
                }
                $converted = $treasury->convertMinor($minor, $currency, $target);
                if ($converted === null) {
                    $partial = true;
                    continue;
                }
                $totals[$field] += $converted;
            }
        }

        return ['components' => $totals, 'partial' => $partial];
    }

    public function recent(int $shop, string $direction): array
    {
        return $this->data->rows('SELECT * FROM fizzpay_order WHERE shop_id=? AND direction=? ORDER BY created_at DESC,id DESC LIMIT 5', [$shop, $direction]);
    }

    /**
     * 商户概览：近 N 日收款、付款按日曲线（主币单位）。
     *
     * @return array{days:list<string>,labels:list<string>,currencies:list<string>,payin_currencies:list<string>,payout_currencies:list<string>,payin:array<string,list<float>>,payout:array<string,list<float>>}
     */
    public function flowChart(int $shop, int $days = 7): array
    {
        $days = max(7, min(30, $days));
        $end = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        $start = $end->modify('-' . ($days - 1) . ' days');
        $dayList = [];
        for ($cursor = $start; $cursor <= $end; $cursor = $cursor->modify('+1 day')) {
            $dayList[] = $cursor->format('Y-m-d');
        }
        $rows = $this->data->rows(
            "SELECT DATE(created_at) AS day, direction, currency,
                    SUM(CASE WHEN direction = 'payin' THEN captured ELSE amount END) AS volume
             FROM fizzpay_order
             WHERE shop_id = ?
               AND created_at >= ?
               AND (
                    (direction = 'payin' AND captured > 0)
                    OR (direction = 'payout' AND state NOT IN ('FAILED', 'CANCELED'))
               )
             GROUP BY day, direction, currency",
            [$shop, $dayList[0] . ' 00:00:00'],
        );
        $bucket = ['payin' => [], 'payout' => []];
        $currencies = [];
        foreach ($rows as $row) {
            $direction = (string) $row['direction'];
            $currency = (string) $row['currency'];
            if (!isset($bucket[$direction]) || !isset(Money::SYMBOLS[$currency])) {
                continue;
            }
            if (!in_array($currency, $currencies, true)) {
                $currencies[] = $currency;
            }
            $bucket[$direction][$currency][(string) $row['day']] = (int) $row['volume'];
        }
        sort($currencies);
        $payin = [];
        $payout = [];
        foreach ($currencies as $currency) {
            $scale = Money::minorUnitScale($currency) ? 100.0 : 1.0;
            $precision = $scale > 1 ? 2 : 0;
            $payin[$currency] = [];
            $payout[$currency] = [];
            foreach ($dayList as $day) {
                $payin[$currency][] = round(($bucket['payin'][$currency][$day] ?? 0) / $scale, $precision);
                $payout[$currency][] = round(($bucket['payout'][$currency][$day] ?? 0) / $scale, $precision);
            }
        }
        $active = static function (array $seriesByCurrency): array {
            $active = [];
            foreach ($seriesByCurrency as $code => $series) {
                $sum = 0.0;
                foreach ($series as $value) {
                    $sum += (float) $value;
                }
                if ($sum > 0) {
                    $active[] = $code;
                }
            }
            sort($active);

            return $active;
        };

        $payinCurrencies = $active($payin);
        $payoutCurrencies = $active($payout);
        $currencies = $payinCurrencies;
        foreach ($payoutCurrencies as $code) {
            if (!in_array($code, $currencies, true)) {
                $currencies[] = $code;
            }
        }
        sort($currencies);

        return [
            'days' => $dayList,
            'labels' => array_map(static fn (string $day): string => substr($day, 5), $dayList),
            'currencies' => $currencies,
            'payin_currencies' => $payinCurrencies,
            'payout_currencies' => $payoutCurrencies,
            'payin' => $payin,
            'payout' => $payout,
        ];
    }

    public function analysis(int $shop, string $currency, string $component, string $start, string $end): array
    {
        $zone = new DateTimeZone('UTC');
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $start, $zone);
        $last = DateTimeImmutable::createFromFormat('!Y-m-d', $end, $zone);
        $today = new DateTimeImmutable('today', $zone);
        Team::check($first && $last && $start === $first->format('Y-m-d') && $end === $last->format('Y-m-d') && $first <= $last && $last <= $today && $first->diff($last)->days < 93, '请输入有效的 UTC 日期区间，最多查询 93 天');
        Team::check(isset(self::COMPONENTS[$component]), '请选择余额类别');
        $balance = $this->balances($shop)[$currency] ?? [];
        $coverage = $balance['coverage_start'] ?? null;
        $previous = $this->data->one('SELECT after_amount FROM fizzpay_ledger_entry WHERE shop_id=? AND currency=? AND component=? AND created_at<? ORDER BY created_at DESC,id DESC LIMIT 1', [$shop, $currency, $component, $start]);
        $closing = (int) ($previous['after_amount'] ?? 0);
        $rows = $this->data->rows('SELECT id,reference,event,delta,before_amount,after_amount,created_at FROM fizzpay_ledger_entry WHERE shop_id=? AND currency=? AND component=? AND created_at>=? AND created_at<? ORDER BY created_at,id', [$shop, $currency, $component, $start, $last->modify('+1 day')->format('Y-m-d')]);
        $ledger = [];
        foreach ($rows as $row) {
            $ledger[substr($row['created_at'], 0, 10)][] = $row;
        }
        $days = [];
        foreach (new DatePeriod($first, new DateInterval('P1D'), $last->modify('+1 day')) as $date) {
            $key = $date->format('Y-m-d');
            $entries = $ledger[$key] ?? [];
            $opening = $closing;
            $increased = $decreased = 0;
            $consistent = true;
            foreach ($entries as $entry) {
                $delta = (int) $entry['delta'];
                $after = (int) $entry['after_amount'];
                $consistent = $consistent && $closing === (int) $entry['before_amount'] && $closing + $delta === $after;
                $closing = $after;
                $increased += max($delta, 0);
                $decreased += max(-$delta, 0);
            }
            $state = match (true) {
                $coverage === null || $key < $coverage => '覆盖不足',
                !$consistent => '余额不连续',
                $key === $today->format('Y-m-d') => '当日进行中',
                default => '已生成',
            };
            $days[$key] = ['opening' => $opening, 'increase' => $increased, 'decrease' => $decreased, 'closing' => $closing, 'state' => $state, 'entries' => $entries];
        }
        $summary = [];
        $summaryProvisional = false;
        $dayStates = array_values(array_unique(array_column($days, 'state')));
        $reportableStates = ['已生成', '当日进行中'];
        $allReportable = $dayStates !== [] && array_diff($dayStates, $reportableStates) === [];
        if ($allReportable) {
            $summary = [
                'opening' => $days[$start]['opening'],
                'increase' => array_sum(array_column($days, 'increase')),
                'decrease' => array_sum(array_column($days, 'decrease')),
                'closing' => $days[$end]['closing'],
            ];
            $summaryProvisional = in_array('当日进行中', $dayStates, true);
        }
        return ['days' => $days, 'summary' => $summary, 'summaryProvisional' => $summaryProvisional, 'coverage' => $coverage];
    }

    public function banks(): array
    {
        return array_column($this->data->rows('SELECT * FROM fizzpay_platform_bank WHERE active=1 ORDER BY currency'), null, 'currency');
    }

    public function updateBank(array $data, bool $enabled, int $actor): void
    {
        $currency = Money::currency($data['currency'] ?? null);
        $fields = [];
        if ($enabled) {
            foreach (['bank' => 120, 'holder' => 120, 'bank_code' => 50, 'account_number' => 80] as $key => $limit) {
                $value = is_string($data[$key] ?? null) ? trim($data[$key]) : '';
                Team::check($value !== '' && mb_strlen($value) <= $limit, '请填写完整且有效的银行信息');
                $fields[$key] = $value;
            }
        }
        $this->data->tx(function () use ($currency, $enabled, $actor, $fields): void {
            $current = $this->data->one('SELECT id FROM fizzpay_platform_bank WHERE active_currency=? FOR UPDATE', [$currency]);
            if ($current) {
                $this->data->rows('UPDATE fizzpay_platform_bank SET active=0 WHERE id=?', [$current['id']]);
            }
            if ($enabled) {
                $this->data->rows('INSERT INTO fizzpay_platform_bank(currency,bank,holder,bank_code,account_number) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE bank=?,holder=?,active=1', [$currency, ...array_values($fields), $fields['bank'], $fields['holder']]);
            }
            $this->data->audit($actor, 0, '平台收款账户', $currency . ($enabled ? ' · 更新指引' : ' · 停用指引'));
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function depositPayinChannels(int $shop): array
    {
        $config = new PaymentConfiguration($this->data);
        $channels = [];
        foreach ($config->shopFlowSummaries($shop, 'PAYIN') as $group) {
            $chains = [];
            $chainsByCurrency = [];
            if (($group['flow'] ?? '') === PaymentConfiguration::FLOW_PAYMENT_INFO) {
                foreach ($group['currencies'] as $code) {
                    $code = (string) $code;
                    $perCurrency = PaymentConfiguration::depositChainsForCurrency($code);
                    $chainsByCurrency[$code] = $perCurrency;
                    foreach ($perCurrency as $chain) {
                        if (!in_array($chain, $chains, true)) {
                            $chains[] = $chain;
                        }
                    }
                }
                sort($chains);
            }
            $channels[] = [
                'flow' => (string) $group['flow'],
                'label' => PaymentConfiguration::flowLabel((string) $group['flow']),
                'currencies' => $group['currencies'],
                'countries' => $group['countries'],
                'countryOpen' => (bool) $group['country_open'],
                'amountMin' => $group['amount_min'],
                'amountMax' => $group['amount_max'],
                'amountMaxOpen' => (bool) $group['amount_max_open'],
                'chains' => $chains,
                'chainsByCurrency' => $chainsByCurrency,
            ];
        }

        return $channels;
    }

    public function deposits(int $shop): array
    {
        return $this->depositsWithPayin($shop);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function depositsWithPayin(int $shop): array
    {
        $rows = $this->data->rows('SELECT * FROM fizzpay_deposit WHERE shop_id=? ORDER BY id DESC LIMIT 100', [$shop]);
        foreach ($rows as &$row) {
            $row['payin'] = is_string($row['payin_snapshot'] ?? null) ? json_decode($row['payin_snapshot'], true) : ($row['payin_snapshot'] ?? null);
            if (!is_array($row['payin'])) {
                $row['payin'] = null;
            }
            $orderId = (int) ($row['order_id'] ?? 0);
            if ($orderId > 0) {
                $order = $this->data->one('SELECT trade_no,state,captured,amount,currency FROM fizzpay_order WHERE id=? AND shop_id=?', [$orderId, $shop]);
                if ($order) {
                    $row['order'] = $order;
                    $this->syncDepositOrderState((int) $row['id'], (string) $row['status'], $order);
                    $fresh = $this->data->one('SELECT status,received FROM fizzpay_deposit WHERE id=?', [$row['id']]);
                    if ($fresh) {
                        $row['status'] = (string) $fresh['status'];
                        $row['received'] = $fresh['received'];
                    }
                }
            } elseif (is_string($row['instruction'] ?? null)) {
                $row['instruction_bank'] = json_decode($row['instruction'], true);
            }
        }
        unset($row);

        return $rows;
    }

    private function syncDepositOrderState(int $depositId, string $depositStatus, array $order): void
    {
        $state = strtoupper((string) ($order['state'] ?? ''));
        if ($depositStatus === 'POSTED' || $depositStatus === 'CANCELLED') {
            return;
        }
        if ($state === 'SUCCEEDED') {
            $received = (int) ($order['captured'] ?? 0);
            if ($received <= 0) {
                $received = (int) ($order['amount'] ?? 0);
            }
            $this->data->rows("UPDATE fizzpay_deposit SET status='POSTED',received=? WHERE id=? AND status='PENDING'", [$received, $depositId]);
            return;
        }
        if (in_array($state, ['CANCELED', 'CANCELLED', 'FAILED'], true)) {
            $this->data->rows("UPDATE fizzpay_deposit SET status='CANCELLED' WHERE id=? AND status='PENDING'", [$depositId]);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createDepositPayin(int $shop, array $actor, array $data, string $panelReturnBase): int
    {
        $requestKey = (string) ($data['request_key'] ?? '');
        Team::check(preg_match('/^[a-f0-9]{32}$/D', $requestKey) === 1, '充值申请参数无效');
        $flow = trim((string) ($data['flow'] ?? ''));
        $currency = Money::currency($data['currency'] ?? null);
        $amount = Money::parse($data['amount'] ?? null, $currency);
        $country = strtoupper(trim((string) ($data['country'] ?? '')));
        $chain = strtoupper(trim((string) ($data['chain'] ?? '')));

        $channel = null;
        foreach ($this->depositPayinChannels($shop) as $candidate) {
            if ($candidate['flow'] === $flow) {
                $channel = $candidate;
                break;
            }
        }
        Team::check((bool) $channel, '当前没有可用的付款渠道');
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

        $reference = 'DP-' . strtoupper(bin2hex(random_bytes(8)));
        $body = [
            'merchantReference' => $reference,
            'flow' => $flow,
            'amount' => ['value' => $amount, 'currency' => $currency],
            'goods' => ['goodsName' => '商户余额充值', 'goodsDetail' => $reference],
            'locale' => 'zh-CN',
        ];
        if ($country !== '') {
            $body['country'] = $country;
        }
        if ($flow === PaymentConfiguration::FLOW_PAYMENT_INFO && $chain !== '') {
            $body['chain'] = $chain;
        }
        if ($flow === PaymentConfiguration::FLOW_HOSTED_CHECKOUT) {
            $base = rtrim($panelReturnBase, '/');
            $body['successUrl'] = $base . '/fizzpay/treasury/index.html?page=funds&tab=deposit&panel=1&merchant=1&saved=1';
            $body['cancelUrl'] = $base . '/fizzpay/treasury/index.html?page=funds&tab=deposit&panel=1&merchant=1';
        }

        $userId = (int) $actor['user_id'];
        $version = (int) $actor['version'];
        $existing = $this->data->one('SELECT id FROM fizzpay_deposit WHERE shop_id=? AND request_key=?', [$shop, $requestKey]);
        if ($existing) {
            return (int) $existing['id'];
        }

        $payin = MerchantOpenApi::createPaymentOrder($this->data, $shop, $body, 'dep-' . $requestKey);
        $tradeNo = trim((string) ($payin['id'] ?? ''));
        Team::check($tradeNo !== '', '付款单创建失败');

        return (int) $this->data->tx(function () use ($shop, $userId, $version, $requestKey, $reference, $currency, $amount, $flow, $payin, $tradeNo): int {
            $this->data->lockMerchantRight($shop, $userId, $version, 'deposit');
            $dup = $this->data->one('SELECT id FROM fizzpay_deposit WHERE shop_id=? AND request_key=? FOR UPDATE', [$shop, $requestKey]);
            if ($dup) {
                return (int) $dup['id'];
            }
            $order = $this->data->one('SELECT id FROM fizzpay_order WHERE shop_id=? AND trade_no=? FOR UPDATE', [$shop, $tradeNo]);
            Team::check((bool) $order, '未找到付款单记录');
            $snapshot = json_encode($payin, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $this->data->rows(
                'INSERT INTO fizzpay_deposit(shop_id,bank_id,reference,request_key,instruction,currency,amount,order_id,flow,payin_snapshot) VALUES(?,?,?,?,?,?,?,?,?,?)',
                [$shop, null, $reference, $requestKey, '{}', $currency, $amount, (int) $order['id'], $flow, $snapshot]
            );

            return (int) $this->data->db->lastInsertId();
        });
    }

    public function requestDeposit(int $shop, string $currency, int $amount, string $requestKey, int $actor, int $version): string
    {
        Team::check($amount > 0 && preg_match('/^[0-9a-f]{32}$/D', $requestKey) === 1, '充值申请参数无效');
        return $this->data->tx(function () use ($shop, $currency, $amount, $requestKey, $actor, $version): string {
            $this->data->lockMerchantRight($shop, $actor, $version, 'deposit');
            $existing = $this->data->one('SELECT reference,amount,currency FROM fizzpay_deposit WHERE shop_id=? AND request_key=? FOR UPDATE', [$shop, $requestKey]);
            if ($existing) {
                Team::check($existing['currency'] === $currency && (int) $existing['amount'] === $amount, '该申请已提交，请刷新后重试');
                return $existing['reference'];
            }
            $bank = $this->data->one('SELECT * FROM fizzpay_platform_bank WHERE active_currency=? FOR UPDATE', [$currency]);
            Team::check((bool) $bank, '该币种暂无收款账户');
            $reference = 'DP-' . strtoupper(bin2hex(random_bytes(8)));
            $this->data->rows('INSERT INTO fizzpay_deposit(shop_id,bank_id,reference,request_key,instruction,currency,amount) VALUES(?,?,?,?,?,?,?)', [$shop, $bank['id'], $reference, $requestKey, json_encode($bank, JSON_THROW_ON_ERROR), $currency, $amount]);
            return $reference;
        });
    }

    public function cancelDeposit(int $shop, int $id, int $actor, int $version): void
    {
        $this->data->tx(function () use ($shop, $id, $actor, $version): void {
            $this->data->lockMerchantRight($shop, $actor, $version, 'deposit');
            $deposit = $this->data->one('SELECT status FROM fizzpay_deposit WHERE shop_id=? AND id=? FOR UPDATE', [$shop, $id]);
            Team::check((bool) $deposit, '未找到此充值申请');
            Team::check(in_array($deposit['status'], ['PENDING', 'CANCELLED'], true), '此申请已进入核对流程');
            $this->data->rows("UPDATE fizzpay_deposit SET status='CANCELLED' WHERE id=?", [$id]);
        });
    }

    public function deposit(int $id): array
    {
        return $this->data->one('SELECT d.*,s.name AS shop_name FROM fizzpay_deposit d JOIN team_shop s ON s.id=d.shop_id WHERE d.id=?', [$id]);
    }

    public function reconcile(int $id, int $received, string $bankReference, string $evidence, bool $confirm, int $reviewer): string
    {
        Team::check($received > 0 && $bankReference !== '' && $evidence !== '' && mb_strlen($bankReference) <= 80 && mb_strlen($evidence) <= 120, '请填写有效的实收金额、银行流水号和证据编号');
        try {
            return $this->data->tx(function () use ($id, $received, $bankReference, $evidence, $confirm, $reviewer): string {
                $deposit = $this->data->one('SELECT * FROM fizzpay_deposit WHERE id=? FOR UPDATE', [$id]);
                Team::check((bool) $deposit, '未找到此充值申请');
                Team::check(empty($deposit['order_id']), '该申请已关联付款单，入账随支付结果自动更新');
                if ($deposit['status'] === 'POSTED') {
                    Team::check($confirm && $deposit['bank_reference'] === $bankReference && (int) $deposit['received'] === $received, '此申请已经入账');
                    return 'POSTED';
                }
                $post = $confirm && ($deposit['status'] === 'REVIEW' || ($deposit['status'] === 'PENDING' && $received === (int) $deposit['amount']));
                $status = $post ? 'POSTED' : 'REVIEW';
                $this->data->rows('UPDATE fizzpay_deposit SET status=?,received=?,bank_reference=?,evidence=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=?', [$status, $received, $bankReference, $evidence, $reviewer, $id]);
                if ($post) {
                    $this->post((int) $deposit['shop_id'], $deposit['currency'], ['available' => $received], $deposit['reference'], '充值到账');
                }
                $this->data->audit($reviewer, (int) $deposit['shop_id'], '预存款核对', $deposit['reference'] . ' · ' . $status);
                return $status;
            });
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('同一银行账户下的流水号已关联其他申请');
            }
            throw $exception;
        }
    }

    public function lockBalance(int $shop, string $currency): array
    {
        if (!$this->data->db->inTransaction()) throw new \LogicException('余额操作需要数据库事务');
        $this->data->rows('INSERT INTO fizzpay_balance(shop_id,currency,coverage_start) VALUES(?,?,UTC_DATE()) ON DUPLICATE KEY UPDATE coverage_start=coverage_start', [$shop, $currency]);
        return $this->data->one('SELECT * FROM fizzpay_balance WHERE shop_id=? AND currency=? FOR UPDATE', [$shop, $currency]);
    }

    public function post(int $shop, string $currency, array $changes, string $reference, string $event): void
    {
        $balance = $this->lockBalance($shop, $currency);
        foreach ($changes as $component => $delta) {
            if (!isset(self::COMPONENTS[$component])) throw new \LogicException('未知余额类别');
            if ($delta === 0) continue;
            $before = (int) $balance[$component];
            $after = $before + $delta;
            Team::check(is_int($after) && $after >= 0, '当前余额不足或超出可处理范围');
            $this->data->rows("UPDATE fizzpay_balance SET $component=? WHERE shop_id=? AND currency=?", [$after, $shop, $currency]);
            $this->data->rows('INSERT INTO fizzpay_ledger_entry(shop_id,currency,component,reference,event,delta,before_amount,after_amount) VALUES(?,?,?,?,?,?,?,?)', [$shop, $currency, $component, $reference, $event, $delta, $before, $after]);
        }
    }
}
