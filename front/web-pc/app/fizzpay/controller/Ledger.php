<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Ledger as LedgerBook;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;

class Ledger extends MerchantPage
{
    /**
     * 商户资金流水
     * @menu true
     */
    public function index()
    {
        $team = new Team(Database::connect());
        $access = $this->merchantScope($team);
        $context = $access['context'];
        if (!in_array('balance', $context['rights'], true)) {
            abort(403, '当前角色无权查看资金流水。');
        }
        $shop = (int) $context['shop_id'];
        $shopName = $context['shop'];
        $title = '资金流水';
        $platform = $access['platform'];
        $scope = $platform ? ['shop' => $shop] : ['merchant' => '1'];
        $url = static fn (array $data = []): string => '/fizzpay/ledger/index.html?' . http_build_query($data + ['panel' => '1'] + $scope);
        if ($this->request->get('panel') !== '1') {
            return $this->frame($title, $url());
        }
        $currency = $this->filterCurrency((string) $this->request->get('currency', ''));
        $component = $this->filterComponent((string) $this->request->get('component', ''));
        $keyword = trim((string) $this->request->get('q', ''));
        $start = $this->filterDate((string) $this->request->get('start', ''));
        $end = $this->filterDate((string) $this->request->get('end', ''));
        $number = max(1, min(10000, (int) $this->request->get('number', 1)));
        $result = (new LedgerBook($team))->listing($shop, $currency, $component, $keyword, $start, $end, $number);
        $operations = false;
        $shopChoices = $access['choices'];
        $formAction = '/fizzpay/ledger/index.html';
        $components = LedgerBook::COMPONENTS;
        $currencies = array_keys(Money::SYMBOLS);
        $escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/layout/start.php';
        require dirname(__DIR__) . '/view/ledger/index.php';
        require dirname(__DIR__) . '/view/layout/end.php';

        return response(ob_get_clean())->header(['Cache-Control' => 'no-store', 'X-Frame-Options' => 'SAMEORIGIN']);
    }

    private function filterCurrency(string $value): string
    {
        return isset(Money::SYMBOLS[$value]) ? $value : '';
    }

    private function filterComponent(string $value): string
    {
        return isset(LedgerBook::COMPONENTS[$value]) ? $value : '';
    }

    private function filterDate(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ? $value : '';
    }
}
