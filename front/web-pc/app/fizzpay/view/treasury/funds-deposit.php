<?php
use app\fizzpay\service\PaymentConfiguration;
use app\fizzpay\service\Trades;

$depositStatusLabels = ['PENDING' => '待到账', 'CANCELLED' => '已取消', 'REVIEW' => '待核对', 'POSTED' => '已入账'];
$canPayin = $canPayin ?? false;
?>
<div class="funds-block">
    <div class="section-heading">
        <h2 style="margin:0">充值申请记录</h2>
        <?php if (!$platform && $canPayin): ?>
            <button type="button" data-open="payin-create-dialog">充值</button>
        <?php endif ?>
    </div>
    <?php if (!$platform && $canPayin): ?>
        <p class="muted">与「收款交易 → 创建收款」相同：在后台开立收款单，支付成功后自动入账；新单请在收款交易中查看付款链接。</p>
    <?php elseif (!$platform): ?>
        <p class="muted">历史线下充值申请记录。新建收款请使用「收款交易」中的创建收款（需收款权限）。</p>
    <?php endif ?>
    <table class="team-table"><thead><tr><th>申请 ID</th><th>申请金额</th><th>充值状态</th><th>充值参考号</th><th>付款信息</th><th>实收</th><th>申请时间 UTC</th><th class="col-actions">操作</th></tr></thead><tbody>
    <?php if (!$deposits): ?><tr><td colspan="8" class="muted">暂无充值申请</td></tr><?php endif ?>
    <?php foreach ($deposits as $deposit):
        $payin = is_array($deposit['payin'] ?? null) ? $deposit['payin'] : [];
        $pi = (string) ($payin['id'] ?? $deposit['order']['trade_no'] ?? '');
        $piStatus = (string) ($payin['status'] ?? $deposit['order']['state'] ?? '');
        $paymentInfo = is_array($payin['paymentInfo'] ?? null) ? $payin['paymentInfo'] : [];
        $checkoutUrl = trim((string) ($payin['checkoutUrl'] ?? ''));
        ?>
        <tr>
            <td><?= (int) $deposit['id'] ?></td>
            <td><?= $escape($amount($deposit['amount'], $deposit['currency'])) ?><?php if (!empty($deposit['flow'])): ?><br><span class="muted"><?= $escape(PaymentConfiguration::flowLabel((string) $deposit['flow'])) ?></span><?php endif ?></td>
            <td><?= status_badge_code((string) $deposit['status'], $depositStatusLabels) ?></td>
            <td><?= $escape($deposit['reference']) ?></td>
            <td class="muted" style="font-size:13px;line-height:1.45;max-width:280px">
                <?php if ($pi !== ''): ?><div>单号 <?= $escape($pi) ?></div><div>支付 <?= $escape(Trades::stateLabel($piStatus !== '' ? $piStatus : 'REQUIRES_CONFIRMATION')) ?></div><?php endif ?>
                <?php if ($checkoutUrl !== ''): ?><div><a href="<?= $escape($checkoutUrl) ?>" target="_blank" rel="noopener">打开收银台</a></div><?php endif ?>
                <?php if ($paymentInfo !== []): ?>
                    <?php if (!empty($paymentInfo['chain'])): ?><div>链 <?= $escape((string) $paymentInfo['chain']) ?></div><?php endif ?>
                    <?php if (!empty($paymentInfo['address'])): ?><div>地址 <?= $escape((string) $paymentInfo['address']) ?></div><?php endif ?>
                    <?php if (!empty($paymentInfo['qrContent'])): ?><div>扫码付</div><?php endif ?>
                <?php elseif ($pi === '' && !empty($deposit['instruction_bank'])): ?>
                    <?php $ib = $deposit['instruction_bank']; ?>
                    <div><?= $escape(($ib['bank'] ?? '') . ' · ' . ($ib['account_number'] ?? '')) ?></div>
                    <div>线下转账备注填参考号</div>
                <?php elseif ($pi === ''): ?>—<?php endif ?>
            </td>
            <td><?= $deposit['received'] === null ? '—' : $escape($amount($deposit['received'], $deposit['currency'])) ?></td>
            <td><?= $escape($deposit['created_at']) ?></td>
            <td class="col-actions"><?php if (!$platform && $deposit['status'] === 'PENDING'): ?><div class="table-actions"><form method="post" action="<?= $escape($url()) ?>"><input type="hidden" name="op" value="cancel"><input type="hidden" name="id" value="<?= (int) $deposit['id'] ?>"><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><button class="button-secondary">取消</button></form></div><?php endif ?></td>
        </tr>
    <?php endforeach ?>
    </tbody></table>
</div>
<?php if (!$platform && $canPayin): ?>
    <?php
        $payinCreateFormAction = '/fizzpay/trade/index.html?' . http_build_query(['panel' => '1', 'page' => 'payin', 'merchant' => '1']);
        $payinCreateDialogTitle = '充值';
        $payinCreateSubmitLabel = '充值';
        $payinCreateHint = '填写充值信息并创建收款单，支付成功后余额自动入账；创建完成后请在「收款交易」中打开付款链接。';
        require dirname(__DIR__) . '/partial/payin-create-dialog.php';
    ?>
<?php endif ?>