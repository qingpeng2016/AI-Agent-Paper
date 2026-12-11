<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\LoginPortal;
use think\admin\Controller;
use think\admin\service\AdminService;

abstract class Page extends Controller
{
    protected function requireNode(string $node): int
    {
        if (!AdminService::isLogin()) {
            $this->redirect(LoginPortal::loginUrl($this->request));
        }
        $user = AdminService::apply();
        if (empty($user['status']) || !empty($user['is_deleted'])) {
            $this->app->session->delete('user');
            $this->redirect(LoginPortal::loginUrl($this->request));
        }
        if (!$this->hasNode($node)) {
            abort(403, '当前账号无权访问此页面。');
        }
        return AdminService::getUserId();
    }

    protected function hasNode(string $node): bool
    {
        return AdminService::isSuper() || in_array($node, $this->app->session->get('user.nodes', []), true);
    }

    protected function panel(string $title, string $node, array $parameters = [])
    {
        $forward = [];
        foreach ($this->request->get() as $key => $value) {
            if ($key === 'panel' || !is_scalar($value)) {
                continue;
            }
            $text = (string) $value;
            if ($text === '') {
                continue;
            }
            $forward[$key] = $text;
        }
        $panelUrl = sysuri($node, $parameters + $forward + ['panel' => '1']);
        return view('layout/panel', compact('title', 'panelUrl'))->header(['Cache-Control' => 'no-store']);
    }

    protected function render(string $template, array $variables)
    {
        return $this->renderFile(dirname(__DIR__) . '/view/' . $template . '.php', $variables);
    }

    protected function renderShared(string $template, array $variables)
    {
        return $this->renderFile(dirname(__DIR__, 2) . '/fizzpay/view/' . $template . '.php', $variables);
    }

    private function renderFile(string $file, array $variables)
    {
        extract($variables, EXTR_SKIP);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/layout/start.php';
        require $file;
        require dirname(__DIR__) . '/view/layout/end.php';
        return response(ob_get_clean())->header(['Cache-Control' => 'no-store', 'X-Frame-Options' => 'SAMEORIGIN']);
    }

    protected function csrf(): string
    {
        $session = $this->app->session;
        $token = $session->get('fizzpayadmin.csrf');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $session->set('fizzpayadmin.csrf', $token);
        }
        return $token;
    }

    protected function stashFlashError(string $message): void
    {
        $this->app->session->set('fizzpayadmin.flash_error', $message);
    }

    protected function pullFlashError(): string
    {
        $message = $this->app->session->get('fizzpayadmin.flash_error');
        $this->app->session->delete('fizzpayadmin.flash_error');

        return is_string($message) ? $message : '';
    }
}
