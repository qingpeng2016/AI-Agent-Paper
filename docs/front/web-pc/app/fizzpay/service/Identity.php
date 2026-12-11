<?php
declare(strict_types=1);
namespace app\fizzpay\service;

use DomainException;
use RuntimeException;
use Throwable;

final class Identity
{
    private const RECOVERY_TTL_MINUTES = 120;

    public function __construct(private Team $team) {}
    public static function verifyPassword(string $raw,string $stored): bool
    {
        if (preg_match('/^[a-f0-9]{32}$/D',$stored)) return hash_equals($stored,md5($raw));
        return password_verify($raw,$stored);
    }
    public function throttle(string $who): void
    {
        $key=hash('sha256',$who);
        $this->team->rows('INSERT INTO team_throttle(bucket,hits,since_at) VALUES(?,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE hits=IF(since_at < UTC_TIMESTAMP()-INTERVAL 10 MINUTE,1,hits+1),since_at=IF(hits=1,UTC_TIMESTAMP(),since_at)',[$key]);
        $r=$this->team->one('SELECT hits FROM team_throttle WHERE bucket=?',[$key]);
        Team::check($r['hits']<=12,'操作过于频繁，请稍后再试');
    }
    public function login(string $email,string $pass): array
    {
        $email=Team::email($email); $this->throttle('login:'.$email);
        return $this->team->tx(function()use($email,$pass){
            $row=$this->team->one('SELECT user_id FROM team_identity WHERE email=?',[$email]);
            $u=$this->team->identity((int)($row['user_id']??0),true);
            Team::check($u && self::verifyPassword($pass,$u['password']),'邮箱或密码错误，或账号已停用');
            $u['shop_id'] = $this->team->merchantId((int) $u['user_id']);
            return $u;
        });
    }
    public function register(string $email,string $pass): int
    {
        $hash=Team::password($pass);
        // Reserve a system identity without giving the merchant a ThinkAdmin credential.
        $this->team->rows(
            "INSERT INTO system_user(username,password,nickname,usertype,authorize,status,is_deleted) VALUES(?,?,?,'merchant','',1,0)",
            ['mt_'.bin2hex(random_bytes(8)), bin2hex(random_bytes(16)), mb_substr(strstr($email,'@',true),0,40)]
        );
        $uid=(int)$this->team->db->lastInsertId();
        $this->team->rows('INSERT INTO team_identity(user_id,email,password_hash,verified_at) VALUES(?,?,?,UTC_TIMESTAMP())',[$uid,$email,$hash]);
        return $uid;
    }
    public function accept(string $token,string $pass): array
    {
        $hash=hash('sha256',$token);
        $start=$this->team->one('SELECT shop_id FROM team_invite WHERE token_hash=?',[$hash]);
        Team::check((bool)$start,'邀请无效');
        $this->throttle('accept:'.$hash);
        return $this->team->tx(function()use($start,$hash,$pass){
            $sid=$start['shop_id']; $this->team->rows('SELECT id FROM team_shop WHERE id=? FOR UPDATE',[$sid]);
            $invite=$this->team->one("SELECT * FROM team_invite WHERE token_hash=? AND status='PENDING' AND expires_at>UTC_TIMESTAMP() FOR UPDATE",[$hash]);
            Team::check((bool)$invite,'邀请已失效或已被接受');
            $email=$invite['email'];
            $r=$this->team->one('SELECT user_id FROM team_identity WHERE email=? FOR UPDATE',[$email]);
            if ($r) {
                $u=$this->team->identity((int)$r['user_id'],true);
                Team::check($u && self::verifyPassword($pass,$u['password']),'原账号密码错误或账号已停用');
                $uid=(int)$r['user_id'];
            } else {
                $matches=$this->team->rows('SELECT id,password,status FROM system_user WHERE is_deleted=0 AND (username=? OR contact_mail=?) FOR UPDATE',[$email,$email]);
                if ($matches) {
                    Team::check(count($matches)===1 && $matches[0]['status'] && self::verifyPassword($pass,$matches[0]['password']),'请使用已关联账号的密码，或联系管理员核对邮箱');
                    $uid=(int)$matches[0]['id'];
                    $this->team->rows('INSERT INTO team_identity(user_id,email,password_hash,verified_at) VALUES(?,?,?,UTC_TIMESTAMP())',[$uid,$email,password_hash($pass,PASSWORD_DEFAULT)]);
                } else $uid=$this->register($email,$pass);
            }
            $this->team->checkMerchantBinding($uid, (int) $sid);
            $this->team->rows('INSERT INTO team_member(shop_id,user_id,role_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE role_id=?,active=1',[$sid,$uid,$invite['role_id'],$invite['role_id']]);
            $this->team->rows("UPDATE team_invite SET status='ACCEPTED' WHERE id=?",[$invite['id']]);
            $this->team->audit($uid,$sid,'接受邀请','已建立成员关系');
            return $this->team->identity($uid) + ['shop_id' => (int) $sid];
        });
    }
    public function recovery(string $email): ?string
    {
        $email=Team::email($email); $this->throttle('recover:'.$email);
        $r=$this->team->one('SELECT user_id FROM team_identity i JOIN system_user u ON u.id=i.user_id WHERE email=? AND u.status=1 AND u.is_deleted=0',[$email]);
        if (!$r) return null;
        $this->ensureRecoverySchema();
        $uid = (int) $r['user_id'];
        $ttl = self::RECOVERY_TTL_MINUTES;
        $existing = $this->team->one('SELECT token_hash,token_sealed,expires_at FROM team_recovery WHERE user_id=?', [$uid]);
        if ($existing && is_string($existing['token_sealed'] ?? null) && $existing['token_sealed'] !== ''
            && (string) $existing['expires_at'] > gmdate('Y-m-d H:i:s')) {
            try {
                $token = self::decrypt($existing['token_sealed']);
                if (hash_equals(hash('sha256', $token), (string) $existing['token_hash'])) {
                    $this->team->rows("UPDATE team_recovery SET expires_at=UTC_TIMESTAMP()+INTERVAL {$ttl} MINUTE WHERE user_id=?", [$uid]);
                    return $token;
                }
            } catch (Throwable) {
            }
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $sealed = self::encrypt($token);
        $this->team->rows(
            "INSERT INTO team_recovery(user_id,token_hash,token_sealed,expires_at) VALUES(?,?,?,UTC_TIMESTAMP()+INTERVAL {$ttl} MINUTE)"
            . " ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),token_sealed=VALUES(token_sealed),expires_at=VALUES(expires_at)",
            [$uid, $hash, $sealed]
        );
        return $token;
    }

    private function ensureRecoverySchema(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }
        $col = $this->team->one("SHOW COLUMNS FROM team_recovery LIKE 'token_sealed'");
        if (!$col) {
            $this->team->rows('ALTER TABLE team_recovery ADD COLUMN token_sealed TEXT NULL AFTER token_hash');
        }
        $ready = true;
    }
    public function reset(string $token,string $password): void
    {
        $hash=hash('sha256',$token);$this->throttle('reset:'.$hash);
        $this->team->tx(function()use($hash,$password){
            $r=$this->team->one('SELECT user_id FROM team_recovery WHERE token_hash=? AND expires_at>UTC_TIMESTAMP() FOR UPDATE',[$hash]);
            Team::check((bool)$r,'重置链接已失效');$uid=(int)$r['user_id'];
            $u=$this->team->identity($uid,true); Team::check((bool)$u,'账号已停用');
            $this->setPassword($uid,$password);
        });
    }
    public function setPassword(int $uid,string $raw): void
    {
        $this->team->rows('UPDATE team_identity SET password_hash=?,version=version+1 WHERE user_id=?',[Team::password($raw),$uid]);
        $this->team->rows('DELETE FROM team_recovery WHERE user_id=?',[$uid]);
    }
    private static function configuredKey(): string|false
    {
        $value=getenv('TEAM_MFA_KEY');
        if (!is_string($value) || $value==='') {
            $value=$_SERVER['TEAM_MFA_KEY']??$_ENV['TEAM_MFA_KEY']??'';
        }
        if (!is_string($value) || $value==='') return false;
        $key=base64_decode($value,true);
        return is_string($key) && strlen($key)===32 ? $key : false;
    }
    private static function key(): string
    {
        $key=self::configuredKey();
        if ($key===false) {
            $dir=dirname(__DIR__,3).'/runtime/team';
            if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('无法建立密钥目录');
            $f=fopen($dir.'/mfa.key','c+b'); if (!$f || !flock($f,LOCK_EX)) throw new RuntimeException('无法读取设备密钥');
            try {
                chmod($dir.'/mfa.key',0600);$key=stream_get_contents($f);
                if ($key==='') {$key=random_bytes(32);if(fwrite($f,$key)!==32)throw new RuntimeException('密钥保存失败');fflush($f);}
            } finally {fclose($f);}
        }
        if (!is_string($key)||strlen($key)!==32) throw new RuntimeException('TEAM_MFA_KEY 配置无效');
        return $key;
    }
    public static function encrypt(string $s): string
    {
        $n=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($n.sodium_crypto_secretbox($s,$n,self::key()));
    }

