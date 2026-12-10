<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Ledger as LedgerBook;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;

class Ledger extends Page
{
    public const NODE = 'fizzpayadmin/ledger/index';

    /**
     * 全商户资金流水
     * @auth true
     * @menu true
     */
    public function index()
    {
        $this->requireNode(self::NODE);
        $title = '资金流水';
        $shop = max(0, (int) $this->request->get('shop', 0));
        if ($this->request->get('panel') !== '1') {
            return $this->panel($title, self::NODE, ['shop' => $shop]);
        }
        $team = new Team(Database::connect());
        $currency = isset(Money::SYMBOLS[(string) $this->request->get('currency', '')]) ? (string) $this->request->get('currency') : '';
        $componentRaw = (string) $this->request->get('component', '');
        $component = isset(LedgerBook::COMPONENTS[$componentRaw]) ? $componentRaw : '';
        $keyword = trim((string) $this->request->get('q', ''));
        $startRaw = (string) $this->request->get('start', '');
        $endRaw = (string) $this->request->get('end', '');
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $startRaw) ? $startRaw : '';
        $end = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $endRaw) ? $endRaw : '';
        $number = max(1, min(10000, (int) $this->request->get('number', 1)));
        $result = (new LedgerBook($team))->listing($shop, $currency, $component, $keyword, $start, $end, $number);
        $operations = true;
        $shopChoices = array_column($team->rows('SELECT id, CONCAT(name, " · ", code) AS label FROM team_shop ORDER BY id'), 'label', 'id');
        $shopName = '';
        $platform = false;
        $formAction = '/fizzpayadmin/ledger/index.html';
        $components = LedgerBook::COMPONENTS;
        $currencies = array_keys(Money::SYMBOLS);
        $url = static fn (array $data = []): string => '/fizzpayadmin/ledger/index.html?' . http_build_query($data + ['panel' => '1', 'shop' => $shop]);

        return $this->renderShared('ledger/index', compact(
            'title', 'shop', 'shopName', 'shopChoices', 'operations', 'platform', 'url', 'formAction',
            'currency', 'component', 'keyword', 'start', 'end', 'number', 'result', 'components', 'currencies'
        ));
    }
}
