<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use think\file\UploadedFile;

final class Casebook
{
    public const DISPUTE_STATES = [
        'PENDING' => '待确认',
        'COMPLETED' => '已完成',
        'ACCEPTED' => '商户已接受',
        'VOIDED' => '已撤销',
        'OPEN' => '待确认',
        'EVIDENCE' => '待确认',
        'WON' => '已完成',
        'LOST' => '商户已接受',
    ];

    /** 争议是否仍为待确认（可修改 / 审核 / 商户接受） */
    public static function isPendingDisputeState(string $state): bool
    {
        return in_array($state, ['PENDING', 'OPEN', 'EVIDENCE'], true);
    }

    /** @return list<string> */
    private static function settledDisputeStates(): array
    {
        return ['COMPLETED', 'ACCEPTED', 'VOIDED', 'WON', 'LOST'];
    }
    public const LATE_STATES = ['PENDING'=>'待处理','REFUNDING'=>'退款处理中','RESOLVED'=>'已处理'];
    private const EVIDENCE_MAX_BYTES = 4_194_304;
    private const EVIDENCE_MAX_FILES = 8;

    public function __construct(private Team $team) {}

    public function listing(string $page, int $shop, string $state, string $trade, int $number): array
    {
        $from = $page === 'dispute' ? 'fizzpay_dispute' : 'fizzpay_late_payment';
        $orderBy = $page === 'dispute' ? 'd.opened_at' : 'd.arrived_at';
        $where = [];
        $args = [];
        if ($shop) { $where[] = 'o.shop_id=?'; $args[] = $shop; }
        if ($state !== '') { $where[] = 'd.state=?'; $args[] = $state; }
        if ($trade !== '') { $where[] = 'o.trade_no=?'; $args[] = $trade; }
        $query = " FROM $from d JOIN fizzpay_order o ON o.id=d.order_id JOIN team_shop s ON s.id=o.shop_id" . ($where ? ' WHERE ' . implode(' AND ',$where) : '');
        $limit = $page === 'dispute' ? 25 : 200;
        $offset = ($number - 1) * $limit;
        return ['rows'=>$this->team->rows("SELECT d.*,o.trade_no,o.currency,o.shop_id,s.name AS shop_name" . $query . " ORDER BY $orderBy DESC,d.id DESC LIMIT $limit OFFSET $offset",$args), 'total'=>(int) $this->team->one('SELECT COUNT(*) AS total'.$query,$args)['total'],'limit'=>$limit];
    }

