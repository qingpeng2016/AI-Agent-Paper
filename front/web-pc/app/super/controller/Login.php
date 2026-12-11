<?php

declare(strict_types=1);

namespace app\super\controller;

use app\aipaper\controller\Portal;
use think\facade\Db;

class Login extends Portal
{
    public function index()
    {
        if ($this->request->isPost()) {
            $username = (string) $this->request->post('username');
            $password = (string) $this->request->post('password');
            $user = Db::name('system_user')->where('username', $username)->where('is_deleted', 0)->find();
            $admin = $user ? Db::name('mvp_admin_users')->where('user_id', $user['id'])->where('disabled', 0)->find() : null;
            if (!$user || !$admin || $user['password'] !== md5($password) || $user['usertype'] !== 'super' || (int) $user['status'] !== 1) {
                $this->app->session->set($this->authSessionKey('super', 'flash_error'), '账号或密码错误');
                $this->redirect('/super/login/index.html');
            }
            $this->setSessionUser('super', [
                'id' => (int) $user['id'], 'username' => $user['username'], 'usertype' => 'super',
                'nickname' => $user['nickname'], 'role' => $admin['role'],
            ]);
            $this->redirect('/super/desk/index.html');
        }
        $this->render('super', 'login', [
            'title' => '超管登录',
            'authPortal' => 'super',
            'authHomeHref' => '/super/desk/index.html',
        ]);
    }

    public function out()
    {
        $this->clearPortalSession('super');
        $this->redirect('/super/login/index.html');
    }
}
