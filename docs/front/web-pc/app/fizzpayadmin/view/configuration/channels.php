<?php
use app\fizzpay\service\PaymentConfiguration;

require __DIR__ . '/common.php';
require dirname(__DIR__, 3) . '/fizzpay/view/status-badge.php';
$createDraft = $error !== '' && !$id && (($_POST['op'] ?? '') === 'save');
$createCode = 'ch-' . bin2hex(random_bytes(4));
$stateLabels = ['ACTIVE' => '启用', 'DRAFT' => '草稿', 'DISABLED' => '已停用'];
$channelListStateBadge = static function (string $state) use ($stateLabels): string {
    $label = $stateLabels[$state] ?? $state;
    if ($state === 'DRAFT') {
        return status_badge($label, 'DISABLED');
    }

    return status_badge_code($state, $stateLabels);
};
$listUrl = static fn (): string => $url(['id' => 0]);
$methodCapabilityMeta = [];
foreach ($methods as $method) {
    $methodCapabilityMeta[(int) $method['id']] = [
        'flows' => json_decode($method['flows'] ?? '[]', true) ?: [],
        'default_flow' => $method['default_flow'] ?? '',
        'currencies' => json_decode($method['currencies'] ?? '[]', true) ?: [],
        'countries' => json_decode($method['countries'] ?? '[]', true) ?: [],
    ];
}
$gatePlatformRow = $upstreamPlatform ?? ['callback_url' => '', 'api_base_url' => \app\fizzpay\upstream\gate\GateHttpClient::BASE_URL_SANDBOX, 'upstream_env' => 'sandbox'];
$channelForm = static function (bool $editing) use ($hidden, $options, $value, $escape, $record, $createCode, $post, $gatePlatformRow, $upstreamAdapters): void {
    echo '<form method="post" class="ops-filters" style="margin-bottom:0;flex-wrap:wrap">';
    $hidden('save');
    $codeValue = $editing ? $value('code') : $value('code', $createCode);
    echo '<div class="form-field-row">';
    echo '<label>渠道代码<input name="code" required readonly value="' . $codeValue . '"></label>';
    echo '<label>渠道名称<input name="name" required value="' . $value('name') . '"></label>';
    echo '<label>上游接入<select name="upstream_adapter_id" required>';
    $selectedAdapter = (int) ($post['upstream_adapter_id'] ?? $record['upstream_adapter_id'] ?? 0);
    echo '<option value="">— 请选择 —</option>';
    foreach ($upstreamAdapters as $adapter) {
        if (!is_array($adapter)) {
            continue;
        }
        $aid = (int) ($adapter['id'] ?? 0);
        $code = (string) ($adapter['code'] ?? '');
        if ($aid <= 0 || $code === '') {
            continue;
        }
        $label = (string) ($adapter['display_name'] ?? $code) . ' · ' . $code;
        echo '<option value="' . $aid . '"' . ($selectedAdapter === $aid ? ' selected' : '') . '>' . $escape($label) . '</option>';
    }
    echo '</select></label>';
    echo '</div>';
    echo '<div class="form-field-row">';
    echo '<label>分配模式<select name="allocation">';
    $options(['OPEN' => '全部商户', 'ASSIGNED' => '仅分配商户'], $record['allocation'] ?? 'OPEN');
    echo '</select></label>';
    echo '<label>优先级<input name="priority" type="number" min="0" value="' . $value('priority', 100) . '" required></label>';
    echo '<label>权重<input name="weight" type="number" min="1" value="' . $value('weight', 1) . '" required></label>';
    echo '</div>';
    if ($editing) {
        echo '<hr class="channel-credential-divider" aria-hidden="true">';
        $credentialProfile = (string) ($record['credential_profile'] ?? '');
        if ($credentialProfile === 'bkpay_openapi' || (($record['provider'] ?? '') === 'bkpay' && $credentialProfile === '')) {
            echo '<div class="form-field-row">';
            echo '<label>上游环境<select name="upstream_env">';
            $upEnv = (string) ($post['upstream_env'] ?? $record['upstream_env'] ?? '');
            $options(['' => '—', 'production' => 'production（生产）'], $upEnv);
            echo '</select></label>';
            echo '<label>API Base URL<input name="api_base_url" placeholder="https://prod.bkpay888.com/api" value="' . $value('api_base_url') . '"></label>';
            echo '<label>回调基址 URL<input name="callback_url" placeholder="https://your-api/api/v1/callbacks/bkpay" value="' . $value('callback_url') . '"><span class="muted" style="display:block;font-size:12px">系统追加 /payin、/payout</span></label>';
            echo '</div>';
            echo '<div class="form-field-row">';
            echo '<label>商户号 merchantId<input name="client" value="' . $value('client', (string) ($record['public_client'] ?? '')) . '"></label>';
            echo '<label>API 密钥 key<input type="text" name="secret" autocomplete="off" value="' . $value('secret') . '"></label>';
            echo '</div>';
        } elseif ($credentialProfile === 'gate_openplatform' || (($record['provider'] ?? '') === 'gate' && $credentialProfile === '')) {
            echo '<div class="form-field-row">';
            echo '<label>上游环境<select name="upstream_env">';
            $upEnv = (string) ($post['upstream_env'] ?? $record['upstream_env'] ?? '');
            $options(['' => '—', 'sandbox' => 'sandbox（沙盒）', 'production' => 'production（生产）'], $upEnv);
            echo '</select></label>';
            echo '<label>API Base URL<input name="api_base_url" placeholder="https://openplatform-sandbox.gateapi.io" value="' . $value('api_base_url') . '"></label>';
            echo '<label>异步回调 URL<input name="callback_url" value="' . $value('callback_url') . '"></label>';
            echo '</div>';
            echo '<div class="form-field-row">';
            echo '<label>Client ID<input name="client" value="' . $value('client', (string) ($record['public_client'] ?? '')) . '"></label>';
            echo '<label>Payment API Secret<input type="text" name="secret" autocomplete="off" value="' . $value('secret') . '"></label>';
            echo '<label>Authorization Secret<input type="text" name="signing" autocomplete="off" value="' . $value('signing') . '"></label>';
            echo '</div>';
        } else {
            echo '<div class="form-field-row">';
            echo '<label>Client ID<input name="client" value="' . $value('client', (string) ($record['public_client'] ?? '')) . '"></label>';
            echo '<label>Client secret<input type="text" name="secret" autocomplete="off" value="' . $value('secret') . '"></label>';
            echo '<label>Webhook signing key<input type="text" name="signing" autocomplete="off" value="' . $value('signing') . '"></label>';
            echo '</div>';
        }
    }
    $payerRequirementsHint = '与支付配置的同类项<strong>合并生效</strong>：任一处勾选即视为要求（取并集）。';
    require __DIR__ . '/payer-requirements-fieldsets.php';
    echo '<div class="dialog-actions" style="width:100%">';
    if (!$editing) {
        echo '<button type="button" class="button-secondary" data-close>取消</button>';
    }
    echo '<button>' . ($editing ? '保存配置' : '确认') . '</button></div></form>';
};
?>
<?php if ($id): ?>
    <section class="merchant-panel">
        <p class="detail-back"><a href="<?= $escape($listUrl()) ?>">← 返回渠道清单</a></p>
        <div class="section-heading">
            <div>
                <h2 style="margin:0"><?= $escape($record['name']) ?></h2>
                <p class="muted hero-meta" style="margin:6px 0 0"><?= $escape((string) ($record['adapter_display_name'] ?? $record['provider'])) ?> · <?= $escape((string) ($record['adapter_code'] ?? '')) ?> · <?= $record['allocation'] === 'OPEN' ? '全部商户' : '仅分配商户' ?></p>
            </div>
            <div class="detail-title-actions" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <?= status_badge_code($record['state'], $stateLabels) ?>
                <form method="post" style="margin:0"><?php $hidden('state'); ?>
                    <button class="button-secondary" name="active" value="<?= $record['state'] === 'ACTIVE' ? 0 : 1 ?>"><?= $record['state'] === 'ACTIVE' ? '停用' : '启用' ?></button>
                </form>
            </div>
        </div>
    </section>
    <?php
    $channelTab ??= 'detail';
    $upstreamProbeSupported ??= false;
    $upstreamProbeOperations ??= [];
    $channelTabUrl = static fn (string $tab): string => $tab === 'detail' ? $url() : $url(['tab' => $tab]);
    ?>
    <section class="merchant-panel channel-config-shell">
        <nav class="config-tabs channel-config-tabs" role="tablist" aria-label="渠道配置">
            <a href="<?= $escape($channelTabUrl('detail')) ?>" role="tab" aria-selected="<?= $channelTab === 'detail' ? 'true' : 'false' ?>">渠道详情</a>
            <?php if ($upstreamProbeSupported): ?>
                <a href="<?= $escape($channelTabUrl('openapi')) ?>" role="tab" aria-selected="<?= $channelTab === 'openapi' ? 'true' : 'false' ?>">OpenAPI</a>
            <?php endif ?>
            <?php if (!empty($gateAccountSupported)): ?>
                <a href="<?= $escape($channelTabUrl('account')) ?>" role="tab" aria-selected="<?= $channelTab === 'account' ? 'true' : 'false' ?>">账户信息</a>
            <?php endif ?>
        </nav>
        <div class="config-tab-panels channel-config-panels">
        <div id="channel-tab-detail" class="channel-config-panel" role="tabpanel" tabindex="0"<?= $channelTab !== 'detail' ? ' hidden' : '' ?>>
    <div class="channel-config-block">
        <h2 class="panel-title">基本配置</h2>
        <p class="muted" style="margin:0 0 12px">维护渠道凭证、渠道路由<?= $record['allocation'] === 'ASSIGNED' ? '与商户分配' : '' ?>。</p>
        <?php if (!empty($record['credential_unreadable'])): ?><p class="error" role="alert">已保存的渠道密钥无法用当前密钥解开，输入框已留空。请重新填写密钥并保存，否则上游调用仍会使用旧密文。</p><?php endif ?>
        <?php $channelForm(true); ?>
    </div>
    <?php
    $capDraft = $error !== '' && (($_POST['op'] ?? '') === 'capability');
    $capMethodId = (int) ($post['method_id'] ?? array_key_first($methodOptions) ?? 0);
    $capMeta = $methodCapabilityMeta[$capMethodId] ?? null;
    $capFlow = (string) ($post['flow'] ?? ($capMeta['default_flow'] ?? ''));
    $capCurrenciesSelected = $capDraft ? array_values(array_map('strval', (array) ($post['currencies'] ?? []))) : [];
    $capCountriesSelected = $capDraft ? array_values(array_map('strval', (array) ($post['countries'] ?? []))) : [];
    $capFlows = $capMeta['flows'] ?? [];
    if (!$capFlows) {
        $capFlows = array_keys($flowOptions);
    }
    $capCurrencies = $capMeta['currencies'] ?? [];
    if (!$capCurrencies) {
        $capCurrencies = array_keys($currencyOptions);
    }
    $capCountries = $capMeta['countries'] ?? [];
    $capExistingMeta = [];
    foreach ($capabilities as $cap) {
        $mid = (int) $cap['method_id'];
        $capExistingMeta[$mid] ??= ['flows' => [], 'currencies' => [], 'countries' => []];
        if (!in_array($cap['flow'], $capExistingMeta[$mid]['flows'], true)) {
            $capExistingMeta[$mid]['flows'][] = $cap['flow'];
        }
        $currency = (string) ($cap['currency'] ?? '');
        if (!in_array($currency, $capExistingMeta[$mid]['currencies'], true)) {
            $capExistingMeta[$mid]['currencies'][] = $currency;
        }
        $country = (string) ($cap['country'] ?? '');
        if (!in_array($country, $capExistingMeta[$mid]['countries'], true)) {
            $capExistingMeta[$mid]['countries'][] = $country;
        }
    }
    $capEditMethodOptions = array_intersect_key($methodOptions, array_flip(array_keys($capExistingMeta)));
    $capEditDraft = $error !== '' && (($_POST['op'] ?? '') === 'capability_update');
    $capEditMethodId = (int) ($post['method_id'] ?? array_key_first($capEditMethodOptions) ?? 0);
    $capEditMeta = $capExistingMeta[$capEditMethodId] ?? ['flows' => [], 'currencies' => [], 'countries' => []];
    $capEditFlow = (string) ($post['flow'] ?? ($capEditMeta['flows'][0] ?? ''));
    $capEditCurrenciesSelected = $capEditDraft ? array_values(array_map('strval', (array) ($post['currencies'] ?? []))) : [];
    $capEditCountriesSelected = $capEditDraft ? array_values(array_map('strval', (array) ($post['countries'] ?? []))) : [];
    $capRowDraft = $error !== '' && (($_POST['op'] ?? '') === 'capability_row');
    ?>
    <div class="channel-config-block" id="channel-capabilities">
        <div class="table-toolbar">
            <div>
                <h2 class="panel-title" style="margin:0">渠道路由</h2>
                <p class="muted" style="margin:4px 0 0">先选<strong>支付配置</strong>，集成形态与币种/IP限制来自该方式配置。可多选，<strong>不选表示不限</strong>；按组合批量生成路由行。</p>
            </div>
            <div class="table-actions" style="margin:0">
                <?php if ($capabilities): ?>
                    <button type="button" class="button-secondary" data-open="channel-capability-edit">修改路由</button>
                <?php endif ?>
                <button type="button" data-open="channel-capability">添加路由</button>
            </div>
        </div>
        <table class="team-table"><thead><tr><th>方式</th><th>集成形态</th><th>币种 / IP限制</th><th>最小/最大（金额）</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$capabilities): ?><tr><td colspan="5" class="muted">尚未配置路由</td></tr><?php endif ?>
        <?php foreach ($capabilities as $cap):
            $capMethod = PaymentConfiguration::methodDisplayLabel([
                'kind' => (string) ($cap['kind'] ?? ''),
                'name' => (string) ($cap['method_name'] ?? ''),
            ]);
            $capFlowLabel = $flowLabel((string) $cap['flow']);
            $capLabel = $escape($capMethod !== '' ? $capMethod : ($cap['kind'].' / '.$cap['code'])).' · '.$escape($capFlowLabel).' · '.($cap['currency'] ?: '不限').'/'.($cap['country'] ?: '不限');
        ?><tr>
            <td><?= $escape($capMethod !== '' ? $capMethod : $cap['kind'].' / '.$cap['code']) ?></td>
            <td><?= $escape($capFlowLabel) ?></td>
            <td><?= $escape(($cap['currency'] ?: '不限').' / '.($cap['country'] ?: '不限')) ?></td>
            <td><?= (int) $cap['minimum'] ?> / <?= $escape($cap['maximum'] ?? '不限') ?></td>
            <td class="col-actions"><div class="table-actions">
                <form method="post" data-confirm="确定撤下该渠道路由？<?= $capLabel ?>"><?php $hidden('capability_remove'); ?>
                    <input type="hidden" name="capability_id" value="<?= (int) $cap['id'] ?>">
                    <button type="submit" class="button-secondary">撤下</button>
                </form>
                <button type="button" class="button-secondary" data-open="channel-capability-row" data-cap-row-edit
                    data-cap-id="<?= (int) $cap['id'] ?>"
                    data-cap-label="<?= $escape($capLabel) ?>"
                    data-cap-minimum="<?= (int) $cap['minimum'] ?>"
                    data-cap-maximum="<?= $escape($cap['maximum'] ?? '不限') ?>">编辑</button>
            </div></td>
        </tr><?php endforeach ?>
        </tbody></table>
        <dialog id="channel-capability" class="dialog-wide" aria-labelledby="channel-capability-title"<?= $capDraft ? ' data-reopen' : '' ?>>
            <div class="section-heading">
                <h2 id="channel-capability-title" style="margin:0">添加渠道路由</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <form method="post" class="ops-filters stack-form" style="margin:0" id="channel-capability-form"><?php $hidden('capability'); ?>
                <label>方式<select name="method_id" id="cap-method" required><?php $options($methodOptions, $capMethodId); ?></select></label>
                <label>集成形态<select name="flow" id="cap-flow" required>
                <?php foreach ($capFlows as $flowCode): ?>
                    <option value="<?= $escape($flowCode) ?>"<?= $capFlow === $flowCode ? ' selected' : '' ?>><?= $escape($flowLabel($flowCode)) ?></option>
                <?php endforeach ?>
                </select></label>
                <fieldset style="width:100%"><legend>币种</legend>
                <p class="muted" style="margin:0 0 8px;width:100%">直接勾选；<strong>一项都不勾选</strong>表示不限币种。法币与链上资产分开勾选（与「支付配置」一致）。</p>
                <div id="cap-currency" role="group" aria-label="币种"></div>
                </fieldset>
                <fieldset style="width:100%"><legend>IP限制</legend>
                <p class="muted" style="margin:0 0 8px;width:100%">直接勾选；<strong>一项都不勾选</strong>表示不限 IP 地理。</p>
                <div id="cap-country" role="group" aria-label="IP限制"></div>
                </fieldset>
                <label>最小（金额）<input type="number" name="minimum" min="1" value="<?= $escape($post['minimum'] ?? '1') ?>" required></label>
                <label>最大（金额）<input type="number" name="maximum" min="1" value="<?= $escape($post['maximum'] ?? '') ?>"></label>
                <div class="dialog-actions" style="width:100%">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">添加路由</button>
                </div>
            </form>
        </dialog>
        <dialog id="channel-capability-edit" class="dialog-wide" aria-labelledby="channel-capability-edit-title"<?= $capEditDraft ? ' data-reopen' : '' ?>>
            <div class="section-heading">
                <h2 id="channel-capability-edit-title" style="margin:0">修改渠道路由</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <p class="muted" style="margin:0 0 12px">仅列出本渠道<strong>已添加</strong>的支付配置、集成形态、币种与 IP限制；勾选要调整的组合后修改金额上下限。</p>
            <form method="post" class="ops-filters stack-form" style="margin:0" id="channel-capability-edit-form"><?php $hidden('capability_update'); ?>
                <label>方式<select name="method_id" id="cap-edit-method" required>
                <?php if (!$capEditMethodOptions): ?>
                    <option value="">暂无已配置路由</option>
                <?php else: ?>
                    <?php $options($capEditMethodOptions, $capEditMethodId); ?>
                <?php endif ?>
                </select></label>
                <label>集成形态<select name="flow" id="cap-edit-flow" required>
                <?php foreach ($capEditMeta['flows'] as $flowCode): ?>
                    <option value="<?= $escape($flowCode) ?>"<?= $capEditFlow === $flowCode ? ' selected' : '' ?>><?= $escape($flowLabel($flowCode)) ?></option>
                <?php endforeach ?>
                </select></label>
                <fieldset style="width:100%"><legend>币种</legend>
                <p class="muted" style="margin:0 0 8px;width:100%">仅显示本渠道已配置的币种；勾选要修改金额的组合。法币与链上资产分组展示。</p>
                <div id="cap-edit-currency" role="group" aria-label="币种"></div>
                </fieldset>
                <fieldset style="width:100%"><legend>IP限制</legend>
                <p class="muted" style="margin:0 0 8px;width:100%">仅显示本渠道已配置的 IP 限制项；勾选要修改金额的组合。</p>
                <div id="cap-edit-country" role="group" aria-label="IP限制"></div>
                </fieldset>
                <label>最小（金额）<input type="number" name="minimum" id="cap-edit-minimum" min="1" value="<?= $escape($post['minimum'] ?? '1') ?>" required></label>
                <label>最大（金额）<input type="number" name="maximum" id="cap-edit-maximum" min="1" value="<?= $escape($post['maximum'] ?? '') ?>"></label>
                <div class="dialog-actions" style="width:100%">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">保存修改</button>
                </div>
            </form>
        </dialog>
        <dialog id="channel-capability-row" aria-labelledby="channel-capability-row-title"<?= $capRowDraft ? ' data-reopen' : '' ?>>
            <div class="section-heading">
                <h2 id="channel-capability-row-title" style="margin:0">编辑路由金额</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <form method="post" class="ops-filters stack-form" style="margin:0" id="channel-capability-row-form"><?php $hidden('capability_row'); ?>
                <input type="hidden" name="capability_id" id="cap-row-id" value="<?= $escape($post['capability_id'] ?? '') ?>">
                <p class="muted" id="cap-row-meta" style="margin:0"></p>
                <label>最小（金额）<input type="number" name="minimum" id="cap-row-minimum" min="1" value="<?= $escape($post['minimum'] ?? '1') ?>" required></label>
                <label>最大（金额）<input type="number" name="maximum" id="cap-row-maximum" min="1" value="<?= $escape($post['maximum'] ?? '') ?>"></label>
                <div class="dialog-actions" style="width:100%">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">保存</button>
                </div>
            </form>
        </dialog>
        <script>
        (() => {
            const rowDialog = document.getElementById('channel-capability-row');
            const fillCapRow = (button) => {
                if (!rowDialog) return;
                document.getElementById('cap-row-id').value = button.dataset.capId || '';
                document.getElementById('cap-row-meta').textContent = button.dataset.capLabel || '';
                document.getElementById('cap-row-minimum').value = button.dataset.capMinimum || '1';
                const max = button.dataset.capMaximum || '';
                document.getElementById('cap-row-maximum').value = !max || max === '不限' ? '' : max;
            };
            document.addEventListener('click', event => {
                const trigger = event.target.closest('[data-cap-row-edit]');
                if (!trigger || trigger.dataset.open !== 'channel-capability-row') return;
                fillCapRow(trigger);
            });
            if (rowDialog?.hasAttribute('data-reopen') && document.getElementById('cap-row-id')?.value) {
                rowDialog.showModal();
            }
        })();
        (() => {
            const meta = <?= json_encode($methodCapabilityMeta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const flowLabels = <?= json_encode($flowOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const fiatCurrencyLabels = <?= json_encode($fiatCurrencyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const cryptoCurrencyLabels = <?= json_encode($cryptoCurrencyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const fiatCodes = new Set(Object.keys(fiatCurrencyLabels));
            const cryptoCodes = new Set(Object.keys(cryptoCurrencyLabels));
            const countryLabels = <?= json_encode($countryOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const method = document.getElementById('cap-method');
            const flow = document.getElementById('cap-flow');
            const currency = document.getElementById('cap-currency');
            const country = document.getElementById('cap-country');
            if (!method || !flow || !currency || !country) return;
            const readPicked = (container) => [...container.querySelectorAll('input[type="checkbox"]:checked')].map(input => input.value);
            const currencyLabel = (code) => fiatCurrencyLabels[code] || cryptoCurrencyLabels[code] || code;
            const allConfiguredCurrencyCodes = () => [
                ...Object.keys(fiatCurrencyLabels),
                ...Object.keys(cryptoCurrencyLabels),
            ];
            const fillChips = (container, field, codes, labelFor, picked = []) => {
                container.innerHTML = '';
                container.className = 'multi-pick-grid';
                codes.forEach(code => {
                    const row = document.createElement('label');
                    row.className = 'multi-pick-chip';
                    const input = document.createElement('input');
                    input.type = 'checkbox';
                    input.name = field + '[]';
                    input.value = code;
                    if (picked.includes(code)) input.checked = true;
                    const span = document.createElement('span');
                    span.textContent = labelFor(code);
                    row.append(input, span);
                    container.appendChild(row);
                });
            };
            const fillCurrencyChips = (container, field, codes, picked = []) => {
                container.innerHTML = '';
                container.className = 'channel-currency-pick';
                const fiatList = [];
                const cryptoList = [];
                const otherList = [];
                codes.forEach(code => {
                    if (code === '') {
                        otherList.push(code);
                        return;
                    }
                    if (fiatCodes.has(code)) fiatList.push(code);
                    else if (cryptoCodes.has(code)) cryptoList.push(code);
                    else otherList.push(code);
                });
                const appendGrid = (parent, list) => {
                    if (!list.length) return;
                    const grid = document.createElement('div');
                    grid.className = 'multi-pick-grid';
                    list.forEach(code => {
                        const row = document.createElement('label');
                        row.className = 'multi-pick-chip';
                        const input = document.createElement('input');
                        input.type = 'checkbox';
                        input.name = field + '[]';
                        input.value = code;
                        if (picked.includes(code) || picked.includes(String(code))) input.checked = true;
                        const span = document.createElement('span');
                        span.textContent = code === '' ? '不限' : currencyLabel(code);
                        row.append(input, span);
                        grid.appendChild(row);
                    });
                    parent.appendChild(grid);
                };
                if (otherList.some(c => c === '')) {
                    appendGrid(container, otherList.filter(c => c === ''));
                }
                const fiatCodesToShow = [...fiatList, ...otherList.filter(c => c !== '')];
                if (fiatCodesToShow.length) {
                    const fiatTitle = document.createElement('p');
                    fiatTitle.className = 'currency-pick-group-label';
                    fiatTitle.textContent = '法币（ISO 4217）';
                    container.appendChild(fiatTitle);
                    appendGrid(container, fiatCodesToShow);
                }
                if (cryptoList.length) {
                    const cryptoTitle = document.createElement('p');
                    cryptoTitle.className = 'currency-pick-group-label';
                    if (fiatCodesToShow.length) cryptoTitle.style.marginTop = '12px';
                    cryptoTitle.textContent = '链上资产（数字货币）';
                    container.appendChild(cryptoTitle);
                    appendGrid(container, cryptoList);
                }
            };
            const capDraftPick = <?= json_encode(['currencies' => $capCurrenciesSelected, 'countries' => $capCountriesSelected], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const fill = (keep = false, preset = null) => {
                const m = meta[method.value];
                if (!m) return;
                const selectedFlow = keep ? flow.value : m.default_flow;
                const selectedCurrencies = preset?.currencies ?? (keep ? readPicked(currency) : []);
                const selectedCountries = preset?.countries ?? (keep ? readPicked(country) : []);
                flow.innerHTML = '';
                (m.flows.length ? m.flows : Object.keys(flowLabels)).forEach(code => {
                    const opt = document.createElement('option');
                    opt.value = code;
                    opt.textContent = flowLabels[code] || code;
                    if (code === selectedFlow) opt.selected = true;
                    flow.appendChild(opt);
                });
                const currencies = m.currencies.length ? m.currencies : allConfiguredCurrencyCodes();
                fillCurrencyChips(currency, 'currencies', currencies, selectedCurrencies);
                const countries = m.countries.length ? m.countries : Object.keys(countryLabels);
                fillChips(country, 'countries', countries, code => (countryLabels[code] ? code + ' · ' + countryLabels[code] : code), selectedCountries);
            };
            const dialog = document.getElementById('channel-capability');
            method.addEventListener('change', () => fill(false));
            document.querySelector('[data-open="channel-capability"]')?.addEventListener('click', () => fill(false));
            if (dialog?.hasAttribute('data-reopen')) {
                fill(false, capDraftPick);
            }
        })();
        (() => {
            const existingMeta = <?= json_encode($capExistingMeta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const flowLabels = <?= json_encode($flowOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const fiatCurrencyLabels = <?= json_encode($fiatCurrencyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const cryptoCurrencyLabels = <?= json_encode($cryptoCurrencyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const fiatCodes = new Set(Object.keys(fiatCurrencyLabels));
            const cryptoCodes = new Set(Object.keys(cryptoCurrencyLabels));
            const countryLabels = <?= json_encode($countryOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const capsRows = <?= json_encode($capabilities, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const capEditDraftPick = <?= json_encode(['currencies' => $capEditCurrenciesSelected, 'countries' => $capEditCountriesSelected], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
            const method = document.getElementById('cap-edit-method');
            const flow = document.getElementById('cap-edit-flow');
            const currency = document.getElementById('cap-edit-currency');
            const country = document.getElementById('cap-edit-country');
            const minimum = document.getElementById('cap-edit-minimum');
            const maximum = document.getElementById('cap-edit-maximum');
            if (!method || !flow || !currency || !country) return;
            const readPicked = (container) => [...container.querySelectorAll('input[type="checkbox"]:checked')].map(input => input.value);
            const currencyLabel = (code) => {
                if (code === '') return '不限';
                return fiatCurrencyLabels[code] || cryptoCurrencyLabels[code] || code;
            };
            const fillChips = (container, field, codes, labelFor, picked = []) => {
                container.innerHTML = '';
                container.className = 'multi-pick-grid';
                codes.forEach(code => {
                    const row = document.createElement('label');
                    row.className = 'multi-pick-chip';
                    const input = document.createElement('input');
                    input.type = 'checkbox';
                    input.name = field + '[]';
                    input.value = code;
                    if (picked.includes(code) || picked.includes(String(code))) input.checked = true;
                    const span = document.createElement('span');
                    span.textContent = labelFor(code);
                    row.append(input, span);
                    container.appendChild(row);
                });
            };
            const fillCurrencyChips = (container, field, codes, picked = []) => {
                container.innerHTML = '';
                container.className = 'channel-currency-pick';
                const fiatList = [];
                const cryptoList = [];
                const otherList = [];
                codes.forEach(code => {
                    if (code === '') {
                        otherList.push(code);
                        return;
                    }
                    if (fiatCodes.has(code)) fiatList.push(code);
                    else if (cryptoCodes.has(code)) cryptoList.push(code);
                    else otherList.push(code);
                });
                const appendGrid = (parent, list) => {
                    if (!list.length) return;
                    const grid = document.createElement('div');
                    grid.className = 'multi-pick-grid';
                    list.forEach(code => {
                        const row = document.createElement('label');
                        row.className = 'multi-pick-chip';
                        const input = document.createElement('input');
                        input.type = 'checkbox';
                        input.name = field + '[]';
                        input.value = code;
                        if (picked.includes(code) || picked.includes(String(code))) input.checked = true;
                        const span = document.createElement('span');
                        span.textContent = currencyLabel(code);
                        row.append(input, span);
                        grid.appendChild(row);
                    });
                    parent.appendChild(grid);
                };
                if (otherList.some(c => c === '')) {
                    appendGrid(container, otherList.filter(c => c === ''));
                }
                const fiatCodesToShow = [...fiatList, ...otherList.filter(c => c !== '')];
                if (fiatCodesToShow.length) {
                    const fiatTitle = document.createElement('p');
                    fiatTitle.className = 'currency-pick-group-label';
                    fiatTitle.textContent = '法币（ISO 4217）';
                    container.appendChild(fiatTitle);
                    appendGrid(container, fiatCodesToShow);
                }
                if (cryptoList.length) {
                    const cryptoTitle = document.createElement('p');
                    cryptoTitle.className = 'currency-pick-group-label';
                    if (fiatCodesToShow.length) cryptoTitle.style.marginTop = '12px';
                    cryptoTitle.textContent = '链上资产（数字货币）';
                    container.appendChild(cryptoTitle);
                    appendGrid(container, cryptoList);
                }
            };
            const amountDefaults = (methodId, flowCode) => {
                const rows = capsRows.filter(row => String(row.method_id) === String(methodId) && row.flow === flowCode);
                if (!rows.length) return { minimum: '1', maximum: '' };
                const min = rows[0].minimum;
                const max = rows[0].maximum;
                const uniform = rows.every(row => String(row.minimum) === String(min) && String(row.maximum ?? '') === String(max ?? ''));
                if (!uniform) return { minimum: String(min), maximum: max != null && max !== '' ? String(max) : '' };
                return { minimum: String(min), maximum: max != null && max !== '' ? String(max) : '' };
            };
            const fillEdit = (preset = null, keepAmount = false) => {
                const m = existingMeta[method.value] || existingMeta[String(method.value)];
                if (!m) return;
                const selectedFlow = preset?.flow ?? flow.value;
                const selectedCurrencies = preset?.currencies ?? readPicked(currency);
                const selectedCountries = preset?.countries ?? readPicked(country);
                flow.innerHTML = '';
                (m.flows || []).forEach(code => {
                    const opt = document.createElement('option');
                    opt.value = code;
                    opt.textContent = flowLabels[code] || code;
                    if (code === selectedFlow || (!selectedFlow && m.flows[0] === code)) opt.selected = true;
                    flow.appendChild(opt);
                });
                fillCurrencyChips(currency, 'currencies', m.currencies || [], selectedCurrencies);
                fillChips(country, 'countries', m.countries || [], code => (code === '' ? '不限' : (countryLabels[code] ? code + ' · ' + countryLabels[code] : code)), selectedCountries);
                if (!keepAmount && minimum) {
                    const defaults = amountDefaults(method.value, flow.value);
                    minimum.value = defaults.minimum;
                    if (maximum) maximum.value = defaults.maximum;
                }
            };
            const editDialog = document.getElementById('channel-capability-edit');
            method.addEventListener('change', () => {
                const m = existingMeta[method.value] || existingMeta[String(method.value)];
                fillEdit({
                    currencies: m?.currencies ?? [],
                    countries: m?.countries ?? [],
                }, false);
            });
            flow.addEventListener('change', () => fillEdit(readPicked(currency).length ? { currencies: readPicked(currency), countries: readPicked(country) } : null, false));
            document.querySelector('[data-open="channel-capability-edit"]')?.addEventListener('click', () => {
                const m = existingMeta[method.value] || existingMeta[String(method.value)];
                fillEdit({
                    currencies: m?.currencies ?? [],
                    countries: m?.countries ?? [],
                }, false);
            });
            if (editDialog?.hasAttribute('data-reopen')) {
                fillEdit(capEditDraftPick, true);
            }
        })();
        </script>
    </div>
    <?php
    $assignDraft = $error !== '' && (($_POST['op'] ?? '') === 'assign') && (($post['assigned'] ?? '') === '1');
    $assignableShops = array_diff_key($choices, array_flip($assignments ?? []));
    $pickedAssignShops = $assignDraft ? array_map('intval', (array) ($post['shop_ids'] ?? [])) : [];
    ?>
    <div class="channel-config-block" id="channel-assignments">
        <?php if ($record['allocation'] === 'OPEN'): ?>
            <h2 class="panel-title">商户分配</h2>
            <p class="muted" style="margin:0">分配模式为<strong>全部商户</strong>，所有已开通对应支付配置的店铺均可路由到本渠道，无需单独分配。</p>
        <?php else: ?>
            <div class="table-toolbar">
                <div>
                    <h2 class="panel-title" style="margin:0">商户分配</h2>
                    <p class="muted" style="margin:4px 0 0">分配模式为<strong>仅分配商户</strong>：下列店铺可在<strong>路由</strong>时命中本渠道（开通方式仍须在<strong>商户配置</strong>订阅）。</p>
                </div>
                <?php if ($assignableShops): ?>
                    <button type="button" data-open="channel-assign">分配商户</button>
                <?php elseif ($choices): ?>
                    <span class="muted">可分配商户已全部加入</span>
                <?php endif ?>
            </div>
            <?php
            $assignedShops = [];
            foreach ($assignments as $shopId) {
                if (!isset($choices[$shopId])) {
                    continue;
                }
                $label = $choices[$shopId];
                $parts = explode(' · ', $label, 2);
                $assignedShops[] = ['id' => (int) $shopId, 'name' => $parts[0] ?? $label, 'code' => $parts[1] ?? ''];
            }
            ?>
            <table class="team-table"><thead><tr><th>商户名称</th><th>商户号</th><th class="col-actions">操作</th></tr></thead><tbody>
            <?php if (!$assignedShops): ?><tr><td colspan="3" class="muted">暂无分配</td></tr><?php endif ?>
            <?php foreach ($assignedShops as $shop): ?>
                <tr>
                    <td><?= $escape($shop['name']) ?></td>
                    <td><code><?= $escape($shop['code']) ?></code></td>
                    <td class="col-actions"><div class="table-actions">
                        <form method="post" data-confirm="确定撤下 <?= $escape($shop['name']) ?>？"><?php $hidden('assign'); ?>
                            <input type="hidden" name="shop" value="<?= (int) $shop['id'] ?>">
                            <input type="hidden" name="assigned" value="0">
                            <button type="submit" class="button-secondary">撤下</button>
                        </form>
                    </div></td>
                </tr>
            <?php endforeach ?>
            </tbody></table>
            <dialog id="channel-assign" class="dialog-wide" aria-labelledby="channel-assign-title"<?= $assignDraft ? ' data-reopen' : '' ?>>
                <div class="section-heading">
                    <h2 id="channel-assign-title" style="margin:0">分配商户</h2>
                    <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
                </div>
                <form method="post" class="ops-filters stack-form" style="margin:0"><?php $hidden('assign'); ?>
                    <input type="hidden" name="assigned" value="1">
                    <fieldset style="width:100%"><legend>商户</legend>
                    <p class="muted" style="margin:0 0 8px;width:100%">直接勾选要分配的商户；已分配本渠道的不在此列出，须至少选一家。</p>
                    <?php $multiPickChips('shop_ids', $assignableShops, $pickedAssignShops, '分配商户'); ?>
                    </fieldset>
                    <div class="dialog-actions" style="width:100%">
                        <button type="button" class="button-secondary" data-close>取消</button>
                        <button type="submit">确认分配</button>
                    </div>
                </form>
            </dialog>
        <?php endif ?>
    </div>
    </div>
    <?php if ($upstreamProbeSupported): ?>
    <div id="channel-tab-openapi" class="channel-config-panel" role="tabpanel" tabindex="0"<?= $channelTab !== 'openapi' ? ' hidden' : '' ?>>
            <h2 class="panel-title">OpenAPI 联调</h2>
            <p class="muted" style="margin:0 0 12px">使用「渠道详情」中已保存的 <strong>Client ID / Payment API Secret / API Base URL</strong> 调用 Gate 核心接口。开单类探测会在上游产生真实测试单。</p>
            <div class="upstream-probe-list">
            <?php foreach ($upstreamProbeOperations as $op): ?>
                <details class="upstream-probe-op">
                    <summary><strong><?= $escape($op['label']) ?></strong> <span class="muted"><?= $escape($op['method'] . ' ' . $op['path']) ?></span></summary>
                    <p class="muted" style="margin:8px 0"><?= $escape($op['desc']) ?></p>
                    <form class="upstream-probe-form ops-filters stack-form" style="margin:0" data-probe-op="<?= $escape($op['id']) ?>">
                        <?php foreach ($op['fields'] as $field): ?>
                            <label><?= $escape($field['label']) ?>
                                <?php $fieldDefault = (string) ($field['default'] ?? ''); ?>
                                <input name="<?= $escape($field['name']) ?>" value="<?= $escape($fieldDefault) ?>" placeholder="<?= $escape((string) ($field['placeholder'] ?? '')) ?>"<?= !empty($field['required']) ? ' required' : '' ?>>
                            </label>
                        <?php endforeach ?>
                        <div class="upstream-probe-curl-wrap">
                            <div class="upstream-probe-block-head">
                                <span class="upstream-probe-curl-label muted">等价 curl（与「调用上游」同一 URL / Body / 回调头；Timestamp·Nonce·Signature 每次新生成）</span>
                                <button type="button" class="button-secondary upstream-probe-copy" data-probe-copy="curl" data-copy-label="复制">复制</button>
                            </div>
                            <pre class="upstream-probe-curl" data-probe-curl aria-live="polite">生成中…</pre>
                        </div>
                        <div class="dialog-actions" style="width:100%">
                            <button type="submit">调用上游</button>
                        </div>
                    </form>
                    <div class="upstream-probe-result-wrap" hidden>
                        <div class="upstream-probe-block-head">
                            <span class="muted upstream-probe-result-label">调用结果</span>
                            <button type="button" class="button-secondary upstream-probe-copy" data-probe-copy="result" data-copy-label="复制">复制</button>
                        </div>
                        <pre class="upstream-probe-result muted"></pre>
                    </div>
                </details>
            <?php endforeach ?>
            </div>
        <script>
        (() => {
            const postUrl = <?= json_encode($url(), JSON_THROW_ON_ERROR) ?>;
            const csrf = <?= json_encode($csrf, JSON_THROW_ON_ERROR) ?>;
            const copyProbeText = async (button, text) => {
                const label = button.dataset.copyLabel || '复制';
                const value = (text || '').trim();
                if (value === '' || value === '生成中…' || value === '请求中…') return;
                try {
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        await navigator.clipboard.writeText(text);
                    } else {
                        const ta = document.createElement('textarea');
                        ta.value = text;
                        ta.setAttribute('readonly', '');
                        ta.style.position = 'fixed';
                        ta.style.left = '-9999px';
                        document.body.appendChild(ta);
                        ta.select();
                        document.execCommand('copy');
                        ta.remove();
                    }
                    button.textContent = '已复制';
                    window.setTimeout(() => { button.textContent = label; }, 2000);
                } catch (_err) {
                    /* ignore */
                }
            };
            document.getElementById('channel-tab-openapi')?.addEventListener('click', (event) => {
                const button = event.target.closest('[data-probe-copy]');
                if (!button) return;
                const block = button.closest('.upstream-probe-op');
                if (!block) return;
                const kind = button.dataset.probeCopy;
                const pre = kind === 'curl'
                    ? block.querySelector('[data-probe-curl]')
                    : block.querySelector('.upstream-probe-result');
                if (pre) copyProbeText(button, pre.textContent);
            });
            const collectProbeParams = (form) => {
                const params = {};
                new FormData(form).forEach((v, k) => { params[k] = String(v); });
                return params;
            };
            const applyEffectiveParams = (form, effective) => {
                if (!effective || typeof effective !== 'object') return;
                Object.entries(effective).forEach(([name, value]) => {
                    let input = form.querySelector(`input[name="${name.replace(/"/g, '\\"')}"]`);
                    if (!input) {
                        input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = name;
                        form.appendChild(input);
                    }
                    input.value = String(value);
                });
            };
            const refreshCurl = async (form) => {
                const op = form.dataset.probeOp;
                const params = collectProbeParams(form);
                const pre = form.querySelector('[data-probe-curl]');
                if (!pre) return false;
                pre.textContent = '生成中…';
                pre.classList.remove('error');
                const body = new FormData();
                body.append('csrf', csrf);
                body.append('op', 'upstream_probe_curl');
                body.append('probe_op', op);
                body.append('probe_params', JSON.stringify(params));
                try {
                    const res = await fetch(postUrl, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } });
                    const raw = await res.text();
                    let data;
                    try {
                        data = JSON.parse(raw);
                    } catch (parseErr) {
                        pre.textContent = '接口返回异常（' + res.status + '），请刷新页面后重试';
                        pre.classList.add('error');
                        return false;
                    }
                    if (data.ok && data.curl) {
                        pre.textContent = data.curl;
                        pre.classList.remove('error');
                        applyEffectiveParams(form, data.effectiveParams);
                        return true;
                    }
                    pre.textContent = data.error || data.msg || '无法生成 curl';
                    pre.classList.add('error');
                    return false;
                } catch (err) {
                    pre.textContent = String(err);
                    pre.classList.add('error');
                    return false;
                }
            };
            document.querySelectorAll('.upstream-probe-form').forEach((form) => {
                let curlTimer = null;
                let curlSynced = false;
                const markCurlStale = () => { curlSynced = false; };
                const scheduleCurl = () => {
                    clearTimeout(curlTimer);
                    curlTimer = setTimeout(async () => {
                        if (await refreshCurl(form)) curlSynced = true;
                    }, 320);
                };
                scheduleCurl();
                form.addEventListener('input', () => { markCurlStale(); scheduleCurl(); });
                form.addEventListener('change', () => { markCurlStale(); scheduleCurl(); });
                form.addEventListener('submit', async (e) => {
                    e.preventDefault();
                    clearTimeout(curlTimer);
                    const curlPre = form.querySelector('[data-probe-curl]');
                    if (!curlSynced || (curlPre && (curlPre.textContent === '生成中…' || curlPre.classList.contains('error')))) {
                        const ok = await refreshCurl(form);
                        if (!ok) return;
                        curlSynced = true;
                    }
                    const op = form.dataset.probeOp;
                    const params = collectProbeParams(form);
                    const resultWrap = form.parentElement?.querySelector('.upstream-probe-result-wrap');
                    const pre = resultWrap?.querySelector('.upstream-probe-result');
                    if (resultWrap && pre) {
                        resultWrap.hidden = false;
                        pre.textContent = '请求中…';
                        pre.classList.remove('error');
                    }
                    const body = new FormData();
                    body.append('csrf', csrf);
                    body.append('op', 'upstream_probe');
                    body.append('probe_op', op);
                    body.append('probe_params', JSON.stringify(params));
                    try {
                        const res = await fetch(postUrl, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                        const data = await res.json();
                        if (pre) {
                            pre.textContent = JSON.stringify(data, null, 2);
                            if (!data.ok) pre.classList.add('error');
                        }
                    } catch (err) {
                        if (pre) {
                            pre.textContent = String(err);
                            pre.classList.add('error');
                        }
                    }
                });
            });
        })();
        </script>
    </div>
    <?php endif ?>
    <?php if (!empty($gateAccountSupported)): ?>
    <div id="channel-tab-account" class="channel-config-panel" role="tabpanel" tabindex="0" data-account-autoload="<?= $channelTab === 'account' ? '1' : '0' ?>"<?= $channelTab !== 'account' ? ' hidden' : '' ?>>
        <style>
            #channel-tab-account .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
            #channel-tab-account .channel-account-loading { min-height: calc(100vh - 220px); display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 14px; color: var(--muted); }
            #channel-tab-account .channel-account-loading[hidden] { display: none; }
            #channel-tab-account .channel-account-loading p { margin: 0; font-size: 14px; }
            #channel-tab-account .channel-account-spinner { width: 36px; height: 36px; border: 3px solid var(--border); border-top-color: var(--accent); border-radius: 50%; animation: channel-account-spin 0.8s linear infinite; }
            @keyframes channel-account-spin { to { transform: rotate(360deg); } }
        </style>
        <div class="channel-account-loading" data-account-loading<?= $channelTab === 'account' ? '' : ' hidden' ?> role="status">
            <span class="channel-account-spinner" aria-hidden="true"></span>
            <p>正在读取 Gate 账户…</p>
        </div>
        <div data-account-body hidden></div>
    </div>
    <script>
    (() => {
        const panel = document.getElementById('channel-tab-account');
        const tabs = document.querySelector('.channel-config-tabs');
        if (!panel || !tabs) return;
        const loading = panel.querySelector('[data-account-loading]');
        const body = panel.querySelector('[data-account-body]');
        const accountLink = tabs.querySelector('a[href*="tab=account"]');
        let loadedKey = '';
        let seq = 0;
        let current = null;
        const keyOf = (href) => {
            const url = new URL(href, location.href);
            return [url.searchParams.get('start') || '', url.searchParams.get('end') || '', url.searchParams.get('page') || '1'].join('|');
        };
        const selectTab = (name) => {
            tabs.querySelectorAll('[role="tab"]').forEach((tab) => {
                const href = tab.getAttribute('href') || '';
                const tabName = href.includes('tab=account') ? 'account' : (href.includes('tab=openapi') ? 'openapi' : 'detail');
                tab.setAttribute('aria-selected', tabName === name ? 'true' : 'false');
            });
            document.querySelectorAll('.channel-config-panel').forEach((item) => {
                item.hidden = item.id !== 'channel-tab-' + name;
            });
        };
        const showLoading = () => {
            panel.setAttribute('aria-busy', 'true');
            if (loading) loading.hidden = false;
            if (body) {
                body.hidden = true;
                body.replaceChildren();
            }
        };
        const showFailure = (message) => {
            panel.removeAttribute('aria-busy');
            if (loading) loading.hidden = true;
            if (!body) return;
            body.hidden = false;
            const alert = document.createElement('p');
            alert.className = 'error';
            alert.setAttribute('role', 'alert');
            alert.textContent = message;
            body.replaceChildren(alert);
        };
        const loadAccount = async (href) => {
            const key = keyOf(href);
            const request = ++seq;
            if (current) current.abort();
            current = new AbortController();
            showLoading();
            const url = new URL(href, location.href);
            url.searchParams.set('account_fragment', '1');
            url.searchParams.set('tab', 'account');
            try {
                const res = await fetch(url.toString(), {
                    signal: current.signal,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (request !== seq) return;
                const html = await res.text();
                if (!res.ok || !html.includes('data-account-ready')) {
                    showFailure(res.status === 403 ? '当前账号无权读取该渠道账户。' : 'Gate 账户没有读到，请再试一次。');
                    return;
                }
                if (body) {
                    body.innerHTML = html;
                    body.hidden = false;
                }
                if (loading) loading.hidden = true;
                panel.removeAttribute('aria-busy');
                loadedKey = key;
            } catch (err) {
                if (err && err.name === 'AbortError') return;
                if (request !== seq) return;
                showFailure('Gate 账户没有读到，请再试一次。');
            }
        };
        const openAccount = (href, replaceHistory) => {
            selectTab('account');
            const clean = new URL(href, location.href);
            clean.searchParams.delete('account_fragment');
            clean.searchParams.set('tab', 'account');
            const next = clean.pathname + clean.search;
            if (next !== location.pathname + location.search) {
                history[replaceHistory ? 'replaceState' : 'pushState']({ channelTab: 'account' }, '', next);
            }
            if (loadedKey === keyOf(clean) && body && body.querySelector('[data-account-ready]')) return;
            loadAccount(clean.toString());
        };
        accountLink?.addEventListener('click', (event) => {
            event.preventDefault();
            openAccount(accountLink.href, false);
        });
        panel.addEventListener('click', (event) => {
            const listTab = event.target.closest('[data-account-list]');
            if (listTab && panel.contains(listTab)) {
                const key = listTab.dataset.accountList;
                panel.querySelectorAll('[data-account-list]').forEach((button) => {
                    button.setAttribute('aria-selected', button.dataset.accountList === key ? 'true' : 'false');
                });
                panel.querySelectorAll('[data-account-table]').forEach((table) => {
                    table.hidden = table.dataset.accountTable !== key;
                });
                return;
            }
            const link = event.target.closest('a');
            if (!link || !panel.contains(link)) return;
            const href = link.getAttribute('href') || '';
            if (!href.includes('tab=account')) return;
            event.preventDefault();
            openAccount(link.href, false);
        });
        panel.addEventListener('submit', (event) => {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !form.classList.contains('ops-filters')) return;
            event.preventDefault();
            const query = new URLSearchParams(new FormData(form));
            openAccount(form.action.split('?')[0] + '?' + query.toString(), false);
        });
        window.addEventListener('popstate', () => {
            const tab = new URL(location.href).searchParams.get('tab') || 'detail';
            const name = tab === 'account' || tab === 'openapi' ? tab : 'detail';
            selectTab(name);
            if (name === 'account') openAccount(location.href, true);
        });
        if (panel.dataset.accountAutoload === '1') openAccount(location.href, true);
    })();
    </script>
    <?php endif ?>
        </div>
    </section>
<?php else: ?>
    <dialog id="channel-create" class="dialog-wide" aria-labelledby="channel-create-title"<?= $createDraft ? ' data-reopen' : '' ?>>
        <div class="section-heading">
            <h2 id="channel-create-title" style="margin:0">新建渠道</h2>
            <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
        </div>
        <?php $channelForm(false); ?>
    </dialog>
    <section class="merchant-panel">
        <div class="table-toolbar">
            <div>
                <h2 class="panel-title" style="margin:0">渠道清单</h2>
                <p class="muted" style="margin:4px 0 0">点「详情」进入单条渠道，配置路由、凭证与分配。</p>
            </div>
            <button type="button" data-open="channel-create">新建渠道</button>
        </div>
        <table class="team-table"><thead><tr><th>渠道</th><th>上游接入</th><th>分配</th><th>优先级 / 权重</th><th>状态</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$rows): ?><tr><td colspan="6" class="muted">暂无渠道</td></tr><?php endif ?>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td><?= $escape(PaymentConfiguration::channelDisplayLabel($row)) ?></td>
                <td><?= $escape((string) ($row['adapter_label'] ?? $row['provider'])) ?><br><span class="muted" style="font-size:12px"><?= $escape((string) ($row['adapter_code'] ?? '')) ?></span></td>
                <td><?= $row['allocation'] === 'OPEN' ? '全部商户' : '仅分配' ?></td>
                <td><?= (int) $row['priority'] ?> / <?= (int) $row['weight'] ?></td>
                <td><?= $channelListStateBadge($row['state']) ?></td>
                <td class="col-actions"><div class="table-actions">
                    <a class="button-secondary" href="<?= $escape($url(['id' => $row['id']])) ?>">详情</a>
                    <form method="post" action="<?= $escape($url(['id' => 0])) ?>"><?php $hidden('state'); ?>
                        <input type="hidden" name="channel_id" value="<?= (int) $row['id'] ?>">
                        <button class="button-secondary" name="active" value="<?= $row['state'] === 'ACTIVE' ? 0 : 1 ?>"><?= $row['state'] === 'ACTIVE' ? '停用' : '启用' ?></button>
                    </form>
                </div></td>
            </tr>
        <?php endforeach ?>
        </tbody></table>
</section>
<?php endif ?>