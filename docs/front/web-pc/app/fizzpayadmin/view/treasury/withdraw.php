<?php
use app\fizzpay\service\Money;

require dirname(__DIR__, 3) . '/fizzpay/view/status-badge.php';

$money = static fn (int|string $n, string $code): string => Money::display((int) $n, $code);
$recordLabels = ['PROCESSING' => '处理中', 'SUCCEEDED' => '已到账', 'FAILED' => '已驳回'];
$accountLabels = ['PENDING'=>'待审核','APPROVED'=>'已通过','REJECTED'=>'已驳回','DISABLED'=>'已停用'];
$tab = in_array($tab ?? '', ['records', 'accounts'], true) ? $tab : 'records';
$filters = $filters ?? [];
$hidden = static function (string $op, int $id = 0, int $reviewShop = 0) use ($escape, $csrf): void {
    echo '<input type="hidden" name="csrf" value="' . $escape($csrf) . '"><input type="hidden" name="op" value="' . $escape($op) . '"><input type="hidden" name="id" value="' . $id . '">';
    if ($reviewShop > 0) {
        echo '<input type="hidden" name="shop_id" value="' . $reviewShop . '">';
    }
};
$tabUrl = static fn (string $name): string => $url(['tab' => $name]);
?>
<section class="funds-shell" aria-label="提现管理">
<nav class="config-tabs funds-shell-tabs" role="tablist" aria-label="提现管理">
    <a href="<?= $escape($tabUrl('records')) ?>" role="tab" aria-selected="<?= $tab === 'records' ? 'true' : 'false' ?>">提现记录</a>
    <a href="<?= $escape($tabUrl('accounts')) ?>" role="tab" aria-selected="<?= $tab === 'accounts' ? 'true' : 'false' ?>">提现账号</a>
</nav>
<div class="funds-shell-toolbar">
<form method="get" class="ops-filters">
    <input type="hidden" name="panel" value="1">
    <input type="hidden" name="tab" value="<?= $escape($tab) ?>">
    <label>商户<select name="shop"><option value="0" <?= $shop === 0 ? 'selected' : '' ?>>全部商户</option><?php foreach ($choices as $id => $name): ?><option value="<?= (int) $id ?>" <?= $shop === (int) $id ? 'selected' : '' ?>><?= $escape($name) ?></option><?php endforeach ?></select></label>
    <?php if ($tab === 'records'): ?>
        <label>状态<select name="state"><option value="">全部</option><?php foreach ($recordLabels as $code => $label): ?><option value="<?= $escape($code) ?>" <?= ($filters['state'] ?? '') === $code ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label>
    <?php endif ?>
    <button>查看</button>
</form>
</div>
<div class="funds-panel">
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>

<?php if ($tab === 'records'): ?>
<div class="funds-block">
    <h2>提现记录</h2>
    <p class="muted">商户提交后资金已冻结。确认到账则结清冻结；驳回则退回可用余额。</p>
    <div class="team-table-wrap">
        <table class="team-table">
            <thead><tr><?php if (!$shop): ?><th class="col-shop">商户</th><?php endif ?><th>提现单号</th><th>收款账户</th><th class="col-money">到账金额</th><th class="col-money">手续费</th><th class="col-money">总扣款</th><th class="col-status">状态</th><th class="col-actions">操作</th></tr></thead>
            <tbody>
            <?php $cols = $shop ? 7 : 8; ?>
            <?php if (!$withdrawals): ?><tr><td colspan="<?= $cols ?>" class="muted">暂无提现</td></tr><?php endif ?>
            <?php foreach ($withdrawals as $row):
                $rowShop = (int) ($row['shop_id'] ?? $shop);
                ?>
                <tr>
                    <?php if (!$shop): ?><td class="col-shop"><?= $escape($row['shop_label'] ?? '') ?></td><?php endif ?>
                    <td><?= $escape($row['reference']) ?></td>
                    <td class="col-payee"><span class="payee-block"><?= $escape(implode("\n", $service->withdrawAccountLines($row))) ?></span></td>
                    <td class="col-money"><?= $escape($money($row['net'], $row['buy_currency'])) ?></td>
                    <td class="col-money"><?= $escape($money($row['fee'], $row['sell_currency'])) ?></td>
                    <td class="col-money"><?= $escape($money($row['gross'], $row['sell_currency'])) ?></td>
                    <td class="col-status"><?= status_badge_code((string) $row['state'], $recordLabels) ?></td>
                    <td class="col-actions col-actions-wide">
                        <?php if ($row['state'] === 'PROCESSING'): ?>
                        <div class="table-actions">
                            <button type="button" class="button-secondary" data-withdraw-edit data-id="<?= (int) $row['id'] ?>" data-shop="<?= $rowShop ?>" data-ref="<?= $escape($row['reference']) ?>" data-buy="<?= $escape($row['buy_currency']) ?>" data-sell="<?= $escape($row['sell_currency']) ?>" data-net="<?= $escape(Money::majorPlain((int) $row['net'], (string) $row['buy_currency'])) ?>" data-fee="<?= $escape(Money::majorPlain((int) $row['fee'], (string) $row['sell_currency'])) ?>" data-gross="<?= $escape(Money::majorPlain((int) $row['gross'], (string) $row['sell_currency'])) ?>">修改</button>
                            <form method="post" class="ops-review-form" action="<?= $escape($url(['tab' => 'records'])) ?>">
                                <?php $hidden('settle', (int) $row['id'], $rowShop); ?>
                                <input type="hidden" name="review_note" value="">
                                <button type="button" data-ops-review-approve>确认到账</button>
                                <button type="button" class="button-secondary" data-ops-review-reject>驳回</button>
                            </form>
                        </div>
                        <?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </div>
