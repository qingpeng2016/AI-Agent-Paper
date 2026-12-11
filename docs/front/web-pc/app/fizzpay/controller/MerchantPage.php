<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\MerchantSession;
use app\fizzpay\service\Team;
use think\admin\Controller;
use think\admin\service\AdminService;

abstract class MerchantPage extends Controller
{
    protected function merchantScope(Team $team): array
    {
        $platform = AdminService::isSuper() && $this->request->get('merchant') !== '1';
        if ($platform) {
            $choices = array_column($team->rows('SELECT id,name FROM team_shop ORDER BY id'), 'name', 'id');
            $shop = (int) $this->request->get('shop', array_key_first($choices));
            if (!isset($choices[$shop])) abort(404, '未找到该商户');
            return ['platform' => true, 'choices' => $choices, 'context' => ['shop_id' => $shop, 'shop' => $choices[$shop], 'rights' => array_keys(Team::RIGHTS)], 'user' => ['user_id' => AdminService::getUserId()], 'csrf' => ''];
        }
        if (!$this->request->cookie(MerchantSession::COOKIE)) {
            $this->redirect('/team.php?p=login');
        }
        MerchantSession::start();
        try {
            $access = MerchantSession::access($team);
        } finally {
            session_write_close();
        }
        if (!$access) {
            $this->redirect('/team.php?p=login');
        }
        return $access + ['platform' => false, 'choices' => []];
    }

    protected function frame(string $title, string $url)
    {
        return view('team/index', ['title' => $title, 'panelUrl' => $url])->header(['Cache-Control' => 'no-store']);
    }

    protected function stashMerchantFlashError(string $message): void
    {
        MerchantSession::start();
        $_SESSION['flash_error'] = $message;
        session_write_close();
    }

    protected function pullMerchantFlashError(): string
    {
        MerchantSession::start();
        $message = is_string($_SESSION['flash_error'] ?? null) ? (string) $_SESSION['flash_error'] : '';
        unset($_SESSION['flash_error']);
        session_write_close();

        return $message;
    }
}
