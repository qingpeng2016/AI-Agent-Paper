<?php
use app\fizzpay\service\Money;
use app\fizzpay\service\Treasury;

$reopenWithdrawQuoteDialog = $error !== '' && ($_POST['op'] ?? '') === 'quote' && empty($verify);
?>
<?php if (!empty($canWithdraw) && !$platform): ?>
<dialog id="withdraw-quote-dialog" class="dialog-wide" aria-labelledby="withdraw-quote-dialog-title"<?= $reopenWithdrawQuoteDialog ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="withdraw-quote-dialog-title" style="margin:0">提现</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <?php if (!$accounts): ?>
        <p class="muted" style="margin:0 0 14px">请先创建提现账号</p>
        <?php if (!empty($canManageBank)): ?>
            <div class="dialog-actions"><button type="button" class="button-secondary" data-close>关闭</button><button type="button" id="withdraw-quote-open-bank" class="button-secondary">去添加提现账号</button></div>
        <?php else: ?>
            <div class="dialog-actions"><button type="button" class="button-secondary" data-close>关闭</button></div>
        <?php endif ?>
    <?php else:
        $selectedAccount = (int) ($_POST['account'] ?? $quote['account_id'] ?? 0);
        if ($selectedAccount === 0) {
            $selectedAccount = (int) ($accounts[0]['id'] ?? 0);
        }
        $accountById = [];
        foreach ($accounts as $bank) {
            $accountById[(int) $bank['id']] = $bank;
        }
        $selectedSell = (string) ($_POST['sell_currency'] ?? $quote['sell_currency'] ?? '');
        if ($selectedSell === '' || !isset($balances[$selectedSell])) {
            $selectedSell = '';
            foreach ($balances as $code => $row) {
                if ((int) ($row['available'] ?? 0) > 0) {
                    $selectedSell = (string) $code;
                    break;
                }
            }
            if ($selectedSell === '') {
                $selectedSell = (string) (array_key_first($balances) ?: 'USDT');
            }
        }
        $selectedBuy = (string) ($_POST['buy_currency'] ?? $quote['buy_currency'] ?? ($accountById[$selectedAccount]['currency'] ?? ''));
        if ($selectedBuy === '' || !isset(Money::SYMBOLS[$selectedBuy])) {
            $selectedBuy = (string) ($accountById[$selectedAccount]['currency'] ?? 'USDT');
        }
        $fxPreview = ['rate_label' => '—', 'net_label' => '—'];
        try {
            $fxPreview = $service->fxQuotePreview($shop, $selectedSell, $selectedBuy);
        } catch (DomainException $exception) {
            $fxPreview['net_label'] = $exception->getMessage();
        }
        $postedAmount = (string) ($_POST['amount'] ?? '');
        ?>
        <p id="withdraw-quote-error" class="error" role="alert"<?= ($error !== '' && ($_POST['op'] ?? '') === 'quote') ? '' : ' hidden' ?>><?= $error !== '' && ($_POST['op'] ?? '') === 'quote' ? $escape($error) : '' ?></p>
        <form method="post" class="stack-form stack-form-grid-2" action="<?= $escape($url()) ?>" data-withdraw-quote-form>
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="op" value="quote">
            <label class="span-full">收款账户<select name="account" required><?php foreach ($accounts as $bank):
                $accountNo = (string) (($bank['account'] ?? '') !== '' ? $bank['account'] : $bank['tail']);
                $ccyLabel = (string) $bank['currency'];
                if ($service->isOnchainAccount($bank)) {
                    $ccyLabel .= ' * ' . Treasury::onchainDisplayName($service->onchainNetworkKey($bank));
                }
                $accountLabel = $bank['holder'] . ' · ' . $ccyLabel . ' · ' . $accountNo;
                ?><option value="<?= (int) $bank['id'] ?>" data-currency="<?= $escape($bank['currency']) ?>" title="<?= $escape($accountLabel) ?>" <?= $selectedAccount === (int) $bank['id'] ? 'selected' : '' ?>><?= $escape($accountLabel) ?></option><?php endforeach ?></select></label>
            <label>扣款币种<select name="sell_currency"><?php foreach ($balances as $code => $row): ?><option value="<?= $escape($code) ?>" <?= $selectedSell === $code ? 'selected' : '' ?>><?= $escape($code . ' · 可用 ' . Money::formatMajor((int) $row['available'], $code)) ?></option><?php endforeach ?></select></label>
            <label>提现币种<select name="buy_currency" required><?php foreach (Money::SYMBOLS as $code => $_symbol): ?><option value="<?= $escape($code) ?>" <?= $selectedBuy === $code ? 'selected' : '' ?>><?= $escape($code) ?></option><?php endforeach ?></select></label>
            <p class="withdraw-quote-rate span-full"><span class="muted">汇率</span> <span id="withdraw-quote-rate-text"><?= $escape($fxPreview['rate_label']) ?></span></p>
            <p class="withdraw-quote-net span-full"><span class="muted">预计可兑换</span> <span id="withdraw-quote-net-text"><?= $escape($fxPreview['net_label']) ?></span></p>
            <label class="span-full">提现金额<input name="amount" inputmode="decimal" autocomplete="off" required placeholder="不超过可兑换数量" value="<?= $escape($postedAmount) ?>"></label>
            <div class="dialog-actions span-full">
                <button type="submit">确认</button>
            </div>
        </form>
    <?php endif ?>
