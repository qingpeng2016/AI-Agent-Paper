<?php

declare(strict_types=1);

namespace app\fizzpay\service;

use DomainException;
use think\Request;

final class ReconciliationScreen
{
    public static function load(Team $team, Request $request, string $page, int $shop, string $csrf): array
    {
        $scope = new Statements($team);
        $billId = (int) $request->get('bill', 0);
        $id = $billId;
        $cycle = (string) $request->get('cycle', 'DAILY');
        $start = (string) $request->get('start', gmdate('Y-m-d', time() - 86400));
        $end = (string) $request->get('end', $start);
        $lookup = trim((string) $request->get('order', ''));
        $currency = '';
        $error = '';
        $statement = $versions = $orders = [];
        try {
            if ($shop && $id) {
                $statement = $scope->open($shop, $id);
                if (!$statement) abort(404, '未找到此商户的账单版本');
            }
            $currency = Money::currency($statement['currency'] ?? $request->get('currency', 'USD'));
            if ($request->isPost()) {
                $token = $request->post('csrf');
                if (!$shop || $page !== 'statement' || !is_string($token) || $csrf === '' || !hash_equals($csrf, $token)) abort(403);
                [$periodStart, $periodEnd] = $scope->normalize(
                    $statement['cycle'] ?? $cycle,
                    $statement['starts'] ?? $start,
                    $statement['ends'] ?? $end,
                );
                $latest = $scope->latestForPeriod($shop, $currency, $statement['cycle'] ?? $cycle, $periodStart, $periodEnd);
                $id = $scope->generate(
                    $shop,
                    $currency,
                    $statement['cycle'] ?? $cycle,
                    $periodStart,
                    $periodEnd,
                    $latest !== null,
                );
                $statement = $scope->open($shop, $id);
            }
            if ($shop && $page === 'statement') {
                $versions = $scope->versions($shop, $currency);
                if (!$statement && $request->get('start') !== null) {
                    [$start, $end] = $scope->normalize($cycle, $start, $end);
                    foreach ($versions as $row) {
                        if ($row['cycle'] === $cycle && $row['starts'] === $start && $row['ends'] === $end) {
                            $statement = $scope->open($shop, (int) $row['id']);
                            break;
                        }
                    }
                }
            }
            if ($statement) {
                $cycle = $statement['cycle'];
                $start = $statement['starts'];
                $end = $statement['ends'];
            }
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
        }
        $detailView = $page === 'statement'
            && $billId > 0
            && $statement
            && (int) $statement['id'] === $billId;

        return compact(
            'currency',
            'cycle',
            'start',
            'end',
            'lookup',
            'statement',
            'versions',
            'orders',
            'error',
            'csrf',
            'shop',
            'page',
            'billId',
            'detailView',
        );
    }

    public static function download(Team $team, array $statement)
    {
        if (!$statement) abort(404, '未找到此账单');
        return response((new Statements($team))->csv($statement))->header([
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="statement-' . (int) $statement['id'] . '-v' . (int) $statement['version'] . '.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
