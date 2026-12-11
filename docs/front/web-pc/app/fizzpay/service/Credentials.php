<?php

declare(strict_types=1);

namespace app\fizzpay\service;

final class Credentials
{
    public const EVENTS = [
        'dispute' => ['evidence_submitted','opened','won','lost','voided'],
        'payment_intent' => ['requires_payment_method','requires_confirmation','requires_action','processing','requires_capture','succeeded','payment_failed','canceled','late_payment','refund_succeeded','refund_failed'],
        'payout' => ['processing','succeeded','failed','returned'],
    ];

    public const EVENT_GROUP_LABELS = [
        'dispute' => '争议',
        'payment_intent' => '收款（支付意图）',
        'payout' => '出款',
    ];

    private const EVENT_LABELS = [
        'dispute.evidence_submitted' => '商户已提交争议举证材料',
        'dispute.opened' => '争议已开启',
        'dispute.won' => '争议商户胜诉',
        'dispute.lost' => '争议商户败诉',
        'dispute.voided' => '争议已撤销',
        'payment_intent.requires_payment_method' => '待买家选择支付方式',
        'payment_intent.requires_confirmation' => '待确认（如 3DS）',
        'payment_intent.requires_action' => '待买家完成操作（扫码等）',
        'payment_intent.processing' => '支付处理中',
        'payment_intent.requires_capture' => '已授权，待捕获入账',
        'payment_intent.succeeded' => '支付成功',
        'payment_intent.payment_failed' => '支付失败',
        'payment_intent.canceled' => '支付已取消',
        'payment_intent.late_payment' => '迟到付款（逾期待处理）',
        'payment_intent.refund_succeeded' => '退款成功',
        'payment_intent.refund_failed' => '退款失败',
        'payout.processing' => '出款处理中',
        'payout.succeeded' => '出款成功',
        'payout.failed' => '出款失败',
        'payout.returned' => '出款被退回',
    ];

    public static function webhookEventLabel(string $type): string
    {
        return self::EVENT_LABELS[$type] ?? $type;
    }

    public static function webhookEventGroupLabel(string $prefix): string
    {
        return self::EVENT_GROUP_LABELS[$prefix] ?? $prefix;
    }

    /** @return list<string> */
    public static function defaultWebhookSubscriptions(): array
    {
        $items = [];
        foreach (self::EVENTS as $prefix => $suffixes) {
            foreach ($suffixes as $suffix) {
                $items[] = $prefix . '.' . $suffix;
            }
        }

        return $items;
    }

    public function __construct(private Team $team) {}

    public function list(int $shop): array
    {
        return $this->team->rows("SELECT id,public_id,name,payin,payout,state,webhook_url,subscriptions,webhook_tail FROM fizzpay_credential WHERE shop_id=? AND state<>'DELETED' ORDER BY id", [$shop]);
    }

    public function keys(int $shop, int $id): array
    {
        return $this->team->rows('SELECT k.key_id,k.rsa_public,k.fingerprint,k.state,k.created_at FROM fizzpay_key_version k JOIN fizzpay_credential c ON c.id=k.credential_id WHERE c.shop_id=? AND c.id=? ORDER BY k.id DESC', [$shop,$id]);
    }

    public function create(int $shop, array $actor, array $data): array
    {
        (new Identity($this->team))->throttle('credential-verify:' . $actor['user_id']);
        [$name,$payin,$payout] = $this->validate($data);
        return $this->team->tx(function () use ($shop,$actor,$data,$name,$payin,$payout): array {
            $this->verifyOwner($shop,$actor,'aes');
            Team::check(!$this->team->one('SELECT id FROM fizzpay_credential WHERE shop_id=? AND name=?', [$shop,$name]), '凭证名称已使用');
            $public = bin2hex(random_bytes(16));
            $subscriptions = json_encode(self::defaultWebhookSubscriptions(), JSON_THROW_ON_ERROR);
            $this->team->rows('INSERT INTO fizzpay_credential(public_id,shop_id,name,payin,payout,subscriptions) VALUES(?,?,?,?,?,?)', [$public,$shop,$name,$payin,$payout,$subscriptions]);
            $id = (int) $this->team->db->lastInsertId();
            $this->team->audit((int) $actor['user_id'],$shop,'创建 API 凭证',$public);
            return ['id'=>$id,'secret'=>$this->newVersion($id)];
        });
    }

    public function save(int $shop, int $id, array $actor, array $data): void
    {
        [$name,$payin,$payout] = $this->validate($data);
        $enabled = ($data['active'] ?? '0') === '1';
        $this->team->tx(function () use ($shop,$id,$actor,$name,$payin,$payout,$enabled): void {
            $this->team->lockMerchantRight($shop,(int) $actor['user_id'],(int) $actor['version'],'aes');
            $row = $this->lock($shop,$id);
            Team::check(!$this->team->one('SELECT id FROM fizzpay_credential WHERE shop_id=? AND name=? AND id<>?', [$shop,$name,$id]), '凭证名称已使用');
            $this->team->rows('UPDATE fizzpay_credential SET name=?,payin=?,payout=?,state=? WHERE id=?', [$name,$payin,$payout,$enabled?'ACTIVE':'DISABLED',$id]);
            $this->team->audit((int) $actor['user_id'],$shop,'更新 API 凭证',$row['public_id']);
        });
    }

    public function remove(int $shop, int $id, array $actor): void
    {
        $this->team->tx(function () use ($shop,$id,$actor): void {
            $this->team->lockMerchantRight($shop,(int) $actor['user_id'],(int) $actor['version'],'aes');
            $row = $this->lock($shop,$id);
            $this->team->rows("UPDATE fizzpay_credential SET state='DELETED' WHERE id=?", [$id]);
            $this->team->rows("UPDATE fizzpay_key_version SET state='REVOKED' WHERE credential_id=?", [$id]);
            $this->team->audit((int) $actor['user_id'],$shop,'删除 API 凭证',$row['public_id']);
        });
    }

