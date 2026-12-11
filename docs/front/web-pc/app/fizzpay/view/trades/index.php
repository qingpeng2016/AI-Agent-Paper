<?php
use app\fizzpay\service\Money;
use app\fizzpay\service\Trades;

require __DIR__ . '/../status-badge.php';

$get = static fn (string $key, string $default = ''): string => (string) ($filters[$key] ?? $default);
$format = static fn (int|string $amount, string $code): string => Money::display((int) $amount, $code);
$detailUrl = static fn (string $trade): string => $url(['trade' => $trade] + $filters);
$tradeStatusBadge = static fn (string $code): string => status_badge_code(strtoupper(trim($code)), Trades::STATE);
$refundStatusBadge = static fn (string $code): string => status_badge_code(strtolower(trim($code)), Trades::REFUND_STATE);
$payinDetailUrl = static function (string $tradeNo) use ($url, $filters, $direction, $operations, $shop): string {
    if ($direction === 'refunds' && $operations) {
        $query = ['panel' => 1, 'trade' => $tradeNo];
        if ($shop) {
            $query['shop'] = $shop;
        }
        return '/fizzpayadmin/trade/payin.html?' . http_build_query($query);
    }
    return $url(['page' => 'payin', 'trade' => $tradeNo] + array_diff_key($filters, ['number' => true]));
};
$inputs = parse_url($url(), PHP_URL_QUERY);
parse_str($inputs ?: '', $scope);
$showPayoutChannel = $direction === 'payout' && $operations;
$payinLinkStates = ['REQUIRES_CONFIRMATION', 'REQUIRES_ACTION', 'PROCESSING'];
$showPayinLinkColumn = $direction === 'payin' && !$operations;
$payUrlForRow = static function (array $row) use ($payinLinkStates): string {
    $token = trim((string) ($row['pay_token'] ?? ''));
    if ($token === '' || !in_array((string) ($row['state'] ?? ''), $payinLinkStates, true)) {
        return '';
    }

    return '/fizzpay/pay/index.html?token=' . $token;
};
$orderFee = $orderFee ?? [];
$extraFilterKeys = ['state', 'currency', 'amount'];
if ($direction === 'payin' || $operations) {
    $extraFilterKeys[] = 'method';
}
if ($operations) {
    $extraFilterKeys[] = 'channel';
}
?>
<?php if ($direction === 'refunds'): ?>
    <?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
    <form class="ops-filters" method="get">
        <?php foreach ($scope as $key => $value): if ($key === 'shop' && $shopChoices) continue; ?><input type="hidden" name="<?= $escape($key) ?>" value="<?= $escape($value) ?>"><?php endforeach ?>
        <?php if ($shopChoices): ?><label>商户<select name="shop"><?php if ($operations): ?><option value="">全部商户</option><?php endif ?>
            <?php foreach ($shopChoices as $id => $label): ?><option value="<?= (int) $id ?>" <?= $shop === (int) $id ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?>
        </select></label><?php endif ?>
        <label>退款单号 / 收款单号 / 商户订单号<input name="q" value="<?= $escape($get('q')) ?>"></label>
        <label>时间<select name="period"><?php foreach ([7 => '近 7 天', 30 => '近 30 天', 90 => '近 90 天', 0 => '全部时间'] as $number => $label): ?><option value="<?= $number ?>" <?= (int) $get('period', '30') === $number ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label>
        <button>搜索</button>
        <details <?= array_intersect_key(array_filter($filters), array_flip(['state', 'currency'])) ? 'open' : '' ?> style="flex-basis:100%">
            <summary>添加筛选</summary>
            <div class="ops-filters" style="margin:10px 0 0">
                <label>退款状态<select name="state"><option value="">全部状态</option><?php foreach (Trades::REFUND_STATE as $code => $label): ?><option value="<?= $escape($code) ?>" <?= $get('state') === $code ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label>
                <label>币种<select name="currency"><option value="">全部币种</option><?php foreach (Money::SYMBOLS as $code => $symbol): ?><option <?= $get('currency') === $code ? 'selected' : '' ?>><?= $escape($code) ?></option><?php endforeach ?></select></label>
            </div>
        </details>
    </form>
    <section><table class="team-table"><thead><tr><th>退款时间 UTC</th><?php if ($operations): ?><th>商户</th><?php endif ?><th>退款单号</th><th>关联收款单</th><th>商户订单号</th><th>金额</th><th>状态</th><th>原因</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$listing['rows']): ?><tr><td colspan="<?= 8 + (int) $operations ?>" class="muted">暂无退款记录</td></tr><?php endif ?>
        <?php foreach ($listing['rows'] as $row): ?><tr>
            <td><?= $escape($row['created_at']) ?></td>
            <?php if ($operations): ?><td><?= $escape($row['shop_code']) ?></td><?php endif ?>
            <td><code><?= $escape($row['reference']) ?></code></td>
            <td><code><?= $escape($row['trade_no']) ?></code></td>
            <td><?= $escape($row['merchant_reference']) ?></td>
            <td><?= $escape($format($row['amount'], $row['currency'])) ?></td>
            <td><?= $refundStatusBadge((string) $row['state']) ?></td>
            <td><?= $escape($row['reason']) ?></td>
            <td class="col-actions"><div class="table-actions"><a class="button-secondary" href="<?= $escape($payinDetailUrl((string) $row['trade_no'])) ?>">查看</a></div></td>
        </tr><?php endforeach ?>
    </tbody></table>
    <?php
        $paginationTotal = (int) $listing['total'];
        $paginationPage = (int) $listing['page'];
        $paginationPerPage = 25;
        $paginationQuery = array_filter($filters, static fn ($value, string $key): bool => $key !== 'number' && $value !== '' && $value !== null, ARRAY_FILTER_USE_BOTH);
        $paginationUrl = $url;
        require dirname(__DIR__) . '/partial/ops-pagination.php';
    ?></section>
