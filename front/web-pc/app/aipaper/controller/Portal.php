<?php

declare(strict_types=1);

namespace app\aipaper\controller;

use app\aipaper\service\PaperException;
use think\admin\Controller;
use think\facade\Db;

abstract class Portal extends Controller
{
    protected function portalType(): string
    {
        return str_contains(static::class, '\\super\\') ? 'super' : 'student';
    }

    protected function authSessionKey(string $type, string $field): string
    {
        return 'aipaper.' . $type . '.' . $field;
    }

    protected function sessionUser(string $type): ?array
    {
        $this->migrateLegacySession($type);
        $user = $this->app->session->get($this->authSessionKey($type, 'user'));
        return is_array($user) ? $user : null;
    }

    protected function setSessionUser(string $type, array $user): void
    {
        $this->app->session->set($this->authSessionKey($type, 'user'), $user);
    }

    protected function clearPortalSession(string $type): void
    {
        foreach (['user', 'flash_error', 'flash_ok'] as $field) {
            $this->app->session->delete($this->authSessionKey($type, $field));
        }
    }

    private function migrateLegacySession(string $type): void
    {
        $key = $this->authSessionKey($type, 'user');
        if ($this->app->session->has($key)) {
            return;
        }
        $legacy = $this->app->session->get('user');
        if (is_array($legacy) && ($legacy['usertype'] ?? '') === $type) {
            $this->setSessionUser($type, $legacy);
        }
    }

    protected function uid(): int
    {
        $type = $this->portalType();
        $user = $this->sessionUser($type);
        return (int) ($user['id'] ?? 0);
    }

    protected function guard(string $type): array
    {
        $user = $this->sessionUser($type);
        if (!$user || ($user['usertype'] ?? '') !== $type || (int) ($user['id'] ?? 0) < 1) {
            $this->redirect('/' . ($type === 'student' ? 'student' : 'super') . '/login/index.html');
        }
        return $user;
    }

    protected function flashError(\Throwable $e): void
    {
        $msg = $e instanceof PaperException ? $e->getMessage() : $e->getMessage();
        $type = $this->portalType();
        $this->app->session->set($this->authSessionKey($type, 'flash_error'), $msg);
    }

    protected function flashOk(string $message): void
    {
        $type = $this->portalType();
        $this->app->session->set($this->authSessionKey($type, 'flash_ok'), $message);
    }

    protected function render(string $root, string $view, array $vars = []): void
    {
        $type = $root === 'super' ? 'super' : 'student';
        $vars['error'] = (string) $this->app->session->pull($this->authSessionKey($type, 'flash_error'));
        $vars['ok'] = (string) $this->app->session->pull($this->authSessionKey($type, 'flash_ok'));
        $vars['viewFile'] = $this->app->getBasePath() . $root . '/view/' . $view . '.php';
        $vars['user'] = $this->sessionUser($type) ?? [];
        $lang = 'zh';
        $uid = (int) ($vars['user']['id'] ?? 0);
        if ($uid > 0 && ($vars['user']['usertype'] ?? '') === 'student') {
            $profile = Db::name('mvp_user_profiles')->where('user_id', $uid)->find();
            $lang = ($profile['ui_lang'] ?? 'zh') === 'en' ? 'en' : 'zh';
            if (!array_key_exists('balance', $vars)) {
                $vars['balance'] = (new \app\aipaper\service\Paper())->balance($uid);
            }
        }
        $vars['uiLang'] = $lang;
        extract($vars);
        include $this->app->getBasePath() . $root . '/view/layout.php';
        $this->app->session->save();
        exit;
    }
}