<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\MerchantSession;
use app\fizzpay\service\Team;
use think\admin\Controller;
use think\admin\service\AdminService;
use think\admin\service\MenuService;

class Console extends Controller
{
    public function index()
    {
        if ($this->request->isPost()) {
            $this->redirect('/fizzpay/console/index.html', 303);
        }
        $access = $this->access();
        $menus = $this->merchantMenus($access['context']);
        $view = $this->app->view;
        $view->engine()->config(['view_path' => $this->app->getBasePath() . 'admin/view/']);
        $landing = MerchantSession::landingUrl($access['context']);
        $defaultHash = str_contains($landing, '#') ? substr($landing, strpos($landing, '#')) : '';
        return response($view->fetch('index/index', [
            'title' => '商户后台',
            'merchantConsole' => true,
            'merchantName' => $access['user']['nickname'] ?: $access['user']['email'],
            'merchantCsrf' => $access['csrf'],
            'consoleHome' => $landing,
            'merchantDefaultHashJs' => json_encode($defaultHash, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'menus' => $menus,
        ]))->header(['Cache-Control' => 'no-store']);
    }

    public function panel()
    {
        $access = $this->access();
        $page = $this->request->get('page', 'members');
        $titles = ['members' => '团队成员', 'roles' => '商户角色', 'profile' => '个人资料', 'security' => '修改密码'];
        if (!is_string($page) || !isset($titles[$page]) || ($page !== 'security' && !Team::canViewPage($access['context'], $page))) {
            abort(403, '当前角色无权访问此页面。');
        }
        return view('team/index', [
            'title' => $titles[$page],
            'panelUrl' => '/team.php?p=' . $page . '&embed=1',
        ])->header(['Cache-Control' => 'no-store']);
    }

    private function access(): array
    {
        if (!$this->request->cookie(MerchantSession::COOKIE)) {
            $this->redirect('/team.php?p=login');
        }
        MerchantSession::start();
        try {
            $access = MerchantSession::access(new Team(Database::connect()));
            if (!$access) {
                MerchantSession::clear();
                $this->redirect('/team.php?p=login');
            }
            return $access;
        } finally {
            session_write_close();
        }
    }

    private function merchantMenus(array $context): array
    {
        $teamNode = 'fizzpay/team/index';
        $accountNode = 'fizzpay/account/index';
        $tradeNode = 'fizzpay/trade/index';
        $treasuryNode = 'fizzpay/treasury/index';
        $developerNode = 'fizzpay/developer/index';
        $disputeNode = 'fizzpay/dispute/index';
        $merchantUserNode = 'fizzpay/merchant_user/index';
        $ledgerNode = 'fizzpay/ledger/index';
        $nodes = [$teamNode, $accountNode, $tradeNode, $treasuryNode, $developerNode, $disputeNode, $merchantUserNode, $ledgerNode];
        // Use the framework tree builder with only merchant launch nodes enabled for this lookup.
        $check = AdminService::registerCheckCallable(static fn (string $name): bool => in_array($name, $nodes, true));
        try {
            $menus = MenuService::getTree();
        } finally {
            AdminService::removeCheckCallable($check);
        }
        $visible = static function (array $items) use (&$visible, $nodes, $teamNode, $accountNode, $tradeNode, $treasuryNode, $developerNode, $disputeNode, $merchantUserNode, $ledgerNode, $context): array {
            $result = [];
            foreach ($items as $item) {
                if (!empty($item['sub'])) {
                    $item['sub'] = $visible($item['sub']);
                    if ($item['sub']) {
                        $result[] = $item;
                    }
                } elseif (in_array($item['node'], $nodes, true)) {
                    parse_str($item['params'], $params);
                    $page = $params['page'] ?? '';
                    if (!is_string($page)) {
                        continue;
                    }
                    $canView = match ($item['node']) {
                        $teamNode => Team::canViewPage($context, $page),
                        $accountNode => Account::canView($context, $page),
                        $tradeNode => isset(Trade::PAGES[$page]) && in_array($page === 'refunds' ? 'payin' : $page, $context['rights'], true),
                        $treasuryNode => Treasury::canView($context, $page),
                        $developerNode => Developer::canView($context, $page),
                        $disputeNode => (bool) array_intersect(['dispute','accept_dispute'], $context['rights']),
                        $merchantUserNode => in_array('merchant_users', $context['rights'], true) || in_array('payin', $context['rights'], true),
                        $ledgerNode => in_array('balance', $context['rights'], true),
                    };
                    if ($canView) {
                        $item['url'] = $item['node'] === $teamNode ? MerchantSession::consoleUrl($page)
                            : (in_array($item['node'], [$merchantUserNode, $ledgerNode], true)
                                ? MerchantSession::consoleUrl() . '#/' . $item['node'] . '.html?' . http_build_query(['merchant' => '1', 'panel' => '1'])
                                : MerchantSession::consoleUrl() . '#/' . $item['node'] . '.html?' . http_build_query(['page' => $page, 'merchant' => '1', 'panel' => '1']));
                        $result[] = $item;
                    }
                }
            }
            return $result;
        };
        return $visible($menus);
    }
}
