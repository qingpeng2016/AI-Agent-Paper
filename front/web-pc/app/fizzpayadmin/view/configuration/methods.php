<?php
use app\fizzpay\service\PaymentConfiguration;

require __DIR__ . '/common.php';
require dirname(__DIR__, 3) . '/fizzpay/view/status-badge.php';
$createDraft = $error !== '' && (($_POST['op'] ?? '') === 'save') && (int) ($post['method_id'] ?? 0) <= 0;
$editDraft = $error !== '' && (($_POST['op'] ?? '') === 'save') && (int) ($post['method_id'] ?? 0) > 0;
$categoryDraft = $error !== '' && !$id && (($_POST['op'] ?? '') === 'category');
$createCode = 'm-' . bin2hex(random_bytes(3));
$createCategoryCode = 'cat-' . bin2hex(random_bytes(3));
$listUrl = static fn (): string => $url(['id' => 0]);
$methodFormFields = static function (bool $creating) use ($options, $value, $escape, $record, $post, $integrationFlowOptions, $createCode, $categoryOptions, $defaultCategory, $countryOptions, $fiatCurrencyOptions, $cryptoCurrencyOptions, $multiPickChips): void {
    $flowsChecked = (array) ($post['flows'] ?? json_decode($record['flows'] ?? '[]', true));
    $kindDefault = $record['kind'] ?? $post['kind'] ?? 'PAYIN';
    if ($creating) {
        echo '<label>业务<select name="kind" id="method-kind">';
        $options(['PAYIN' => '收款', 'PAYOUT' => '付款'], $kindDefault);
        echo '</select></label>';
    } else {
        $kindLabel = ($record['kind'] ?? $post['kind'] ?? 'PAYIN') === 'PAYOUT' ? '付款' : '收款';
        echo '<input type="hidden" name="kind" id="method-edit-kind" value="' . $escape($record['kind'] ?? $post['kind'] ?? 'PAYIN') . '">';
        echo '<p class="muted" id="method-edit-meta" style="margin:0;width:100%"><code>' . $escape($record['code'] ?? $post['code'] ?? '') . '</code> · ' . $escape($kindLabel) . ' · 代码与业务类型不可改</p>';
    }
    $codeDefault = $creating ? $value('code', $createCode) : $value('code');
    $codeId = $creating ? 'method-code' : 'method-edit-code';
    echo '<label>方式代码';
    if ($creating) {
        echo '<p class="muted" style="margin:4px 0 0;width:100%">默认自动生成，创建后不可改</p>';
    }
    echo '<input name="code" id="' . $codeId . '" required readonly value="' . $codeDefault . '"></label>';
    echo '<label>名称<input name="name" id="' . ($creating ? 'method-name' : 'method-edit-name') . '" required value="' . $value('name') . '"></label>';
    $defaultFlow = (string) ($record['default_flow'] ?? $post['default_flow'] ?? '');
    if ($defaultFlow === '' && $flowsChecked) {
        $defaultFlow = $flowsChecked[0];
    }
    echo '<label>分组<select name="category" id="' . ($creating ? 'method-category' : 'method-edit-category') . '" required>';
    if (!$categoryOptions) {
        echo '<option value="">请先在「支付分组」中新增</option>';
    } else {
        $options($categoryOptions, $record['category'] ?? $post['category'] ?? $defaultCategory);
    }
    echo '</select></label>';
    $methodCode = (string) ($record['code'] ?? $post['code'] ?? '');
    $isBuiltinMock = $methodCode === 'mock';
    $flowListId = $creating ? 'method-flow-list' : 'method-edit-flow-list';
    if ($isBuiltinMock) {
        echo '<fieldset style="width:100%"><legend>内置开发模拟</legend>';
        echo '<p class="muted" style="margin:0 0 8px;width:100%">系统预置「模拟支付」专用，固定为<strong>开发模拟</strong>，与下列集成形态不是同一维度。</p>';
        echo '<input type="hidden" name="flows[]" value="dev_mock">';
        echo '<input type="hidden" name="default_flow" value="dev_mock">';
        echo '<p style="margin:0">开发模拟</p></fieldset>';
    } else {
        if (in_array('dev_mock', $flowsChecked, true)) {
            echo '<p class="notice" role="status" style="margin:0 0 10px">此方式曾勾选「开发模拟」。请改为真实集成形态；联调请在「渠道配置」选用 mock 供应商，并配置<strong>相同</strong>的集成形态。</p>';
        }
        echo '<fieldset style="width:100%" id="' . $flowListId . '"><legend>集成形态</legend>';
        echo '<p class="muted" style="margin:0 0 10px;width:100%"><strong>托管收银台</strong>：下游打开平台 checkoutUrl。<strong>收款信息</strong>：平台返回展示用收款信息，由下游自研页面。须与渠道路由一致；点<strong>默认</strong>表示调用未指明形态时的优先项。</p>';
        echo '<div class="flow-pick-list">';
        foreach ($integrationFlowOptions as $flow => $label) {
            $enabled = in_array($flow, $flowsChecked, true);
            $isDefault = $enabled && $defaultFlow === $flow;
            echo '<div class="flow-pick-row">';
            echo '<label style="display:inline-flex;flex-direction:row;flex:1;min-width:9rem"><input type="checkbox" name="flows[]" value="' . $escape($flow) . '" data-flow="' . $escape($flow) . '"' . ($enabled ? ' checked' : '') . '>' . $escape($label) . '</label>';
            echo '<label class="flow-default-mark"><input type="radio" name="default_flow" value="' . $escape($flow) . '" data-default-pick' . ($isDefault ? ' checked' : '') . ($enabled ? '' : ' disabled') . '>默认</label>';
            echo '</div>';
        }
        echo '</div></fieldset>';
    }
    $countriesChecked = (array) ($post['countries'] ?? json_decode($record['countries'] ?? '[]', true) ?: []);
    $currenciesChecked = (array) ($post['currencies'] ?? json_decode($record['currencies'] ?? '[]', true) ?: []);
    $countryPick = [];
    foreach ($countryOptions as $code => $name) {
        $countryPick[$code] = $code . ' · ' . $name;
    }
    echo '<fieldset style="width:100%"><legend>IP限制</legend>';
    echo '<p class="muted" style="margin:0 0 8px;width:100%">按国家/地区代码勾选允许来源；<strong>一项都不勾选</strong>表示不限 IP 地理。仅本国支付（如 PIX）时通常只勾一项。</p>';
    $multiPickChips('countries', $countryPick, $countriesChecked, 'IP限制');
    echo '</fieldset>';
    echo '<fieldset style="width:100%"><legend>适用币种</legend>';
    echo '<p class="currency-pick-group-label">法币（ISO 4217）</p>';
    $multiPickChips('currencies', $fiatCurrencyOptions, $currenciesChecked, '适用法币');
    echo '<p class="currency-pick-group-label" style="margin-top:12px">链上资产（数字货币）</p>';
    $multiPickChips('currencies', $cryptoCurrencyOptions, $currenciesChecked, '适用链上资产');
    echo '</fieldset>';
    echo '<label>排序<input type="number" min="0" required name="sort_order" value="' . $value('sort_order', 100) . '"></label>';
    $payerRequirementsHint = '与渠道配置的同类项<strong>合并生效</strong>：任一处勾选即视为要求（取并集）。';
    require __DIR__ . '/payer-requirements-fieldsets.php';
};
$methodCatalog = [];
foreach ($rows as $row) {
    $methodCatalog[(int) $row['id']] = [
        'id' => (int) $row['id'],
        'kind' => $row['kind'],
        'code' => $row['code'],
        'name' => $row['name'],
        'default_flow' => $row['default_flow'],
        'category' => $row['category'] ?? '',
        'flows' => json_decode($row['flows'] ?? '[]', true) ?: [],
        'countries' => json_decode($row['countries'] ?? '[]', true) ?: [],
        'currencies' => json_decode($row['currencies'] ?? '[]', true) ?: [],
        'fields' => json_decode($row['required_fields'] ?? '[]', true) ?: [],
        'documents' => json_decode($row['documents'] ?? '[]', true) ?: [],
        'sort_order' => (int) $row['sort_order'],
    ];
}
$tabParam = strtolower((string) (($_GET['tab'] ?? null) ?: ($post['tab'] ?? '')));
$defaultMethodsTab = in_array($tabParam, ['payin', 'payout', 'categories'], true) ? $tabParam : 'payin';
if ($categoryDraft) {
    $defaultMethodsTab = 'categories';
} elseif ($createDraft) {
    $defaultMethodsTab = strtolower($post['kind'] ?? 'payin') === 'payout' ? 'payout' : 'payin';
} elseif ($editDraft) {
    $mid = (int) ($post['method_id'] ?? 0);
    $defaultMethodsTab = ($methodCatalog[$mid]['kind'] ?? 'PAYIN') === 'PAYOUT' ? 'payout' : 'payin';
}
$methodsPanelHidden = static fn (string $tab): string => $defaultMethodsTab === $tab ? '' : ' hidden';
?>
    <section class="merchant-panel methods-config-panel" id="methods-config">
        <nav class="config-tabs" role="tablist" aria-label="支付配置" data-methods-tabs data-default-tab="<?= $escape($defaultMethodsTab) ?>">
            <button type="button" role="tab" data-methods-tab="payin" aria-selected="<?= $defaultMethodsTab === 'payin' ? 'true' : 'false' ?>">收款方式</button>
            <button type="button" role="tab" data-methods-tab="payout" aria-selected="<?= $defaultMethodsTab === 'payout' ? 'true' : 'false' ?>">付款方式</button>
            <button type="button" role="tab" data-methods-tab="categories" aria-selected="<?= $defaultMethodsTab === 'categories' ? 'true' : 'false' ?>">支付分组</button>
        </nav>
        <div class="config-tab-panels">
