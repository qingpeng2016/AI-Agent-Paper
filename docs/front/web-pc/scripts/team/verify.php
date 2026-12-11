<?php
declare(strict_types=1);

use app\fizzpay\service\Database;
use app\fizzpay\service\Identity;
use app\fizzpay\service\Team;
require dirname(__DIR__,2).'/vendor/autoload.php';
$team=new Team(Database::connect()); $auth=new Identity($team);
$name=$team->db->query('SELECT DATABASE()')->fetchColumn();
if (!str_ends_with($name,'test') && !str_ends_with($name,'_synthetic')) throw new RuntimeException('请选择独立测试库');
function expect(bool $condition,string $msg):void {if(!$condition) throw new RuntimeException($msg);}
function denied(callable $fn):void{
    try {$fn();} catch(DomainException $e){return;}
    throw new RuntimeException('缺少预期的权限或状态拦截');
}
$id=bin2hex(random_bytes(5)); $pw=bin2hex(random_bytes(12));
$a=$team->tx(fn()=>$auth->register("a$id@example.test",$pw));
$b=$team->tx(fn()=>$auth->register("b$id@example.test",$pw));
$s1=$team->tx(fn()=>$team->createShop('Demo A','A'.$id,$a));
$s2=$team->tx(fn()=>$team->createShop('Demo B','B'.$id,$b));
$role=fn($shop,$name)=>(int)$team->one('SELECT id FROM team_role WHERE shop_id=? AND name=?',[$shop,$name])['id'];
$finance=$role($s2,'Finance');
[, $crossInvite]=$team->change($b,$s2,'invite',['email'=>"a$id@example.test",'role'=>$finance],1);
denied(fn()=>$auth->accept($crossInvite,$pw));
expect($team->merchantId($a)===$s1,'跨商户邀请不改变所属商户');
denied(fn()=>$team->tx(fn()=>$team->createShop('Another store','X'.$id,$a)));
[, $invite]=$team->change($b,$s2,'invite',['email'=>"member$id@example.test",'role'=>$finance],1);
$accepted=$auth->accept($invite,$pw);
$member=(int) $accepted['user_id'];
expect($accepted['shop_id']===$s2 && $team->merchantId($member)===$s2,'邀请建立唯一商户绑定');
denied(fn()=>$auth->accept($invite,$pw));
denied(fn()=>$team->change($a,$s2,'save_role',['name'=>'X','rights'=>['invite']],1));
$team->change($b,$s2,'save_role',['name'=>'Support','rights'=>['docs']],1);
$support=$role($s2,'Support');
$team->change($b,$s2,'assign',['target'=>$member,'role'=>$support],1);
denied(fn()=>$team->change($b,$s2,'save_role',['name'=>'Support','role'=>$support,'rights'=>[]],1));
denied(fn()=>$team->change($b,$s2,'transfer',['target'=>$member,'role'=>$finance],1));
expect($auth->login("member$id@example.test",$pw)['shop_id']===$s2,'登录锁定商户');
$team->change($b,$s2,'transfer',['target'=>$member,'role'=>$finance],1);
expect($team->context($member,$s2)['is_owner']==1 && $team->context($b,$s2)['name']==='Finance','原子转移');
$team->change($member,$s2,'remove',['target'=>$b],1);
denied(fn()=>$team->context($b,$s2));
denied(fn()=>$auth->login("b$id@example.test",$pw));
expect($team->context($a,$s1)['is_owner']==1,'其他商户保留');
[, $token]=$team->change($a,$s1,'invite',['email'=>"new$id@example.test",'role'=>$role($s1,'Developer')],1);
$new=$auth->accept($token,$pw);expect($new['shop_id']===$s1,'接受邀请注册');
$reset=$auth->recovery("new$id@example.test");$newpw=bin2hex(random_bytes(10));
$auth->reset($reset,$newpw);denied(fn()=>$auth->reset($reset,$pw));
expect($auth->login("new$id@example.test",$newpw)['version']==2,'密码恢复与旧会话失效');
denied(fn()=>$auth->login("new$id@example.test",$pw));
$staffEmail = "staff$id@example.test";
$staffPassword = md5($pw);
$team->rows("INSERT INTO system_user(username,password,nickname,usertype,authorize,status,is_deleted) VALUES(?,?,'Staff','','',1,0)", [$staffEmail, $staffPassword]);
$staff = (int) $team->db->lastInsertId();
[, $staffInvite] = $team->change($a, $s1, 'invite', ['email' => $staffEmail, 'role' => $role($s1, 'Developer')], 1);
expect((int) $auth->accept($staffInvite, $pw)['user_id'] === $staff, '系统账号接受商户邀请后沿用原身份 ID');
$staffReset = $auth->recovery($staffEmail);
$auth->reset($staffReset, $newpw);
expect($team->one('SELECT password FROM system_user WHERE id=?', [$staff])['password'] === $staffPassword, '商户重置不能修改原系统密码');
expect($auth->login($staffEmail, $newpw)['user_id'] == $staff, '独立商户密码生效');
$team->change($member,$s2,'delete_role',['role'=>$support],1);
echo "通过：注册、登录、单商户绑定、角色增改删、邀请去重、跨店拦截、Owner 转移、成员移除、密码恢复。\n";
