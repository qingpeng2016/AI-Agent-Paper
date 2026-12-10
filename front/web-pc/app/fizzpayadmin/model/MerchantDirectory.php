<?php

declare(strict_types=1);

namespace app\fizzpayadmin\model;

use app\fizzpay\service\Identity;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;

final class MerchantDirectory
{
    public function __construct(private Team $team) {}

    public function create(int $actor, array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $email = Team::email((string) ($data['email'] ?? ''));
        Team::check($name !== '' && mb_strlen($name)<=120 && (bool) preg_match('/^[A-Z0-9][A-Z0-9_-]{3,47}$/D',$code), '请输入商户名和有效商户号');
        return $this->team->tx(function () use ($actor,$name,$code,$email): array {
            $old = $this->team->one('SELECT id FROM team_shop WHERE code=? FOR UPDATE',[$code]);
            Team::check(!$old,'商户号已存在，请打开原商户查看');
            $shop = $this->team->createShop($name,$code,null);
            $role = $this->team->one('SELECT id FROM team_role WHERE shop_id=? AND is_owner=1',[$shop]);
            $token = bin2hex(random_bytes(32));
            $this->team->rows("INSERT INTO team_invite(shop_id,email,role_id,token_hash,status,delivery,expires_at) VALUES(?,?,?,?,'PENDING','QUEUED',UTC_TIMESTAMP()+INTERVAL 3 DAY)",[$shop,$email,$role['id'],hash('sha256',$token)]);
            $this->team->audit($actor,$shop,'新建商户',$code);
            return ['shop'=>$shop,'email'=>$email,'token'=>$token];
        });
    }

    public function resend(int $actor, int $shop, string $email): array
    {
        $email = Team::email($email);
        return $this->team->tx(function () use ($actor,$shop,$email): array {
            Team::check((bool) $this->team->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE',[$shop]),'未找到商户');
            $role = $this->team->one('SELECT id FROM team_role WHERE shop_id=? AND is_owner=1',[$shop]);
            Team::check($role && !$this->team->one('SELECT 1 FROM team_member WHERE shop_id=? AND role_id=? AND active=1',[$shop,$role['id']]),'商户已有 Owner');
            $this->team->rows("UPDATE team_invite SET status='REVOKED' WHERE shop_id=? AND role_id=? AND status='PENDING'",[$shop,$role['id']]);
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256',$token);
            $this->team->rows("INSERT INTO team_invite(shop_id,email,role_id,token_hash,status,delivery,expires_at) VALUES(?,?,?,?,'PENDING','QUEUED',UTC_TIMESTAMP()+INTERVAL 3 DAY) ON DUPLICATE KEY UPDATE role_id=?,token_hash=?,status='PENDING',delivery='QUEUED',expires_at=UTC_TIMESTAMP()+INTERVAL 3 DAY",[$shop,$email,$role['id'],$hash,$role['id'],$hash]);
            $this->team->audit($actor,$shop,'重新邀请 Owner','Owner 凭证已刷新');
            return ['shop'=>$shop,'email'=>$email,'token'=>$token];
        });
    }

    public function profile(int $shop): array
    {
        return $this->team->one('SELECT * FROM fizzpay_shop_settings WHERE shop_id=?',[$shop]);
    }

    public function saveProfile(int $actor, int $shop, array $data): void
    {
        $mark = filter_var($data['fx_markup'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>9999]]);
        Team::check($mark !== false,'换汇加点须在 0 至 9999 基点之间');
        $currencies = array_values(array_unique(array_filter(preg_split('/[\s,，]+/u',strtoupper((string) ($data['currencies'] ?? ''))))));
        foreach ($currencies as $currency) Money::currency($currency);
        $payin = self::ipList((string) ($data['payin_ip'] ?? ''));
        $payout = self::ipList((string) ($data['payout_ip'] ?? ''));
        $settings = [isset($data['credentials_enabled']) ? 1:0,$mark,json_encode($currencies,JSON_THROW_ON_ERROR),$payin,$payout,isset($data['redact_webhook']) ? 1:0];
        $this->team->rows('INSERT INTO fizzpay_shop_settings(shop_id,credentials_enabled,fx_markup,currencies,payin_ip,payout_ip,redact_webhook) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE credentials_enabled=?,fx_markup=?,currencies=?,payin_ip=?,payout_ip=?,redact_webhook=?',[$shop,...$settings,...$settings]);
        $this->team->audit($actor,$shop,'更新商户配置','已更新兑汇、币种和通知设置');
    }

    public function brand(int $shop): array
    {
        return $this->team->one('SELECT display_name,color,locale,support_email,support_url,logo_mime,changed_at FROM fizzpay_checkout_brand WHERE shop_id=?',[$shop]);
    }

