<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class Treasury
{
    public const RAILS = ['ACH' => 'ACH', 'SEPA' => 'SEPA', 'SWIFT' => 'SWIFT'];
    public const ONCHAIN_RAIL = 'ONCHAIN';
    public const CRYPTO_COUNTRY = 'WW';

    /** @var array<string, array{label: string, currencies: list<string>}> Gate 链类型 → 展示名与可选到账币种 */
    public const ONCHAIN_NETWORKS = [
        'BTC' => ['label' => 'Bitcoin 主网', 'currencies' => ['BTC']],
        'TRX' => ['label' => 'Tron (TRC20)', 'currencies' => ['USDT', 'USDC', 'TRX']],
        'ETH' => ['label' => 'Ethereum (ERC20)', 'currencies' => ['USDT', 'USDC', 'ETH']],
        'BSC' => ['label' => 'BSC (BEP20)', 'currencies' => ['USDT', 'USDC']],
        'POLYGON' => ['label' => 'Polygon (PoS)', 'currencies' => ['USDT', 'USDC', 'MATIC']],
    ];
    public const RESERVES = ['rolling' => '滚动保证金', 'fixed_reserve' => '固定保证金'];
    private Finance $finance;

    /** @var array<string, array<string, mixed>> */
    private array $merchantFxRateCache = [];

    /** @var array<string, ?string> */
    private array $minorPairRateCache = [];

    /** @var array<string, float>|null */
    private ?array $marketUsdQuotes = null;

    public function __construct(private Team $team)
    {
        $this->finance = new Finance($team);
    }

    public function accounts(int $shop, bool $approvedOnly = false, bool $withAddress = false): array
    {
        $approved = $approvedOnly ? " AND status='APPROVED'" : '';
        $cols = 'id,rail,currency,country,bank,holder,tail,evidence,status,reason,created_at';
        if ($withAddress) {
            $cols .= ',encrypted_account';
        }
        $rows = $this->team->rows('SELECT ' . $cols . ' FROM fizzpay_bank_account WHERE shop_id=?' . $approved . ' ORDER BY id DESC', [$shop]);
        if (!$withAddress) {
            return $rows;
        }

        return array_map(function (array $row): array {
            $payload = $this->decryptBankPayload((string) ($row['encrypted_account'] ?? ''));
            unset($row['encrypted_account']);
            $row['account'] = (string) ($payload['account'] ?? '');

            return $row;
        }, $rows);
    }

    /** 运营审核列表：shop=0 时返回全部商户账户并带 shop_label */
    public function accountsForReview(int $shop = 0): array
    {
        if ($shop > 0) {
            $label = $this->team->one('SELECT code AS label FROM team_shop WHERE id=?', [$shop]);
            $shopLabel = (string) ($label['label'] ?? '');

            return array_map(
                static fn (array $row): array => $row + ['shop_id' => $shop, 'shop_label' => $shopLabel],
                $this->accounts($shop),
            );
        }

        return $this->team->rows(
            'SELECT b.id,b.shop_id,b.rail,b.currency,b.country,b.bank,b.holder,b.tail,b.evidence,b.status,b.reason,b.created_at,s.code AS shop_label
             FROM fizzpay_bank_account b
             INNER JOIN team_shop s ON s.id=b.shop_id
             ORDER BY (b.status=\'PENDING\') DESC,b.id DESC',
        );
    }

    /** @return array<string, mixed> */
    public function bankAccountDetail(int $shop, int $id): array
    {
        $row = $this->team->one(
            'SELECT id,rail,currency,country,bank,holder,encrypted_account,tail,evidence,status,reason,created_at FROM fizzpay_bank_account WHERE shop_id=? AND id=?',
            [$shop, $id],
        );
        Team::check($row !== [], '账户不存在');
        $payload = $this->decryptBankPayload((string) $row['encrypted_account']);
        $onchain = $this->isOnchainAccount($row);
        $networkKey = $onchain ? $this->onchainNetworkKey($row) : '';

        return [
            'id' => (int) $row['id'],
            'rail' => (string) $row['rail'],
            'currency' => (string) $row['currency'],
            'country' => (string) $row['country'],
            'bank' => (string) $row['bank'],
            'holder' => (string) $row['holder'],
            'tail' => (string) $row['tail'],
            'evidence' => (string) $row['evidence'],
            'status' => (string) $row['status'],
            'reason' => (string) $row['reason'],
            'created_at' => (string) $row['created_at'],
            'account' => (string) ($payload['account'] ?? ''),
            'bank_code' => (string) ($payload['bank_code'] ?? ''),
            'onchain' => $onchain,
            'network_key' => $networkKey,
            'network_label' => $onchain ? (self::ONCHAIN_NETWORKS[$networkKey]['label'] ?? $row['bank']) : '',
            'decrypt_failed' => !empty($payload['decrypt_failed']),
        ];
    }

    /** @return array{account: string, bank_code: string, decrypt_failed?: true} */
    private function decryptBankPayload(string $sealed): array
    {
        try {
            $json = Identity::decrypt($sealed);
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            return [
                'account' => (string) ($data['account'] ?? ''),
                'bank_code' => (string) ($data['bank_code'] ?? ''),
            ];
        } catch (\DomainException|\JsonException) {
            return ['account' => '', 'bank_code' => '', 'decrypt_failed' => true];
        }
    }

    public function isOnchainAccount(array $account): bool
    {
        return ($account['rail'] ?? '') === self::ONCHAIN_RAIL || Money::isCrypto((string) ($account['currency'] ?? ''));
    }

    public function saveBank(int $shop, array $actor, array $data): void
    {
        if (($data['account_kind'] ?? 'fiat') === 'crypto') {
            $this->saveCryptoBank($shop, $actor, $data);
            return;
        }
        $id = (int) ($data['id'] ?? 0);
        $rail = self::text($data, 'rail', 12);
        $currency = Money::currency($data['currency'] ?? null);
        $country = strtoupper(self::text($data, 'country', 2));
        $bank = self::text($data, 'bank', 120);
        $holder = self::text($data, 'holder', 120);
        $evidence = self::text($data, 'evidence', 120);
        $account = strtoupper(str_replace(' ', '', self::text($data, 'account', 80)));
        $bankCode = strtoupper(str_replace(' ', '', self::text($data, 'bank_code', 50)));
        Team::check(isset(self::RAILS[$rail]) && preg_match('/^[A-Z]{2}$/D', $country), '请选择合适的轨道与国家代码');
        $valid = match ($rail) {
            'ACH' => $currency === 'USD' && $country === 'US' && preg_match('/^\d{4,17}$/D', $account) && preg_match('/^\d{9}$/D', $bankCode),
            'SEPA' => $currency === 'EUR' && preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D', $account) && str_starts_with($account, $country),
            'SWIFT' => preg_match('/^[A-Z0-9]{4,34}$/D', $account) && preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/D', $bankCode),
        };
        Team::check((bool) $valid, '银行账号或银行识别码不符合所选轨道');
        $sealed = Identity::encrypt(json_encode(['account' => $account, 'bank_code' => $bankCode], JSON_THROW_ON_ERROR));
        $tail = substr($account, -4);
        $this->team->tx(function () use ($shop, $actor, $id, $rail, $currency, $country, $bank, $holder, $evidence, $sealed, $tail): void {
            $this->lockActor($shop, $actor, 'bank');
            $values = [$rail, $currency, $country, $bank, $holder, $sealed, $tail, $evidence];
            if ($id) {
                $record = $this->team->one('SELECT status FROM fizzpay_bank_account WHERE shop_id=? AND id=? FOR UPDATE', [$shop, $id]);
                Team::check($record && in_array($record['status'], ['REJECTED', 'DISABLED'], true), '仅可修改被驳回或停用的本店账户');
                $this->team->rows("UPDATE fizzpay_bank_account SET rail=?,currency=?,country=?,bank=?,holder=?,encrypted_account=?,tail=?,evidence=?,status='PENDING',reason='' WHERE shop_id=? AND id=?", [...$values, $shop, $id]);
            } else {
                $this->team->rows('INSERT INTO fizzpay_bank_account(rail,currency,country,bank,holder,encrypted_account,tail,evidence,shop_id) VALUES(?,?,?,?,?,?,?,?,?)', [...$values, $shop]);
            }
            $this->team->audit((int) $actor['user_id'], $shop, '提交提现账户', $rail . ' ' . $currency . ' · 尾号 ' . $tail);
        });
    }

    public static function onchainCurrencies(string $network): array
    {
        return self::ONCHAIN_NETWORKS[$network]['currencies'] ?? [];
    }

    public function onchainNetworkKey(array $account): string
    {
        $bank = strtoupper((string) ($account['bank'] ?? ''));
        if (isset(self::ONCHAIN_NETWORKS[$bank])) {
            return $bank;
        }
        if (($account['currency'] ?? '') === 'BTC' || $bank === 'BITCOIN') {
            return 'BTC';
        }

        return 'TRX';
    }

    public static function onchainDisplayName(string $networkKey): string
    {
        return match (strtoupper($networkKey)) {
            'POLYGON' => 'Polygon',
            'ETH' => 'Ethereum',
            'TRX' => 'Tron',
            'BTC' => 'Bitcoin',
            'BSC' => 'BSC',
            default => $networkKey,
        };
    }

    public function saveCryptoBank(int $shop, array $actor, array $data): void
    {
        $id = (int) ($data['id'] ?? 0);
        $network = strtoupper(self::text($data, 'network', 12));
        Team::check(isset(self::ONCHAIN_NETWORKS[$network]), '请选择支持的链上网络');
        $currency = Money::currency($data['currency'] ?? null);
        Team::check(in_array($currency, self::onchainCurrencies($network), true), '到账币种与所选网络不匹配');
        $holder = self::text($data, 'holder', 120);
        $evidence = self::text($data, 'evidence', 120);
        $address = trim(self::text($data, 'account', 80));
        Team::check(self::validOnchainAddress($network, $address), '钱包地址与所选网络不匹配');
        $rail = self::ONCHAIN_RAIL;
        $country = self::CRYPTO_COUNTRY;
        $bank = $network;
        $bankCode = $network;
        $sealed = Identity::encrypt(json_encode(['account' => $address, 'bank_code' => $bankCode], JSON_THROW_ON_ERROR));
        $tail = substr($address, -4);
        $this->team->tx(function () use ($shop, $actor, $id, $rail, $currency, $country, $bank, $holder, $evidence, $sealed, $tail, $network): void {
            $this->lockActor($shop, $actor, 'bank');
            $values = [$rail, $currency, $country, $bank, $holder, $sealed, $tail, $evidence];
            if ($id) {
                $record = $this->team->one('SELECT status,rail,currency FROM fizzpay_bank_account WHERE shop_id=? AND id=? FOR UPDATE', [$shop, $id]);
                Team::check($record && in_array($record['status'], ['REJECTED', 'DISABLED'], true), '仅可修改被驳回或停用的本店账户');
                Team::check($this->isOnchainAccount($record), '账户类型与提交内容不一致');
                Team::check($this->onchainNetworkKey($record) === $network, '修正时不可更换链上网络');
                $this->team->rows("UPDATE fizzpay_bank_account SET rail=?,currency=?,country=?,bank=?,holder=?,encrypted_account=?,tail=?,evidence=?,status='PENDING',reason='' WHERE shop_id=? AND id=?", [...$values, $shop, $id]);
            } else {
                $this->team->rows('INSERT INTO fizzpay_bank_account(rail,currency,country,bank,holder,encrypted_account,tail,evidence,shop_id) VALUES(?,?,?,?,?,?,?,?,?)', [...$values, $shop]);
            }
            $this->team->audit((int) $actor['user_id'], $shop, '提交链上提现账户', $network . ' 链上 · 尾号 ' . $tail);
        });
    }

    public function legal(int $shop): array
    {
        return $this->team->one('SELECT legal_name,registration,country,evidence FROM fizzpay_shop_legal WHERE shop_id=?', [$shop]);
    }

    public function saveLegal(int $shop, int $actor, array $data): void
    {
        $legal = [
            'legal_name' => self::text($data, 'legal_name', 120), 'registration' => self::text($data, 'registration', 80),
            'country' => strtoupper(self::text($data, 'country', 2)), 'evidence' => self::text($data, 'evidence', 120),
        ];
        Team::check((bool) preg_match('/^[A-Z]{2}$/D', $legal['country']), '请输入两位注册国家代码');
        $this->team->tx(function () use ($shop, $actor, $legal): void {
            $this->lockShop($shop);
            $original = $this->legal($shop);
            if ($original === $legal) return;
            $this->team->rows('INSERT INTO fizzpay_shop_legal(shop_id,legal_name,registration,country,evidence) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE legal_name=?,registration=?,country=?,evidence=?', [$shop, ...array_values($legal), ...array_values($legal)]);
            $subject = array_diff_key($legal, ['evidence' => true]);
            if ($original && array_intersect_key($original, $subject) !== $subject) {
                $this->team->rows("UPDATE fizzpay_bank_account SET status='DISABLED',reason='法定主体变更，需重新提交审核' WHERE shop_id=? AND status='APPROVED'", [$shop]);
            }
            $this->team->audit($actor, $shop, '更新法定主体', '已核对主体字段');
        });
    }

    public function resealBankAccount(int $shop, array $actor, int $id, array $data): void
    {
        $row = $this->team->one(
            'SELECT id,rail,currency,country,bank,holder,evidence,encrypted_account,status FROM fizzpay_bank_account WHERE shop_id=? AND id=?',
            [$shop, $id],
        );
        Team::check($row !== [], '账户不存在');
        $broken = $this->decryptBankPayload((string) $row['encrypted_account']);
        Team::check(!empty($broken['decrypt_failed']), '该账户收款信息可读，无需补录');

        if ($this->isOnchainAccount($row)) {
            $network = $this->onchainNetworkKey($row);
            $address = trim(self::text($data, 'account', 80));
            Team::check(self::validOnchainAddress($network, $address), '钱包地址与所选网络不匹配');
            $sealed = Identity::encrypt(json_encode(['account' => $address, 'bank_code' => $network], JSON_THROW_ON_ERROR));
            $tail = substr($address, -4);
            $this->team->tx(function () use ($shop, $actor, $id, $sealed, $tail, $network): void {
                $this->lockActor($shop, $actor, 'bank');
                $this->team->rows(
                    "UPDATE fizzpay_bank_account SET encrypted_account=?,tail=?,status='PENDING',reason='' WHERE shop_id=? AND id=?",
                    [$sealed, $tail, $shop, $id],
                );
                $this->team->audit((int) $actor['user_id'], $shop, '补录提现账户收款信息', $network . ' 链上 · 尾号 ' . $tail);
            });

            return;
        }

        $rail = (string) $row['rail'];
        $currency = Money::currency($row['currency'] ?? null);
        $country = strtoupper((string) $row['country']);
        $account = strtoupper(str_replace(' ', '', self::text($data, 'account', 80)));
        $bankCode = strtoupper(str_replace(' ', '', self::text($data, 'bank_code', 50)));
        Team::check(isset(self::RAILS[$rail]) && preg_match('/^[A-Z]{2}$/D', $country), '账户轨道无效');
        $valid = match ($rail) {
            'ACH' => $currency === 'USD' && $country === 'US' && preg_match('/^\d{4,17}$/D', $account) && preg_match('/^\d{9}$/D', $bankCode),
            'SEPA' => $currency === 'EUR' && preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D', $account) && str_starts_with($account, $country),
            'SWIFT' => preg_match('/^[A-Z0-9]{4,34}$/D', $account) && preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/D', $bankCode),
        };
        Team::check((bool) $valid, '银行账号或银行识别码不符合所选轨道');
        $sealed = Identity::encrypt(json_encode(['account' => $account, 'bank_code' => $bankCode], JSON_THROW_ON_ERROR));
        $tail = substr($account, -4);
        $this->team->tx(function () use ($shop, $actor, $id, $sealed, $tail, $rail, $currency): void {
            $this->lockActor($shop, $actor, 'bank');
            $this->team->rows(
                "UPDATE fizzpay_bank_account SET encrypted_account=?,tail=?,status='PENDING',reason='' WHERE shop_id=? AND id=?",
                [$sealed, $tail, $shop, $id],
            );
            $this->team->audit((int) $actor['user_id'], $shop, '补录提现账户收款信息', $rail . ' ' . $currency . ' · 尾号 ' . $tail);
        });
    }

    public function deleteBank(int $shop, array $actor, int $id): void
    {
        $this->team->tx(function () use ($shop, $actor, $id): void {
            $this->lockActor($shop, $actor, 'bank');
            $bank = $this->team->one('SELECT id,status,tail FROM fizzpay_bank_account WHERE shop_id=? AND id=? FOR UPDATE', [$shop, $id]);
            Team::check($bank !== [], '账户不存在');
            Team::check(
                !$this->team->one('SELECT id FROM fizzpay_withdraw_quote WHERE shop_id=? AND account_id=? AND expires_at>UTC_TIMESTAMP() LIMIT 1', [$shop, $id]),
                '该账户存在未过期的提现报价，请稍后再试',
            );
            $used = $this->team->one('SELECT q.id FROM fizzpay_withdraw_quote q WHERE q.account_id=? LIMIT 1', [$id]);
            if ($used) {
                $this->team->rows("UPDATE fizzpay_bank_account SET status='DISABLED',reason='商户删除' WHERE shop_id=? AND id=?", [$shop, $id]);
            } else {
                $this->team->rows('DELETE FROM fizzpay_bank_account WHERE shop_id=? AND id=?', [$shop, $id]);
            }
            $this->team->audit((int) $actor['user_id'], $shop, '删除提现账户', '尾号 ' . $bank['tail']);
        });
    }

    public function reviewBank(int $shop, int $actor, int $id, bool $approve, string $reason): void
    {
        Team::check(mb_strlen($reason) <= 255 && ($approve || $reason !== ''), '拒绝账户时须填写审核原因');
        $this->team->tx(function () use ($shop, $actor, $id, $approve, $reason): void {
            $this->lockShop($shop);
            $bank = $this->team->one('SELECT status FROM fizzpay_bank_account WHERE shop_id=? AND id=? FOR UPDATE', [$shop, $id]);
            Team::check($bank && $bank['status'] === 'PENDING', '此提现账户已由其他运营人员处理或不存在');
            $status = $approve ? 'APPROVED' : 'REJECTED';
            $this->team->rows('UPDATE fizzpay_bank_account SET status=?,reason=? WHERE id=?', [$status, $reason, $id]);
            $this->team->audit($actor, $shop, '提现账户审核', "账户 #$id · $status");
        });
    }

    public function rate(string $sell, string $buy): array
    {
        if ($sell === $buy) {
            return ['rate' => '1', 'fee_bps' => 80];
        }
        $key = $sell . '|' . $buy;
        if (isset($this->merchantFxRateCache[$key])) {
            return $this->merchantFxRateCache[$key];
        }
        $row = $this->team->one(
            'SELECT rate,fee_bps FROM fizzpay_fx_rate WHERE sell_currency=? AND buy_currency=? AND effective_at<=UTC_TIMESTAMP() ORDER BY effective_at DESC LIMIT 1',
            [$sell, $buy],
        );
        $this->merchantFxRateCache[$key] = is_array($row) ? $row : [];

        return $this->merchantFxRateCache[$key];
    }

    /** 最小单位折算汇率（请求内缓存），供概览多字段换算。 */
    public function minorConversionRate(string $from, string $to): ?string
    {
        $from = Money::currency($from);
        $to = Money::currency($to);
        if ($from === $to) {
            return '1';
        }
        $pair = $from . '>' . $to;
        if (array_key_exists($pair, $this->minorPairRateCache)) {
            return $this->minorPairRateCache[$pair];
        }
        $rate = $this->resolveMinorConversionRate($from, $to, []);
        $this->minorPairRateCache[$pair] = $rate;

        return $rate;
    }

    /** 按「汇率管理」表将最小单位金额从 $from 折算为 $to（不含提现手续费）。 */
    public function convertMinor(int $amount, string $from, string $to): ?int
    {
        if ($amount === 0) {
            return 0;
        }
        $rate = $this->minorConversionRate($from, $to);
        if ($rate === null) {
            return null;
        }

        return $this->scaleMinorWithRate($amount, $from, $to, $rate);
    }

    /** @param array<string, true> $visited */
    private function resolveMinorConversionRate(string $from, string $to, array $visited): ?string
    {
        $pair = $from . '>' . $to;
        if (isset($visited[$pair])) {
            return null;
        }
        $visited[$pair] = true;
        $rule = $this->rate($from, $to);
        if (isset($rule['rate']) && (float) $rule['rate'] > 0) {
            return (string) $rule['rate'];
        }
        $reverse = $this->rate($to, $from);
        if (isset($reverse['rate']) && (float) $reverse['rate'] > 0) {
            return sprintf('%.12F', 1 / (float) $reverse['rate']);
        }
        foreach (['USD', 'USDT', 'CNY', 'EUR', 'BRL'] as $hub) {
            if ($hub === $from || $hub === $to) {
                continue;
            }
            $leg1 = $this->resolveMinorConversionRate($from, $hub, $visited);
            if ($leg1 === null) {
                continue;
            }
            $leg2 = $this->resolveMinorConversionRate($hub, $to, $visited);
            if ($leg2 === null) {
                continue;
            }

            return sprintf('%.12F', (float) $leg1 * (float) $leg2);
        }

        return $this->marketCrossRate($from, $to);
    }

    private function marketCrossRate(string $from, string $to): ?string
    {
        $rFrom = $this->marketQuotePerUsd($from);
        $rTo = $this->marketQuotePerUsd($to);
        if ($rFrom === null || $rTo === null || $rFrom <= 0) {
            return null;
        }

        return sprintf('%.12F', $rTo / $rFrom);
    }

    /** @return float|null 1 USD = ? quote（主币单位） */
    private function marketQuotePerUsd(string $quote): ?float
    {
        if ($quote === MarketRateFeed::STORAGE_BASE) {
            return 1.0;
        }
        $table = $this->marketUsdQuoteTable();
        if (!isset($table[$quote])) {
            return null;
        }
        $rate = $table[$quote];

        return $rate > 0 ? $rate : null;
    }

    /** @return array<string, float> */
    private function marketUsdQuoteTable(): array
    {
        if ($this->marketUsdQuotes !== null) {
            return $this->marketUsdQuotes;
        }
        $this->marketUsdQuotes = [MarketRateFeed::STORAGE_BASE => 1.0];
        try {
            foreach ($this->team->rows(
                'SELECT quote_currency, rate FROM fizzpay_market_rate WHERE base_currency=?',
                [MarketRateFeed::STORAGE_BASE],
            ) as $row) {
                $code = (string) $row['quote_currency'];
                $this->marketUsdQuotes[$code] = (float) $row['rate'];
            }
        } catch (\Throwable) {
        }

        return $this->marketUsdQuotes;
    }

    private function scaleMinorWithRate(int $amount, string $from, string $to, string $rate): int
    {
        $fromPrecision = $from === 'JPY' ? 1 : 100;
        $toPrecision = $to === 'JPY' ? 1 : 100;

        return (int) round(((float) $amount * (float) $rate * $toPrecision) / $fromPrecision);
    }

    private function applyFxMinor(int $amount, string $from, string $to, string $rate): ?int
    {
        if ($amount === 0) {
            return 0;
        }

        return $this->scaleMinorWithRate($amount, $from, $to, $rate);
    }

    public function quote(int $shop, array $actor, int $account, string $currency, int $amount): string
    {
        return $this->quoteToCurrency($shop, $actor, $account, $currency, '', $amount);
    }

    /** 按扣款币种可用余额，对所选提现币种给出汇率与可提金额。 */
    public function quoteAvailable(int $shop, array $actor, int $account, string $sell, string $buy): string
    {
        return $this->quoteToCurrency($shop, $actor, $account, $sell, $buy, null);
    }

    /** 按提现币种到账金额生成报价。 */
    public function quoteBuyAmount(int $shop, array $actor, int $account, string $sell, string $buy, string $rawAmount): string
    {
        $fx = $this->fxQuotePreview($shop, $sell, $buy);
        $buyNet = Money::parseWithin($rawAmount, $buy, (int) $fx['net']);
        Team::check($buyNet > 0, '请输入提现金额');
        Team::check($buyNet <= (int) $fx['net'], '提现金额超过可兑换数量');
        $available = (int) $fx['available'];
        $sellNet = $this->applyFxMinorInverse($buyNet, $sell, $buy, (string) $fx['rate']);
        Team::check($sellNet > 0, '提现金额过小');
        $feeBps = (int) $fx['fee_bps'];
        $gross = $sellNet;
        $fee = $feeBps > 0 ? intdiv($gross * $feeBps + 5000, 10000) : 0;
        while ($gross - $fee < $sellNet) {
            $gross++;
            Team::check($gross <= $available, '提现金额超过可兑换数量');
            $fee = intdiv($gross * $feeBps + 5000, 10000);
        }
        Team::check($gross > 0 && $gross <= $available, '提现金额超过可兑换数量');

        return $this->quoteToCurrency($shop, $actor, $account, $sell, $buy, $gross, $buyNet);
    }

    /** @return array{rate:string,fee_bps:int,net:int,available:int,rate_label:string,net_label:string} */
    public function fxQuotePreview(int $shop, string $sell, string $buy): array
    {
        $sell = Money::currency($sell);
        $buy = Money::currency($buy);
        [$rate, $feeBps] = $this->resolvedFx($shop, $sell, $buy);
        $available = (int) (($this->finance->balances($shop)[$sell] ?? [])['available'] ?? 0);
        $net = (int) ($this->applyFxMinor($available, $sell, $buy, $rate) ?? 0);
        Team::check($rate !== '' && (float) $rate > 0, '暂无该币对的有效汇率');

        return [
            'rate' => $rate,
            'fee_bps' => $feeBps,
            'net' => $net,
            'available' => $available,
            'rate_label' => '1 ' . $sell . ' = ' . $this->formatFxRate($rate) . ' ' . $buy,
            'net_label' => Money::formatMajor($net, $buy),
        ];
    }

    /** @return array{0:string,1:int} */
    private function resolvedFx(int $shop, string $sell, string $buy): array
    {
        $direct = $this->rate($sell, $buy);
        $feeBps = (int) ($direct['fee_bps'] ?? ($this->rate($buy, $sell)['fee_bps'] ?? 80));
        $rate = $this->minorConversionRate($sell, $buy);
        Team::check($rate !== null && (float) $rate > 0, '暂无该币对的有效汇率');
        if ($sell !== $buy) {
            $markup = (int) ($this->team->one('SELECT fx_markup FROM fizzpay_shop_settings WHERE shop_id=?', [$shop])['fx_markup'] ?? 0);
            if ($markup) {
                $rate = (string) $this->team->one(
                    'SELECT CAST(ROUND(CAST(? AS DECIMAL(20,10)) * (? / 10000.0000),10) AS DECIMAL(20,10)) AS rate',
                    [$rate, 10000 - $markup],
                )['rate'];
            }
        }

        return [(string) $rate, $feeBps];
    }

    private function formatFxRate(string $rate): string
    {
        return rtrim(rtrim(number_format((float) $rate, 8, '.', ''), '0'), '.') ?: '0';
    }

    private function applyFxMinorInverse(int $buyMinor, string $from, string $to, string $rate): int
    {
        $fromPrecision = $from === 'JPY' ? 1 : 100;
        $toPrecision = $to === 'JPY' ? 1 : 100;
        $den = (float) $rate * $toPrecision;
        Team::check($den > 0, '暂无该币对的有效汇率');

        return (int) ceil(($buyMinor * $fromPrecision) / $den);
    }

    private function quoteToCurrency(int $shop, array $actor, int $account, string $sell, string $buy, ?int $amount, ?int $buyNet = null): string
    {
        $sell = Money::currency($sell);
        return $this->team->tx(function () use ($shop, $actor, $account, $sell, $buy, $amount, $buyNet): string {
            $this->lockActor($shop, $actor, 'withdraw');
            $bank = $this->team->one("SELECT currency FROM fizzpay_bank_account WHERE shop_id=? AND id=? AND status='APPROVED' FOR UPDATE", [$shop, $account]);
            Team::check((bool) $bank, '请选择当前商户的已审核提现账户');
            $buy = $buy !== '' ? Money::currency($buy) : Money::currency((string) $bank['currency']);
            $balance = $this->finance->lockBalance($shop, $sell);
            $available = (int) $balance['available'];
            if ($amount === null) {
                $amount = $available;
            }
            Team::check($amount > 0 && $available >= $amount, '可用余额不足');
            [$rate, $feeBps] = $this->resolvedFx($shop, $sell, $buy);
            $fee = intdiv($amount * $feeBps + 5000, 10000);
            $cover = $this->applyFxMinor($amount - $fee, $sell, $buy, (string) $rate);
            Team::check($cover !== null && $cover > 0, '报价金额超出可处理范围');
            $net = $buyNet ?? $cover;
            Team::check($net > 0 && $net <= $cover, '报价金额超出可处理范围');
            $token = bin2hex(random_bytes(16));
            $this->team->rows(
                'INSERT INTO fizzpay_withdraw_quote(token,shop_id,account_id,sell_currency,buy_currency,gross,fee,net,rate,expires_at) VALUES(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)',
                [$token, $shop, $account, $sell, $buy, $amount, $fee, $net, $rate],
            );

            return $token;
        });
    }

    public function getQuote(int $shop, string $token): array
    {
        $row = $this->team->one('SELECT q.*,b.holder,b.tail,b.rail,b.currency,b.bank,b.encrypted_account,w.reference,w.state FROM fizzpay_withdraw_quote q JOIN fizzpay_bank_account b ON b.id=q.account_id LEFT JOIN fizzpay_withdrawal w ON w.quote_id=q.id WHERE q.shop_id=? AND q.token=?', [$shop, $token]);
        if (!$row) {
            return [];
        }
        $payload = $this->decryptBankPayload((string) ($row['encrypted_account'] ?? ''));
        unset($row['encrypted_account']);
        $row['account'] = (string) ($payload['account'] ?? '');

        return $row;
    }

    public function submitWithdrawal(int $shop, array $actor, string $token): string
    {
        (new Identity($this->team))->throttle('withdraw-verify:' . $actor['user_id']);
        return $this->team->tx(function () use ($shop, $actor, $token): string {
            $this->lockActor($shop, $actor, 'withdraw');
            $quote = $this->team->one('SELECT * FROM fizzpay_withdraw_quote WHERE shop_id=? AND token=? FOR UPDATE', [$shop, $token]);
            Team::check((bool) $quote, '未找到本店提现报价');
            $existing = $this->team->one('SELECT reference FROM fizzpay_withdrawal WHERE quote_id=?', [$quote['id']]);
            if ($existing) return $existing['reference'];
            Team::check($quote['expires_at'] > gmdate('Y-m-d H:i:s'), '报价已过期，请重新获取');
            $bank = $this->team->one('SELECT status FROM fizzpay_bank_account WHERE shop_id=? AND id=? FOR UPDATE', [$shop, $quote['account_id']]);
            Team::check($bank && $bank['status'] === 'APPROVED', '收款账户需要重新审核');
            $reference = 'WD-' . strtoupper(bin2hex(random_bytes(8)));
            $this->finance->post($shop, $quote['sell_currency'], ['available' => -(int) $quote['gross'], 'frozen' => (int) $quote['gross']], $reference, '提现资金预留');
            $this->team->rows('INSERT INTO fizzpay_withdrawal(quote_id,reference) VALUES(?,?)', [$quote['id'], $reference]);
            return $reference;
        });
    }

    /** @return list<string> */
    public function withdrawAccountLines(array $row): array
    {
        $accountNo = (string) (($row['account'] ?? '') !== '' ? $row['account'] : ($row['tail'] ?? ''));
        $ccy = (string) ($row['currency'] ?? $row['buy_currency'] ?? '');
        $network = $this->isOnchainAccount($row) ? self::onchainDisplayName($this->onchainNetworkKey($row)) : '';
        $lines = [];
        foreach ([$ccy, $network, $accountNo] as $line) {
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    public function withdrawAccountLabel(array $row): string
    {
        return implode("\n", $this->withdrawAccountLines($row));
    }

    public function withdrawals(int $shop = 0, array $filters = []): array
    {
        $where = [];
        $params = [];
        if ($shop > 0) {
            $where[] = 'q.shop_id=?';
            $params[] = $shop;
        }
        foreach (['currency' => 'q.buy_currency', 'state' => 'w.state'] as $key => $field) {
            if (!empty($filters[$key])) { $where[] = "$field=?"; $params[] = $filters[$key]; }
        }
        foreach (['start' => '>=', 'end' => '<='] as $key => $operator) {
            $date = $filters[$key] ?? '';
            if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                $where[] = "DATE(w.created_at)$operator?"; $params[] = $date;
            }
        }
        $sql = 'SELECT w.*,q.shop_id,q.sell_currency,q.buy_currency,q.gross,q.net,q.fee,b.tail,b.rail,b.currency,b.bank,b.encrypted_account,s.code AS shop_label FROM fizzpay_withdrawal w JOIN fizzpay_withdraw_quote q ON q.id=w.quote_id JOIN fizzpay_bank_account b ON b.id=q.account_id JOIN team_shop s ON s.id=q.shop_id';
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= " ORDER BY (w.state='PROCESSING') DESC, w.id DESC LIMIT 100";
        $rows = $this->team->rows($sql, $params);
        return array_map(function (array $row): array {
            $payload = $this->decryptBankPayload((string) ($row['encrypted_account'] ?? ''));
            unset($row['encrypted_account']);
            $row['account'] = (string) ($payload['account'] ?? '');

            return $row;
        }, $rows);
    }

    public function updateWithdrawalAmounts(int $shop, int $actor, int $id, array $data): void
    {
        $this->team->tx(function () use ($shop, $actor, $id, $data): void {
            $this->lockShop($shop);
            $record = $this->team->one(
                'SELECT w.id,w.state,w.reference,w.quote_id,q.sell_currency,q.buy_currency,q.gross,q.fee,q.net FROM fizzpay_withdrawal w JOIN fizzpay_withdraw_quote q ON q.id=w.quote_id WHERE w.id=? AND q.shop_id=? FOR UPDATE',
                [$id, $shop],
            );
            Team::check((bool) $record, '此商户下没有该提现单');
            Team::check($record['state'] === 'PROCESSING', '已到账或已驳回的提现不能修改');
            $net = $this->parseEditableAmount($data['net'] ?? '', (string) $record['buy_currency'], false);
            $fee = $this->parseEditableAmount($data['fee'] ?? '', (string) $record['sell_currency'], true);
            $gross = $this->parseEditableAmount($data['gross'] ?? '', (string) $record['sell_currency'], false);
            $oldGross = (int) $record['gross'];
            $this->team->rows('UPDATE fizzpay_withdraw_quote SET net=?,fee=?,gross=? WHERE id=? AND shop_id=?', [$net, $fee, $gross, (int) $record['quote_id'], $shop]);
            $delta = $gross - $oldGross;
            if ($delta !== 0) {
                $this->finance->post($shop, (string) $record['sell_currency'], ['available' => -$delta, 'frozen' => $delta], $record['reference'] . '-EDIT-' . bin2hex(random_bytes(3)), '提现金额调整');
            }
            $this->team->audit($actor, $shop, '修改提现', $record['reference']);
        });
    }

    private function parseEditableAmount(mixed $value, string $currency, bool $allowZero): int
    {
        $raw = str_replace([',', ' '], '', trim((string) $value));
        if ($allowZero && in_array($raw, ['0', '0.0', '0.00'], true)) {
            return 0;
        }
        return Money::parse($raw, $currency);
    }

    public function settleWithdrawal(int $shop, int $actor, int $id, string $state, string $reason): void
    {
        Team::check(in_array($state, ['SUCCEEDED','FAILED'], true) && mb_strlen($reason) <= 255 && ($state === 'SUCCEEDED' || $reason !== ''), '请确认到账或填写驳回原因');
        $this->team->tx(function () use ($shop, $actor, $id, $state, $reason): void {
            $this->lockShop($shop);
            $record = $this->team->one('SELECT w.state,w.reference,q.sell_currency,q.gross FROM fizzpay_withdrawal w JOIN fizzpay_withdraw_quote q ON q.id=w.quote_id WHERE w.id=? AND q.shop_id=? FOR UPDATE', [$id, $shop]);
            Team::check((bool) $record, '此商户下没有该提现单');
            if ($record['state'] === $state) return;
            Team::check($record['state'] === 'PROCESSING', '提现单已经有最终结果');
            $gross = (int) $record['gross'];
            $this->finance->post($shop, $record['sell_currency'], ['frozen' => -$gross, 'available' => $state === 'FAILED' ? $gross : 0], $record['reference'], $state === 'FAILED' ? '提现失败释放资金' : '提现执行结清');
            $this->team->rows('UPDATE fizzpay_withdrawal SET state=?,result_note=?,resolved_at=UTC_TIMESTAMP() WHERE id=?', [$state, $reason, $id]);
            $this->team->audit($actor, $shop, '确认提现', $record['reference'] . ' · ' . $state);
        });
    }

    public function reserveRule(int $shop, string $currency): array
    {
        return $this->team->one('SELECT * FROM fizzpay_reserve_rule WHERE shop_id=? AND currency=? AND starts_at<=UTC_TIMESTAMP() ORDER BY starts_at DESC LIMIT 1', [$shop, $currency]);
    }

    public function saveReserveRule(int $shop, int $actor, string $currency, array $data): void
    {
        $bps = filter_var($data['rolling_bps'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10000]]);
        $days = filter_var($data['hold_days'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
        Team::check($bps !== false && $days !== false, '滚动比例或持有天数无效');
        $target = trim((string) ($data['fixed_target'] ?? ''));
        $minor = in_array($target, ['0','0.0','0.00'], true) ? 0 : Money::parse($target, $currency);
        $starts = trim((string) ($data['starts_at'] ?? ''));
        if ($starts !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $starts, new \DateTimeZone('UTC'));
            Team::check($date && $date->format('Y-m-d\TH:i') === $starts, '生效时间须使用 UTC');
            $starts = $date->format('Y-m-d H:i:s');
        } else {
            $starts = gmdate('Y-m-d H:i:s');
        }
        $reason = self::text($data, 'reason', 255);
        $auto = isset($data['auto_fixed']) ? 1 : 0;
        $this->team->tx(function () use ($shop, $actor, $currency, $bps, $days, $minor, $starts, $reason, $auto): void {
            $this->lockShop($shop);
            Team::check(!$this->team->one('SELECT id FROM fizzpay_reserve_rule WHERE shop_id=? AND currency=? AND starts_at=?', [$shop, $currency, $starts]), '已有从相同时间生效的版本');
            $this->team->rows('INSERT INTO fizzpay_reserve_rule(shop_id,currency,rolling_bps,hold_days,fixed_target,auto_fixed,reason,starts_at) VALUES(?,?,?,?,?,?,?,?)', [$shop, $currency, $bps, $days, $minor, $auto, $reason, $starts]);
            $this->team->audit($actor, $shop, '保存保证金规则', $currency . ' · 版本 #' . $this->team->db->lastInsertId());
        });
    }

    public function fundFixed(int $shop, array $actor, string $currency, int $amount, string $key): void
    {
        Team::check((bool) preg_match('/^[a-f0-9]{32}$/D', $key), '缴纳请求无效');
        $this->team->tx(function () use ($shop, $actor, $currency, $amount, $key): void {
            $this->lockActor($shop, $actor, 'reserve_apply');
            $reference = 'RF-' . $key;
            $existing = $this->team->one("SELECT delta FROM fizzpay_ledger_entry WHERE shop_id=? AND currency=? AND component='fixed_reserve' AND reference=?", [$shop, $currency, $reference]);
            if ($existing) {
                Team::check((int) $existing['delta'] === $amount, '该缴纳请求已处理');
                return;
            }
            $balance = $this->finance->lockBalance($shop, $currency);
            $rule = $this->reserveRule($shop, $currency);
            $needed = max(0, (int) ($rule['fixed_target'] ?? 0) - (int) $balance['fixed_reserve']);
            Team::check($amount > 0 && $amount <= min($needed, (int) $balance['available']), '缴纳金额超过可补额度');
            $this->finance->post($shop, $currency, ['available' => -$amount, 'fixed_reserve' => $amount], $reference, '缴纳固定保证金');
        });
    }

    public function applications(int $shop, string $currency): array
    {
        return $this->team->rows('SELECT * FROM fizzpay_reserve_application WHERE shop_id=? AND currency=? ORDER BY id DESC LIMIT 100', [$shop, $currency]);
    }

    public function requestRelease(int $shop, array $actor, string $currency, string $category, int $amount, array $data): void
    {
        Team::check(isset(self::RESERVES[$category]), '请选择保证金类型');
        $reason = self::text($data, 'reason', 255);
        $key = self::text($data, 'request_key', 32);
        Team::check((bool) preg_match('/^[a-f0-9]{32}$/D', $key), '申请参数无效');
        $this->team->tx(function () use ($shop, $actor, $currency, $category, $amount, $reason, $key): void {
            $this->lockActor($shop, $actor, 'reserve_apply');
            $existing = $this->team->one('SELECT currency,category,amount FROM fizzpay_reserve_application WHERE shop_id=? AND request_key=?', [$shop, $key]);
            if ($existing) {
                Team::check($existing['currency'] === $currency && $existing['category'] === $category && (int) $existing['amount'] === $amount, '该请求已处理');
                return;
            }
            $balance = $this->finance->lockBalance($shop, $currency);
            $pending = (int) $this->team->one("SELECT COALESCE(SUM(amount),0) AS amount FROM fizzpay_reserve_application WHERE shop_id=? AND currency=? AND category=? AND state='PENDING'", [$shop, $currency, $category])['amount'];
            Team::check($amount > 0 && $amount <= (int) $balance[$category] - $pending, '申请金额超出可释放额度');
            $this->team->rows('INSERT INTO fizzpay_reserve_application(shop_id,currency,category,amount,requested_by,reason,request_key) VALUES(?,?,?,?,?,?,?)', [$shop, $currency, $category, $amount, $actor['user_id'], $reason, $key]);
        });
    }

    public function cancelRelease(int $shop, array $actor, int $id): void
    {
        $this->team->tx(function () use ($shop, $actor, $id): void {
            $this->lockActor($shop, $actor, 'reserve_apply');
            $request = $this->team->one('SELECT state FROM fizzpay_reserve_application WHERE shop_id=? AND id=? FOR UPDATE', [$shop, $id]);
            Team::check($request && in_array($request['state'], ['PENDING','CANCELLED'], true), '申请已处理或不存在');
            $this->team->rows("UPDATE fizzpay_reserve_application SET state='CANCELLED' WHERE id=?", [$id]);
        });
    }

    public function resolveRelease(int $shop, int $actor, int $id, bool $approve, string $reason): void
    {
        Team::check(mb_strlen($reason) <= 255 && ($approve || $reason !== ''), '驳回时请填写原因');
        $this->team->tx(function () use ($shop, $actor, $id, $approve, $reason): void {
            $this->lockShop($shop);
            $request = $this->team->one('SELECT * FROM fizzpay_reserve_application WHERE shop_id=? AND id=? FOR UPDATE', [$shop, $id]);
            Team::check((bool) $request, '未找到该商户申请');
            $state = $approve ? 'RELEASED' : 'REJECTED';
            if ($request['state'] === $state) return;
            Team::check($request['state'] === 'PENDING', '申请已经处理');
            if ($approve) {
                $amount = (int) $request['amount'];
                $currency = $request['currency'];
                $balance = $this->finance->lockBalance($shop, $currency);
                if ($request['category'] === 'rolling') {
                    $this->consumeRolling($shop, $currency, $amount, (int) $balance['rolling']);
                }
                $this->releaseToBalance($shop, $currency, $balance, $request['category'], $amount, 'RR-' . $id, '保证金释放');
            }
            $this->team->rows('UPDATE fizzpay_reserve_application SET state=?,review_note=?,reviewed_by=?,reviewed_at=UTC_TIMESTAMP() WHERE id=?', [$state, $reason, $actor, $id]);
            $this->team->audit($actor, $shop, '保证金释放审核', "申请 #$id · $state");
        });
    }

    public function reservePlans(int $shop, string $currency): array
    {
        return $this->team->rows('SELECT h.*,r.rolling_bps FROM fizzpay_reserve_hold h JOIN fizzpay_reserve_rule r ON r.id=h.rule_id WHERE h.shop_id=? AND h.currency=? ORDER BY (h.remaining>0) DESC,h.releases_at,h.id LIMIT 100', [$shop, $currency]);
    }

    public function releaseDue(int $shop, string $currency, int $actor = 0): int
    {
        return $this->team->tx(function () use ($shop, $currency, $actor): int {
            $this->lockShop($shop);
            $balance = $this->finance->lockBalance($shop, $currency);
            $plans = $this->team->rows('SELECT id,remaining FROM fizzpay_reserve_hold WHERE shop_id=? AND currency=? AND remaining>0 AND releases_at<=UTC_TIMESTAMP() ORDER BY releases_at,id LIMIT 100 FOR UPDATE', [$shop, $currency]);
            foreach ($plans as $plan) {
                $amount = (int) $plan['remaining'];
                $reference = 'RH-' . $plan['id'];
                $offset = $this->releaseToBalance($shop, $currency, $balance, 'rolling', $amount, $reference, '滚动保证金到期释放');
                $balance['rolling'] -= $amount;
                $balance['receivable'] -= $offset;
                $this->team->rows('UPDATE fizzpay_reserve_hold SET remaining=0 WHERE id=?', [$plan['id']]);
                $this->team->audit($actor, $shop, '滚动保证金到期释放', $reference);
            }
            return count($plans);
        });
    }

    private function consumeRolling(int $shop, string $currency, int $released, int $balance): void
    {
        $plans = $this->team->rows('SELECT id,remaining FROM fizzpay_reserve_hold WHERE shop_id=? AND currency=? AND remaining>0 ORDER BY releases_at,id FOR UPDATE', [$shop, $currency]);
        $unallocated = max(0, $balance - array_sum(array_column($plans, 'remaining')));
        $toConsume = max(0, $released - $unallocated);
        foreach ($plans as $plan) {
            if ($toConsume === 0) break;
            $deduction = min((int) $plan['remaining'], $toConsume);
            $this->team->rows('UPDATE fizzpay_reserve_hold SET remaining=remaining-? WHERE id=?', [$deduction, $plan['id']]);
            $toConsume -= $deduction;
        }
    }

    private function releaseToBalance(int $shop, string $currency, array $balance, string $category, int $amount, string $reference, string $event): int
    {
        Team::check($amount <= (int) $balance[$category], '当前保证金不足，请核对到期释放及其他申请');
        $offset = min($amount, (int) $balance['receivable']);
        $this->finance->post($shop, $currency, [$category => -$amount, 'receivable' => -$offset, 'available' => $amount - $offset], $reference, $event);
        return $offset;
    }

    public function reserveLedger(int $shop, string $currency): array
    {
        return $this->team->rows("SELECT component,reference,event,delta,before_amount,after_amount,created_at FROM fizzpay_ledger_entry WHERE shop_id=? AND currency=? AND component IN ('rolling','fixed_reserve') ORDER BY created_at DESC,id DESC LIMIT 100", [$shop, $currency]);
    }

    private function lockActor(int $shop, array $actor, string $right): array
    {
        return $this->team->lockMerchantRight($shop, (int) $actor['user_id'], (int) $actor['version'], $right);
    }

    private function lockShop(int $shop): void
    {
        Team::check((bool) $this->team->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE', [$shop]), '未找到该商户');
    }

    private static function text(array $data, string $name, int $limit): string
    {
        $value = $data[$name] ?? '';
        Team::check(is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= $limit, '请填写有效的完整资料');
        return trim($value);
    }

    private static function validOnchainAddress(string $network, string $address): bool
    {
        return match ($network) {
            'BTC' => self::validBtcAddress($address),
            'TRX' => preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/D', $address) === 1,
            'ETH', 'BSC', 'POLYGON' => preg_match('/^0x[a-fA-F0-9]{40}$/D', $address) === 1,
            default => false,
        };
    }

    private static function validBtcAddress(string $address): bool
    {
        if (preg_match('/^(1|3)[a-km-zA-HJ-NP-Z1-9]{25,34}$/D', $address) === 1) {
            return true;
        }

        return preg_match('/^bc1[a-z0-9]{25,87}$/Di', $address) === 1;
    }
}