</dialog>
<script>
(() => {
    const link = document.getElementById('withdraw-quote-open-bank');
    if (!link) return;
    link.addEventListener('click', () => {
        document.getElementById('withdraw-quote-dialog')?.close();
        document.getElementById('bank-account-dialog')?.showModal();
    });
})();
</script>
<?php endif ?>
<?php if ($quote && !empty($verify)):
    $verifyAccountNo = (string) (($quote['account'] ?? '') !== '' ? $quote['account'] : $quote['tail']);
    $verifyCcy = (string) ($quote['currency'] ?? $quote['buy_currency'] ?? '');
    if ($service->isOnchainAccount($quote)) {
        $verifyCcy .= ' * ' . Treasury::onchainDisplayName($service->onchainNetworkKey($quote));
    }
    $verifyAccountLabel = $quote['holder'] . ' · ' . $verifyCcy . ' · ' . $verifyAccountNo;
    $verifyRateLabel = '1 ' . $quote['sell_currency'] . ' = ' . rtrim(rtrim(number_format((float) $quote['rate'], 8, '.', ''), '0'), '.') . ' ' . $quote['buy_currency'];
    $reopenWithdrawVerify = true;
    ?>
<dialog id="withdraw-verify-dialog" class="dialog-wide" aria-labelledby="withdraw-verify-dialog-title"<?= $reopenWithdrawVerify ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="withdraw-verify-dialog-title" style="margin:0">确认提现</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <?php if ($error !== '' && ($_POST['op'] ?? '') === 'withdraw'): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
    <dl class="withdraw-verify-dl">
        <div><dt>收款账户</dt><dd><?= $escape($verifyAccountLabel) ?></dd></div>
        <div><dt>银行到账</dt><dd><?= $escape($amount($quote['net'], $quote['buy_currency'])) ?></dd></div>
        <div><dt>手续费</dt><dd><?= $escape($amount($quote['fee'], $quote['sell_currency'])) ?></dd></div>
        <div><dt>余额总扣款</dt><dd><?= $escape($amount($quote['gross'], $quote['sell_currency'])) ?></dd></div>
        <div><dt>提现汇率</dt><dd><?= $escape($verifyRateLabel) ?></dd></div>
        <div><dt>有效期 UTC</dt><dd><?= $escape($quote['expires_at']) ?></dd></div>
    </dl>
    <?php if ($quote['reference']): ?>
        <p class="notice">提现 <?= $escape($quote['reference']) ?> · <?= $escape($status[$quote['state']]) ?></p>
        <div class="dialog-actions"><button type="button" class="button-secondary" data-close>关闭</button></div>
    <?php elseif ($quote['expires_at'] <= gmdate('Y-m-d H:i:s')): ?>
        <p class="error">报价已过期，请重新获取。</p>
        <div class="dialog-actions"><button type="button" class="button-secondary" data-close>关闭</button></div>
    <?php else: ?>
        <form method="post" class="stack-form" action="<?= $escape($url(['quote' => $quote['token'], 'verify' => '1'])) ?>" data-withdraw-verify-form>
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="op" value="withdraw">
            <label style="flex-direction:row;align-items:center"><input type="checkbox" name="confirm" value="1" required checked>确认以上金额和收款账户</label>
            <div class="dialog-actions">
                <button type="submit">确认并提交</button>
            </div>
        </form>
    <?php endif ?>
