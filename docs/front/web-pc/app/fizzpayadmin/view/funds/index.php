<?php
use app\fizzpay\service\Money;

require dirname(__DIR__, 3) . '/fizzpay/view/status-badge.php';
$statusLabels = ['PENDING' => '待到账', 'REVIEW' => '待核对', 'POSTED' => '已入账', 'CANCELLED' => '已取消'];
?>
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
<section><h2>预存款核对</h2>
    <form class="ops-filters" method="get"><input type="hidden" name="panel" value="1"><label>充值申请 ID<input type="number" min="1" name="deposit" value="<?= $id ?: '' ?>" required></label><button>查找申请</button></form>
    <?php if ($deposit): ?>
        <dl><dt>商户</dt><dd><?= $escape($deposit['shop_name']) ?></dd>
            <dt>申请金额</dt><dd><?= $escape(Money::display((int) $deposit['amount'], $deposit['currency'])) ?></dd>
            <dt>状态</dt><dd><?= status_badge_code($deposit['status'], $statusLabels) ?></dd>
            <dt>商户转账参考号</dt><dd><?= $escape($deposit['reference']) ?></dd>
            <?php $instruction = json_decode($deposit['instruction'], true); ?>
            <dt>申请时收款账户</dt><dd><?= $escape(($instruction['bank'] ?? '') . ' · ' . ($instruction['holder'] ?? '') . ' · ' . ($instruction['account_number'] ?? '')) ?></dd>
            <?php if ($deposit['received'] !== null): ?><dt>实际到账</dt><dd><?= $escape(Money::display((int) $deposit['received'], $deposit['currency'])) ?></dd><dt>银行流水号</dt><dd><?= $escape($deposit['bank_reference']) ?></dd><dt>证据编号</dt><dd><?= $escape($deposit['evidence']) ?></dd><?php endif ?>
        </dl>
        <?php if ($deposit['status'] !== 'POSTED'): ?><form method="post" class="ops-filters" action="<?= $escape($url(['deposit' => $id])) ?>">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <label>实收金额<input name="received" inputmode="decimal" required value="<?= $escape($_POST['received'] ?? '') ?>"></label>
            <label>银行流水号<input name="bank_reference" maxlength="80" required value="<?= $escape($_POST['bank_reference'] ?? $deposit['bank_reference']) ?>"></label>
            <label>证据编号<input name="evidence" maxlength="120" required value="<?= $escape($_POST['evidence'] ?? $deposit['evidence']) ?>"></label>
            <button name="action" value="confirm">确认到账并入账</button><button class="button-secondary" name="action" value="review">标记金额不符</button>
        </form><?php endif ?>
    <?php endif ?>
</section>
<section><h2>近期充值申请</h2><table class="team-table"><thead><tr><th>申请 ID</th><th>商户</th><th>转账参考号</th><th>申请金额</th><th>状态</th><th class="col-actions">操作</th></tr></thead><tbody>
    <?php if (!$recent): ?><tr><td colspan="6" class="muted">暂无申请</td></tr><?php endif ?>
    <?php foreach ($recent as $item): ?><tr><td><?= (int) $item['id'] ?></td><td><?= $escape($item['name']) ?></td><td><?= $escape($item['reference']) ?></td><td><?= $escape(Money::display((int) $item['amount'], $item['currency'])) ?></td><td><?= status_badge_code($item['status'], $statusLabels) ?></td><td class="col-actions"><div class="table-actions"><a class="button-secondary" href="<?= $escape($url(['deposit' => $item['id']])) ?>">核对</a></div></td></tr><?php endforeach ?>
</tbody></table></section>
<?php if ($canManageBanks): ?>
<section><h2>平台收款账户</h2><p class="muted">新申请使用当前收款指引，既有申请保留提交时的账户。</p>
    <?php foreach (Money::SYMBOLS as $currency => $symbol): $bank = $banks[$currency] ?? []; ?>
    <form class="ops-filters" method="post" action="<?= $escape($url()) ?>">
        <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><input type="hidden" name="currency" value="<?= $escape($currency) ?>">
        <strong><?= $escape($currency) ?> · </strong><?= status_badge_bool((bool) $bank) ?>
        <?php foreach (['bank' => ['银行', 120], 'holder' => ['户名', 120], 'bank_code' => ['银行代码', 50], 'account_number' => ['收款账号', 80]] as $field => [$label, $limit]): ?>
        <label><?= $escape($label) ?><input name="<?= $escape($field) ?>" maxlength="<?= $limit ?>" value="<?= $escape($bank[$field] ?? '') ?>" required></label>
        <?php endforeach ?>
        <button name="action" value="save_bank">保存并启用</button>
        <?php if ($bank): ?><button class="button-secondary" name="action" value="disable_bank" formnovalidate>停用</button><?php endif ?>
    </form>
    <?php endforeach ?>
</section>
<?php endif ?>
