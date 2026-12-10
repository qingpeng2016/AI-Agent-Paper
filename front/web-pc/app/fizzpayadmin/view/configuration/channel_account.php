<?php
$accountPage = (int) ($account['page'] ?? 1);
$accountStart = (string) ($account['start'] ?? '');
$accountEnd = (string) ($account['end'] ?? '');
$accountUrl = static fn (int $page): string => $url(['tab' => 'account', 'start' => $accountStart, 'end' => $accountEnd, 'page' => $page]);
$dash = static fn (string $value): string => $value !== '' ? $value : '—';
?>
<div data-account-ready="1">
<form class="ops-filters" method="get" action="<?= $escape($url(['tab' => 'account'])) ?>" style="margin-bottom:16px">
    <input type="hidden" name="panel" value="1">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <input type="hidden" name="tab" value="account">
    <label>开始<input type="date" name="start" value="<?= $escape($accountStart) ?>"></label>
    <label>结束<input type="date" name="end" value="<?= $escape($accountEnd) ?>"></label>
    <button>查询</button>
</form>
<?php if ($account['merchantId'] !== ''): ?><p class="muted" style="margin:0 0 12px">Gate 商户号 <?= $escape($account['merchantId']) ?></p><?php endif ?>
<h3 style="margin:0 0 8px;font-size:15px">余额</h3>
<?php if (!$account['balance']['ok']): ?><p class="error" role="alert"><?= $escape($account['balance']['error']) ?></p><?php endif ?>
<div class="table-x-scroll" style="margin-bottom:20px">
    <table class="team-table"><thead><tr><th>币种</th><th class="num">可用</th><th class="num">冻结</th><th class="num">合计</th></tr></thead><tbody>
    <?php if (!$account['balance']['rows']): ?><tr><td colspan="4" class="muted"><?= $account['balance']['ok'] ? '暂无余额' : '余额未取到' ?></td></tr><?php endif ?>
    <?php foreach ($account['balance']['rows'] as $row): ?>
        <tr>
            <td><?= $escape($row['currency']) ?></td>
            <td class="num"><?= $escape($row['available']) ?></td>
            <td class="num"><?= $escape($row['frozen']) ?></td>
            <td class="num"><?= $escape($row['total']) ?></td>
        </tr>
    <?php endforeach ?>
    </tbody></table>
</div>
<nav class="config-tabs" role="tablist" aria-label="账户明细" data-account-lists>
    <button type="button" role="tab" data-account-list="ledger" aria-selected="true">资金流水</button>
    <button type="button" role="tab" data-account-list="orders" aria-selected="false">收款订单</button>
    <button type="button" role="tab" data-account-list="refunds" aria-selected="false">退款</button>
    <button type="button" role="tab" data-account-list="withdrawals" aria-selected="false">提现</button>
