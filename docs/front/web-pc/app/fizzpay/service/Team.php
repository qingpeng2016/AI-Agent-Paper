<?php
declare(strict_types=1);
namespace app\fizzpay\service;

use DomainException;
use PDO;
use Throwable;

final class Team
{
    public const RIGHTS = [
        'aes'=>'轮换 API AES 密钥','rsa'=>'轮换 API RSA 公钥','balance'=>'查看余额','recipient'=>'查看收款方完整信息',
        'dashboard'=>'查看工作台','accept_dispute'=>'接受争议（放弃抗辩）','dispute'=>'查看争议','docs'=>'查看对接文档与非机密对接参数',
        'invite'=>'邀请成员','members'=>'查看成员','remove'=>'移除成员',
        'assign'=>'分配成员角色','payer'=>'查看付款人完整信息','merchant_users'=>'查看商户侧用户 KYC 档案','payin'=>'查看收款','methods'=>'调整收银台支付方式的展示与排序',
        'payout'=>'查看付款','settings'=>'更新商户资料','roles'=>'管理角色','statement'=>'通过 API 查看及下载资金账单',
        'webhook'=>'管理 Webhook','bank'=>'管理提现账户','withdraw'=>'提交余额提现','deposit'=>'创建充值申请',
    ];
    public const NODE_NAMES = [
        'aes'=>'api.aes_key.rotate','rsa'=>'api.rsa_key.rotate','balance'=>'balance.read','recipient'=>'beneficiary.reveal',
        'dashboard'=>'dashboard.read','accept_dispute'=>'dispute.accept','dispute'=>'dispute.read','docs'=>'docs.read',
        'invite'=>'member.invite','members'=>'member.read','remove'=>'member.remove',
        'assign'=>'member.role.assign','payer'=>'payer.reveal','merchant_users'=>'merchant_user.read','payin'=>'payin.read','methods'=>'payment_methods.manage',
        'payout'=>'payout.read','settings'=>'profile.update','roles'=>'role.manage','statement'=>'statement.read',
        'webhook'=>'webhook.manage','bank'=>'withdraw_account.manage','withdraw'=>'withdrawal.create','deposit'=>'deposit.create',
    ];
    public function __construct(public PDO $db) {}
    public function rows(string $sql, array $args=[]): array
    {
        $st=$this->db->prepare($sql); $st->execute($args);
        return $st->columnCount() ? $st->fetchAll() : [];
    }
    public function one(string $sql,array $args=[]): array { return $this->rows($sql,$args)[0]??[]; }
    public function tx(callable $fn): mixed
    {
        if ($this->db->inTransaction()) return $fn();
        $this->db->beginTransaction();
        try { $result=$fn(); $this->db->commit(); return $result; }
        catch(Throwable $e){ if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }
    public static function check(bool $ok,string $message): void { if (!$ok) throw new DomainException($message); }
    public static function email(string $value): string
    {
        $v=strtolower(trim($value));
        self::check(strlen($v)<=254 && (bool)filter_var($v,FILTER_VALIDATE_EMAIL),'请输入有效邮箱'); return $v;
    }
    public static function password(string $value): string
    {
        self::check(strlen($value)>=10 && strlen($value)<=72,'密码长度应为 10 至 72 字节');
        return password_hash($value,PASSWORD_DEFAULT);
    }
    public function identity(int $uid,bool $lock=false): array
    {
        return $this->one("SELECT i.*,u.username,COALESCE(i.password_hash,u.password) AS password,u.nickname FROM team_identity i JOIN system_user u ON u.id=i.user_id WHERE i.user_id=? AND u.status=1 AND u.is_deleted=0".($lock?' FOR UPDATE':''),[$uid]);
    }
    public function merchantId(int $uid): int
    {
        $shops = $this->rows('SELECT shop_id FROM team_member WHERE user_id=? AND active=1 LIMIT 2', [$uid]);
        self::check((bool) $shops, '当前账号未绑定可用商户，请联系管理员');
        self::check(count($shops) === 1, '当前账号绑定了多个商户，请联系管理员核对所属商户');
        return (int) $shops[0]['shop_id'];
    }

    public function checkMerchantBinding(int $uid, int $shop = 0): void
    {
        self::check(!$this->one('SELECT 1 FROM team_member WHERE user_id=? AND active=1 AND shop_id<>? LIMIT 1 FOR UPDATE', [$uid, $shop]),
            '该账号已绑定其他商户，请使用独立的商户账号');
    }

    public function lockMerchantRight(int $shop, int $actor, int $version, string $right): array
    {
        $this->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE', [$shop]);
        $identity = $this->identity($actor, true);
        self::check($identity && (int) $identity['version'] === $version, '登录状态已失效，请重新登录');
        self::check(in_array($right, $this->context($actor, $shop)['rights'], true), '当前角色无权执行此操作');
        return $identity;
    }
    public function context(int $uid,int $sid): array
    {
        $r=$this->one('SELECT m.*,r.name,r.is_owner,r.permissions,s.name shop,s.code shop_code FROM team_member m JOIN team_role r ON m.role_id=r.id JOIN team_shop s ON s.id=m.shop_id WHERE m.shop_id=? AND m.user_id=? AND m.active=1',[$sid,$uid]);
        self::check((bool)$r,'您已无权访问该商户');
        $r['rights']=$r['is_owner'] ? array_keys(self::RIGHTS) : json_decode($r['permissions'],true,512,JSON_THROW_ON_ERROR);
        return $r;
    }
    public static function canViewPage(array $context, string $page): bool
    {
        $rights = $context['rights'] ?? [];
        return match ($page) {
            'members' => (bool) array_intersect(['members', 'invite', 'remove', 'assign'], $rights),
            'roles' => in_array('roles', $rights, true),
            'profile' => true,
            default => false,
        };
    }
    public function audit(int $uid,int $sid,string $action,string $detail): void
    {
        $this->rows('INSERT INTO system_oplog(node,action,content,username) VALUES(?,?,?,?)',['fizzpay/team',$action,"商户 #$sid · ".$detail,"user:$uid"]);
    }
    public function createShop(string $name,string $code,?int $owner): int
    {
        $name = trim($name);
        $code = trim($code);
        self::check($name !== '' && mb_strlen($name) <= 120, '请输入有效商户名称');
        self::check(!$this->one('SELECT id FROM team_shop WHERE name=?', [$name]), '商户名称已存在，请使用其他名称');
        self::check(!$this->one('SELECT id FROM team_shop WHERE code=?', [$code]), '商户号已存在');
        if ($owner !== null) {
            self::check((bool) $this->identity($owner, true), 'Owner 登录账号不可用');
            $this->checkMerchantBinding($owner);
        }
        $this->rows('INSERT INTO team_shop(code,name) VALUES(?,?)',[$code,$name]);
        $sid=(int)$this->db->lastInsertId();
        foreach (['OWNER'=>array_keys(self::RIGHTS),'Developer'=>['docs','dashboard','merchant_users'],'Finance'=>['balance','payin','statement','merchant_users']] as $label=>$rights) {
            $role=$this->storeRole($sid,$label,$rights,$label==='OWNER');
            if ($label==='OWNER' && $owner!==null) $this->rows('INSERT INTO team_member(shop_id,user_id,role_id) VALUES(?,?,?)',[$sid,$owner,$role]);
        }
        return $sid;
    }
    private function storeRole(int $sid,string $name,array $rights,bool $owner=false): int
    {
        $this->rows('INSERT INTO team_role(shop_id,name,is_owner,permissions) VALUES(?,?,?,?)',[$sid,$name,(int)$owner,json_encode(array_values($rights))]);
        return (int)$this->db->lastInsertId();
    }
    public function role(int $sid,int $rid,array $rights): array
    {
        $r=$this->one('SELECT * FROM team_role WHERE id=? AND shop_id=? AND is_owner=0',[$rid,$sid]);
        self::check((bool)$r,'请选择本店自定义角色');
        $r['rights']=json_decode($r['permissions'],true);
        self::check(!array_diff($r['rights'],$rights),'该角色超出您的授权范围'); return $r;
    }
    public function change(int $uid,int $sid,string $op,array $d,int $version): mixed
    {
        return $this->tx(function()use($uid,$sid,$op,$d,$version){
            $this->rows('SELECT id FROM team_shop WHERE id=? FOR UPDATE',[$sid]);
            $actor=$this->identity($uid,true);
            self::check($actor && $actor['version']==$version,'请重新登录');
            $ctx=$this->context($uid,$sid);
            $required=['invite'=>'invite','revoke'=>'invite','remove'=>'remove','assign'=>'assign','save_role'=>'roles','delete_role'=>'roles'];
            if ($op==='transfer') self::check((bool)$ctx['is_owner'],'仅 Owner 能转移所有权');
            else self::check(isset($required[$op]) && in_array($required[$op],$ctx['rights'],true),'无权执行此操作');
            return $this->applyChange($uid, $sid, $op, $d, $ctx);
        });
    }

    public function changeForPlatform(int $uid, int $sid, string $op, array $data): mixed
    {
        self::check(in_array($op, ['invite', 'revoke', 'remove', 'assign', 'save_role', 'delete_role'], true), '该操作须在商户后台执行');
        return $this->tx(function () use ($uid, $sid, $op, $data) {
            $shop = $this->one('SELECT id FROM team_shop WHERE id=? FOR UPDATE', [$sid]);
            self::check((bool) $shop, '商户不存在');
            $actor = $this->one("SELECT id FROM system_user WHERE id=? AND status=1 AND is_deleted=0 AND COALESCE(usertype,'')<>'merchant' FOR UPDATE", [$uid]);
            self::check((bool) $actor, '平台登录已失效');
            return $this->applyChange($uid, $sid, $op, $data, ['rights' => array_keys(self::RIGHTS)], true);
        });
    }

    private function applyChange(int $uid, int $sid, string $op, array $d, array $ctx, bool $platform = false): mixed
    {
        $rid=(int)($d['role']??0); $target=(int)($d['target']??0);
        switch ($op) {
        case 'save_role':
            $rights=array_unique($d['rights']??[]);
            self::check(!array_diff($rights,$ctx['rights']),'不可授予自身未持有的权限');
            $label=trim($d['name']??''); self::check($label!=='' && mb_strlen($label)<=80 && strtoupper($label)!=='OWNER','角色名称无效');
            $same=$this->one('SELECT id FROM team_role WHERE shop_id=? AND name=? AND id<>?',[$sid,$label,$rid]);
            self::check(!$same,'角色名称已存在');
            if ($rid) {
                $old=$this->role($sid,$rid,$ctx['rights']);
                $used=$this->one('SELECT 1 FROM team_member WHERE shop_id=? AND role_id=? AND active=1 LIMIT 1',[$sid,$rid]);
                self::check(!$used || !array_diff($old['rights'],$rights),'成员正在使用该角色，请先改派后再撤销权限');
                $this->rows('UPDATE team_role SET name=?,permissions=? WHERE id=?',[$label,json_encode(array_values($rights)),$rid]);
            } else $rid=$this->storeRole($sid,$label,$rights);
            break;
        case 'delete_role':
            $this->role($sid,$rid,$ctx['rights']);
            self::check(!$this->one('SELECT 1 FROM team_member WHERE role_id=? AND active=1 LIMIT 1',[$rid]),'该角色仍有成员');
            self::check(!$this->one("SELECT 1 FROM team_invite WHERE role_id=? AND status='PENDING' AND expires_at>UTC_TIMESTAMP() LIMIT 1",[$rid]),'该角色有待接受邀请');
            $this->rows('DELETE FROM team_member WHERE role_id=? AND active=0',[$rid]);
            $this->rows('DELETE FROM team_role WHERE id=?',[$rid]); break;
        case 'invite':
            $email=self::email($d['email']); $this->role($sid,$rid,$ctx['rights']);
            self::check(!$this->one('SELECT 1 FROM team_member m JOIN team_identity i ON i.user_id=m.user_id WHERE m.shop_id=? AND m.active=1 AND i.email=?',[$sid,$email]),'该邮箱已是本店成员');
            $token=bin2hex(random_bytes(32)); $hash=hash('sha256',$token);
            $this->rows("INSERT INTO team_invite(shop_id,email,role_id,token_hash,status,delivery,expires_at) VALUES(?,?,?,?,'PENDING','QUEUED',UTC_TIMESTAMP()+INTERVAL 3 DAY) ON DUPLICATE KEY UPDATE role_id=?,token_hash=?,status='PENDING',delivery='QUEUED',expires_at=UTC_TIMESTAMP()+INTERVAL 3 DAY",[$sid,$email,$rid,$hash,$rid,$hash]);
            $this->audit($uid,$sid,$platform ? '平台邀请成员' : '邀请成员','角色 #'.$rid); return [$email,$token];
        case 'revoke':
            $invite = $this->one("SELECT role_id FROM team_invite WHERE id=? AND shop_id=? AND status='PENDING'", [$target, $sid]);
            self::check((bool) $invite, '该邀请已处理或不存在');
            $this->role($sid, (int) $invite['role_id'], $ctx['rights']);
            $this->rows("UPDATE team_invite SET status='REVOKED' WHERE id=? AND shop_id=? AND status='PENDING'",[$target,$sid]); break;
        case 'assign': case 'remove': case 'transfer':
            self::check($uid!==$target,'请选择其他成员');
            $member=$this->context($target,$sid);
            self::check(!$member['is_owner'],'Owner 须先转移所有权');
            self::check(!array_diff($member['rights'],$ctx['rights']),'目标成员超出您的授权范围');
            if ($op==='remove') $this->rows('UPDATE team_member SET active=0 WHERE shop_id=? AND user_id=?',[$sid,$target]);
            else {
                $this->role($sid,$rid,$ctx['rights']);
                if ($op==='transfer') {
                    $this->identity($target,true);
                    $this->rows('UPDATE team_member SET role_id=? WHERE shop_id=? AND user_id=?',[$rid,$sid,$uid]);
                    $rid=$ctx['role_id'];
                }
                $this->rows('UPDATE team_member SET role_id=? WHERE shop_id=? AND user_id=?',[$rid,$sid,$target]);
            }
            break;
        }
        $this->audit($uid,$sid,$platform ? '平台 '.$op : $op,"角色 #$rid 成员或邀请 #$target"); return null;
    }
}