    public function saveBrand(int $actor, int $shop, array $data, array $image): void
    {
        $label = trim((string) ($data['display_name'] ?? ''));
        $color = trim((string) ($data['color'] ?? ''));
        $locale = (string) ($data['locale'] ?? '');
        $email = trim((string) ($data['support_email'] ?? ''));
        $support = trim((string) ($data['support_url'] ?? ''));
        Team::check($label!=='' && mb_strlen($label)<=120 && preg_match('/^#[0-9a-f]{6}$/iD',$color) && in_array($locale,['zh-CN','en-US'],true),'请填写品牌名、颜色和语言');
        Team::check($email==='' || (strlen($email)<=254 && filter_var($email,FILTER_VALIDATE_EMAIL)),'客服邮箱无效');
        Team::check($support==='' || (strlen($support)<=500 && filter_var($support,FILTER_VALIDATE_URL) && str_starts_with($support,'https://')),'客服页面须使用 HTTPS');
        $logo = $type = null;
        if (($image['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            Team::check(($image['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($image['tmp_name']) && $image['size']<=524288,'Logo 最大 512 KB');
            $details = getimagesize($image['tmp_name']);
            Team::check($details && $details[0]<=1024 && $details[1]<=1024 && in_array($details['mime'],['image/png','image/jpeg'],true),'Logo 须为不超过 1024×1024 的 PNG 或 JPEG');
            $logo = file_get_contents($image['tmp_name']);
            $type = $details['mime'];
        }
        $values = [$label,$color,$locale,$email,$support,$logo,$type];
        $this->team->rows('INSERT INTO fizzpay_checkout_brand(shop_id,display_name,color,locale,support_email,support_url,logo,logo_mime) VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE display_name=?,color=?,locale=?,support_email=?,support_url=?,logo=COALESCE(?,logo),logo_mime=COALESCE(?,logo_mime)',[$shop,...$values,...$values]);
        $this->team->audit($actor,$shop,'更新收银台品牌',$label);
    }

    public function members(int $shop): array
    {
        return $this->team->rows('SELECT m.user_id,i.email,r.name AS role,m.active,u.status,u.is_deleted,(i.password_hash IS NOT NULL AND i.password_hash<>\'\') AS has_password FROM team_member m JOIN team_identity i ON i.user_id=m.user_id JOIN team_role r ON r.id=m.role_id JOIN system_user u ON u.id=m.user_id WHERE m.shop_id=? ORDER BY m.active DESC,r.is_owner DESC,i.email',[$shop]);
    }

    public function fees(int $shop): array
    {
        $rows = $this->team->rows("SELECT f.*,m.code,m.name,m.kind,COALESCE(NULLIF(c.name,''),'通用') AS channel FROM fizzpay_shop_fee f JOIN fizzpay_payment_method m ON m.id=f.method_id LEFT JOIN fizzpay_channel c ON c.id=f.channel_id WHERE f.shop_id=? ORDER BY f.starts_at DESC,f.id DESC LIMIT 100",[$shop]);
        $allowed = $this->subscribedMethodIds($shop);
        if ($allowed === []) {
            return $rows;
        }

        return array_values(array_filter($rows, static fn (array $row): bool => in_array((int) $row['method_id'], $allowed, true)));
    }

    /** @return list<int> */
    private function subscribedMethodIds(int $shop): array
    {
        return array_map('intval', array_column($this->team->rows(
            'SELECT DISTINCT pm.method_id FROM fizzpay_plan_shop ps JOIN fizzpay_plan_method pm ON pm.plan_id=ps.plan_id WHERE ps.shop_id=?',
            [$shop]
        ), 'method_id'));
    }

    public function recover(int $shop, int $actor, int $target, string $type): void
    {
        Team::check($type==='recover_password','未知身份恢复操作');
        $member=$this->team->one('SELECT i.email FROM team_member m JOIN team_identity i ON i.user_id=m.user_id WHERE m.shop_id=? AND m.user_id=? AND m.active=1',[$shop,$target]);
        Team::check((bool) $member,'未找到本商户的有效成员');
        $token=(new Identity($this->team))->recovery($member['email']);
        Team::check(is_string($token),'商户登录账号已停用或不存在');
        $sent = Identity::deliver($member['email'], 'reset', $token);
        $this->team->audit($actor, $shop, '商户身份恢复', ($sent ? '发送密码恢复邮件' : '密码恢复邮件投递失败') . ' · 成员 #' . $target);
        Team::check($sent, Identity::lastDeliveryError() ?? '恢复邮件投递失败，请检查邮局配置');
    }

    private static function ipList(string $text): string
    {
        Team::check(strlen($text)<=700,'IP 白名单超出长度');
        $items = array_values(array_unique(array_filter(preg_split('/[\s,，]+/u',trim($text)))));
        foreach ($items as $item) {
            [$ip,$mask] = array_pad(explode('/',$item,2),2,null);
            Team::check((bool) filter_var($ip,FILTER_VALIDATE_IP) && ($mask===null || (ctype_digit($mask) && (int) $mask<=(str_contains($ip,':')?128:32))),'IP 地址或掩码无效');
        }
        return implode(',',$items);
    }
}