</nav>
<?php
$lists = $account['lists'];
$listMeta = [
    'ledger' => '资金流水',
    'orders' => '收款订单',
    'refunds' => '退款流水（财务类型 refund_fi）',
    'withdrawals' => '提现记录',
];
?>
<?php foreach ($listMeta as $key => $label): $list = $lists[$key]; ?>
<div data-account-table="<?= $escape($key) ?>"<?= $key === 'ledger' ? '' : ' hidden' ?>>
    <p class="muted" style="margin:12px 0 8px"><?= $escape($label) ?><?= $list['total'] !== '' ? ' · 共 ' . $escape($list['total']) . ' 条' : '' ?></p>
    <?php if (!$list['ok']): ?><p class="error" role="alert"><?= $escape($list['error']) ?></p><?php endif ?>
    <div class="table-x-scroll">
    <table class="team-table"><thead><tr>
        <?php if ($key === 'orders'): ?>
            <th>时间 UTC</th><th>商户订单号</th><th>Gate 订单号</th><th>状态</th><th class="num">订单金额</th><th class="num">实付</th><th class="num">结算</th><th>方式</th><th>链</th><th>地址</th><th class="num">已退款</th>
        <?php elseif ($key === 'withdrawals'): ?>
            <th>时间 UTC</th><th>提现单号</th><th>商户单号</th><th>币种</th><th class="num">金额</th><th class="num">手续费</th><th>链</th><th>地址</th><th>状态</th><th>Tx</th>
        <?php elseif ($key === 'refunds'): ?>
            <th>时间 UTC</th><th>类型</th><th class="num">金额</th><th>币种</th><th class="num">余额</th><th>商户订单号</th><th>Gate 订单号</th><th>退款单号</th><th>状态</th>
        <?php else: ?>
            <th>时间 UTC</th><th>类型</th><th class="num">金额</th><th>币种</th><th class="num">余额</th><th>商户订单号</th><th>Gate 订单号</th><th>状态</th><th>付款方</th><th>链</th><th>Hash</th>
        <?php endif ?>
    </tr></thead><tbody>
    <?php if (!$list['rows']): ?><tr><td colspan="11" class="muted"><?= $list['ok'] ? '这段时间没有记录' : '列表未取到' ?></td></tr><?php endif ?>
    <?php foreach ($list['rows'] as $row): ?>
        <tr>
        <?php if ($key === 'orders'): ?>
            <td><?= $escape($row['time']) ?></td>
            <td><?= $escape($dash($row['merchantTradeNo'])) ?></td>
            <td><?= $escape($dash($row['orderId'])) ?></td>
            <td><?= $escape($row['status']) ?></td>
            <td class="num"><?= $escape($dash($row['orderAmount'])) ?> <?= $escape($row['orderCurrency']) ?></td>
            <td class="num"><?= $escape($dash($row['payAmount'])) ?> <?= $escape($row['payCurrency']) ?></td>
            <td class="num"><?= $escape($dash($row['receiveAmount'])) ?></td>
            <td><?= $escape($dash($row['channel'])) ?></td>
            <td><?= $escape($dash($row['chain'])) ?></td>
            <td><?= $escape($dash($row['address'])) ?></td>
            <td class="num"><?= $escape($dash($row['refundAmount'])) ?></td>
        <?php elseif ($key === 'withdrawals'): ?>
            <td><?= $escape($row['time']) ?></td>
            <td><?= $escape($dash($row['id'])) ?></td>
            <td><?= $escape($dash($row['orderId'])) ?></td>
            <td><?= $escape($dash($row['currency'])) ?></td>
            <td class="num"><?= $escape($dash($row['amount'])) ?></td>
            <td class="num"><?= $escape($dash($row['fee'])) ?></td>
            <td><?= $escape($dash($row['chain'])) ?></td>
            <td><?= $escape($dash($row['address'])) ?></td>
            <td><?= $escape($dash($row['status'])) ?></td>
            <td><?= $escape($dash($row['txid'])) ?></td>
        <?php elseif ($key === 'refunds'): ?>
            <td><?= $escape($row['time']) ?></td>
            <td><?= $escape($row['type']) ?></td>
            <td class="num"><?= $escape($dash($row['amount'])) ?></td>
            <td><?= $escape($dash($row['currency'])) ?></td>
            <td class="num"><?= $escape($dash($row['balance'])) ?> <?= $escape($row['balanceCurrency']) ?></td>
            <td><?= $escape($dash($row['merchantTradeNo'])) ?></td>
            <td><?= $escape($dash($row['orderId'])) ?></td>
            <td><?= $escape($dash($row['refundId'])) ?></td>
            <td><?= $escape($dash($row['status'])) ?></td>
        <?php else: ?>
            <td><?= $escape($row['time']) ?></td>
            <td><?= $escape($row['type']) ?></td>
            <td class="num"><?= $escape($dash($row['amount'])) ?></td>
            <td><?= $escape($dash($row['currency'])) ?></td>
            <td class="num"><?= $escape($dash($row['balance'])) ?> <?= $escape($row['balanceCurrency']) ?></td>
            <td><?= $escape($dash($row['merchantTradeNo'])) ?></td>
            <td><?= $escape($dash($row['orderId'])) ?></td>
            <td><?= $escape($dash($row['status'])) ?></td>
            <td><?= $escape($dash($row['payer'])) ?></td>
            <td><?= $escape($dash($row['chain'])) ?></td>
            <td><?= $escape($dash($row['hash'])) ?></td>
        <?php endif ?>
        </tr>
    <?php endforeach ?>
    </tbody></table>
    </div>
</div>
<?php endforeach ?>
<p style="margin-top:12px">
    <?php if ($accountPage > 1): ?><a class="button-secondary" href="<?= $escape($accountUrl($accountPage - 1)) ?>">上一页</a><?php endif ?>
    <span class="muted">第 <?= $accountPage ?> 页</span>
    <a class="button-secondary" href="<?= $escape($accountUrl($accountPage + 1)) ?>">下一页</a>
</p>
</div>
