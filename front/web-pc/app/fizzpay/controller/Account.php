<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Finance;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;
use app\fizzpay\service\Treasury;
use DomainException;

class Account extends MerchantPage
{
    public const PAGES = ['overview' => ['概览', 'dashboard']];

    public static function canView(array $context, string $page): bool
    {
        $rights = $context['rights'];
        return isset(self::PAGES[$page]) && (in_array(self::PAGES[$page][1], $rights, true) || ($page === 'overview' && in_array('balance', $rights, true)));
    }

    /**
     * 商户账户与资金
     * @menu true
     */
    public function index()
    {
        $page = $this->request->get('page', 'overview');
        if ($page === 'deposit') {
            $scope = $this->request->get('merchant') === '1' ? ['merchant' => '1'] : [];
            if ($this->request->get('shop')) {
                $scope = ['shop' => $this->request->get('shop')];
            }
            $target = '/fizzpay/treasury/index.html?' . http_build_query([
                'panel' => '1',
                'page' => 'funds',
                'tab' => 'deposit',
            ] + $scope);
            if ($this->request->get('panel') !== '1') {
                return $this->frame('余额充提', $target);
            }
            $this->redirect($target, 302);
        }
        if ($page === 'analysis') {
            $scope = $this->request->get('merchant') === '1' ? ['merchant' => '1'] : [];
            if ($this->request->get('shop')) {
                $scope = ['shop' => $this->request->get('shop')];
            }
            $target = '/fizzpay/ledger/index.html?' . http_build_query(['panel' => '1'] + $scope);
            if ($this->request->get('panel') !== '1') {
                return $this->frame('资金流水', $target);
            }
            $this->redirect($target, 302);
        }
        if (!is_string($page) || !isset(self::PAGES[$page])) {
            abort(404);
        }
        [$title] = self::PAGES[$page];
        $team = new Team(Database::connect());
        $finance = new Finance($team);
        $treasury = new Treasury($team);
        $access = $this->merchantScope($team);
        $platform = $access['platform'];
        $previewShops = $access['choices'];
        $context = $access['context'];
        if (!self::canView($context, $page)) {
            abort(403, '当前角色无权访问此页面。');
        }
        $shop = (int) $context['shop_id'];
        $shopName = $context['shop'];

        $convertCurrency = 'CNY';
        try {
            $convertCurrency = Money::currency((string) $this->request->get('convert_currency', 'CNY'));
        } catch (DomainException) {
        }
        $url = static function (array $parameters = []) use ($page, $platform, $shop, $convertCurrency): string {
            $scope = $platform ? ['shop' => $shop] : ['merchant' => 1];
            $extra = $page === 'overview' && !isset($parameters['convert_currency'])
                ? ['convert_currency' => $convertCurrency]
                : [];

            return '/fizzpay/account/index.html?' . http_build_query($parameters + ['page' => $page, 'panel' => 1] + $extra + $scope);
        };
        $embedded = $this->request->get('panel') === '1' || $this->request->isAjax();
        if (!$embedded) {
            return $this->frame($title, $url());
        }

        $balances = $finance->balances($shop);
        $currencyParam = $this->request->get('currency');
        if (is_string($currencyParam) && $currencyParam !== '') {
            $currency = Money::currency($currencyParam);
        } else {
            $currency = 'USDT';
        }
        $recent = [];
        $flowChart = ['days' => [], 'labels' => [], 'currencies' => [], 'payin_currencies' => [], 'payout_currencies' => [], 'payin' => [], 'payout' => []];
        $flowDirections = [];
        $recentLists = [];
        $convertedOverview = ['components' => array_fill_keys(array_keys(Finance::COMPONENTS), 0), 'partial' => false];
        $convertedByTarget = [];
        $error = '';
        $notice = '';
        $csrf = $access['csrf'] ?? '';
        try {
            $currency = Money::currency($currency);
            if ($this->request->isPost()) {
                abort(403);
            }
            if ($page === 'overview') {
                foreach (array_keys(Money::SYMBOLS) as $targetCode) {
                    try {
                        $convertedByTarget[$targetCode] = $finance->balancesInCurrency($balances, $targetCode, $treasury);
                    } catch (\Throwable) {
                        $convertedByTarget[$targetCode] = [
                            'components' => array_fill_keys(array_keys(Finance::COMPONENTS), 0),
                            'partial' => true,
                        ];
                    }
                }
                $convertedOverview = $convertedByTarget[$convertCurrency] ?? $convertedOverview;
                $flowChart = $finance->flowChart($shop, 7);
                foreach (['payin', 'payout'] as $direction) {
                    if ($platform || in_array($direction, $context['rights'], true)) {
                        $flowDirections[] = $direction;
                    }
                }
                foreach (['payin' => '最近收款', 'payout' => '最近付款'] as $direction => $heading) {
                    if ($platform || in_array($direction, $context['rights'], true)) {
                        $recentLists[$direction] = [
                            'heading' => $heading,
                            'orders' => $finance->recent($shop, $direction),
                        ];
                    }
                }
            }
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
        }

        ob_start();
        require dirname(__DIR__) . '/view/account/index.php';
        return response(ob_get_clean())->header(['Cache-Control' => 'no-store', 'X-Frame-Options' => 'SAMEORIGIN']);
    }
}