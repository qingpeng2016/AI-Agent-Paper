<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Team;
use app\fizzpayadmin\model\Operators;
use DomainException;

class Login extends \app\admin\controller\Login
{
    protected const OPERATIONS = true;

    public function accept()
    {
        $token=$this->request->get('token','');
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) abort(404);
        $operators=new Operators(new Team(Database::connect()));
        $invite=$operators->invited($token);
        if (!$invite) abort(404,'运营邀请已失效');
        $session=$this->app->session;
        $csrf=$session->get('operator.invite.csrf');
        if (!is_string($csrf)) { $csrf=bin2hex(random_bytes(32)); $session->set('operator.invite.csrf',$csrf); }
        $error='';
        if ($this->request->isPost()) {
            try {
                $data=$this->request->post();
                Team::check(is_string($data['csrf'] ?? null) && hash_equals($csrf,$data['csrf']),'页面已过期');
                Team::check(is_string($data['password'] ?? null) && $data['password']===($data['confirm'] ?? null),'两次密码输入不一致');
                $operators->accept($token,$data['password']);
                $session->delete('operator.invite.csrf');
                $this->redirect(sysuri('fizzpayadmin/login/index'),303);
            } catch (DomainException $exception) { $error=$exception->getMessage(); }
        }
        return view('login/accept',['username'=>$invite['username'],'csrf'=>$csrf,'error'=>$error])->header(['Cache-Control'=>'no-store','Referrer-Policy'=>'no-referrer']);
    }
}