</dialog>
<?php endif ?>
<?php if (!$verify && !empty($canManageBank) && empty($canWithdraw)): ?>
<div class="funds-block">
    <div class="section-heading">
        <h2>提现账号</h2>
        <button type="button" class="button-secondary" data-open="bank-account-dialog">管理提现账号</button>
    </div>
    <p class="muted" style="margin:0">当前角色仅可维护收款账户；提交提现需「余额提现」权限。</p>
</div>
<?php endif ?>
<?php if (!empty($canWithdraw)): ?>
<div class="funds-block">
    <div class="section-heading">
        <h2>提现记录</h2>
        <div class="row-actions">
            <?php if (!$platform): ?>
                <button type="button" data-fizzpay-dialog="withdraw-quote-dialog">提现</button>
                <?php if (!empty($canManageBank)): ?>
                    <button type="button" class="button-secondary" data-open="bank-account-dialog">提现账号</button>
                <?php endif ?>
            <?php endif ?>
        </div>
    </div>
    <form method="get" class="ops-filters"><?php $formScope(); ?><label>到账币种<select name="filter_currency"><option value="">全部币种</option><?php $currencyOptions($filters['filter_currency'] ?? ''); ?></select></label><label>状态<select name="state"><option value="">全部</option><?php foreach (['PROCESSING','SUCCEEDED','FAILED'] as $key): ?><option value="<?= $key ?>" <?= ($filters['state'] ?? '') === $key ? 'selected' : '' ?>><?= $escape($status[$key]) ?></option><?php endforeach ?></select></label><label>开始 UTC<input type="date" name="start" value="<?= $escape($filters['start'] ?? '') ?>"></label><label>结束 UTC<input type="date" name="end" value="<?= $escape($filters['end'] ?? '') ?>"></label><button>查询</button></form>
    <table><thead><tr><th>提现单号</th><th>收款账户</th><th>到账金额</th><th>手续费</th><th>总扣款</th><th>状态</th></tr></thead><tbody>
        <?php if (!$withdrawals): ?><tr><td colspan="6">暂无提现记录</td></tr><?php endif ?>
        <?php foreach ($withdrawals as $row):
            $rowAccountNo = (string) (($row['account'] ?? '') !== '' ? $row['account'] : $row['tail']);
            $rowCcy = (string) ($row['currency'] ?? $row['buy_currency'] ?? '');
            if ($service->isOnchainAccount($row)) {
                $rowCcy .= ' * ' . Treasury::onchainDisplayName($service->onchainNetworkKey($row));
            }
            $rowAccountLabel = $rowCcy . ' · ' . $rowAccountNo;
            ?><tr><td><?= $escape($row['reference']) ?></td><td><?= $escape($rowAccountLabel) ?></td><td><?= $escape($amount($row['net'], $row['buy_currency'])) ?></td><td><?= $escape($amount($row['fee'], $row['sell_currency'])) ?></td><td><?= $escape($amount($row['gross'], $row['sell_currency'])) ?></td><td><?= status_badge_code((string) $row['state'], $status) ?><?php if ($row['result_note']): ?> <span class="muted">· <?= $escape($row['result_note']) ?></span><?php endif ?></td></tr><?php endforeach ?>
    </tbody></table>
</div>
<?php endif ?>