    public static function decrypt(string $sealed): string
    {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new DomainException('无法读取加密数据');
        }
        $text = sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),self::key());
        if ($text === false) throw new DomainException('无法读取加密数据');
        return $text;
    }
    public function sendInvitation(array $invitation): string
    {
        [$email, $token] = $invitation;
        $sent = self::deliver($email, 'accept', $token);
        $this->team->rows('UPDATE team_invite SET delivery=? WHERE token_hash=?', [$sent ? 'SENT' : 'FAILED', hash('sha256', $token)]);
        return $sent ? '邀请已发送' : '邀请已保存，邮件投递失败。修复发信配置后可重新邀请。';
    }

    public static function publicOrigin(): ?string
    {
        return MailPostbox::publicOrigin();
    }

    public static function lastDeliveryError(): ?string
    {
        return MailDelivery::lastError();
    }

    public static function recoveryResetLink(string $token): ?string
    {
        $base = MailPostbox::teamPublicUrl();
        if (!$base || !preg_match('~^https?://~i', $base) || !filter_var($base, FILTER_VALIDATE_URL)) {
            return null;
        }

        return $base . '?p=reset&token=' . rawurlencode($token);
    }

    public static function deliver(string $email,string $page,string $token): bool
    {
        $base=MailPostbox::teamPublicUrl();
        if (!$base || !preg_match('~^https?://~i',$base) || !filter_var($base,FILTER_VALIDATE_URL)) {
            return false;
        }
        $link=$base.'?p='.$page.'&token='.$token;
        if ($page === 'accept') {
            $subject = 'FizzPay 商户团队邀请';
            $lead = '您收到加入 FizzPay 商户团队的邀请。请点击下方按钮接受邀请并设置或验证登录密码。';
            $button = '接受邀请';
        } else {
            $subject = 'FizzPay 密码找回';
            $lead = '我们收到了重置您 FizzPay 登录密码的请求。如非本人操作，请忽略此邮件。';
            $button = '重置密码';
        }
        $text = $lead . "\n\n" . $link;
        $html = MailDelivery::actionHtml($subject, $lead, $link, $button);
        // Explicit loopback development delivery, readable only by the local OS user.
        if ($dir=MailPostbox::localMailDir()) {
            if (!in_array(parse_url($base,PHP_URL_HOST), ['localhost','127.0.0.1','[::1]'],true)) return false;
            if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) return false;
            $path=realpath($dir);
            $public=realpath(dirname(__DIR__,3).'/public');
            if (!$path || $path===$public || str_starts_with($path,$public.DIRECTORY_SEPARATOR) || (fileperms($path)&0077)) return false;
            $file=$path.'/'.bin2hex(random_bytes(12)).'.txt';
            $f=fopen($file,'xb');
            if (!$f) return false;
            chmod($file,0600);
            try { $message=$email."\n".$link."\n"; return fwrite($f,$message)===strlen($message); }
            finally { fclose($f); }
        }
        return MailDelivery::send($email, $subject, $text, $html);
    }

    public static function deliverOperatorInvite(string $email, string $token): bool
    {
        $origin = self::publicOrigin();
        if (!$origin) {
            return false;
        }
        $link = $origin . '/fizzpayadmin/login/accept.html?token=' . rawurlencode($token);
        $subject = 'FizzPay 运营后台邀请';
        $lead = '您已被邀请开通 FizzPay 运营后台账号。请点击下方按钮设置密码并完成注册。';
        $text = $lead . "\n\n" . $link;
        $html = MailDelivery::actionHtml($subject, $lead, $link, '接受邀请');
        if ($dir = MailPostbox::localMailDir()) {
            $host = parse_url($origin, PHP_URL_HOST);
            if (!in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
                return false;
            }
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                return false;
            }
            $path = realpath($dir);
            $public = realpath(dirname(__DIR__, 3) . '/public');
            if (!$path || $path === $public || str_starts_with($path, $public . DIRECTORY_SEPARATOR) || (fileperms($path) & 0077)) {
                return false;
            }
            $file = $path . '/' . bin2hex(random_bytes(12)) . '.txt';
            $f = fopen($file, 'xb');
            if (!$f) {
                return false;
            }
            chmod($file, 0600);
            try {
                $message = $email . "\n" . $link . "\n";
                return fwrite($f, $message) === strlen($message);
            } finally {
                fclose($f);
            }
        }
        return MailDelivery::send($email, $subject, $text, $html);
    }
}
