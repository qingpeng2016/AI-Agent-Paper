<?php

declare(strict_types=1);

namespace app\fizzpayadmin\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\MarketRateFeed;
use app\fizzpay\service\Money;
use app\fizzpay\service\Team;

class MarketRate extends Page
{
    public const NODE = 'fizzpayadmin/market_rate/index';

    /**
     * 市场汇率（第三方参考）
     * @auth true
     * @menu true
     */
    public function index()
    {
        $title = '市场汇率';
        $this->requireNode(self::NODE);
        if ($this->request->get('panel') !== '1') {
            return $this->panel($title, self::NODE);
        }
        $team = new Team(Database::connect());
        $feed = new MarketRateFeed($team);
        $displayBase = strtoupper((string) $this->request->param('base', MarketRateFeed::BASE));
        if (!isset(Money::SYMBOLS[$displayBase])) {
            $displayBase = MarketRateFeed::BASE;
        }
        if ($this->request->isPost() && $this->request->post('op') === 'sync') {
            if ($this->request->post('csrf') !== $this->csrf()) {
                abort(403, '请求无效');
            }
            $keepBase = strtoupper((string) $this->request->post('base', $displayBase));
            if (!isset(Money::SYMBOLS[$keepBase])) {
                $keepBase = MarketRateFeed::BASE;
            }
            $result = $feed->sync();
            $q = $result['ok'] ? 'synced=1' : 'sync_error=1';
            $extra = 'base=' . rawurlencode($keepBase);

            return redirect(sysuri(self::NODE, ['panel' => '1']) . '?' . $q . '&' . $extra, 302);
        }
        $notice = match (true) {
            $this->request->get('synced') === '1' => '已手动同步最新市场汇率。',
            $this->request->get('sync_error') === '1' => '同步失败，请查看最近同步记录或稍后重试。',
            default => '',
        };

        return $this->render('market_rate/index', [
            'title' => $title,
            'base' => $displayBase,
            'rows' => $feed->dashboardRows($displayBase),
            'lastSync' => $feed->lastSync(),
            'notice' => $notice,
            'currencyLabels' => Money::currencyLabels(Money::SYMBOLS),
            'baseOptions' => Money::currencyLabels(Money::SYMBOLS),
            'csrf' => $this->csrf(),
        ]);
    }
}