<?php elseif (!$order): ?>
    <?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
    <?php if (!empty($payinFlashError)): ?><p class="error" role="alert"><?= $escape($payinFlashError) ?></p><?php endif ?>
    <?php if ($direction === 'payin' && !$operations && ($scope['payin_created'] ?? '') === '1'): ?>
        <p class="notice" role="status">收款单已创建，请在列表「付款链接」中打开 FizzPay 收银台发给付款人。</p>
    <?php endif ?>
    <div class="trade-list-toolbar<?= $direction === 'payin' && !$operations ? ' trade-list-toolbar--payin' : '' ?>">
    <form class="ops-filters" method="get">
        <?php foreach ($scope as $key => $value): if ($key === 'shop' && $shopChoices) continue; ?><input type="hidden" name="<?= $escape($key) ?>" value="<?= $escape($value) ?>"><?php endforeach ?>
        <?php if ($shopChoices): ?><label>商户<select name="shop"><?php if ($operations): ?><option value="">全部商户</option><?php endif ?>
            <?php foreach ($shopChoices as $id => $label): ?><option value="<?= (int) $id ?>" <?= $shop === (int) $id ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?>
        </select></label><?php endif ?>
        <label>订单号 / 交易号 / 支付参考号<input name="q" value="<?= $escape($get('q')) ?>"></label>
        <label>时间<select name="period"><?php foreach ([7 => '近 7 天', 30 => '近 30 天', 90 => '近 90 天', 0 => '全部时间'] as $number => $label): ?><option value="<?= $number ?>" <?= (int) $get('period', '30') === $number ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label>
        <button>搜索</button>
        <?php if ($direction === 'payin' && !$operations): ?>
        <button type="button" data-open="payin-create-dialog">创建收款</button>
        <?php endif ?>
        <details <?= array_intersect_key(array_filter($filters), array_flip($extraFilterKeys)) ? 'open' : '' ?> style="flex-basis:100%">
            <summary>添加筛选</summary>
            <div class="ops-filters" style="margin:10px 0 0">
                <label>状态<select name="state"><option value="">全部状态</option><?php foreach (Trades::STATE as $code => $label): ?><option value="<?= $escape($code) ?>" <?= $get('state') === $code ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label>
                <label>币种<select name="currency"><option value="">全部币种</option><?php foreach (Money::SYMBOLS as $code => $symbol): ?><option <?= $get('currency') === $code ? 'selected' : '' ?>><?= $escape($code) ?></option><?php endforeach ?></select></label>
                <?php if ($direction === 'payin' || $operations): ?><label><?= $direction === 'payin' ? '支付方式' : '出款通道' ?><input name="method" value="<?= $escape($get('method')) ?>"></label><?php endif ?>
                <?php if ($operations): ?><label>渠道<input name="channel" value="<?= $escape($get('channel')) ?>"></label><?php endif ?>
                <label>金额<input name="amount" inputmode="decimal" value="<?= $escape($get('amount')) ?>"></label>
            </div>
        </details>
    </form>
    </div>
    <section><table class="team-table"><thead><tr><th>创建时间 UTC</th><?php if ($operations): ?><th>商户号</th><?php endif ?><th>商户订单号</th><th>金额</th><th>手续费 / 费率</th><th>状态</th><?php if ($showPayoutChannel): ?><th>出款通道</th><?php endif ?><th><?= $direction === 'payin' ? '平台交易号' : '平台出款号' ?></th><?php if ($showPayinLinkColumn): ?><th>付款链接</th><?php endif ?><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$listing['rows']): ?><tr><td colspan="<?= 8 + (int) $operations + (int) $showPayoutChannel + (int) $showPayinLinkColumn ?>" class="muted">暂无匹配记录</td></tr><?php endif ?>
        <?php foreach ($listing['rows'] as $row):
            $payHref = $showPayinLinkColumn ? $payUrlForRow($row) : '';
            $feeLabel = (string) ($row['fee_label'] ?? $format((int) ($row['fee'] ?? 0), (string) $row['currency']));
            $feeRateLabel = (string) ($row['fee_rate_label'] ?? '—');
        ?><tr><td><?= $escape($row['created_at']) ?></td><?php if ($operations): ?><td><?= $escape($row['shop_code']) ?></td><?php endif ?><td><?= $escape($row['merchant_reference']) ?></td><td><?= $escape($format($row['amount'], $row['currency'])) ?></td><td><?= $escape($feeLabel) ?><?php if ($feeRateLabel !== '' && $feeRateLabel !== '—'): ?><small class="muted" style="display:block;margin-top:2px"><?= $escape($feeRateLabel) ?></small><?php endif ?></td><td><?= $tradeStatusBadge((string) $row['state']) ?></td><?php if ($showPayoutChannel): ?><td><?= $escape($row['method']) ?></td><?php endif ?><td><code><?= $escape($row['trade_no']) ?></code></td><?php if ($showPayinLinkColumn): ?><td><?php if ($payHref !== ''): ?><a href="<?= $escape($payHref) ?>" target="_blank" rel="noopener">打开收银台</a><?php else: ?><span class="muted">—</span><?php endif ?></td><?php endif ?><td class="col-actions"><div class="table-actions"><a class="button-secondary" href="<?= $escape($detailUrl($row['trade_no'])) ?>">查看</a><button type="button" class="button-secondary" data-order-copy="<?= $escape($row['trade_no']) ?>" aria-label="复制交易号">复制</button></div></td></tr><?php endforeach ?>
    </tbody></table>
    <?php
        $paginationTotal = (int) $listing['total'];
        $paginationPage = (int) $listing['page'];
        $paginationPerPage = 25;
        $paginationQuery = array_filter($filters, static fn ($value, string $key): bool => $key !== 'number' && $value !== '' && $value !== null, ARRAY_FILTER_USE_BOTH);
        $paginationUrl = $url;
        require dirname(__DIR__) . '/partial/ops-pagination.php';
    ?></section>
    <script>document.addEventListener('click', async ({target}) => { if (target.dataset.orderCopy && navigator.clipboard) { await navigator.clipboard.writeText(target.dataset.orderCopy); target.textContent = '已复制'; } });</script>
    <?php if ($direction === 'payin' && !$operations): ?>
        <?php
            $payinCreateFormAction = $url();
            $payinCreateHint = '填写信息后创建收款单，创建成功将返回本列表，通过「付款链接」打开 FizzPay 收银台。';
            require dirname(__DIR__) . '/partial/payin-create-dialog.php';
        ?>
    <?php endif ?>
