<?php

declare(strict_types=1);

namespace app\student\controller;

use app\aipaper\controller\Portal;
use app\aipaper\service\Paper;
use app\aipaper\service\PaperException;
use think\facade\Db;

class Login extends Portal
{
    public function index()
    {
        if ($this->request->isPost()) {
            $mode = (string) $this->request->post('login_mode', 'account');
            $password = (string) $this->request->post('password');
            $username = $this->resolveStudentUsername($mode, (string) $this->request->post('username'), (string) $this->request->post('login'));
            $this->attempt('student', $username, $password, '/student/home/index.html');
        }
        $this->render('student', 'login', [
            'title' => '学生登录',
            'mode' => 'login',
            'authPortal' => 'student',
            'authHomeHref' => '/student/home/index.html',
        ]);
    }

    public function register()
    {
        if (!(new Paper())->flag('allow_register')) {
            $this->app->session->set($this->authSessionKey('student', 'flash_error'), '注册已关闭');
            $this->redirect('/student/login/index.html');
        }
        if ($this->request->isPost()) {
            try {
                $username = trim((string) $this->request->post('username'));
                $password = (string) $this->request->post('password');
                $email = trim((string) $this->request->post('email'));
                $phone = trim((string) $this->request->post('phone'));
                if ($email === '' && $phone === '') {
                    throw new PaperException('VALIDATION', '邮箱或手机号至少填一个');
                }
                $confirm = (string) $this->request->post('password_confirm', '');
                if ($confirm !== '' && $confirm !== $password) {
                    throw new PaperException('VALIDATION', '两次输入的密码不一致');
                }
                if (strlen($username) < 4 || strlen($password) < 8) {
                    throw new PaperException('VALIDATION', '账号至少 4 位，密码至少 8 位');
                }
                if (Db::name('system_user')->where('username', $username)->find()) {
                    throw new PaperException('VALIDATION', '账号已存在');
                }
                if ($email !== '' && Db::name('mvp_user_profiles')->where('email', $email)->find()) {
                    throw new PaperException('VALIDATION', '账号已存在');
                }
                if ($phone !== '' && Db::name('mvp_user_profiles')->where('phone', $phone)->find()) {
                    throw new PaperException('VALIDATION', '账号已存在');
                }
                $paper = new Paper();
                $uid = (int) Db::name('system_user')->insertGetId([
                    'usertype' => 'student', 'username' => $username, 'password' => md5($password),
                    'nickname' => $username, 'contact_mail' => mb_substr($email, 0, 190), 'status' => 1, 'is_deleted' => 0,
                ]);
                $uiLang = $this->request->post('ui_lang') === 'en' ? 'en' : 'zh';
                $writingLang = $this->request->post('writing_lang') === 'en' ? 'en' : 'zh';
                Db::name('mvp_user_profiles')->insert([
                    'user_id' => $uid, 'email' => $email !== '' ? $email : null,
                    'phone' => $phone !== '' ? $phone : null,
                    'degree' => (string) $this->request->post('degree', 'master'),
                    'major' => (string) $this->request->post('major', ''),
                    'ui_lang' => $uiLang, 'writing_lang' => $writingLang, 'disabled' => 0,
                    'created_at' => $paper->now(), 'updated_at' => $paper->now(),
                ]);
                $paper->grant($uid, $paper->signupGrant(), 'signup_grant', '注册赠送');
                $this->app->session->set($this->authSessionKey('student', 'flash_ok'), '注册成功，请登录');
                $this->redirect('/student/login/index.html');
            } catch (PaperException $e) {
                $this->flashError($e);
            }
        }
        $this->render('student', 'login', [
            'title' => '学生注册',
            'mode' => 'register',
            'authPortal' => 'student',
            'authHomeHref' => '/student/home/index.html',
            'authSubtitle' => '注册后即可登录 AI Research Studio（AIRS）。',
        ]);
    }

    private function resolveStudentUsername(string $mode, string $username, string $login): string
    {
        $username = trim($username);
        $login = trim($login);
        if ($mode === 'account' || $login === '') {
            return $username;
        }
        $uid = null;
        if ($mode === 'email') {
            $uid = Db::name('mvp_user_profiles')->where('email', $login)->value('user_id');
        } elseif ($mode === 'phone') {
            $uid = Db::name('mvp_user_profiles')->where('phone', $login)->value('user_id');
        }
        if (!$uid) {
            return '';
        }

        return (string) Db::name('system_user')->where('id', (int) $uid)->value('username');
    }

    public function out()
    {
        $this->clearPortalSession('student');
        $this->redirect('/student/login/index.html');
    }

    protected function attempt(string $type, string $username, string $password, string $next): void
    {
        $user = Db::name('system_user')->where('username', $username)->where('is_deleted', 0)->find();
        if (!$user || $user['password'] !== md5($password) || $user['usertype'] !== $type || (int) $user['status'] !== 1) {
            $this->app->session->set($this->authSessionKey($type, 'flash_error'), '账号或密码错误');
            $this->redirect('/' . ($type === 'student' ? 'student' : 'super') . '/login/index.html');
        }
        if ($type === 'student') {
            $profile = Db::name('mvp_user_profiles')->where('user_id', $user['id'])->find();
            if ($profile && (int) $profile['disabled'] === 1) {
                $this->app->session->set($this->authSessionKey('student', 'flash_error'), '账号已被禁用');
                $this->redirect('/student/login/index.html');
            }
        }
        $this->setSessionUser($type, [
            'id' => (int) $user['id'], 'username' => $user['username'], 'usertype' => $type, 'nickname' => $user['nickname'],
        ]);
        $this->redirect($next);
    }
}
