<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Team;
use app\fizzpay\service\OrderFee;
use app\fizzpay\service\Trades;
use app\fizzpay\service\TradeScreen;
use think\admin\service\AdminService;

class Trade extends Page
{
    /**
     * 全局收款交易
     * @auth true
     * @menu true
     */
    public function payin()
    {
        return $this->orders('payin', '收款交易');
    }

    /**
     * 全局付款交易
     * @auth true
     * @menu true
     */
    public function payout()
    {
        return $this->orders('payout', '付款交易');
    }

    /**
     * 全局退款记录
     * @auth true
     * @menu true
     */
    public function refunds()
    {
        return $this->orders('refunds', '退款记录');
    }

    private function orders(string $direction, string $title)
    {
        $node = 'fizzpayadmin/trade/' . $direction;
        $actor = $this->requireNode($node);
        $shop = (int) $this->request->get('shop', 0) ?: null;
        $trade = $this->request->get('trade', '');
        if ($this->request->get('panel') !== '1') {
            return $this->panel($title, $node, ['shop' => $shop, 'trade' => is_string($trade) ? $trade : '']);
        }
        $team = new Team(Database::connect());
        $shopChoices = array_column($team->rows('SELECT id, CONCAT(name, " · ", code) AS label FROM team_shop ORDER BY id'), 'label', 'id');
        $shopName = $shopChoices[$shop] ?? '';
        $url = static fn (array $data = []): string => '/fizzpayadmin/trade/' . $direction . '.html?' . http_build_query($data + ['panel' => '1', 'shop' => $shop]);
        $data = TradeScreen::data(new Trades($team), $this->request, $direction, $shop, $actor, AdminService::isSuper(), $this->csrf(), true);
        if ($direction !== 'refunds' && !$data['order'] && $data['listing']['rows'] !== []) {
            $data['listing']['rows'] = OrderFee::annotateListingRows($team, $data['listing']['rows']);
        }
        $data['orderFee'] = [];
        if ($data['order'] && $direction !== 'refunds') {
            $data['orderFee'] = OrderFee::resolve($team, $data['order'], (string) ($data['order']['extra'] ?? ''));
        }
        return $this->renderShared('trades/index', compact('title', 'shopChoices', 'shopName', 'url') + $data);
    }
}
