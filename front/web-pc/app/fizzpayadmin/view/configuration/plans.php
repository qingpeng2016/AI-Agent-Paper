<?php
use app\fizzpay\service\PaymentConfiguration;

require __DIR__ . '/common.php';
$createDraft = $error !== '' && !$id && (($_POST['op'] ?? '') === 'save');
$createCode = 'plan-' . bin2hex(random_bytes(3));
$listUrl = static fn (): string => $url(['id' => 0]);
$selectedMethods = $id ? $planMethods : array_map('intval', (array) ($post['method_ids'] ?? []));
$planForm = static function (bool $editing) use ($hidden, $value, $escape, $record, $post, $methods, $createCode, $selectedMethods, $url, $id): void {
    $codeDefault = $editing ? $value('code') : $value('code', $createCode);
    $formClass = $editing ? 'ops-filters' : 'ops-filters stack-form';
    $formId = $editing ? ' id="plan-edit-form"' : '';
    echo '<form method="post"' . $formId . ' class="' . $formClass . '" style="margin:0' . ($editing ? ';flex-wrap:wrap' : '') . '">';
    $hidden('save');
    echo '<label>方案代码<input name="code" required value="' . $codeDefault . '"' . ($editing ? ' readonly' : '') . '></label>';
    echo '<label>方案名称<input name="name" required value="' . $value('name') . '"></label>';
    echo '<label>说明<input name="description" value="' . $value('description') . '"></label>';
    echo '<fieldset style="width:100%"><legend>包含支付配置</legend>';
    echo '<p class="muted" style="margin:0 0 12px;width:100%">按业务类型勾选；订阅本方案的商户将开通对应收款或付款能力。</p>';
    foreach (['PAYIN' => '收款方式', 'PAYOUT' => '付款方式'] as $kind => $sectionTitle) {
        $sectionMethods = array_values(array_filter($methods, static fn (array $m): bool => ($m['kind'] ?? '') === $kind));
        echo '<fieldset style="width:100%;margin:0 0 12px"><legend>' . $escape($sectionTitle) . '</legend>';
        echo '<div class="plan-method-picks">';
        if (!$sectionMethods) {
            echo '<p class="muted" style="margin:0">暂无' . ($kind === 'PAYIN' ? '收款' : '付款') . '方式，请先在「支付配置」中配置。</p>';
        }
        foreach ($sectionMethods as $method) {
            $key = (int) $method['id'];
            $checked = in_array($key, $selectedMethods, true) ? ' checked' : '';
            echo '<label class="multi-pick-chip"><input type="checkbox" name="method_ids[]" value="' . $key . '"' . $checked . '><span>' . $escape(PaymentConfiguration::methodDisplayLabel($method)) . '</span></label>';
        }
        echo '</div></fieldset>';
    }
    echo '</fieldset>';
    if ($editing) {
        echo '</form>';
        echo '<div class="plan-form-footer table-toolbar" style="margin:12px 0 0;padding:0;border:none;background:transparent">';
        echo '<div class="table-actions" style="margin:0">';
        echo '<a class="button-secondary" href="' . $escape($url(['file' => 'json'])) . '">导出配置</a>';
        echo '<form method="post" style="display:inline;margin:0">';
        $hidden('delete');
        echo '<button type="submit" class="button-secondary">删除无订阅方案</button></form>';
        echo '</div>';
        echo '<div class="dialog-actions" style="margin:0;width:auto;flex:0 0 auto">';
        echo '<button type="submit" form="plan-edit-form">保存方案</button></div></div>';
        return;
    }
    echo '<div class="dialog-actions" style="width:100%">';
    echo '<button type="button" class="button-secondary" data-close>取消</button>';
    echo '<button>新增</button></div></form>';
};
?>
<?php if ($id): ?>
    <section class="merchant-panel">
        <p class="detail-back"><a href="<?= $escape($listUrl()) ?>">← 返回方案清单</a></p>
        <h2 class="panel-title">编辑商户配置</h2>
        <p class="muted" style="margin:0 0 12px"><code><?= $escape($record['code'] ?? '') ?></code> · 代码创建后不可改</p>
        <?php $planForm(true); ?>
    </section>
    <?php
    $feeFixedInput = static function (int $minor, string $currency): string {
        if ($minor === 0) {
            return '0';
        }
        if ($currency === 'JPY') {
            return (string) $minor;
        }
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    };
    $feeRateLabel = static function (int $bps): string {
        $value = $bps / 100;

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    };
    $allCurrencyCodes = array_keys($currencyOptions);
    $methodCurrencyMeta = [];
    foreach ($methods as $method) {
        $mid = (int) $method['id'];
        if (!in_array($mid, $planMethods, true)) {
            continue;
        }
        $codes = json_decode($method['currencies'] ?? '[]', true) ?: [];
        $methodCurrencyMeta[$mid] = $codes ?: $allCurrencyCodes;
    }
    $feeTemplateMoneyCode = static function (array $fee) use ($methodCurrencyMeta): string {
        if ((string) ($fee['currency'] ?? '') !== '') {
            return (string) $fee['currency'];
        }
        $codes = $methodCurrencyMeta[(int) ($fee['method_id'] ?? 0)] ?? [];

        return $codes[0] ?? 'USD';
    };
    $feeTemplateFixedCell = static function (array $fee) use ($feeTemplateMoneyCode): string {
        $minor = (int) $fee['fixed_minor'];
        if ($minor <= 0) {
            return '0';
        }
        $moneyCode = $feeTemplateMoneyCode($fee);
        $text = \app\fizzpay\service\Money::display($minor, $moneyCode);

        return (string) ($fee['currency'] ?? '') === '' ? $text . '（各币种）' : $text;
    };
    $feeTemplateKeys = [];
    foreach ($templates as $fee) {
        $feeTemplateKeys[$fee['method_id'] . ':' . $fee['currency']] = [
            'id' => (int) $fee['id'],
            'name' => PaymentConfiguration::methodDisplayLabel($fee),
            'rate' => $feeRateLabel((int) $fee['bps']),
            'fixed' => $feeTemplateFixedCell($fee),
            'currency_label' => PaymentConfiguration::feeTemplatePricingLabel((string) $fee['currency']),
        ];
    }
    $feeRatePost = (string) ($post['rate_percent'] ?? '');
    if ($feeRatePost === '' && (($post['op'] ?? '') === 'fee') && ($post['bps'] ?? '') !== '') {
        $feeRatePost = $feeRateLabel((int) $post['bps']);
    }
    $feeEditDraft = $error !== '' && (($_POST['op'] ?? '') === 'fee') && (int) ($post['fee_id'] ?? 0) > 0;
    $feeCreateDraft = $error !== '' && (($_POST['op'] ?? '') === 'fee') && (int) ($post['fee_id'] ?? 0) <= 0;
    $feeMethodId = (int) ($post['method_id'] ?? array_key_first($methodCurrencyMeta) ?? 0);
    $feeAllowedCurrencies = $methodCurrencyMeta[$feeMethodId] ?? $allCurrencyCodes;
    $feePricingCurrency = array_key_exists('currency', $post) ? (string) $post['currency'] : '';
    if ($feePricingCurrency !== '' && !in_array($feePricingCurrency, $feeAllowedCurrencies, true)) {
        $feePricingCurrency = $feeAllowedCurrencies[0] ?? (array_key_first($currencyOptions) ?: 'CNY');
    }
    $subscribeDraft = $error !== '' && (($_POST['op'] ?? '') === 'subscriptions') && (($post['action'] ?? '') === 'subscribe');
    $subscribedCodes = array_column($subscribers ?? [], 'code');
    $pickedMerchants = (array) ($post['merchant_codes'] ?? []);
    if (!$pickedMerchants && is_string($post['merchant_codes'] ?? null)) {
        $pickedMerchants = array_values(array_filter(preg_split('/[\s,，]+/u', trim($post['merchant_codes']))));
    }
    if (!$subscribeDraft) {
        $pickedMerchants = [];
    }
    $subscribeMerchantOptions = array_diff_key(
        $merchantCodeOptions ?? [],
        array_flip(array_merge($subscribedCodes, $merchantsOnOtherPlans ?? []))
    );
    ?>
    <section class="merchant-panel" id="plan-fees">
        <div class="table-toolbar">
            <div>
                <h2 class="panel-title" style="margin:0">费率模板</h2>
                <p class="muted" style="margin:4px 0 0">每种<strong>支付配置 + 计价币种</strong>仅一条；重复新增会提示。计价可选<strong>全部</strong>。可在列表中<strong>编辑</strong>或<strong>删除</strong>。</p>
            </div>
            <button type="button" data-open="plan-fee-create">新增模板</button>
        </div>
        <?php if (($saved ?? '') === 'fee'): ?>
            <p class="notice" role="status" style="margin:0 0 12px">费率模板已保存，并已同步到全部订阅商户。</p>
        <?php elseif (($saved ?? '') === 'fee_deleted'): ?>
            <p class="notice" role="status" style="margin:0 0 12px">费率模板已删除，并已移除订阅商户上由方案同步的对应通用费率。</p>
        <?php endif ?>
        <table class="team-table"><thead><tr><th>支付配置</th><th>计价币种</th><th>比例（0–100）</th><th>固定费</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$templates): ?><tr><td colspan="5" class="muted">暂无费率模板</td></tr><?php endif ?>
        <?php foreach ($templates as $fee): ?>
            <tr>
                <td><?= $escape(PaymentConfiguration::methodDisplayLabel($fee)) ?></td>
                <td><?= $escape(PaymentConfiguration::feeTemplatePricingLabel((string) $fee['currency'])) ?></td>
                <td><?= $escape($feeRateLabel((int) $fee['bps'])) ?></td>
                <td><?= $escape($feeTemplateFixedCell($fee)) ?></td>
                <td class="col-actions"><div class="table-actions">
                    <button type="button" class="button-secondary" data-open="plan-fee-edit" data-fee-edit
                        data-fee-id="<?= (int) $fee['id'] ?>"
                        data-fee-method-id="<?= (int) $fee['method_id'] ?>"
                        data-fee-name="<?= $escape(PaymentConfiguration::methodDisplayLabel($fee)) ?>"
                        data-fee-currency="<?= $escape($fee['currency']) ?>"
                        data-fee-rate="<?= $escape($feeRateLabel((int) $fee['bps'])) ?>"
                        data-fee-fixed="<?= $escape($feeFixedInput((int) $fee['fixed_minor'], $feeTemplateMoneyCode($fee))) ?>">编辑</button>
                    <form method="post" action="<?= $escape($url(['id' => $id])) ?>#plan-fees" data-confirm="确定删除 <?= $escape(PaymentConfiguration::methodDisplayLabel($fee)) ?> · <?= $escape(PaymentConfiguration::feeTemplatePricingLabel((string) $fee['currency'])) ?> 费率模板？订阅商户上由方案同步的对应通用费率（channel_id=0）将一并移除。"><?php $hidden('fee_delete'); ?>
                        <input type="hidden" name="fee_id" value="<?= (int) $fee['id'] ?>">
                        <button type="submit" class="button-secondary">删除</button>
                    </form>
                </div></td>
            </tr>
        <?php endforeach ?>
        </tbody></table>
        <dialog id="plan-fee-create" class="dialog-wide" aria-labelledby="plan-fee-create-title"<?= $feeCreateDraft ? ' data-reopen' : '' ?>>
            <div class="section-heading">
                <h2 id="plan-fee-create-title" style="margin:0">新增费率模板</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <form class="ops-filters stack-form" method="post" style="margin:0" action="<?= $escape($url(['id' => $id])) ?>#plan-fees" id="plan-fee-form">
                <?php $hidden('fee'); ?>
                <?php if ($feeCreateDraft && ($error ?? '') !== ''): ?><p class="error" role="alert" style="margin:0 0 12px;width:100%"><?= $escape($error) ?></p><?php endif ?>
                <label>支付配置<select name="method_id" id="plan-fee-method"><?php $options(array_intersect_key($methodOptions, array_flip($planMethods)), $post['method_id'] ?? ''); ?></select></label>
                <label>计价币种<select name="currency" id="plan-fee-currency"><?php echo '<option value=""' . ($feePricingCurrency === '' ? ' selected' : '') . '>全部（各币种通用）</option>'; $options(array_intersect_key($currencyOptions, array_flip($feeAllowedCurrencies)), $feePricingCurrency); ?></select></label>
                <label>比例（0–100）<p class="muted" style="margin:4px 0">与固定费至少填一项；按百分比，如 2.5 表示 2.5%。</p><input type="number" name="rate_percent" min="0" max="100" step="0.01" value="<?= $escape($feeRatePost) ?>"></label>
                <label>固定金额<input name="fixed" value="<?= $escape($post['fixed'] ?? '') ?>" inputmode="decimal" placeholder="按计价币种"></label>
                <div class="dialog-actions" style="width:100%;align-items:center">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">新增模板</button>
                </div>
            </form>
        </dialog>
        <dialog id="plan-fee-exists" aria-labelledby="plan-fee-exists-title">
            <div class="section-heading">
                <h2 id="plan-fee-exists-title" style="margin:0">模板已存在</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <p id="plan-fee-exists-text" class="muted" style="margin:0 0 16px"></p>
            <div class="dialog-actions">
                <button type="button" data-close>知道了</button>
            </div>
        </dialog>
        <dialog id="plan-fee-edit" aria-labelledby="plan-fee-edit-title"<?= $feeEditDraft ? ' data-reopen' : '' ?>>
            <div class="section-heading">
                <h2 id="plan-fee-edit-title" style="margin:0">编辑费率模板</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <form method="post" class="ops-filters stack-form" style="margin:0" action="<?= $escape($url(['id' => $id])) ?>#plan-fees" id="plan-fee-edit-form">
                <?php $hidden('fee'); ?>
                <?php if ($feeEditDraft && ($error ?? '') !== ''): ?><p class="error" role="alert" style="margin:0 0 12px;width:100%"><?= $escape($error) ?></p><?php endif ?>
                <input type="hidden" name="fee_id" id="plan-fee-id" value="<?= $escape($post['fee_id'] ?? '') ?>">
                <p class="muted" id="plan-fee-edit-meta" style="margin:0"></p>
                <label>计价币种<input id="plan-fee-edit-currency" readonly value=""></label>
                <label>比例（0–100）<p class="muted" style="margin:4px 0">与固定费至少填一项；按百分比，如 2.5 表示 2.5%。</p><input type="number" name="rate_percent" id="plan-fee-edit-rate" min="0" max="100" step="0.01" value="<?= $escape($feeRatePost) ?>"></label>
                <label>固定金额<input name="fixed" id="plan-fee-edit-fixed" inputmode="decimal" value="<?= $escape($post['fixed'] ?? '') ?>"></label>
                <div class="dialog-actions" style="width:100%">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">保存修改</button>
                </div>
            </form>
        </dialog>
        <script>
        (() => {
            const existing = <?= json_encode($feeTemplateKeys, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const currencyLabels = <?= json_encode($currencyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const methodCurrencies = <?= json_encode($methodCurrencyMeta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const allCurrencies = <?= json_encode($allCurrencyCodes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const createForm = document.getElementById('plan-fee-form');
            const existsDialog = document.getElementById('plan-fee-exists');
            const existsText = document.getElementById('plan-fee-exists-text');
            const feeMethod = document.getElementById('plan-fee-method');
            const feeCurrency = document.getElementById('plan-fee-currency');
            const pricingAllValue = '';
            const pricingAllLabel = '全部（各币种通用）';
            const codesForMethod = (methodId) => {
                const list = methodCurrencies[methodId] ?? methodCurrencies[String(methodId)];
                return (list && list.length) ? list : allCurrencies;
            };
            const fillPricingSelect = (select, codes, preferred) => {
                if (!select) return;
                const wantAll = preferred === pricingAllValue;
                const keep = wantAll ? pricingAllValue
                    : (preferred && codes.includes(preferred) ? preferred
                    : (codes.includes(select.value) ? select.value : pricingAllValue));
                select.innerHTML = '';
                const allOpt = document.createElement('option');
                allOpt.value = pricingAllValue;
                allOpt.textContent = pricingAllLabel;
                if (keep === pricingAllValue) allOpt.selected = true;
                select.appendChild(allOpt);
                codes.forEach(code => {
                    const opt = document.createElement('option');
                    opt.value = code;
                    opt.textContent = currencyLabels[code] || code;
                    if (code === keep) opt.selected = true;
                    select.appendChild(opt);
                });
            };
            const syncFeeCurrencies = (keepPricing) => {
                fillPricingSelect(feeCurrency, codesForMethod(feeMethod?.value || ''), keepPricing ?? pricingAllValue);
            };
            feeMethod?.addEventListener('change', () => syncFeeCurrencies(pricingAllValue));
            document.querySelector('[data-open="plan-fee-create"]')?.addEventListener('click', () => syncFeeCurrencies(pricingAllValue));
            const editDialog = document.getElementById('plan-fee-edit');
            if (createForm && existsDialog) {
                createForm.addEventListener('submit', event => {
                    const method = document.getElementById('plan-fee-method')?.value;
                    const currency = document.getElementById('plan-fee-currency')?.value;
                    const row = existing[method + ':' + currency];
                    if (!row) return;
                    event.preventDefault();
                    const curLabel = row.currency_label || (currency === '' ? pricingAllLabel : currency);
                    existsText.textContent = row.name + ' · ' + curLabel + ' 已有模板（当前比例 ' + row.rate + '，固定费 ' + row.fixed + '）。请关闭本提示后在列表中点「编辑」修改。';
                    existsDialog.showModal();
                });
            }
            const fillEdit = (button) => {
                if (!editDialog) return;
                document.getElementById('plan-fee-id').value = button.dataset.feeId || '';
                document.getElementById('plan-fee-edit-meta').textContent = button.dataset.feeName || '';
                const pricing = button.dataset.feeCurrency ?? '';
                const pricingLabel = pricing === '' ? '全部' : pricing;
                document.getElementById('plan-fee-edit-currency').value = pricingLabel + ' · ' + (button.dataset.feeName || '');
                document.getElementById('plan-fee-edit-rate').value = button.dataset.feeRate || '';
                const fixed = button.dataset.feeFixed || '';
                document.getElementById('plan-fee-edit-fixed').value = fixed === '0' ? '' : fixed;
            };
            document.addEventListener('click', event => {
                const trigger = event.target.closest('[data-fee-edit]');
                if (!trigger || trigger.dataset.open !== 'plan-fee-edit') return;
                fillEdit(trigger);
            });
            if (editDialog?.hasAttribute('data-reopen') && document.getElementById('plan-fee-id')?.value) {
                editDialog.showModal();
            }
        })();
        </script>
    </section>
    <section class="merchant-panel" id="plan-subscribers">
        <div class="table-toolbar">
            <h2 class="panel-title" style="margin:0">订阅商户</h2>
            <?php if ($subscribeMerchantOptions): ?>
                <button type="button" data-open="plan-subscribe">新增订阅</button>
            <?php elseif ($merchantCodeOptions ?? []): ?>
                <span class="muted">可订阅商户已全部加入</span>
            <?php endif ?>
        </div>
        <?php if (($saved ?? '') === 'subscriptions'): ?>
            <p class="notice" role="status" style="margin:0 0 12px">商户订阅已更新。</p>
        <?php endif ?>
        <table class="team-table"><thead><tr><th>商户名称</th><th>商户号</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$subscribers): ?><tr><td colspan="3" class="muted">暂无订阅</td></tr><?php endif ?>
        <?php foreach ($subscribers as $subscriber): ?>
            <tr>
                <td><?= $escape($subscriber['name']) ?></td>
                <td><code><?= $escape($subscriber['code']) ?></code></td>
                <td class="col-actions"><div class="table-actions">
                    <form method="post" action="<?= $escape($url(['id' => $id])) ?>#plan-subscribers" data-confirm="确定取消 <?= $escape($subscriber['name']) ?> 对本方案的订阅？"><?php $hidden('subscriptions'); ?>
                        <input type="hidden" name="merchant_codes[]" value="<?= $escape($subscriber['code']) ?>">
                        <input type="hidden" name="action" value="unsubscribe">
                        <button type="submit" class="button-secondary">退订</button>
                    </form>
                </div></td>
            </tr>
        <?php endforeach ?>
        </tbody></table>
        <dialog id="plan-subscribe" class="dialog-wide" aria-labelledby="plan-subscribe-title"<?= $subscribeDraft ? ' data-reopen' : '' ?>>
            <div class="section-heading">
                <h2 id="plan-subscribe-title" style="margin:0">新增订阅</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <form method="post" class="ops-filters stack-form" style="margin:0" action="<?= $escape($url(['id' => $id])) ?>#plan-subscribers">
                <?php $hidden('subscriptions'); ?>
                <input type="hidden" name="action" value="subscribe">
                <fieldset style="width:100%"><legend>商户</legend>
                <p class="muted" style="margin:0 0 8px;width:100%">直接勾选要订阅的商户。<strong>一个商户只能绑定一套商户配置</strong>；已订阅本配置或已绑定其他配置的商户不在此列出。须至少选一家。</p>
                <?php if ($subscribeDraft && ($error ?? '') !== ''): ?><p class="error" role="alert" style="margin:0 0 8px;width:100%"><?= $escape($error) ?></p><?php endif ?>
                <?php $multiPickChips('merchant_codes', $subscribeMerchantOptions, $pickedMerchants, '订阅商户'); ?>
                </fieldset>
                <div class="dialog-actions" style="width:100%">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">确认订阅</button>
                </div>
            </form>
        </dialog>
    </section>
<?php else: ?>
    <dialog id="plan-create" class="dialog-wide" aria-labelledby="plan-create-title"<?= $createDraft ? ' data-reopen' : '' ?>>
        <div class="section-heading">
            <h2 id="plan-create-title" style="margin:0">新增商户配置</h2>
            <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
        </div>
        <?php $planForm(false); ?>
    </dialog>
    <section class="merchant-panel">
        <div class="table-toolbar">
            <h2 class="panel-title" style="margin:0">方案清单</h2>
            <button type="button" data-open="plan-create">新增商户配置</button>
        </div>
        <table class="team-table"><thead><tr><th>方案</th><th>代码</th><th>支付配置数量</th><th>费率模板</th><th>订阅商户</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$rows): ?><tr><td colspan="6" class="muted">暂无方案</td></tr><?php endif ?>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><?= $escape($row['name']) ?></td>
                <td><code><?= $escape($row['code']) ?></code></td>
                <td><?= (int) $row['methods'] ?></td>
                <td><?= (int) $row['templates'] ?></td>
                <td><?= (int) $row['shops'] ?></td>
                <td class="col-actions"><div class="table-actions">
                    <a class="button-secondary" href="<?= $escape($url(['id' => $row['id']])) ?>">编辑</a>
                </div></td>
            </tr>
        <?php endforeach ?>
        </tbody></table>
    </section>
<?php endif ?>