<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;
use app\fizzpay\service\TradePayinCreate;
use app\fizzpay\service\Treasury as Service;
use DomainException;

class Treasury extends MerchantPage
{
    public const PAGES = ['funds' => '余额充提'];

    public static function canView(array $context, string $page): bool
    {
        if ($page !== 'funds') {
            return false;
        }
        $rights = $context['rights'];

        return in_array('deposit', $rights, true) || in_array('withdraw', $rights, true) || in_array('bank', $rights, true);
    }

    /**
     * 商户提现账户与余额充提
     * @menu true
     */
    public function index()
    {
        $page = $this->request->get('page', 'funds');
        if ($page === 'reserve') {
            $scope = $this->request->get('merchant') === '1' ? ['merchant' => '1'] : [];
            if ($this->request->get('shop')) {
                $scope = ['shop' => $this->request->get('shop')];
            }
            $this->redirect('/fizzpay/treasury/index.html?' . http_build_query(['panel' => '1', 'page' => 'funds'] + $scope), 302);
        }
        if ($page === 'withdraw' || $page === 'deposit' || $page === 'bank') {
            $legacyTab = $page === 'deposit' ? 'deposit' : 'withdraw';
            $scope = $this->request->get('merchant') === '1' ? ['merchant' => '1'] : [];
            if ($this->request->get('shop')) {
                $scope = ['shop' => $this->request->get('shop')];
            }
            $extra = [];
            if ($page === 'bank') {
                foreach (['edit', 'add_bank', 'view_bank'] as $key) {
                    if ($this->request->get($key) !== null && $this->request->get($key) !== '') {
                        $extra[$key] = $this->request->get($key);
                    }
                }
            }
            $target = '/fizzpay/treasury/index.html?' . http_build_query([
                'panel' => '1',
                'page' => 'funds',
                'tab' => $legacyTab,
            ] + $extra + $scope);
            if ($this->request->get('panel') !== '1') {
                return $this->frame(self::PAGES['funds'], $target);
            }
            $this->redirect($target, 302);
        }
        if (!is_string($page) || !isset(self::PAGES[$page])) {
            abort(404);
        }
        $team = new Team(Database::connect());
        $access = $this->merchantScope($team);
        $context = $access['context'];
        if (!self::canView($context, $page)) {
            abort(403, '当前角色无权访问此页面。');
        }
        $shop = (int) $context['shop_id'];
        $shopName = $context['shop'];
        $title = self::PAGES[$page];
        $platform = $access['platform'];
        $scope = $platform ? ['shop' => $shop] : ['merchant' => '1'];
        $rights = $context['rights'];
        $canDeposit = in_array('deposit', $rights, true);
        $canWithdraw = in_array('withdraw', $rights, true);
        $canManageBank = in_array('bank', $rights, true);
        $fundsTab = (string) $this->request->get('tab', '');
        if ($page === 'funds') {
            if (!in_array($fundsTab, ['deposit', 'withdraw'], true)) {
                $fundsTab = $canDeposit ? 'deposit' : ($canWithdraw || $canManageBank ? 'withdraw' : 'deposit');
            }
            if ($fundsTab === 'deposit' && !$canDeposit) {
                abort(403, '当前角色无权充值。');
            }
            if ($fundsTab === 'withdraw' && !$canWithdraw && !$canManageBank) {
                abort(403, '当前角色无权提现。');
            }
        }
        $url = static function (array $data = []) use ($page, $scope, $fundsTab): string {
            $base = ['panel' => '1', 'page' => $page] + $scope;
            if ($page === 'funds') {
                $base['tab'] = $fundsTab;
            }

            return '/fizzpay/treasury/index.html?' . http_build_query($data + $base);
        };
        if ($this->request->get('panel') !== '1') {
            return $this->frame($title, $url());
        }
        $service = new Service($team);
        if ($page === 'funds' && $fundsTab === 'withdraw' && $this->request->get('preview') === 'fx') {
            try {
                $sell = Money::currency($this->request->get('sell'));
                $buy = Money::currency($this->request->get('buy'));

                return json($service->fxQuotePreview($shop, $sell, $buy))->header(['Cache-Control' => 'no-store']);
            } catch (DomainException $exception) {
                return json(['error' => $exception->getMessage()])->header(['Cache-Control' => 'no-store']);
            }
        }
        $finance = new Finance($team);
        $csrf = $access['csrf'];
        $currency = 'USD';
        $error = '';
        $notice = $this->request->get('saved') === '1' ? ($fundsTab === 'deposit' ? '充值申请已保存。' : '操作已保存。') : '';
        $quoteToken = (string) $this->request->get('quote', '');
        $verify = $page === 'funds' && $fundsTab === 'withdraw' && !$platform && $this->request->get('verify') === '1';
        $actor = $access['user'];
        $deposits = [];
        $requestKey = bin2hex(random_bytes(16));
        $canPayin = in_array('payin', $rights, true);
        $payinCreateReady = false;
        $payinCreateError = '';
        $payinCreateChannelsJson = '[]';
        $payinCreateRequestKey = bin2hex(random_bytes(16));
        try {
            $currency = Money::currency($this->request->get('currency', 'USD'));
            if ($this->request->isPost()) {
                if ($platform) {
                    abort(403);
                }
                $post = $this->request->post();
                Team::check(is_string($post['csrf'] ?? null) && hash_equals($csrf, $post['csrf']), '页面已过期，请刷新');
                $operation = $post['op'] ?? '';
                if ($page === 'funds' && $fundsTab === 'withdraw' && $operation === 'bank') {
                    Team::check($canManageBank, '无权管理提现账户');
                    $service->saveBank($shop, $actor, $post);
                } elseif ($page === 'funds' && $fundsTab === 'withdraw' && $operation === 'bank_delete') {
                    Team::check($canManageBank, '无权管理提现账户');
                    $service->deleteBank($shop, $actor, (int) ($post['id'] ?? 0));
                } elseif ($page === 'funds' && $fundsTab === 'withdraw' && $operation === 'bank_reseal') {
                    Team::check($canManageBank, '无权管理提现账户');
                    $bankId = (int) ($post['id'] ?? 0);
                    $service->resealBankAccount($shop, $actor, $bankId, $post);
                    $this->redirect($url(['view_bank' => $bankId, 'saved' => '1']), 303);
                } elseif ($page === 'funds' && $fundsTab === 'deposit' && $operation === 'cancel') {
                    Team::check($canDeposit, '无权充值');
                    $finance->cancelDeposit($shop, (int) ($post['id'] ?? 0), (int) $actor['user_id'], (int) $actor['version']);
                } elseif ($page === 'funds' && $fundsTab === 'withdraw' && $operation === 'quote') {
                    Team::check($canWithdraw, '无权提现');
                    $sell = Money::currency($post['sell_currency'] ?? null);
                    $buy = Money::currency($post['buy_currency'] ?? null);
                    $rawAmount = (string) preg_replace('/[,\s]/', '', trim((string) ($post['amount'] ?? '')));
                    Team::check($rawAmount !== '', '请输入提现金额');
                    $token = $service->quoteBuyAmount(
                        $shop,
                        $actor,
                        (int) ($post['account'] ?? 0),
                        $sell,
                        $buy,
                        $rawAmount,
                    );
                    $this->redirect('/fizzpay/treasury/index.html?' . http_build_query([
                        'panel' => '1',
                        'page' => 'funds',
                        'tab' => 'withdraw',
                        'quote' => $token,
                        'verify' => '1',
                    ] + $scope), 303);
                } elseif ($page === 'funds' && $fundsTab === 'withdraw' && $operation === 'withdraw') {
                    Team::check($canWithdraw && $verify && ($post['confirm'] ?? '') === '1', '请核对金额和收款账户后确认');
                    $service->submitWithdrawal($shop, $actor, $quoteToken);
                    $this->redirect('/fizzpay/treasury/index.html?' . http_build_query([
                        'panel' => '1',
                        'page' => 'funds',
                        'tab' => 'withdraw',
                        'quote' => $quoteToken,
                        'verify' => '1',
                        'saved' => '1',
                    ] + $scope), 303);
                } else {
                    abort(400);
                }
                $this->redirect($url(['currency' => $currency, 'saved' => '1']), 303);
            }
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
        }

        if ($page === 'funds' && $canDeposit) {
            $deposits = $finance->deposits($shop);
        }
        if ($page === 'funds' && $fundsTab === 'deposit' && $canPayin && !$platform) {
            $payinPrep = TradePayinCreate::prepare($team, $shop);
            $payinCreateReady = $payinPrep['ready'];
            $payinCreateError = $payinPrep['error'];
            $payinCreateChannelsJson = json_encode(
                $payinPrep['channels'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
            );
        }

        $balances = $finance->balances($shop);
        $balance = $balances[$currency] ?? [];
        $editing = (int) $this->request->get('edit', 0);
        $needsWithdraw = $page === 'funds' && ($fundsTab === 'withdraw' || $quoteToken !== '');
        $accounts = $needsWithdraw ? $service->accounts($shop, true, true) : [];
        $bankAccountsAll = [];
        $bankEdit = [];
        $reopenBankDialog = false;
        $reopenBankAddDialog = false;
        $reopenBankViewDialog = false;
        $bankView = [];
        $bankViewResealed = false;
        if ($page === 'funds' && $fundsTab === 'withdraw' && $canManageBank) {
            $allBankAccounts = $service->accounts($shop, false);
            $bankAccountsAll = array_values(array_filter(
                $allBankAccounts,
                static fn (array $row): bool => ($row['status'] ?? '') !== 'DISABLED',
            ));
            $candidate = array_column($allBankAccounts, null, 'id')[$editing] ?? [];
            $bankEdit = in_array($candidate['status'] ?? '', ['REJECTED', 'DISABLED'], true) ? $candidate : [];
            $openAddBank = $this->request->get('add_bank') === '1';
            $viewBankId = (int) $this->request->get('view_bank', 0);
            if ($viewBankId < 1 && $this->request->isPost() && ($_POST['op'] ?? '') === 'bank_reseal') {
                $viewBankId = (int) ($_POST['id'] ?? 0);
            }
            $bankViewResealed = $viewBankId > 0 && $this->request->get('saved') === '1';
            if ($viewBankId > 0) {
                try {
                    $bankView = $service->bankAccountDetail($shop, $viewBankId);
                } catch (DomainException $exception) {
                    if ($error === '') {
                        $error = $exception->getMessage();
                    }
                }
            }
            $reopenBankAddDialog = $bankEdit !== [] || $openAddBank || ($error !== '' && ($_POST['op'] ?? '') === 'bank');
            $reopenBankViewDialog = $bankView !== [] || ($error !== '' && ($_POST['op'] ?? '') === 'bank_reseal');
            $reopenBankDialog = $reopenBankAddDialog || $reopenBankViewDialog;
        }
        $quote = $page === 'funds' && $quoteToken !== '' ? $service->getQuote($shop, $quoteToken) : [];
        if ($quoteToken !== '' && !$quote) {
            abort(404, '未找到本店报价');
        }
        $filters = $this->request->only(['filter_currency', 'state', 'start', 'end'], 'get');
        $withdrawals = $page === 'funds' && $fundsTab === 'withdraw' ? $service->withdrawals($shop, ['currency' => $filters['filter_currency'] ?? ''] + $filters) : [];
        $escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/layout/start.php';
        require dirname(__DIR__) . '/view/treasury/index.php';
        require dirname(__DIR__) . '/view/layout/end.php';

        return response(ob_get_clean())->header(['Cache-Control' => 'no-store', 'X-Frame-Options' => 'SAMEORIGIN']);
    }
}