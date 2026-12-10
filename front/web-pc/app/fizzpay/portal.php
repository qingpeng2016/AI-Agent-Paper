<?php
declare(strict_types=1);

namespace app\fizzpay;

use app\fizzpay\service\Database;
use app\fizzpay\service\Identity;
use app\fizzpay\service\LoginPortal;
use app\fizzpay\service\MerchantSession;
use app\fizzpay\service\Team;
use DomainException;
use Throwable;

MerchantSession::start();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("X-Frame-Options: SAMEORIGIN");
$_SESSION['csrf']??=bin2hex(random_bytes(32));
function go(string $page):never {
    $embed = ($_GET['embed'] ?? '') === '1' ? '&embed=1' : '';
    header('Location: /team.php?p=' . rawurlencode($page) . $embed, true, 303);
    exit;
}
function goConsole(?string $page = null):never {
    header('Location: ' . MerchantSession::consoleUrl($page), true, 303);
    exit;
}
function goLanding(array $context): never {
    // 部分环境会丢弃 Location 中的 #fragment，壳页脚本会补默认 hash
    header('Location: ' . MerchantSession::consoleUrl(), true, 303);
    exit;
}
$embedded = ($_GET['embed'] ?? '') === '1';
$page=(string)($_GET['p']??'members');$sid=0;$ctx=[];$user=[];$error='';$uid=(int)($_SESSION['uid']??0);
$notice=$_SESSION['notice']??'';unset($_SESSION['notice']);
$error = '';
$reopenTransferFromSession = false;
if (!empty($_SESSION['team_error'])) {
    $error = (string) $_SESSION['team_error'];
    unset($_SESSION['team_error']);
    $reopenTransferFromSession = !empty($_SESSION['team_reopen_transfer']);
    unset($_SESSION['team_reopen_transfer']);
}
try {
    $team=new Team(Database::connect()); $auth=new Identity($team);
    if ($uid) {
        $access = MerchantSession::access($team);
        if (!$access) {
            MerchantSession::clear();
            go('login');
        }
        $user = $access['user'];
        $ctx = $access['context'];
        $sid = (int) $ctx['shop_id'];
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        Team::check(is_string($_POST['csrf']??null) && hash_equals($_SESSION['csrf'],$_POST['csrf']),'页面已过期，请刷新');
        $d=$_POST;$op=(string)($d['op']??'');
        if ($user && in_array($op, ['login', 'accept', 'switch'], true)) {
            http_response_code(403);
            throw new DomainException('请先退出，再使用其他商户账号登录');
        }
        if (in_array($op,['login','forgot','accept','reset'],true)) $auth->throttle('ip:'.($_SERVER['REMOTE_ADDR']??''));
        foreach (match ($op) {
            'login' => ['email', 'password'],
            'forgot' => ['email'],
            'accept', 'reset' => ['token', 'password'],
            default => [],
        } as $field) {
            Team::check(is_string($d[$field] ?? null) && $d[$field] !== '', '请填写完整表单');
        }
        switch ($op) {
        case 'login':
            $logged=$auth->login($d['email'],$d['password']);
            $context = $team->context((int) $logged['user_id'], $logged['shop_id']);
            MerchantSession::establish($logged, $logged['shop_id']);
            if ($page !== 'login' && Team::canViewPage($context, $page)) {
                goConsole($page);
            }
            goLanding($context);
        case 'logout':
            MerchantSession::clear();go('login');
        case 'accept':
            $accepted=$auth->accept($d['token'],$d['password']);
            MerchantSession::establish($accepted, $accepted['shop_id']);
            goConsole('profile');
        case 'forgot':
            $token=$auth->recovery($d['email']);
            if (!$token) {
                $_SESSION['notice'] = '如该邮箱已注册，重置说明将发送至该邮箱。';
            } elseif (!Identity::deliver($d['email'], 'reset', $token)) {
                $fail = Identity::lastDeliveryError() ?? '邮件发送失败，请联系管理员或在运营后台使用恢复密码。';
                error_log('FizzPay recovery mail could not be delivered: ' . $fail);
                $_SESSION['team_error'] = $fail;
                $link = Identity::recoveryResetLink($token);
                if ($link !== null) {
                    $_SESSION['recovery_link'] = $link;
                }
            } else {
                $_SESSION['notice'] = '重置说明已发送至该邮箱，请查收（含垃圾箱）。链接 120 分钟内有效；有效期内再次发送会延长有效期且仍可使用上一封邮件中的链接。';
            }
            go('forgot');
        case 'reset':
            $auth->reset($d['token'],$d['password']);
            session_regenerate_id(true);$_SESSION=['notice'=>'密码已更新，请重新登录'];go('login');
        }
        Team::check((bool)$user,'请先登录');
        if ((int) ($d['shop'] ?? 0) !== $sid) {
            http_response_code(403);
            throw new DomainException('此操作仅限当前登录的商户');
        }
        if($op==='password'){
            $auth->throttle('security:'.$uid);
            $team->tx(function()use($uid,$sid,$auth,$team,$d){
                $u=$team->identity($uid,true);
                Team::check($u && $u['version']==$_SESSION['version'] && Identity::verifyPassword($d['password'],$u['password']),'密码错误或登录已失效');
                $auth->setPassword($uid,$d['new_password']);
                $team->audit($uid,$sid,'password','身份设置');
            });
            $updated=$team->identity($uid); $_SESSION['version']=(int)$updated['version']; $_SESSION['credential']=hash('sha256',$updated['password']);$_SESSION['notice']='身份设置已更新';go('security');
        }
        $invite=$team->change($uid,$sid,$op,$d,(int)$_SESSION['version']);
        $_SESSION['notice'] = $op === 'invite' ? $auth->sendInvitation($invite) : '已保存';
        if ($op === 'transfer') goLanding($ctx);
        go(in_array($op,['save_role','delete_role'],true)?'roles':'members');
    }
} catch (DomainException $e) {
    $error = $e->getMessage();
    if ($embedded && $user && ($op ?? '') === 'transfer' && http_response_code() !== 403) {
        $_SESSION['team_error'] = $error;
        $_SESSION['team_reopen_transfer'] = '1';
        goConsole(Team::canViewPage($ctx, $page) ? $page : 'members');
    }
}
catch(Throwable $e){error_log('FizzPay team: '.get_class($e).' '.$e->getCode());$error='请求未完成，请刷新后重试';http_response_code(503);}
if (!$user && !in_array($page,['accept','forgot','reset'],true)) $page='login';
if (!$user && $page === 'login') {
    LoginPortal::remember('merchant');
}
if ($user && !in_array($page,['members','roles','profile','security','accept','reset','forgot'],true)) $page='profile';
if ($user && !$embedded && $_SERVER['REQUEST_METHOD'] === 'GET' && !in_array($page, ['accept', 'forgot', 'reset'], true)) {
    if ($page === 'security' || Team::canViewPage($ctx, $page)) {
        goConsole($page);
    }
    goLanding($ctx);
}
$csrf = $_SESSION['csrf'];
$recoveryLink = '';
if (!empty($_SESSION['recovery_link'])) {
    $recoveryLink = (string) $_SESSION['recovery_link'];
    unset($_SESSION['recovery_link']);
}
require __DIR__ . '/view/team/portal.php';
