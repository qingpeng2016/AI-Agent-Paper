<?php
declare(strict_types=1);

use app\fizzpay\service\Database;
use app\fizzpay\service\Identity;
use app\fizzpay\service\Team;

require dirname(__DIR__,2).'/vendor/autoload.php';
if ($argc!==4) exit("用法：php provision.php 商户号 商户名称 Owner邮箱\n");
[, $code,$name,$email]=$argv;
Team::check((bool)preg_match('/^[A-Za-z0-9_-]{1,48}$/D',$code) && trim($name)!=='' && mb_strlen($name)<=120,'商户号或名称无效');
$email=Team::email($email);
$team=new Team(Database::connect());
$token=bin2hex(random_bytes(32));
$team->tx(function()use($team,$code,$name,$email,$token){
    $shop=$team->one('SELECT id FROM team_shop WHERE code=? FOR UPDATE',[$code]);
    $sid=$shop?(int)$shop['id']:$team->createShop($name,$code,null);
    Team::check(!$team->one('SELECT 1 FROM team_member m JOIN team_role r ON r.id=m.role_id WHERE m.shop_id=? AND r.is_owner=1 AND m.active=1',[$sid]),'商户已有 Owner');
    $owner=$team->one('SELECT id FROM team_role WHERE shop_id=? AND is_owner=1',[$sid]);
    $team->rows("UPDATE team_invite SET status='REVOKED' WHERE shop_id=? AND role_id=? AND status='PENDING'",[$sid,$owner['id']]);
    $hash=hash('sha256',$token);
    $team->rows("INSERT INTO team_invite(shop_id,email,role_id,token_hash,status,delivery,expires_at) VALUES(?,?,?,?,'PENDING','QUEUED',UTC_TIMESTAMP()+INTERVAL 3 DAY) ON DUPLICATE KEY UPDATE token_hash=?,role_id=?,status='PENDING',delivery='QUEUED',expires_at=UTC_TIMESTAMP()+INTERVAL 3 DAY",[$sid,$email,$owner['id'],$hash,$hash,$owner['id']]);
});
$sent=Identity::deliver($email,'accept',$token);
$team->rows('UPDATE team_invite SET delivery=? WHERE token_hash=?',[$sent?'SENT':'FAILED',hash('sha256',$token)]);
echo $sent?"Owner 邀请已投递\n":"邮件未投递。配置 TEAM_PUBLIC_URL 及邮件发送服务后，对相同商户重新执行即可重发。\n";