<?php else: ?>
    <p class="detail-back"><a class="button-secondary" href="<?= $escape($url($filters)) ?>">返回列表</a></p>
    <div class="cards">
        <div><section><h2>概要</h2>
            <h3 class="muted" style="margin:0 0 8px;font-size:13px;font-weight:600">商户与平台</h3>
            <dl><dt>商户订单号</dt><dd><?= $escape($order['merchant_reference']) ?></dd>
            <dt>平台交易号</dt><dd><code><?= $escape($order['trade_no']) ?></code></dd>
            <?php if ($operations): ?><dt>商户</dt><dd><?= $escape($order['shop_name']) ?> · <?= $escape($order['shop_code']) ?></dd><?php endif ?>
            <dt>状态</dt><dd><?= $tradeStatusBadge((string) $order['state']) ?></dd>
            <dt>创建时间 UTC</dt><dd><?= $escape($order['created_at']) ?></dd>
            <?php if ($direction === 'payin' && !$operations): ?><dt>支付方式</dt><dd><?= $escape($order['method']) ?></dd><?php endif ?>
            <?php if ($direction === 'payin' && !$operations): ?><dt>客户国家</dt><dd><?= $escape($order['country'] ?? '—') ?></dd><?php endif ?>
            </dl>
            <?php if ($operations): ?>
            <h3 class="muted" style="margin:16px 0 8px;font-size:13px;font-weight:600">平台与上游渠道</h3>
            <dl><dt>渠道</dt><dd><?= $escape($order['channel'] ?? '—') ?></dd>
            <dt>渠道请求号</dt><dd><code><?= $escape($order['channel_request_reference'] ?? '—') ?></code></dd>
            <dt>渠道回执号</dt><dd><code><?= $escape($order['payment_reference'] ?? '—') ?></code></dd>
            <?php if ($direction === 'payin'): ?><dt>支付方式（商户可见）</dt><dd><?= $escape($order['method']) ?></dd><?php else: ?><dt>出款通道</dt><dd><?= $escape($order['method']) ?></dd><?php endif ?>
            </dl>
            <?php endif ?>
        </section>
        <?php if ($operations): ?><section><h2>渠道交互记录</h2>
            <?php if (!$attempts): ?><p class="muted">暂无渠道请求记录</p><?php endif ?>
            <?php foreach ($attempts as $attempt): ?><article><h3>第 <?= (int) $attempt['sequence_no'] ?> 次 · <?= $escape($attempt['channel']) ?></h3>
                <dl><dt>供应商 / 产品</dt><dd><?= $escape($attempt['provider']) ?> / <?= $escape($attempt['product']) ?></dd><dt>本次上送单号</dt><dd><code><?= $escape($attempt['channel_reference']) ?></code></dd><dt>执行状态 / 时间 UTC</dt><dd><?= $escape($attempt['state']) ?> · <?= $escape($attempt['created_at']) ?></dd></dl>
                <details><summary>上游请求与响应</summary><pre><?= $escape($attempt['evidence'] ?? '暂无记录') ?></pre></details>
            </article><?php endforeach ?>
        </section><?php endif ?>
        <section><h2>时间线</h2>
            <?php if (!$events): ?><p class="muted">暂无后续状态记录</p><?php endif ?>
            <?php foreach ($events as $event): ?><dl><dt><?= $escape($event['occurred_at']) ?> UTC</dt><dd><?= $escape($event['label']) ?> <?= $escape($event['note']) ?></dd></dl><?php endforeach ?>
        </section>
        <?php if ($direction === 'payin'): ?><section><h2>退款记录</h2>
            <?php if (!$refunds): ?><p class="muted">该收款单暂无退款</p><?php else: ?>
            <table><thead><tr><th>退款时间 UTC</th><th>退款单号</th><th>金额</th><th>状态</th><th>原因</th><th>上游参考号</th></tr></thead><tbody>
                <?php foreach ($refunds as $refund): ?><tr>
                    <td><?= $escape($refund['created_at']) ?></td>
                    <td><code><?= $escape($refund['reference']) ?></code></td>
                    <td><?= $escape($format($refund['amount'], $order['currency'])) ?></td>
                    <td><?= $refundStatusBadge((string) $refund['state']) ?></td>
                    <td><?= $escape($refund['reason']) ?></td>
                    <td><?= $escape($refund['upstream_reference'] !== '' ? $refund['upstream_reference'] : '—') ?></td>
                </tr><?php endforeach ?>
            </tbody></table>
            <?php endif ?>
        </section><?php endif ?>
        </div>
        <div><section><h2>金额</h2><dl>
            <dt><?= $direction === 'payin' ? '授权金额' : '出款金额' ?></dt><dd><?= $escape($format($order['amount'], $order['currency'])) ?></dd>
            <dt>费率</dt><dd><?= $escape((string) ($orderFee['rateLabel'] ?? '—')) ?></dd>
            <dt>交易手续费</dt><dd><?= $escape((string) ($orderFee['feeDisplay'] ?? $format($order['fee'], $order['currency']))) ?></dd>
            <?php if ($direction === 'payin'): ?>
                <dt>已捕获</dt><dd><?= $escape($format($order['captured'], $order['currency'])) ?></dd>
                <?php if ((int) $order['captured'] > 0): ?>
                    <dt>扣费后金额</dt><dd><?= $escape($format(max(0, (int) $order['captured'] - (int) $order['fee']), $order['currency'])) ?></dd>
                <?php endif ?>
                <dt>已退款</dt><dd><?= $escape($format($order['refunded'], $order['currency'])) ?></dd>
                <dt>争议中</dt><dd><?= $escape($format($order['disputed'], $order['currency'])) ?></dd>
            <?php else: ?>
                <dt>余额总扣款</dt><dd><?= $escape($format((int) $order['amount'] + (int) $order['fee'], $order['currency'])) ?></dd>
            <?php endif ?>
        </dl></section>
        <section><h2><?= $direction === 'payin' ? '付款人' : '收款方' ?></h2>
            <?php if ($party): ?><p><?= $escape($party) ?></p><?php elseif ($order['party_hint']): ?><p><?= $escape($order['party_hint']) ?></p><?php endif ?>
            <?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
            <?php if ($canDisclose): ?><form method="post" action="<?= $escape($detailUrl($order['trade_no'])) ?>"><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><button class="button-secondary">显示<?= $direction === 'payin' ? '付款人' : '收款方' ?></button></form>
            <?php else: ?><p class="muted">当前角色没有明文读取权限。</p><?php endif ?>
        </section>
        </div>
    </div>
<?php endif ?>
