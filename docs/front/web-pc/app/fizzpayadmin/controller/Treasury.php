<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\LoginPortal;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;
use app\fizzpay\service\Treasury as Service;
use DomainException;
use think\admin\service\AdminService;

class Treasury extends Page
{
    public const WITHDRAW = 'fizzpayadmin/treasury/withdraw';
    public const BANK = 'fizzpayadmin/treasury/bank';

    /**
     * 提现账户与法定主体审核
     * @auth true
     */
    public function bank()
    {
        $this->requireWithdrawAccess();
        $query = [];
        foreach ($this->request->get() as $key => $value) {
            if ($key === 'tab' || !is_scalar($value) || (string) $value === '') {
                continue;
            }
            $query[$key] = $value;
        }
        $this->redirect(sysuri(self::WITHDRAW, $query + ['tab' => 'accounts']), 303);
    }

    /**
     * @deprecated 保证金功能已下线，重定向至提现管理
     * @auth true
     */
    public function reserve()
    {
        $this->redirect(sysuri(self::WITHDRAW, ['panel' => '1']), 303);
    }

    /**
     * 商户提现
     * @auth true
     * @menu true
     */
    public function withdraw()
    {
        return $this->operations('withdraw', '提现管理');
    }

    private function requireWithdrawAccess(): int
    {
        if (!AdminService::isLogin()) {
            $this->redirect(LoginPortal::loginUrl($this->request));
        }
        $user = AdminService::apply();
        if (empty($user['status']) || !empty($user['is_deleted'])) {
            $this->app->session->delete('user');
            $this->redirect(LoginPortal::loginUrl($this->request));
        }
        if (!$this->hasNode(self::WITHDRAW) && !$this->hasNode(self::BANK)) {
            abort(403, '当前账号无权访问此页面。');
        }

        return AdminService::getUserId();
    }

    private function operations(string $page, string $title)
    {
        $node = 'fizzpayadmin/treasury/' . $page;
        $actor = $page === 'withdraw' ? $this->requireWithdrawAccess() : $this->requireNode($node);
        $shop = max(0, (int) $this->request->get('shop', 0));
        $tab = (string) $this->request->get('tab', 'records');
        if (!in_array($tab, ['records', 'accounts'], true)) {
            $tab = 'records';
        }
        if ($this->request->get('panel') !== '1') {
            return $this->panel($title, $node, ['shop' => $shop] + ($page === 'withdraw' ? ['tab' => $tab] : []));
        }
        $team = new Team(Database::connect());
        $service = new Service($team);
        $shopLabel = $page === 'withdraw' ? 'code' : 'CONCAT(name," · ",code)';
        $choices = array_column($team->rows("SELECT id, {$shopLabel} AS label FROM team_shop ORDER BY id"), 'label', 'id');
        if ($shop && !isset($choices[$shop])) abort(404, '未找到该商户');
        $csrf = $this->csrf();
        $currency = 'USD';
        $withdrawState = (string) $this->request->get('state', '');
        if (!in_array($withdrawState, ['PROCESSING', 'SUCCEEDED', 'FAILED'], true)) {
            $withdrawState = '';
        }
        $error = '';
        $notice = $this->request->get('saved') === '1' ? '操作已保存。' : '';
        $url = static fn (array $data = []): string => '/fizzpayadmin/treasury/' . $page . '.html?' . http_build_query($data + ['panel' => '1', 'shop' => $shop] + ($page === 'withdraw' ? ['tab' => $tab] : []) + ($page === 'withdraw' && $withdrawState !== '' ? ['state' => $withdrawState] : []));
        try {
            $currency = Money::currency($this->request->get('currency', 'USD'));
            if ($this->request->isPost()) {
                $data = $this->request->post();
                $actionShop = $shop > 0 ? $shop : max(0, (int) ($data['shop_id'] ?? 0));
                Team::check($actionShop > 0 && is_string($data['csrf'] ?? null) && hash_equals($csrf, $data['csrf']), '页面已过期，请刷新后重试');
                $op = $data['op'] ?? '';
                $decision = (string) ($data['decision'] ?? '');
                $reason = trim((string) ($data['review_note'] ?? ''));
                $id = (int) ($data['id'] ?? 0);
                if ($page === 'withdraw' && $op === 'legal') {
                    $tab = 'accounts';
                    $service->saveLegal($actionShop, $actor, $data);
                } elseif ($page === 'withdraw' && $op === 'review_bank' && in_array($decision, ['approve','reject'], true)) {
                    $tab = 'accounts';
                    $service->reviewBank($actionShop, $actor, $id, $decision === 'approve', $reason);
                } elseif ($page === 'withdraw' && $op === 'amounts') {
                    $tab = 'records';
                    $service->updateWithdrawalAmounts($actionShop, $actor, $id, $data);
                } elseif ($page === 'withdraw' && $op === 'settle' && in_array($decision, ['approve', 'reject', 'SUCCEEDED', 'FAILED'], true)) {
                    $tab = 'records';
                    $state = in_array($decision, ['approve', 'SUCCEEDED'], true) ? 'SUCCEEDED' : 'FAILED';
                    $service->settleWithdrawal($actionShop, $actor, $id, $state, $reason);
                } else {
                    abort(400, '未知操作');
                }
                $this->redirect($url(['currency' => $currency, 'saved' => '1'] + ($page === 'withdraw' ? ['tab' => $tab] : [])), 303);
            }
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
        }
        $data = compact('title','page','shop','choices','url','csrf','currency','error','notice','service','tab');
        if ($page === 'withdraw') {
            $data['filters'] = ['state' => $withdrawState];
            $data['withdrawals'] = $service->withdrawals($shop, $withdrawState !== '' ? ['state' => $withdrawState] : []);
            $data['banks'] = $service->accountsForReview($shop);
            $data['legal'] = $shop ? $service->legal($shop) : [];
            return $this->render('treasury/withdraw', $data);
        }
        return $this->render('treasury/index', $data);
    }
}