<?php foreach (['PAYIN' => ['payin', '收款方式', '新增收款方式', 'payin', ''], 'PAYOUT' => ['payout', '付款方式', '新增付款方式', 'payout', '实际上游出款请在「渠道配置」配置渠道路由。']] as $kind => [$tab, $label, $createLabel, $createMode, $note]): ?>
        <div id="methods-tab-<?= $escape($tab) ?>" role="tabpanel" tabindex="0" data-methods-tabpanel="<?= $escape($tab) ?>"<?= $methodsPanelHidden($tab) ?>>
        <div class="table-toolbar">
            <?php if ($note !== ''): ?>
                <p class="muted" style="margin:0;flex:1;min-width:min(100%,280px)"><?= $escape($note) ?></p>
            <?php else: ?>
                <span style="flex:1"></span>
            <?php endif ?>
            <button type="button" data-open="method-form" data-method-create="<?= $escape($createMode) ?>"><?= $escape($createLabel) ?></button>
        </div>
        <div class="table-x-scroll">
        <table class="team-table"><thead><tr><th>方式</th><th>分组</th><th>集成形态</th><th>IP限制 / 币种</th><th>状态</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php
        $sectionRows = array_filter($rows, static fn (array $row): bool => $row['kind'] === $kind);
        if (!$sectionRows): ?>
            <tr><td colspan="6" class="muted">暂无<?= $kind === 'PAYIN' ? '收款' : '付款' ?>方式</td></tr>
        <?php endif ?>
        <?php foreach ($sectionRows as $row): ?>
            <tr>
                <td><?= $escape(PaymentConfiguration::methodDisplayLabel($row)) ?></td>
                <td><?php $group = $row['category'] ?? ''; echo $escape($categoryNames[$group] ?? $group ?: '—'); ?></td>
                <td><?php $flowNames = array_map($flowLabel, json_decode($row['flows'], true) ?: []); echo $escape(implode('、', $flowNames)); ?></td>
                <td><?= $escape(implode('、', json_decode($row['countries'], true) ?: []) ?: '不限') ?> / <?= $escape(implode('、', json_decode($row['currencies'], true) ?: []) ?: '不限') ?></td>
                <td><?= status_badge_bool((bool) $row['active']) ?></td>
                <td class="col-actions"><div class="table-actions">
                    <button type="button" class="button-secondary" data-open="method-form" data-method-edit data-method-id="<?= (int) $row['id'] ?>">编辑</button>
                    <form method="post" action="<?= $escape($listUrl()) ?>"><?php $hidden('toggle'); ?>
                        <input type="hidden" name="method_id" value="<?= (int) $row['id'] ?>">
                        <button class="button-secondary" name="active" value="<?= $row['active'] ? 0 : 1 ?>"><?= $row['active'] ? '停用' : '启用' ?></button>
                    </form>
                </div></td>
            </tr>
        <?php endforeach ?>
        </tbody></table>
        </div>
        </div>
