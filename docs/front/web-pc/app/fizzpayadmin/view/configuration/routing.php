<?php
require __DIR__ . '/common.php';
require dirname(__DIR__, 3) . '/fizzpay/view/status-badge.php';
$selectedShop = (int) ($post['shop'] ?? 0);
$methodPost = $post['method_id'] ?? null;
$selectedMethod = ($methodPost === null || $methodPost === '') ? 0 : (int) $methodPost;
$routingFlow = (string) ($post['flow'] ?? '');
$routingCurrency = (string) ($post['currency'] ?? '');
$routingCountry = strtoupper(trim((string) ($post['country'] ?? '')));
$allFlowCodes = array_keys($flowOptions);
$allCurrencyCodes = array_keys($currencyOptions);
$allCountryCodes = array_keys($countryOptions);
$routingMeta = ['flows' => [], 'currencies' => [], 'countries' => []];
if ($selectedMethod > 0) {
    $routingMeta = $methodRoutingMeta[$selectedMethod] ?? $routingMeta;
} elseif ($routingMethodOptions) {
    foreach (array_keys($routingMethodOptions) as $mid) {
        $m = $methodRoutingMeta[(int) $mid] ?? [];
        foreach (['flows', 'currencies', 'countries'] as $key) {
            foreach ($m[$key] ?? [] as $code) {
                if (!in_array($code, $routingMeta[$key], true)) {
                    $routingMeta[$key][] = $code;
                }
            }
        }
    }
}
$routingFlowCodes = $routingMeta['flows'] ?: $allFlowCodes;
$routingCurrencyCodes = $routingMeta['currencies'] ?: $allCurrencyCodes;
$routingCountryCodes = $routingMeta['countries'] ?: $allCountryCodes;
$showMethodColumn = $selectedMethod <= 0;
?>
<section class="merchant-panel">
    <p class="muted" style="margin:0 0 12px">不真实发起交易，仅预览<strong>可路由</strong>的渠道（按优先级 / 权重排序）。支付配置选<strong>不限制</strong>时，将分别模拟该商户已开通的全部支付配置。</p>
    <form method="post" class="ops-filters" id="routing-simulate-form">
        <?php $hidden('simulate'); ?>
        <label>商户<select name="shop" id="routing-shop" required><?php $options($choices, $selectedShop); ?></select></label>
        <label>支付配置<select name="method_id" id="routing-method">
            <?php if (!$selectedShop): ?>
                <option value="" selected disabled>请先选择商户</option>
            <?php elseif (!$routingMethodOptions): ?>
                <option value="" selected disabled>该商户暂无已开通的支付配置</option>
            <?php else: ?>
                <option value=""<?= $selectedMethod === 0 ? ' selected' : '' ?>>不限制</option>
                <?php $options($routingMethodOptions, $selectedMethod); ?>
            <?php endif ?>
        </select></label>
        <label>集成形态<select name="flow" id="routing-flow">
            <option value=""<?= $routingFlow === '' ? ' selected' : '' ?>>不限制</option>
            <?php foreach ($routingFlowCodes as $flowCode): ?>
                <option value="<?= $escape($flowCode) ?>"<?= $routingFlow === $flowCode ? ' selected' : '' ?>><?= $escape($flowLabel($flowCode)) ?></option>
            <?php endforeach ?>
        </select></label>
        <label>币种<select name="currency" id="routing-currency">
            <option value=""<?= $routingCurrency === '' ? ' selected' : '' ?>>不限制</option>
            <?php foreach ($routingCurrencyCodes as $currencyCode): ?>
                <option value="<?= $escape($currencyCode) ?>"<?= $routingCurrency === $currencyCode ? ' selected' : '' ?>><?= $escape($currencyOptions[$currencyCode] ?? $currencyCode) ?></option>
            <?php endforeach ?>
        </select></label>
        <label>IP限制<select name="country" id="routing-country">
            <option value=""<?= $routingCountry === '' ? ' selected' : '' ?>>不限制</option>
            <?php foreach ($routingCountryCodes as $countryCode): ?>
                <option value="<?= $escape($countryCode) ?>"<?= $routingCountry === $countryCode ? ' selected' : '' ?>><?= $escape($countryCode . ' · ' . ($countryOptions[$countryCode] ?? $countryCode)) ?></option>
            <?php endforeach ?>
        </select></label>
        <label>金额：留空表示不限制<input type="number" min="1" name="minor" inputmode="numeric" value="<?= $escape(isset($post['minor']) ? (string) $post['minor'] : '') ?>"></label>
        <button>模拟路由</button>
    </form>
    <script>
    (() => {
        const map = <?= json_encode($shopMethodMap, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const meta = <?= json_encode($methodRoutingMeta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const flowLabels = <?= json_encode($flowOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const currencyLabels = <?= json_encode($currencyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const countryLabels = <?= json_encode($countryOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const allFlows = <?= json_encode($allFlowCodes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const allCurrencies = <?= json_encode($allCurrencyCodes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const allCountries = <?= json_encode($allCountryCodes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const draft = <?= json_encode(['flow' => $routingFlow, 'currency' => $routingCurrency, 'country' => $routingCountry], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
        const shop = document.getElementById('routing-shop');
        const method = document.getElementById('routing-method');
        const flow = document.getElementById('routing-flow');
        const currency = document.getElementById('routing-currency');
        const country = document.getElementById('routing-country');
        const initialMethod = <?= json_encode($selectedMethod > 0 ? (string) $selectedMethod : '', JSON_THROW_ON_ERROR) ?>;
        if (!shop || !method) return;
        const fillSelect = (select, codes, labelFor, preferred) => {
            if (!select) return;
            const keep = preferred && codes.includes(preferred) ? preferred : (codes.includes(select.value) ? select.value : '');
            select.innerHTML = '';
            const none = document.createElement('option');
            none.value = '';
            none.textContent = '不限制';
            none.selected = keep === '';
            select.appendChild(none);
            codes.forEach(code => {
                const opt = document.createElement('option');
                opt.value = code;
                opt.textContent = labelFor(code);
                if (code === keep) opt.selected = true;
                select.appendChild(opt);
            });
        };
        const unionMeta = (shopId) => {
            const items = shopId ? (map[shopId] || map[String(shopId)] || {}) : {};
            const flows = new Set();
            const currencies = new Set();
            const countries = new Set();
            Object.keys(items).forEach(id => {
                const m = meta[id] || meta[String(id)];
                if (!m) return;
                (m.flows?.length ? m.flows : allFlows).forEach(code => flows.add(code));
                (m.currencies?.length ? m.currencies : allCurrencies).forEach(code => currencies.add(code));
                (m.countries?.length ? m.countries : allCountries).forEach(code => countries.add(code));
            });
            return { flows: [...flows], currencies: [...currencies], countries: [...countries] };
        };
        const syncRoutingDims = (methodId, preset) => {
            let flows;
            let currencies;
            let countries;
            if (!methodId) {
                const u = unionMeta(shop.value);
                flows = u.flows;
                currencies = u.currencies;
                countries = u.countries;
            } else {
                const m = meta[methodId] || meta[String(methodId)];
                if (!m) return;
                flows = m.flows?.length ? m.flows : allFlows;
                currencies = m.currencies?.length ? m.currencies : allCurrencies;
                countries = m.countries?.length ? m.countries : allCountries;
            }
            fillSelect(flow, flows, code => flowLabels[code] || code, preset?.flow ?? draft.flow);
            fillSelect(currency, currencies, code => currencyLabels[code] || code, preset?.currency ?? draft.currency);
            fillSelect(country, countries, code => code + ' · ' + (countryLabels[code] || code), preset?.country ?? draft.country);
        };
        const fillMethods = (shopId, keepMethod, after) => {
            const items = shopId ? (map[shopId] || map[String(shopId)] || {}) : {};
            const keys = Object.keys(items);
            method.innerHTML = '';
            if (!shopId) {
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = '请先选择商户';
                opt.disabled = true;
                opt.selected = true;
                method.appendChild(opt);
                after?.();
                return;
            }
            if (!keys.length) {
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = '该商户暂无已开通的支付配置';
                opt.disabled = true;
                opt.selected = true;
                method.appendChild(opt);
                after?.();
                return;
            }
            const none = document.createElement('option');
            none.value = '';
            none.textContent = '不限制';
            const pickNone = keepMethod === '' || keepMethod === '0';
            none.selected = pickNone;
            method.appendChild(none);
            keys.forEach(id => {
                const opt = document.createElement('option');
                opt.value = id;
                opt.textContent = items[id];
                if (!pickNone && keepMethod && id === String(keepMethod)) opt.selected = true;
                method.appendChild(opt);
            });
            if (!pickNone && keepMethod && !keys.includes(String(keepMethod))) {
                none.selected = true;
            }
            after?.();
        };
        shop.addEventListener('change', () => fillMethods(shop.value, '', () => syncRoutingDims('', { flow: '', currency: '', country: '' })));
        method.addEventListener('change', () => syncRoutingDims(method.value, { flow: '', currency: '', country: '' }));
        fillMethods(shop.value, initialMethod, () => syncRoutingDims(method.value, initialMethod ? null : { flow: '', currency: '', country: '' }));
    })();
    </script>
    <?php if ($simulation):
        $routingSort = static function (array $a, array $b): int {
            $plan = strcmp((string) ($a['plan_sort'] ?? ''), (string) ($b['plan_sort'] ?? ''));
            if ($plan !== 0) {
                return $plan;
            }
            $method = strcmp((string) ($a['method_sort'] ?? ''), (string) ($b['method_sort'] ?? ''));
            if ($method !== 0) {
                return $method;
            }
            $priority = ((int) ($a['priority'] ?? 0)) <=> ((int) ($b['priority'] ?? 0));
            if ($priority !== 0) {
                return $priority;
            }

            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        };
        $routingHits = array_values(array_filter($simulation, static fn (array $row): bool => ($row['match'] ?? '') === '候选'));
        $routingMisses = array_values(array_filter($simulation, static fn (array $row): bool => ($row['match'] ?? '') !== '候选'));
        usort($routingHits, $routingSort);
        usort($routingMisses, $routingSort);
        $routingCapRegion = static function (array $row) use ($escape): string {
            if (!$row['id']) {
                return '—';
            }

            return $escape(($row['currency'] ?: '不限') . ' / ' . ($row['country'] ?: '不限'));
        };
        $routingFlowCell = static function (array $row) use ($flowLabel, $escape): string {
            $code = (string) ($row['flow'] ?? '');
            if ($code === '') {
                return '—';
            }

            return $escape($flowLabel($code));
        };
        $routingCapAmounts = static function (array $row) use ($escape): string {
            if (!$row['id']) {
                return '—';
            }
            $max = $row['maximum'] !== null && $row['maximum'] !== '' ? (string) (int) $row['maximum'] : '不限';

            return (int) $row['minimum'] . ' / ' . $escape($max);
        };
    ?>
        <?php if ($routingHits): ?>
            <details class="routing-sim-block" open>
                <summary>可路由渠道（<?= count($routingHits) ?>）</summary>
                <table><thead><tr>
                    <th>商户配置</th>
                    <?php if ($showMethodColumn): ?><th>支付配置</th><?php endif ?>
                    <th>渠道</th><th>形态</th><th>优先级 / 权重</th><th>币种 / IP限制</th><th>最小/最大（金额）</th><th>状态</th>
                </tr></thead><tbody>
                <?php foreach ($routingHits as $row): ?>
                    <tr>
                        <td><?= $escape($row['plan_label'] ?? '—') ?></td>
                        <?php if ($showMethodColumn): ?><td><?= $escape($row['method_label'] ?? '') ?></td><?php endif ?>
                        <td><?= $escape($row['name']) ?></td>
                        <td><?= $routingFlowCell($row) ?></td>
                        <td><?= (int) $row['priority'] ?> / <?= (int) $row['weight'] ?></td>
                        <td><?= $routingCapRegion($row) ?></td>
                        <td><?= $routingCapAmounts($row) ?></td>
                        <td><?= status_badge('可路由', 'ACTIVE') ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody></table>
            </details>
        <?php else: ?>
            <p class="muted" style="margin:12px 0 0" role="status">当前条件下<strong>没有</strong>可路由渠道。请检查：渠道是否启用、是否已配置该支付配置的渠道路由、分配模式与商户分配、金额是否在路由金额范围内。</p>
        <?php endif ?>
        <?php if ($routingMisses): ?>
            <details class="routing-sim-block" open>
                <summary>未命中渠道（<?= count($routingMisses) ?>）</summary>
                <table><thead><tr>
                    <th>商户配置</th>
                    <?php if ($showMethodColumn): ?><th>支付配置</th><?php endif ?>
                    <th>渠道</th><th>形态</th><th>优先级 / 权重</th><th>币种 / IP限制</th><th>最小/最大（金额）</th><th>原因</th>
                </tr></thead><tbody>
                <?php foreach ($routingMisses as $row): ?>
                    <tr>
                        <td><?= $escape($row['plan_label'] ?? '—') ?></td>
                        <?php if ($showMethodColumn): ?><td><?= $escape($row['method_label'] ?? '') ?></td><?php endif ?>
                        <td><?= $escape($row['name']) ?></td>
                        <td><?= $routingFlowCell($row) ?></td>
                        <td><?= (int) $row['priority'] ?> / <?= (int) $row['weight'] ?></td>
                        <td><?= $routingCapRegion($row) ?></td>
                        <td><?= $routingCapAmounts($row) ?></td>
                        <td><?= status_badge($row['match'], 'DRAFT') ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody></table>
            </details>
        <?php endif ?>
    <?php endif ?>
</section>