</div>
<dialog id="withdraw-amounts-dialog" class="dialog-wide" aria-labelledby="withdraw-amounts-title">
    <div class="section-heading">
        <h2 id="withdraw-amounts-title" style="margin:0">修改提现</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <p class="muted" id="withdraw-amounts-ref"></p>
    <form method="post" class="stack-form" action="<?= $escape($url(['tab' => 'records'])) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
        <input type="hidden" name="op" value="amounts">
        <input type="hidden" name="id" value="">
        <input type="hidden" name="shop_id" value="">
        <label>到账金额 <span data-amount-buy></span><input name="net" inputmode="decimal" required></label>
        <label>手续费 <span data-amount-sell></span><input name="fee" inputmode="decimal" required></label>
        <label>总扣款 <span data-amount-sell></span><input name="gross" inputmode="decimal" required></label>
        <div class="dialog-actions">
            <button type="button" class="button-secondary" data-close>取消</button>
            <button type="submit">保存</button>
        </div>
    </form>
</dialog>
<script>
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-withdraw-edit]');
    if (!button) return;
    event.preventDefault();
    const dialog = document.getElementById('withdraw-amounts-dialog');
    dialog.querySelector('[name="id"]').value = button.dataset.id || '';
    dialog.querySelector('[name="shop_id"]').value = button.dataset.shop || '';
    dialog.querySelector('[name="net"]').value = button.dataset.net || '';
    dialog.querySelector('[name="fee"]').value = button.dataset.fee || '';
    dialog.querySelector('[name="gross"]').value = button.dataset.gross || '';
    dialog.querySelector('[data-amount-buy]').textContent = button.dataset.buy || '';
    dialog.querySelectorAll('[data-amount-sell]').forEach((node) => { node.textContent = button.dataset.sell || ''; });
    const ref = document.getElementById('withdraw-amounts-ref');
    if (ref) ref.textContent = button.dataset.ref || '';
    dialog.showModal();
});
</script>
<?php else: ?>
<div class="funds-block">
    <h2>提现账号</h2>
    <div class="team-table-wrap">
        <table class="team-table">
            <thead><tr><?php if (!$shop): ?><th class="col-shop">商户</th><?php endif ?><th>账户</th><th>轨道 / 币种 / 国家</th><th>银行证明</th><th class="col-status">审核状态</th><th class="col-actions">操作</th></tr></thead>
            <tbody>
            <?php $bankCols = $shop ? 5 : 6; ?>
            <?php if (!$banks): ?><tr><td colspan="<?= $bankCols ?>" class="muted">暂无账户</td></tr><?php endif ?>
            <?php foreach ($banks as $bank): ?><tr>
                <?php if (!$shop): ?><td class="col-shop"><?= $escape($bank['shop_label'] ?? '') ?></td><?php endif ?>
                <td><?= $escape($bank['bank'].' · '.$bank['holder'].' · 尾号 '.$bank['tail']) ?></td>
                <td><?= $escape($bank['rail'].' / '.$bank['currency'].' / '.$bank['country']) ?></td>
                <td><?= $escape($bank['evidence']) ?></td>
                <td class="col-status"><?= status_badge_code($bank['status'], $accountLabels) ?></td>
                <td class="col-actions"><?php if ($bank['status'] === 'PENDING'): ?><div class="table-actions">
                    <form method="post" class="ops-review-form" action="<?= $escape($url(['tab' => 'accounts'])) ?>">
                        <?php $hidden('review_bank', (int) $bank['id'], (int) ($bank['shop_id'] ?? $shop)); ?>
                        <input type="hidden" name="review_note" value="">
                        <button type="button" data-ops-review-approve>通过</button>
                        <button type="button" class="button-secondary" data-ops-review-reject>驳回</button>
                    </form>
                </div><?php endif ?></td>
            </tr><?php endforeach ?>
            </tbody>
        </table>
    </div>
</div>
<?php if ($shop): ?>
<div class="funds-block">
    <h2>法定主体</h2>
    <p class="muted">主体变更后，已审核的提现账户需要重新提交。</p>
    <form method="post" class="ops-filters" action="<?= $escape($url(['tab' => 'accounts'])) ?>"><?php $hidden('legal'); ?>
        <?php foreach (['legal_name'=>'法定名称','registration'=>'登记号','country'=>'注册国家代码','evidence'=>'KYB 证据编号'] as $key => $label): ?><label><?= $escape($label) ?><input name="<?= $escape($key) ?>" value="<?= $escape($_POST[$key] ?? $legal[$key] ?? '') ?>" required></label><?php endforeach ?><button>保存法定主体</button>
    </form>
</div>
<?php endif ?>
<?php endif ?>
</div>
</section>