<?php endforeach ?>
        <div id="methods-tab-categories" role="tabpanel" tabindex="0" data-methods-tabpanel="categories"<?= $methodsPanelHidden('categories') ?>>
        <div class="table-toolbar">
            <p class="muted" style="margin:0;flex:1;max-width:42rem">运营展示标签：按联调 / 收款产品 / 出款轨道归类，便于列表辨认；业务仍由「收款方式」「付款方式」区分，分组不参与渠道路由。</p>
            <button type="button" data-open="category-form" data-category-mode="create">新增分组</button>
        </div>
        <div class="table-x-scroll">
        <table class="team-table"><thead><tr><th>代码</th><th>名称</th><th>说明</th><th>使用数</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$categories): ?>
            <tr><td colspan="5" class="muted">暂无分组，请先新增。</td></tr>
        <?php endif ?>
        <?php foreach ($categories as $category): ?>
            <tr>
                <td><code><?= $escape($category['code']) ?></code></td>
                <td><?= $escape($category['name']) ?></td>
                <td class="muted"><?= $escape($category['description'] ?: '—') ?></td>
                <td><?= (int) $category['used'] ?></td>
                <td class="col-actions"><div class="table-actions">
                    <button type="button" class="button-secondary" data-open="category-form" data-category-mode="edit"
                        data-category-code="<?= $escape($category['code']) ?>"
                        data-category-name="<?= $escape($category['name']) ?>"
                        data-category-description="<?= $escape($category['description']) ?>"
                        data-category-sort="<?= (int) $category['sort_order'] ?>">编辑</button>
                    <?php if (!(int) $category['used']): ?>
                        <form method="post" action="<?= $escape($listUrl()) ?>" data-confirm="确定删除该分组？"><?php $hidden('category_delete'); ?>
                            <input type="hidden" name="code" value="<?= $escape($category['code']) ?>">
                            <button type="submit" class="button-secondary">删除</button>
                        </form>
                    <?php endif ?>
                </div></td>
            </tr>
        <?php endforeach ?>
        </tbody></table>
        </div>
        </div>
        </div>
    </section>
    <dialog id="category-form" aria-labelledby="category-form-title"<?= $categoryDraft ? ' data-reopen' : '' ?>>
        <div class="section-heading">
            <h2 id="category-form-title" style="margin:0">支付分组</h2>
            <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
        </div>
        <form method="post" class="ops-filters stack-form" style="margin:0" action="<?= $escape($listUrl()) ?>" id="category-form-inner">
            <?php $hidden('category'); ?>
            <input type="hidden" name="previous_code" id="category-previous" value="<?= $escape($post['previous_code'] ?? '') ?>">
            <label>代码<input name="code" id="category-code" required readonly value="<?= $escape($post['code'] ?? $createCategoryCode) ?>"></label>
            <label>名称<input name="name" id="category-name" required maxlength="80" value="<?= $escape($post['name'] ?? '') ?>"></label>
            <label>说明<input name="description" id="category-description" maxlength="255" value="<?= $escape($post['description'] ?? '') ?>"></label>
            <label>排序<input type="number" name="sort_order" id="category-sort" min="0" required value="<?= $escape($post['sort_order'] ?? '100') ?>"></label>
            <div class="dialog-actions" style="width:100%">
                <button type="button" class="button-secondary" data-close>取消</button>
                <button type="submit" id="category-submit">保存分组</button>
            </div>
        </form>
    </dialog>
    <script>
    document.addEventListener('click', event => {
        const trigger = event.target.closest('[data-category-mode]');
        if (!trigger || trigger.dataset.open !== 'category-form') return;
        const form = document.getElementById('category-form-inner');
        const code = document.getElementById('category-code');
        const previous = document.getElementById('category-previous');
        const name = document.getElementById('category-name');
        const description = document.getElementById('category-description');
        const sort = document.getElementById('category-sort');
        const title = document.getElementById('category-form-title');
        const submit = document.getElementById('category-submit');
        const freshCategoryCode = () => 'cat-' + Array.from(crypto.getRandomValues(new Uint8Array(3))).map(b => b.toString(16).padStart(2, '0')).join('');
        if (trigger.dataset.categoryMode === 'create') {
            previous.value = '';
            code.value = freshCategoryCode();
            code.readOnly = true;
            name.value = '';
            description.value = '';
            sort.value = '100';
            title.textContent = '新增支付分组';
            submit.textContent = '新增分组';
        } else {
            previous.value = trigger.dataset.categoryCode || '';
            code.value = trigger.dataset.categoryCode || '';
            code.readOnly = true;
            name.value = trigger.dataset.categoryName || '';
            description.value = trigger.dataset.categoryDescription || '';
            sort.value = trigger.dataset.categorySort || '100';
            title.textContent = '编辑支付分组';
            submit.textContent = '保存分组';
        }
    });
    </script>
    <dialog id="method-form" class="dialog-wide" aria-labelledby="method-form-title"<?= $createDraft ? ' data-reopen data-method-mode="create" data-method-create="' . $escape(strtolower($post['kind'] ?? 'payin') === 'payout' ? 'payout' : 'payin') . '"' : ($editDraft ? ' data-reopen data-method-mode="edit"' : '') ?>>
        <div class="section-heading">
            <h2 id="method-form-title" style="margin:0">新增支付配置</h2>
            <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
        </div>
        <div id="method-form-create"<?= $editDraft ? ' hidden' : '' ?>>
            <form method="post" class="ops-filters stack-form" style="margin:0" action="<?= $escape($listUrl()) ?>" id="method-create-form">
                <?php $hidden('save'); ?>
                <?php $methodFormFields(true); ?>
                <div class="dialog-actions" style="width:100%">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">新增</button>
                </div>
            </form>
        </div>
        <div id="method-form-edit"<?= $editDraft ? '' : ' hidden' ?>>
            <form method="post" class="ops-filters stack-form" style="margin:0" action="<?= $escape($listUrl()) ?>" id="method-edit-form">
                <?php $hidden('save'); ?>
                <input type="hidden" name="method_id" id="method-edit-id" value="<?= $escape($post['method_id'] ?? ($record['id'] ?? '')) ?>">
                <?php $methodFormFields(false); ?>
                <div class="dialog-actions" style="width:100%">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">保存</button>
                </div>
            </form>
        </div>
    </dialog>
    <script>
    (() => {
        const catalog = <?= json_encode($methodCatalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const syncFlowDefaults = (form) => {
            if (!form) return;
            const prev = form.querySelector('[data-default-pick]:checked')?.value;
            const rows = [...form.querySelectorAll('.flow-pick-row')];
            const enabled = [];
            rows.forEach(row => {
                const box = row.querySelector('[data-flow]');
                const pick = row.querySelector('[data-default-pick]');
                if (!box || !pick) return;
                if (box.checked) {
                    pick.disabled = false;
                    enabled.push(pick);
                } else {
                    pick.disabled = true;
                    pick.checked = false;
                }
            });
            if (!enabled.length) return;
            const keep = enabled.find(pick => pick.value === prev);
            if (keep) {
                keep.checked = true;
            } else {
                enabled[0].checked = true;
            }
        };
        const dialog = document.getElementById('method-form');
        const title = document.getElementById('method-form-title');
        const createPane = document.getElementById('method-form-create');
        const editPane = document.getElementById('method-form-edit');
        const createForm = document.getElementById('method-create-form');
        const editForm = document.getElementById('method-edit-form');
        [createForm, editForm].forEach(form => {
            if (!form) return;
            form.addEventListener('change', event => {
                if (event.target.matches('[data-flow],[data-default-pick]')) syncFlowDefaults(form);
            });
        });
        const setChecks = (form, name, values) => {
            form?.querySelectorAll('[name="' + name + '[]"]').forEach(input => { input.checked = values.includes(input.value); });
        };
        const presetCreate = (mode) => {
            if (!createForm) return;
            createPane.hidden = false;
            editPane.hidden = true;
            const kind = document.getElementById('method-kind');
            const code = document.getElementById('method-code');
            const name = document.getElementById('method-name');
            const category = document.getElementById('method-category');
            const flows = [...createForm.querySelectorAll('[data-flow]')];
            const freshCode = () => 'm-' + Array.from(crypto.getRandomValues(new Uint8Array(3))).map(b => b.toString(16).padStart(2, '0')).join('');
            if (mode === 'payout') {
                if (kind) kind.value = 'PAYOUT';
                if (code) code.value = freshCode();
                flows.forEach(input => { input.checked = input.dataset.flow === 'payment_info'; });
                if (category) category.value = category.querySelector('option[value="bank"]') ? 'bank' : category.value;
                if (title) title.textContent = '新增付款方式';
            } else {
                if (kind) kind.value = 'PAYIN';
                if (code) code.value = freshCode();
                flows.forEach(input => { input.checked = input.dataset.flow === 'hosted_checkout' || input.dataset.flow === 'payment_info'; });
                if (title) title.textContent = '新增收款方式';
            }
            syncFlowDefaults(createForm);
            setChecks(createForm, 'countries', []);
            setChecks(createForm, 'currencies', []);
        };
        const fillEdit = (row) => {
            if (!editForm || !row) return;
            editPane.hidden = false;
            createPane.hidden = true;
            title.textContent = '编辑支付配置';
            document.getElementById('method-edit-id').value = row.id || '';
            document.getElementById('method-edit-kind').value = row.kind || 'PAYIN';
            const kindLabel = row.kind === 'PAYOUT' ? '付款' : '收款';
            document.getElementById('method-edit-meta').innerHTML = '<code>' + (row.code || '') + '</code> · ' + kindLabel + ' · 代码与业务类型不可改';
            document.getElementById('method-edit-code').value = row.code || '';
            document.getElementById('method-edit-name').value = row.name || '';
            document.getElementById('method-edit-category').value = row.category || '';
            editForm.querySelector('[name="sort_order"]').value = row.sort_order ?? 100;
            setChecks(editForm, 'flows', row.flows || []);
            syncFlowDefaults(editForm);
            const defaultPick = row.default_flow ? editForm.querySelector('[data-default-pick][value="' + row.default_flow + '"]') : null;
            if (defaultPick && !defaultPick.disabled) defaultPick.checked = true;
            setChecks(editForm, 'countries', row.countries || []);
            setChecks(editForm, 'currencies', row.currencies || []);
            setChecks(editForm, 'fields', row.fields || []);
            setChecks(editForm, 'documents', row.documents || []);
        };
        document.addEventListener('click', event => {
            const trigger = event.target.closest('[data-method-create],[data-method-edit]');
            if (!trigger || trigger.dataset.open !== 'method-form') return;
            if (trigger.dataset.methodEdit !== undefined) {
                fillEdit(catalog[trigger.dataset.methodId] || null);
                return;
            }
            presetCreate(trigger.dataset.methodCreate === 'payout' ? 'payout' : 'payin');
        });
        if (dialog?.hasAttribute('data-reopen')) {
            if (dialog.dataset.methodMode === 'edit') {
                fillEdit(catalog[<?= (int) ($post['method_id'] ?? $record['id'] ?? $openMethodId ?? 0) ?>] || null);
            } else {
                presetCreate(dialog.dataset.methodCreate === 'payout' ? 'payout' : 'payin');
            }
        } else if (<?= (int) ($openMethodId ?? 0) ?> && catalog[<?= (int) ($openMethodId ?? 0) ?>]) {
            fillEdit(catalog[<?= (int) ($openMethodId ?? 0) ?>]);
            dialog?.showModal();
        }
    })();
    </script>
    <script>
    (() => {
        const nav = document.querySelector('[data-methods-tabs]');
        if (!nav) return;
        const tabs = [...nav.querySelectorAll('[data-methods-tab]')];
        const panels = [...document.querySelectorAll('[data-methods-tabpanel]')];
        const activate = (key) => {
            tabs.forEach(tab => tab.setAttribute('aria-selected', tab.dataset.methodsTab === key ? 'true' : 'false'));
            panels.forEach(panel => { panel.hidden = panel.dataset.methodsTabpanel !== key; });
            const base = location.pathname + location.search;
            history.replaceState(null, '', base + '#methods-' + key);
        };
        tabs.forEach(tab => tab.addEventListener('click', () => activate(tab.dataset.methodsTab)));
        const hash = location.hash.match(/^#methods-(categories|payin|payout)$/);
        const fallback = nav.dataset.defaultTab || 'categories';
        activate(hash ? hash[1] : fallback);
    })();
    </script>