    /** @return list<string> 站点相对 URL */
    public static function decodeEvidenceImages(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return array_values(array_filter($decoded, static fn ($u): bool => is_string($u) && $u !== ''));
            }
        }
        if (is_array($raw)) {
            return array_values(array_filter($raw, static fn ($u): bool => is_string($u) && $u !== ''));
        }

        return [];
    }

    /** 运营录入争议：按商户 + 完整平台订单号（trade_no）精确匹配 */
    public function searchPayinOrders(int $shop, string $search, int $limit = 25): array
    {
        if ($shop <= 0) {
            return [];
        }
        $tradeNo = trim($search);
        if ($tradeNo === '') {
            return [];
        }
        Team::check(mb_strlen($tradeNo) <= 72, '平台订单号过长');
        $rows = $this->team->rows(
            "SELECT o.id,o.trade_no,o.merchant_reference,o.currency,o.amount,o.captured,o.refunded,o.state,o.created_at,
                    d.payment_reference
             FROM fizzpay_order o
             LEFT JOIN fizzpay_order_detail d ON d.order_id=o.id
             WHERE o.shop_id=? AND o.direction='payin' AND o.state='SUCCEEDED' AND o.trade_no=?
             LIMIT ?",
            [$shop, $tradeNo, max(1, min(5, $limit))]
        );
        $walletAvailable = [];
        foreach ($rows as &$row) {
            $committed = (int) $this->team->one(
                "SELECT COALESCE(SUM(amount),0) AS total FROM fizzpay_dispute WHERE order_id=? AND state NOT IN ('COMPLETED','ACCEPTED','VOIDED','WON','LOST')",
                [(int) $row['id']]
            )['total'];
            $row['dispute_available'] = max(0, (int) $row['captured'] - (int) $row['refunded'] - $committed);
            $currency = (string) $row['currency'];
            if (!isset($walletAvailable[$currency])) {
                $wallet = $this->team->one('SELECT available FROM fizzpay_balance WHERE shop_id=? AND currency=?', [$shop, $currency]);
                $walletAvailable[$currency] = (int) ($wallet['available'] ?? 0);
            }
            $row['wallet_available'] = $walletAvailable[$currency];
        }
        unset($row);

        return $rows;
    }

    public function payinOrderExistsForOtherShop(int $shop, string $tradeNo): bool
    {
        $tradeNo = trim($tradeNo);
        if ($tradeNo === '') {
            return false;
        }
        $row = $this->team->one(
            "SELECT shop_id FROM fizzpay_order WHERE direction='payin' AND trade_no=? LIMIT 1",
            [$tradeNo]
        );

        return (bool) $row && (int) $row['shop_id'] !== $shop;
    }

    /**
     * @param list<UploadedFile|null> $evidenceFiles
     */
    public function open(int $actor, array $data, array $evidenceFiles = []): int
    {
        $trade = self::text($data,'trade',72);
        $note = self::text($data,'note',255);
        $shopId = isset($data['shop_id']) ? (int) $data['shop_id'] : 0;
        Team::check($evidenceFiles !== [], '请上传至少一张证据图片');
        $time = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify('+7 days');
        $preview = $this->team->one("SELECT shop_id,currency,state FROM fizzpay_order WHERE trade_no=? AND direction='payin'", [$trade]);
        Team::check($preview && $preview['state'] === 'SUCCEEDED', '仅已捕获收款可开立争议');
        if ($shopId > 0) {
            Team::check((int) $preview['shop_id'] === $shopId, '该平台订单号不属于所选商户');
        }
        $currency = (string) $preview['currency'];
        $freeze = self::moneyMinor($data, 'freeze_amount', 'freeze_minor', $currency);
        $deduct = self::moneyMinor($data, 'deduct_amount', 'deduct_minor', $currency);
        Team::check($freeze > 0 || $deduct > 0, '请填写冻结金额或扣除金额');

        return $this->team->tx(function () use ($actor,$trade,$note,$freeze,$deduct,$time,$evidenceFiles): int {
            $order = $this->team->one("SELECT * FROM fizzpay_order WHERE trade_no=? AND direction='payin' FOR UPDATE", [$trade]);
            Team::check($order && $order['state'] === 'SUCCEEDED','仅已捕获收款可开立争议');
            $shop = (int) $order['shop_id'];
            $currency = (string) $order['currency'];
            $committed = (int) $this->team->one(
                "SELECT COALESCE(SUM(amount),0) AS total FROM fizzpay_dispute WHERE order_id=? AND state NOT IN ('COMPLETED','ACCEPTED','VOIDED','WON','LOST')",
                [$order['id']]
            )['total'];
            Team::check($deduct <= (int) $order['captured'] - (int) $order['refunded'] - $committed,'扣除金额超出该订单可争议捕获金额');
            $finance = new Finance($this->team);
            $balance = $finance->lockBalance($shop, $currency);
            $available = (int) $balance['available'];
            if ($freeze > 0) {
                Team::check($available >= $freeze, '可用余额不足，无法冻结');
            }
            $pendingRef = 'pending-' . bin2hex(random_bytes(12));
            $this->team->rows(
                'INSERT INTO fizzpay_dispute(order_id,provider,provider_ref,amount,frozen_amount,fee,reason_code,evidence_due,note,evidence_images,state) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                [$order['id'], 'platform', $pendingRef, $deduct, $freeze, 0, '-', $time->format('Y-m-d H:i:s'), $note, '[]', 'PENDING']
            );
            $id = (int) $this->team->db->lastInsertId();
            $publicRef = 'DISPUTE-' . $id;
            $this->team->rows('UPDATE fizzpay_dispute SET provider_ref=? WHERE id=?', [$publicRef, $id]);
            $images = $this->persistEvidenceImages($shop, $id, $evidenceFiles);
            $this->team->rows('UPDATE fizzpay_dispute SET evidence_images=? WHERE id=?', [json_encode($images, JSON_THROW_ON_ERROR), $id]);
            $referenceKey = 'DISPUTE-' . $id;
            if ($freeze > 0) {
                $finance->post($shop, $currency, ['available' => -$freeze, 'frozen' => $freeze], $referenceKey, '争议开立冻结');
                $available -= $freeze;
            }
            $this->team->audit($actor,$shop,'录入争议',$trade . ' · ' . $publicRef);

            return $id;
        });
    }

    /**
     * @param list<UploadedFile|null> $files
     * @return list<string>
     */
    private function persistEvidenceImages(int $shopId, int $disputeId, array $files, bool $requireAtLeastOne = true): array
    {
        $saved = [];
        $base = dirname(__DIR__, 3) . '/public/static/dispute-evidence';
        $root = $base . '/' . $shopId;
        if (!is_dir($base)) {
            if (!@mkdir($base, 02775, true) && !is_dir($base)) {
                throw new \RuntimeException('无法创建证据根目录，请检查 public/static/dispute-evidence 目录权限（需 www 用户可写）');
            }
            @chmod($base, 02775);
        }
        if (!is_dir($root) && !@mkdir($root, 02775, true) && !is_dir($root)) {
            throw new \RuntimeException('无法创建商户证据目录，请检查 dispute-evidence 目录权限');
        }
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                continue;
            }
            Team::check(count($saved) < self::EVIDENCE_MAX_FILES, '证据图片最多 ' . self::EVIDENCE_MAX_FILES . ' 张');
            $mime = (string) $file->getMime();
            $ext = match ($mime) {
                'image/jpeg', 'image/jpg' => '.jpg',
                'image/png' => '.png',
                'image/webp' => '.webp',
                'image/gif' => '.gif',
                default => '',
            };
            Team::check($ext !== '', '仅支持 JPG、PNG、WebP、GIF 图片');
            Team::check($file->getSize() <= self::EVIDENCE_MAX_BYTES, '单张图片不能超过 4MB');
            $name = $disputeId . '-' . bin2hex(random_bytes(6)) . $ext;
            $file->move($root, $name);
            $saved[] = '/static/dispute-evidence/' . $shopId . '/' . $name;
        }
        if ($requireAtLeastOne) {
            Team::check($saved !== [], '请上传至少一张证据图片');
        }

        return $saved;
    }

    /**
     * @param list<UploadedFile|null> $evidenceFiles
     */
    public function updatePending(int $actor, int $id, array $data, array $evidenceFiles = []): void
    {
        $this->team->tx(function () use ($actor, $id, $data, $evidenceFiles): void {
            $row = $this->team->one(
                'SELECT d.*, o.shop_id, o.currency, o.captured, o.refunded, o.trade_no FROM fizzpay_dispute d JOIN fizzpay_order o ON o.id=d.order_id WHERE d.id=? FOR UPDATE',
                [$id]
            );
            Team::check((bool) $row, '未找到争议');
            Team::check(self::isPendingDisputeState((string) $row['state']), '仅待确认争议可修改');
            $shop = (int) $row['shop_id'];
            $currency = (string) $row['currency'];
            $freeze = self::moneyMinor($data, 'freeze_amount', 'freeze_minor', $currency);
            $deduct = self::moneyMinor($data, 'deduct_amount', 'deduct_minor', $currency);
            Team::check($freeze > 0 || $deduct > 0, '请填写冻结金额或扣除金额');
            $committed = (int) $this->team->one(
                "SELECT COALESCE(SUM(amount),0) AS total FROM fizzpay_dispute WHERE order_id=? AND id<>? AND state NOT IN ('COMPLETED','ACCEPTED','VOIDED','WON','LOST')",
                [(int) $row['order_id'], $id]
            )['total'];
            Team::check($deduct <= (int) $row['captured'] - (int) $row['refunded'] - $committed, '扣除金额超出该订单可争议捕获金额');
            $finance = new Finance($this->team);
            $oldFreeze = (int) $row['frozen_amount'];
            $delta = $freeze - $oldFreeze;
            if ($delta !== 0) {
                $balance = $finance->lockBalance($shop, $currency);
                if ($delta > 0) {
                    Team::check((int) $balance['available'] >= $delta, '可用余额不足，无法增加冻结金额');
                }
                $finance->post($shop, $currency, ['available' => -$delta, 'frozen' => $delta], 'DISPUTE-' . $id, '争议调整冻结');
            }
            $keep = $data['evidence_keep'] ?? [];
            if (!is_array($keep)) {
                $keep = [];
            }
            $keep = array_values(array_filter($keep, static fn ($u): bool => is_string($u) && str_starts_with($u, '/static/dispute-evidence/')));
            $added = $this->persistEvidenceImages($shop, $id, $evidenceFiles, false);
            $images = array_values(array_unique(array_merge($keep, $added)));
            Team::check($images !== [], '请保留或上传至少一张证据图片');
            Team::check(count($images) <= self::EVIDENCE_MAX_FILES, '证据图片最多 ' . self::EVIDENCE_MAX_FILES . ' 张');
            $this->team->rows(
                'UPDATE fizzpay_dispute SET amount=?, frozen_amount=?, evidence_images=? WHERE id=?',
                [$deduct, $freeze, json_encode($images, JSON_THROW_ON_ERROR), $id]
            );
            $this->team->audit($actor, $shop, '修改争议', $row['trade_no'] . ' · DISPUTE-' . $id);
        });
    }

    public function audit(int $actor, int $id): void
    {
        $this->team->tx(function () use ($actor, $id): void {
            $this->finalizeDispute($id, 'COMPLETED');
            $row = $this->team->one('SELECT o.trade_no, o.shop_id FROM fizzpay_dispute d JOIN fizzpay_order o ON o.id=d.order_id WHERE d.id=?', [$id]);
            if ($row) {
                $this->team->audit($actor, (int) $row['shop_id'], '争议审核', $row['trade_no'] . ' · DISPUTE-' . $id);
            }
        });
    }

    public function accept(int $shop, int $id, array $actor): void
    {
        $this->team->tx(function () use ($shop, $id, $actor): void {
            $this->team->lockMerchantRight($shop, (int) $actor['user_id'], (int) $actor['version'], 'accept_dispute');
            $row = $this->team->one(
                'SELECT d.state, o.trade_no FROM fizzpay_dispute d JOIN fizzpay_order o ON o.id=d.order_id WHERE d.id=? AND o.shop_id=? FOR UPDATE',
                [$id, $shop]
            );
            Team::check((bool) $row, '未找到本店争议');
            if (in_array($row['state'], ['COMPLETED', 'ACCEPTED', 'WON', 'LOST'], true)) {
                return;
            }
            Team::check(self::isPendingDisputeState((string) $row['state']), '此争议已关闭');
            $this->finalizeDispute($id, 'COMPLETED');
            $this->team->audit((int) $actor['user_id'], $shop, '接受争议', $row['trade_no']);
        });
    }

    private function finalizeDispute(int $id, string $targetState): void
    {
        Team::check(in_array($targetState, ['COMPLETED', 'ACCEPTED'], true), '未知争议终态');
        $row = $this->team->one(
            'SELECT d.*, o.shop_id, o.currency FROM fizzpay_dispute d JOIN fizzpay_order o ON o.id=d.order_id WHERE d.id=? FOR UPDATE',
            [$id]
        );
        Team::check((bool) $row, '未找到争议');
        if (!self::isPendingDisputeState((string) $row['state'])) {
            return;
        }
        $finance = new Finance($this->team);
        $this->settleDisputeBalances(
            $finance,
            (int) $row['shop_id'],
            (string) $row['currency'],
            $id,
            (int) $row['frozen_amount'],
            (int) $row['amount']
        );
        $this->team->rows(
            'UPDATE fizzpay_dispute SET state=?, resolved_at=UTC_TIMESTAMP() WHERE id=?',
            [$targetState, $id]
        );
    }

    public function finishLate(int $actor, int $id, string $action, array $data): void
    {
        $reason = self::text($data,'note',255);
        $evidence = self::text($data,'evidence',120);
        $this->team->tx(function () use ($actor,$id,$action,$reason,$evidence): void {
            $row = $this->team->one('SELECT d.*,o.shop_id,o.trade_no FROM fizzpay_late_payment d JOIN fizzpay_order o ON o.id=d.order_id WHERE d.id=? FOR UPDATE',[$id]);
            Team::check((bool) $row,'未找到迟到款');
            if ($action==='finish' && $row['state']==='RESOLVED') return;
            if ($action==='refund') {
                Team::check($row['can_refund'] && $row['state']==='PENDING','此迟到款无法发起原路退回');
                $state = 'REFUNDING';
            } else {
                Team::check($action==='finish' && ($row['state']==='REFUNDING' || (!$row['can_refund'] && $row['state']==='PENDING')),'请核对原路退回结果或记录人工处理');
                $state = 'RESOLVED';
            }
            $this->team->rows('UPDATE fizzpay_late_payment SET state=?,reason=?,bank_evidence=?,resolved_at=? WHERE id=?',[$state,$reason,$evidence,$state==='RESOLVED' ? gmdate('Y-m-d H:i:s') : null,$id]);
            $this->team->audit($actor,(int) $row['shop_id'],'迟到款处理',$row['trade_no'] . ' · ' . $state);
        });
    }

    private static function text(array $data, string $key, int $limit): string
    {
        $value = $data[$key] ?? '';
        Team::check(is_string($value) && trim($value) !== '' && mb_strlen(trim($value)) <= $limit,'请填写完整的争议或处理信息');
        return trim($value);
    }

    private static function integer(array $data, string $key, int $min): int
    {
        $value = filter_var($data[$key] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>99999999999999]]);
        Team::check($value !== false,'金额无效');
        return $value;
    }

    private static function moneyMinor(array $data, string $majorKey, string $legacyMinorKey, string $currency): int
    {
        $rawMajor = $data[$majorKey] ?? null;
        if ($rawMajor !== null && $rawMajor !== '') {
            return Money::fromApiValue($rawMajor, $currency);
        }

        return self::integer($data, $legacyMinorKey, 0);
    }

    private function settleDisputeBalances(Finance $finance, int $shop, string $currency, int $disputeId, int $freeze, int $deduct): void
    {
        if ($freeze <= 0 && $deduct <= 0) {
            return;
        }
        $ref = 'DISPUTE-' . $disputeId;
        $legacyDeduct = $this->legacyOpenDeductAmount($disputeId);
        if ($freeze > 0) {
            $finance->post($shop, $currency, [
                'frozen' => -$freeze,
                'available' => $freeze,
            ], $ref, '争议冻结归还');
        }
        if ($deduct > 0) {
            $finance->post($shop, $currency, ['available' => -$deduct], $ref, '争议扣除');
        }
        if ($legacyDeduct > 0) {
            $finance->post($shop, $currency, ['available' => $legacyDeduct], $ref, '争议开立已扣冲回');
        }
    }

    private function legacyOpenDeductAmount(int $disputeId): int
    {
        $row = $this->team->one(
            "SELECT COALESCE(SUM(-delta),0) AS total FROM fizzpay_ledger_entry WHERE reference=? AND event='争议开立扣款' AND component='available' AND delta<0",
            ['DISPUTE-' . $disputeId]
        );

        return max(0, (int) ($row['total'] ?? 0));
    }
}