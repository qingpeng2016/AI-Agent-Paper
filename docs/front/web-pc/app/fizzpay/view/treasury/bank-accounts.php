<?php
use app\fizzpay\service\Money;
use app\fizzpay\service\Treasury;

$onchainNetworkKey = static function (array $account): string {
    $bank = strtoupper((string) ($account['bank'] ?? ''));
    if (isset(Treasury::ONCHAIN_NETWORKS[$bank])) {
        return $bank;
    }
    if (($account['currency'] ?? '') === 'BTC' || $bank === 'BITCOIN') {
        return 'BTC';
    }
    return 'TRX';
};
$editOnchain = $bankEdit !== [] && (($bankEdit['rail'] ?? '') === Treasury::ONCHAIN_RAIL || Money::isCrypto((string) ($bankEdit['currency'] ?? '')));
$bankDialogTab = $editOnchain ? 'crypto' : (($bankEdit !== [] || ($_POST['account_kind'] ?? '') === 'fiat') ? 'fiat' : 'crypto');
$bankDialogLock = $bankEdit !== [] ? ($editOnchain ? 'crypto' : 'fiat') : '';
$cryptoNetwork = 'BTC';
if ($editOnchain) {
    $cryptoNetwork = $onchainNetworkKey($bankEdit);
} elseif (($_POST['account_kind'] ?? '') === 'crypto' && is_string($_POST['network'] ?? null)) {
    $postedNetwork = strtoupper($_POST['network']);
    if (isset(Treasury::ONCHAIN_NETWORKS[$postedNetwork])) {
        $cryptoNetwork = $postedNetwork;
    }
}
$cryptoCurrencies = Treasury::onchainCurrencies($cryptoNetwork);
$cryptoCurrency = $cryptoCurrencies[0] ?? 'BTC';
if ($editOnchain && in_array($bankEdit['currency'] ?? '', $cryptoCurrencies, true)) {
    $cryptoCurrency = (string) $bankEdit['currency'];
} elseif (($_POST['account_kind'] ?? '') === 'crypto' && is_string($_POST['currency'] ?? null) && in_array($_POST['currency'], $cryptoCurrencies, true)) {
    $cryptoCurrency = $_POST['currency'];
}
$cryptoNetworksJson = json_encode(Treasury::ONCHAIN_NETWORKS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<dialog id="bank-account-dialog" class="dialog-wide" aria-labelledby="bank-account-dialog-title"<?= !empty($reopenBankDialog) ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="bank-account-dialog-title" style="margin:0">提现账号</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <p class="muted" style="margin:0 0 12px">新增账户提交后须经运营审核通过，方可用于提现。</p>
    <div class="section-heading" style="margin-bottom:8px">
        <span class="muted" style="font-size:14px">已绑定账户</span>
        <button type="button" data-open="bank-account-add-dialog">新增</button>
    </div>
    <div class="funds-block" style="margin-bottom:16px;padding:0;border:none">
        <div class="bank-account-grid" role="table" aria-label="已绑定提现账户">
            <div class="bank-account-grid-row bank-account-grid-head" role="row">
                <div role="columnheader">网络</div>
                <div role="columnheader">轨道</div>
                <div role="columnheader">户名</div>
                <div role="columnheader">尾号</div>
                <div role="columnheader">状态</div>
                <div class="bank-account-grid-actions-head" role="columnheader">操作</div>
            </div>
            <?php if (!$bankAccountsAll): ?><p class="muted" style="margin:12px 0 0">暂无提现账户</p><?php endif ?>
            <?php foreach ($bankAccountsAll as $bank):
                $onchain = ($bank['rail'] ?? '') === Treasury::ONCHAIN_RAIL || Money::isCrypto((string) ($bank['currency'] ?? ''));
                $railLabel = $onchain ? '链上' : (string) $bank['rail'];
                $bankLabel = $onchain
                    ? (Treasury::ONCHAIN_NETWORKS[$onchainNetworkKey($bank)]['label'] ?? $bank['bank'])
                    : $bank['bank'];
                ?>
                <div class="bank-account-grid-row" role="row">
                    <div role="cell"><?= $escape($bankLabel) ?></div>
                    <div role="cell"><?= $escape($railLabel . ' / ' . $bank['currency']) ?></div>
                    <div role="cell"><?= $escape($bank['holder']) ?></div>
                    <div class="bank-account-grid-tail" role="cell"><?= $escape($bank['tail']) ?></div>
                    <div class="bank-account-grid-status" role="cell"><?= status_badge_code($bank['status'], $status) ?><?= $bank['reason'] ? ' <span class="muted">· ' . $escape($bank['reason']) . '</span>' : '' ?></div>
                    <div class="bank-account-grid-actions" role="cell">
                        <a class="button-secondary" href="<?= $escape($url(['view_bank' => (int) $bank['id']])) ?>" data-bank-view-open>查看</a>
                        <?php if (in_array($bank['status'], ['REJECTED', 'DISABLED'], true)): ?>
                            <a class="button-secondary" href="<?= $escape($url(['edit' => (int) $bank['id']])) ?>">修正</a>
                        <?php endif ?>
                        <form method="post" action="<?= $escape($url()) ?>" data-confirm="确认删除该提现账户？删除后不可用于新的提现。">
                            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                            <input type="hidden" name="op" value="bank_delete">
                            <input type="hidden" name="id" value="<?= (int) $bank['id'] ?>">
                            <button type="submit" class="button-danger">删除</button>
                        </form>
                    </div>
                </div>
            <?php endforeach ?>
        </div>
    </div>
</dialog>
<?php if (!empty($bankView)):
    $viewOnchain = !empty($bankView['onchain']);
    $viewRail = $viewOnchain ? '链上' : (string) ($bankView['rail'] ?? '');
    $viewBankName = $viewOnchain ? (string) ($bankView['network_label'] ?? $bankView['bank']) : (string) $bankView['bank'];
    $viewStatus = (string) ($bankView['status'] ?? '');
    ?>
<dialog id="bank-account-view-dialog" class="dialog-wide" aria-labelledby="bank-account-view-dialog-title"<?= !empty($reopenBankViewDialog) ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="bank-account-view-dialog-title" style="margin:0">提现账户详情</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <?php if (!empty($bankView['decrypt_failed'])): ?>
        <p class="muted" style="margin:0 0 12px">部分收款字段因历史加密原因暂无法展示；如需变更请返回列表删除后重新新增。</p>
    <?php endif ?>
    <dl class="bank-account-detail-readonly" style="margin:0">
        <div><dt>账户编号</dt><dd>#<?= (int) $bankView['id'] ?></dd></div>
        <div><dt>审核状态</dt><dd><?= status_badge_code($viewStatus, $status) ?><?= ($bankView['reason'] ?? '') !== '' ? ' <span class="muted">· ' . $escape($bankView['reason']) . '</span>' : '' ?></dd></div>
        <div><dt>类型</dt><dd><?= $escape($viewOnchain ? '链上地址' : '法币银行账户') ?></dd></div>
        <div><dt><?= $viewOnchain ? '网络' : '银行' ?></dt><dd><?= $escape($viewBankName) ?></dd></div>
        <div><dt>轨道 / 币种</dt><dd><?= $escape($viewRail . ' / ' . ($bankView['currency'] ?? '')) ?></dd></div>
        <?php if (!$viewOnchain): ?>
            <div><dt>国家代码</dt><dd><?= $escape($bankView['country'] ?? '') ?></dd></div>
        <?php endif ?>
        <div><dt><?= $viewOnchain ? '钱包别名' : '账户户名' ?></dt><dd><?= $escape($bankView['holder'] ?? '') ?></dd></div>
        <div><dt><?= $viewOnchain ? '钱包地址' : '账户号 / IBAN' ?></dt><dd><?php if (!empty($bankView['decrypt_failed'])): ?><span class="muted">—</span><?php else: ?><code><?= $escape($bankView['account'] ?? '') ?></code><?php endif ?></dd></div>
        <div><dt><?= $viewOnchain ? '网络标识' : '银行识别码' ?></dt><dd><?php if (!empty($bankView['decrypt_failed'])): ?><span class="muted">—</span><?php else: ?><code><?= $escape($bankView['bank_code'] ?? '') ?></code><?php endif ?></dd></div>
        <div><dt>尾号</dt><dd><?= $escape($bankView['tail'] ?? '') ?></dd></div>
        <div><dt>备注 / 证明</dt><dd><?= $escape($bankView['evidence'] ?? '') ?></dd></div>
        <div><dt>创建时间</dt><dd><?= $escape($bankView['created_at'] ?? '') ?> UTC</dd></div>
    </dl>
</dialog>
<?php endif ?>
<dialog id="bank-account-add-dialog" class="dialog-wide" aria-labelledby="bank-account-add-dialog-title"<?= !empty($reopenBankAddDialog) ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="bank-account-add-dialog-title" style="margin:0"><?= $bankEdit !== [] ? '修正并重新送审' : '新增提现账户' ?></h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <p class="muted" style="margin:0 0 14px">提交后进入运营审核，通过后方可出现在提现收款账户列表。</p>
    <nav class="config-tabs" role="tablist" aria-label="提现账户类型" data-bank-account-tabs data-default-tab="<?= $escape($bankDialogTab) ?>"<?= $bankDialogLock !== '' ? ' data-lock-tab="' . $escape($bankDialogLock) . '"' : '' ?>>
        <button type="button" role="tab" data-bank-account-tab="crypto" aria-selected="false">比特币</button>
        <button type="button" role="tab" data-bank-account-tab="fiat" aria-selected="false">法币</button>
    </nav>
    <div class="bank-account-panels">
        <div data-bank-account-tabpanel="crypto" hidden>
            <p class="muted" style="margin:0 0 14px">选择链上网络与到账币种后填写收款地址。</p>
            <form method="post" class="stack-form stack-form-grid-2" id="crypto-bank-form" action="<?= $escape($url()) ?>">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="op" value="bank">
                <input type="hidden" name="account_kind" value="crypto">
                <?php if ($editOnchain): ?><input type="hidden" name="id" value="<?= (int) $bankEdit['id'] ?>"><?php endif ?>
                <label>网络<select name="network" data-crypto-network <?= $editOnchain ? 'disabled' : '' ?>><?php foreach (Treasury::ONCHAIN_NETWORKS as $code => $meta): ?><option value="<?= $escape($code) ?>"<?= $code === $cryptoNetwork ? ' selected' : '' ?>><?= $escape($meta['label']) ?></option><?php endforeach ?></select></label>
                <?php if ($editOnchain): ?><input type="hidden" name="network" value="<?= $escape($cryptoNetwork) ?>"><?php endif ?>
                <label>到账币种<select name="currency" data-crypto-currency><?php foreach ($cryptoCurrencies as $code): ?><option value="<?= $escape($code) ?>"<?= $code === $cryptoCurrency ? ' selected' : '' ?>><?= $escape($code) ?></option><?php endforeach ?></select></label>
                <label class="span-full">钱包别名<input name="holder" maxlength="120" required placeholder="便于识别的名称" value="<?= $escape(($_POST['account_kind'] ?? '') === 'crypto' ? ($_POST['holder'] ?? '') : ($bankEdit['holder'] ?? '')) ?>"></label>
                <label class="span-full">钱包地址<input name="account" maxlength="80" autocomplete="off" required data-crypto-address value="<?= $escape(($_POST['account_kind'] ?? '') === 'crypto' ? ($_POST['account'] ?? '') : '') ?>"></label>
                <label class="span-full">备注<input name="evidence" maxlength="120" required placeholder="补充说明，便于审核" value="<?= $escape(($_POST['account_kind'] ?? '') === 'crypto' ? ($_POST['evidence'] ?? '') : ($bankEdit['evidence'] ?? '')) ?>"></label>
                <div class="dialog-actions span-full">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">提交审核</button>
                </div>
            </form>
        </div>
        <div data-bank-account-tabpanel="fiat" hidden>
            <p class="muted" style="margin:0 0 14px">ACH 填 Routing Number，SEPA 填 IBAN，SWIFT 填银行 BIC。</p>
            <form method="post" class="stack-form stack-form-grid-2" action="<?= $escape($url()) ?>">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="op" value="bank">
                <input type="hidden" name="account_kind" value="fiat">
                <?php if ($bankEdit !== [] && !$editOnchain): ?><input type="hidden" name="id" value="<?= (int) $bankEdit['id'] ?>"><?php endif ?>
                <label>银行轨道<select name="rail"><?php foreach (Treasury::RAILS as $rail): ?><option <?= ($bankEdit['rail'] ?? $_POST['rail'] ?? '') === $rail ? 'selected' : '' ?>><?= $escape($rail) ?></option><?php endforeach ?></select></label>
                <label>币种<select name="currency"><?php $fiatCurrencyOptions((string) ($bankEdit['currency'] ?? $_POST['currency'] ?? 'USD')) ?></select></label>
                <label>国家代码<input name="country" maxlength="2" required value="<?= $escape(($_POST['account_kind'] ?? '') === 'fiat' ? ($_POST['country'] ?? '') : ($bankEdit['country'] ?? '')) ?>"></label>
                <label>银行<input name="bank" maxlength="120" required value="<?= $escape(($_POST['account_kind'] ?? '') === 'fiat' ? ($_POST['bank'] ?? '') : ($bankEdit['bank'] ?? '')) ?>"></label>
                <label>账户户名<input name="holder" maxlength="120" required value="<?= $escape(($_POST['account_kind'] ?? '') === 'fiat' ? ($_POST['holder'] ?? '') : ($bankEdit['holder'] ?? '')) ?>"></label>
                <label>银行证明编号<input name="evidence" maxlength="120" required value="<?= $escape(($_POST['account_kind'] ?? '') === 'fiat' ? ($_POST['evidence'] ?? '') : ($bankEdit['evidence'] ?? '')) ?>"></label>
                <label>账户号或 IBAN<input name="account" maxlength="80" autocomplete="off" required value="<?= $escape(($_POST['account_kind'] ?? '') === 'fiat' ? ($_POST['account'] ?? '') : '') ?>"></label>
                <label>银行识别码<input name="bank_code" maxlength="50" autocomplete="off" required value="<?= $escape(($_POST['account_kind'] ?? '') === 'fiat' ? ($_POST['bank_code'] ?? '') : '') ?>"></label>
                <div class="dialog-actions span-full">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">提交审核</button>
                </div>
            </form>
        </div>
    </div>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('bank-account-add-dialog');
    if (!dialog) return;
    const nav = dialog.querySelector('[data-bank-account-tabs]');
    if (!nav) return;
    const tabs = [...nav.querySelectorAll('[data-bank-account-tab]')];
    const panels = [...dialog.querySelectorAll('[data-bank-account-tabpanel]')];
    const lock = nav.dataset.lockTab || '';
    const activate = (key) => {
        if (lock && key !== lock) return;
        tabs.forEach(tab => {
            const on = tab.dataset.bankAccountTab === key;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.disabled = !!(lock && tab.dataset.bankAccountTab !== lock);
        });
        panels.forEach(panel => { panel.hidden = panel.dataset.bankAccountTabpanel !== key; });
    };
    tabs.forEach(tab => tab.addEventListener('click', () => activate(tab.dataset.bankAccountTab)));
    activate(nav.dataset.defaultTab || 'crypto');
})();
(() => {
    const form = document.getElementById('crypto-bank-form');
    if (!form) return;
    const networks = <?= $cryptoNetworksJson ?>;
    const select = form.querySelector('[data-crypto-network]');
    const currency = form.querySelector('[data-crypto-currency]');
    const address = form.querySelector('[data-crypto-address]');
    const placeholders = { BTC: 'bc1… 或 1… / 3…', TRX: 'T 开头的 Tron 地址', ETH: '0x 开头的 42 位地址', BSC: '0x 开头的 BSC 地址', POLYGON: '0x 开头的 Polygon 地址' };
    const fillCurrencies = () => {
        if (!select || !currency) return;
        const meta = networks[select.value];
        const list = meta?.currencies || [];
        const keep = currency.value;
        currency.replaceChildren(...list.map(code => {
            const opt = document.createElement('option');
            opt.value = code;
            opt.textContent = code;
            return opt;
        }));
        currency.value = list.includes(keep) ? keep : (list[0] || '');
    };
    const sync = () => {
        const meta = networks[select?.value || ''];
        if (!meta) return;
        if (!select?.disabled) fillCurrencies();
        if (address) address.placeholder = placeholders[select?.value || ''] || '';
    };
    select?.addEventListener('change', sync);
    sync();
})();
(() => {
    const list = document.getElementById('bank-account-dialog');
    const add = document.getElementById('bank-account-add-dialog');
    if (!list || !add) return;
    list.querySelectorAll('[data-open="bank-account-add-dialog"]').forEach(btn => {
        btn.addEventListener('click', () => {
            window.setTimeout(() => add.showModal(), 0);
        });
    });
})();
</script>