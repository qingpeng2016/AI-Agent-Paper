<?php

declare(strict_types=1);

namespace app\fizzpay\controller;

use app\fizzpay\service\Database;
use app\fizzpay\service\Team;
use app\fizzpay\service\Trades;
use app\fizzpay\service\OrderFee;
use app\fizzpay\service\PortalPayinOrder;
use app\fizzpay\service\TradePayinCreate;
use app\fizzpay\service\TradeScreen;
use DomainException;

class Trade extends MerchantPage
{
    public const PAGES = ['payin' => '收款交易', 'payout' => '付款交易', 'refunds' => '退款记录'];

    /**
     * 商户收付款
     * @menu true
     */
    public function index()
    {
        $direction = $this->request->get('page', 'payin');
        if (!is_string($direction) || !isset(self::PAGES[$direction])) abort(404);
        $team = new Team(Database::connect());
        $access = $this->merchantScope($team);
        $context = $access['context'];
        $tradeRight = $direction === 'refunds' ? 'payin' : $direction;
        if (!in_array($tradeRight, $context['rights'], true)) abort(403, '当前角色无权访问此页面。');
        $title = self::PAGES[$direction];
        $shop = (int) $context['shop_id'];
        $scope = $access['platform'] ? ['shop' => $shop] : ['merchant' => '1'];
        $url = static fn (array $data = []): string => '/fizzpay/trade/index.html?' . http_build_query($data + ['panel' => '1', 'page' => $direction] + $scope);
        if ($this->request->get('panel') !== '1') {
            $trade = $this->request->get('trade');
            return $this->frame($title, $url(is_string($trade) ? ['trade' => $trade] : []));
        }
        if ($this->request->isPost() && $this->request->post('op') === 'create_payin') {
            return $this->createPayinResponse($access, $direction, $shop);
        }
        $canDisclose = !$access['platform'] && in_array($direction === 'payin' ? 'payer' : 'recipient', $context['rights'], true);
        $screen = TradeScreen::data(new Trades($team), $this->request, $direction, $shop, (int) $access['user']['user_id'], $canDisclose, $access['csrf'], false);
        $panelPublicBase = $this->request->scheme() . '://' . $this->request->host();
        if ($direction === 'payin' && !$access['platform'] && !$screen['order']) {
            $screen['listing']['rows'] = (new PortalPayinOrder($team))->hydratePayTokensForListing(
                $shop,
                $screen['listing']['rows'],
                $panelPublicBase,
            );
        }
        $shopChoices = $access['choices'];
        $shopName = $context['shop'];
        $payinCreateReady = false;
        $payinCreateError = '';
        $payinCreateChannelsJson = '[]';
        $payinCreateRequestKey = bin2hex(random_bytes(16));
        if ($direction === 'payin' && !$access['platform'] && !$screen['order']) {
            $payinPrep = TradePayinCreate::prepare($team, $shop);
            $payinCreateReady = $payinPrep['ready'];
            $payinCreateError = $payinPrep['error'];
            $payinCreateChannelsJson = json_encode(
                $payinPrep['channels'],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
            );
        }
        $payinFlashError = '';
        if ($direction === 'payin' && is_string($this->request->get('payin_error'))) {
            $payinFlashError = trim($this->request->get('payin_error'));
        }
        if ($direction !== 'refunds' && !$screen['order'] && $screen['listing']['rows'] !== []) {
            $screen['listing']['rows'] = OrderFee::annotateListingRows($team, $screen['listing']['rows']);
        }
        $orderFee = [];
        if ($screen['order'] && $direction !== 'refunds') {
            $orderFee = OrderFee::resolve($team, $screen['order'], (string) ($screen['order']['extra'] ?? ''));
        }
        extract($screen, EXTR_SKIP);
        $orderFee = $orderFee ?? [];
        $escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require dirname(__DIR__) . '/view/layout/start.php';
        require dirname(__DIR__) . '/view/trades/index.php';
        require dirname(__DIR__) . '/view/layout/end.php';
        return response(ob_get_clean())->header(['Cache-Control' => 'no-store', 'X-Frame-Options' => 'SAMEORIGIN']);
    }

    private function createPayinResponse(array $access, string $direction, int $shop)
    {
        if ($access['platform'] || $direction !== 'payin') {
            abort(403, '无权创建收款单');
        }
        $rights = $access['context']['rights'];
        if (!in_array('payin', $rights, true)) {
            abort(403, '当前角色无权创建收款单');
        }
        $csrf = $access['csrf'];
        $token = $this->request->post('csrf');
        if (!is_string($token) || $csrf === '' || !hash_equals($csrf, $token)) {
            return json(['ok' => false, 'error' => '页面已过期，请刷新后重试'], 403)->header(['Cache-Control' => 'no-store']);
        }
        $url = static fn (array $data = []): string => '/fizzpay/trade/index.html?' . http_build_query(
            $data + ['panel' => '1', 'page' => 'payin', 'merchant' => '1'],
        );
        try {
            $panelBase = $this->request->scheme() . '://' . $this->request->host();
            TradePayinCreate::create(
                new Team(Database::connect()),
                $shop,
                $this->request->post(),
                $panelBase,
            );

            return redirect($url(['payin_created' => '1']));
        } catch (DomainException $exception) {
            return redirect($url(['payin_error' => $exception->getMessage()]));
        }
    }
}
