<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Identity;
use app\fizzpay\service\Team;
use app\fizzpayadmin\model\Operators;
use DomainException;

class Users extends Page
{
    public const NODE = 'fizzpayadmin/users/index';

    /**
     * 平台用户与权限
     * @auth true
     * @menu true
     */
    public function index()
    {
        $actor = $this->requireNode(self::NODE);
        $title = '平台用户与权限';
        if ($this->request->get('panel') !== '1') return $this->panel($title,self::NODE);
        $model = new Operators(new Team(Database::connect()));
        $csrf = $this->csrf();
        $error=$notice=$invitation='';
        if ($this->request->isPost()) {
            try {
                $data=$this->request->post();
                Team::check(is_string($data['csrf'] ?? null) && hash_equals($csrf,$data['csrf']), '页面已过期');
                if (($data['op'] ?? '')==='invite') {
                    $token = $model->invite($actor, $data);
                    $invitation = '/fizzpayadmin/login/accept.html?token=' . $token;
                    $email = Team::email((string) ($data['email'] ?? ''));
                    $sent = Identity::deliverOperatorInvite($email, $token);
                    $notice = $sent ? '运营邀请已发送到邮箱。' : '运营邀请已创建，邮件未投递；请复制下方链接手动发送。';
                } elseif (($data['op'] ?? '')==='update') {
                    $model->update($actor,(int) ($data['id'] ?? 0),(int) ($data['role'] ?? 0),($data['active'] ?? '')==='1');
                    $notice='运营账号已保存。';
                } else { abort(400); }
            } catch (DomainException $exception) { $error=$exception->getMessage(); }
        }
        $roles=$model->roles();
        $users=$model->listing();
        $invitations=$model->invitations();
        return $this->render('users/index',compact('title','roles','users','invitations','csrf','actor','error','notice','invitation'));
    }
}
