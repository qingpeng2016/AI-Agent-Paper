<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DomainException;
use think\Request;

final class TradeScreen
{
    public static function data(Trades $trades, Request $request, string $direction, ?int $shop, int $actor, bool $canDisclose, string $csrf, bool $operations): array
    {
        $filters = $request->only(['q', 'state', 'currency', 'method', 'channel', 'amount', 'period', 'number'], 'get');
        $trade = trim((string) $request->get('trade', ''));
        $order = $trade !== '' ? $trades->detail($direction, $shop, $trade) : [];
        if ($trade !== '' && !$order) {
            abort(404, '未找到该订单');
        }
        $party = $error = '';
        $listing = ['rows' => [], 'total' => 0, 'page' => 1];
        $refunds = [];
        if ($request->isPost()) {
            if (!$order || !$canDisclose) abort(403, '无权读取此项资料');
            $token = $request->post('csrf');
            if (!is_string($token) || $csrf === '' || !hash_equals($csrf, $token)) abort(403, '页面已过期');
            $party = $trades->disclose($order, $actor);
            if ($party === '') $error = '读取资料失败，当前订单暂无可显示的资料。';
        }
        if ($direction === 'refunds') {
            if ($trade !== '') {
                abort(404, '未找到该退款单');
            }
            try {
                $listing = $trades->refundListing($shop, $filters);
            } catch (DomainException $exception) {
                $error = $exception->getMessage();
            }
        } elseif (!$order) {
            try {
                $listing = $trades->listing($direction, $shop, $filters);
            } catch (DomainException $exception) {
                $error = $exception->getMessage();
            }
        }
        $events = $order ? $trades->events((int) $order['id']) : [];
        $attempts = $operations && $order ? $trades->attempts((int) $order['id']) : [];
        if ($order && $direction === 'payin') {
            $refunds = $trades->refundsForOrder((int) $order['id']);
        }
        return compact('direction', 'shop', 'filters', 'order', 'party', 'error', 'listing', 'events', 'attempts', 'refunds', 'canDisclose', 'csrf', 'operations');
    }
}