    public function saveWebhook(int $shop, int $id, array $actor, array $data): ?string
    {
        $url = trim((string) ($data['url'] ?? ''));
        $parsed = parse_url($url);
        $scheme = $parsed['scheme'] ?? '';
        $host = strtolower($parsed['host'] ?? '');
        Team::check($url === '' || (strlen($url) <= 700 && filter_var($url,FILTER_VALIDATE_URL) && !isset($parsed['user']) && !isset($parsed['pass']) && ($scheme === 'https' || ($scheme === 'http' && in_array($host,['localhost','127.0.0.1','[::1]'],true)))), '请输入有效 HTTPS 地址，回环测试地址可使用 HTTP');
        $items = array_unique((array) ($data['events'] ?? []));
        $allowed = [];
        foreach (self::EVENTS as $prefix=>$events) foreach ($events as $suffix) $allowed[] = $prefix . '.' . $suffix;
        Team::check(!array_diff($items,$allowed),'选择了未知事件');

        return $this->team->tx(function () use ($shop,$id,$actor,$url,$items): ?string {
            $this->team->lockMerchantRight($shop,(int) $actor['user_id'],(int) $actor['version'],'webhook');
            $row = $this->lock($shop,$id);
            $current = $this->team->one('SELECT webhook_secret FROM fizzpay_credential WHERE id=?', [$id]);
            $newSigningSecret = null;
            if ($url !== '' && empty($current['webhook_secret'])) {
                $newSigningSecret = bin2hex(random_bytes(32));
                $this->team->rows(
                    'UPDATE fizzpay_credential SET webhook_url=?,subscriptions=?,webhook_secret=?,webhook_tail=? WHERE id=?',
                    [$url, json_encode(array_values($items), JSON_THROW_ON_ERROR), Identity::encrypt($newSigningSecret), substr($newSigningSecret, -4), $id]
                );
            } else {
                $this->team->rows('UPDATE fizzpay_credential SET webhook_url=?,subscriptions=? WHERE id=?', [$url, json_encode(array_values($items), JSON_THROW_ON_ERROR), $id]);
            }
            $this->team->audit((int) $actor['user_id'], $shop, '更新 Webhook 配置', $row['public_id']);

            return $newSigningSecret;
        });
    }

    public function rotate(int $shop, int $id, array $actor, string $type, array $data): string
    {
        (new Identity($this->team))->throttle('credential-verify:' . $actor['user_id']);
        Team::check(in_array($type, ['aes', 'reset', 'rsa'], true), '未知密钥类型');
        $pem = null;
        if ($type === 'rsa') {
            $candidate = trim((string) ($data['rsa_public'] ?? ''));
            Team::check(strlen($candidate) <= 8000 && !str_contains($candidate,'PRIVATE KEY'),'请输入 RSA 公钥');
            $key = openssl_pkey_get_public($candidate);
            $details = $key !== false ? openssl_pkey_get_details($key) : false;
            Team::check($details && $details['type'] === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048,'RSA 公钥至少为 2048 位');
            $pem = $details['key'];
        }
        return $this->team->tx(function () use ($shop,$id,$actor,$type,$data,$pem): string {
            $right = $type === 'rsa' ? 'rsa' : 'aes';
            $this->verifyOwner($shop, $actor, $right);
            $row = $this->lock($shop, $id);
            $current = $this->team->one("SELECT rsa_public FROM fizzpay_key_version WHERE credential_id=? AND state='ACTIVE' ORDER BY id DESC LIMIT 1 FOR UPDATE", [$id]);
            $this->team->rows("UPDATE fizzpay_key_version SET state=? WHERE credential_id=? AND state<>'REVOKED'", [$type === 'reset' ? 'REVOKED' : 'RETIRED', $id]);
            $secret = $this->newVersion($id, $pem ?? $current['rsa_public'] ?? null);
            $this->team->audit((int) $actor['user_id'],$shop,'轮换凭证密钥',$row['public_id'] . ' · ' . $type);
            return $secret;
        });
    }

    private function newVersion(int $id, ?string $pem = null): string
    {
        $aes = base64_encode(random_bytes(32));
        $this->team->rows('INSERT INTO fizzpay_key_version(credential_id,key_id,encrypted_aes,rsa_public,fingerprint) VALUES(?,?,?,?,?)', [$id,bin2hex(random_bytes(16)),Identity::encrypt($aes),$pem,$pem === null ? null : hash('sha256',$pem)]);
        return $aes;
    }

    private function verifyOwner(int $shop, array $actor, string $right): void
    {
        $this->team->lockMerchantRight($shop,(int) $actor['user_id'],(int) $actor['version'],$right);
        Team::check((bool) $this->team->context((int) $actor['user_id'],$shop)['is_owner'],'仅商户 Owner 可签发或轮换密钥');
    }

    private function lock(int $shop, int $id): array
    {
        $row = $this->team->one("SELECT id,public_id FROM fizzpay_credential WHERE shop_id=? AND id=? AND state<>'DELETED' FOR UPDATE", [$shop,$id]);
        Team::check((bool) $row,'未找到本商户的凭证');
        return $row;
    }

    private function validate(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $payin = !empty($data['payin']);
        $payout = !empty($data['payout']);
        Team::check($name !== '' && mb_strlen($name) <= 100 && ($payin || $payout),'请填写凭证名并选择至少一个业务范围');
        return [$name,(int) $payin,(int) $payout];
    }
}
