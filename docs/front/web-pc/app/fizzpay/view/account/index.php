<?php

use app\fizzpay\service\Finance;
use app\fizzpay\service\Money;
use app\fizzpay\service\Trades;

require __DIR__ . '/../status-badge.php';

$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$amount = static fn (int|string $value, string $code): string => Money::display((int) $value, $code);
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $esc($title) ?> · FizzPay</title>
    <link rel="stylesheet" href="/static/team.css?v=workspace-ui-65">
    <style>
        .amount-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(150px, 100%), 1fr)); gap: 12px; margin: 0 0 16px; }
        .page-toolbar-lead { display: flex; align-items: center; flex-wrap: wrap; gap: 10px 16px; }
        .overview-currency-toolbar { flex-direction: row; align-items: center; gap: 8px; margin: 0; font-size: 13px; font-weight: 550; color: var(--muted); }
        .overview-currency-toolbar select { min-width: 7.5rem; font-weight: 600; color: var(--text); }
        .overview-currency-tag { margin: 0; padding: 4px 10px; border-radius: 999px; border: 1px solid var(--border); background: var(--surface); font-size: 12px; font-weight: 600; }
        .overview-balance-shell { display: grid; gap: 20px; }
        .overview-balance-split {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            grid-auto-rows: auto;
            align-items: start;
            gap: 0;
            margin: 0;
        }
        @media (max-width: 860px) {
            .overview-balance-split {
                grid-template-columns: 1fr;
                gap: 0;
            }
            .overview-balance-pane + .overview-balance-pane { margin-top: 0; padding-top: 8px; }
            .overview-balance-shell .balance-fields {
                grid-template-columns: repeat(5, minmax(0, 1fr));
                min-width: 0;
            }
        }
        .overview-balance-pane {
            min-width: 0;
            padding: 8px clamp(16px, 2vw, 24px) 12px;
            display: flex;
            flex-direction: column;
            gap: 0;
            background: var(--surface);
        }
        .overview-balance-pane + .overview-balance-pane {
            padding: 8px clamp(16px, 2vw, 24px) 12px;
            border-left: 0;
        }
        .overview-pane-head {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px 14px;
            margin: 0 0 22px;
            min-height: 32px;
        }
        .overview-pane-head h3 { margin: 0; font-size: 13px; font-weight: 600; color: var(--muted); }
        .overview-pane-head select { min-width: 6.5rem; font-weight: 600; }
        .overview-pane-head--tabs {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
            margin-bottom: 20px;
            min-height: 4.75rem;
        }
        .overview-pane-head--tabs h3 { margin: 0 0 2px; }
        .overview-convert-toolbar {
            display: flex;
            align-items: center;
            width: 100%;
            margin: 0;
            padding: 2px 0 0;
            border-bottom: 0;
            min-height: calc(var(--control-height) + 4px);
        }
        .overview-convert-select {
            display: block;
            margin: 0;
            width: min(100%, 11rem);
        }
        .overview-convert-select select {
            width: 100%;
            min-width: 7.5rem;
            font-weight: 600;
            color: var(--text);
        }
        .overview-currency-tabs {
            margin: 0;
            flex-wrap: nowrap;
            border-right: 0;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: none;
        }
        .overview-currency-tabs::-webkit-scrollbar {
            display: none;
            width: 0;
            height: 0;
        }
        .funds-shell .funds-panel:has(.overview-balance-shell) { overflow-x: visible; }
        .overview-balance-pane-panels > [hidden],
        .overview-convert-panels > [hidden] { display: none !important; }
        .overview-currency-tabs a[aria-disabled="true"] {
            pointer-events: none;
            cursor: default;
        }
        .overview-available {
            display: grid;
            gap: 10px;
            padding: 0 0 26px;
            margin: 0 0 26px;
            border-bottom: 1px solid var(--border);
        }
        .overview-available span { color: var(--muted); font-size: 13px; line-height: 1.4; }
        .overview-available strong {
            font-size: clamp(18px, 2.2vw, 28px);
            line-height: 1.35;
            margin-top: 2px;
            font-variant-numeric: tabular-nums;
            color: var(--accent);
            white-space: nowrap;
            max-width: 100%;
        }
        .overview-balance-compose {
            margin: 0;
            overflow-x: hidden;
            max-width: 100%;
        }
        .overview-balance-shell h2 { margin: 0 0 18px; font-size: 1rem; font-weight: 600; line-height: 1.35; }
        .overview-balance-shell .balance-fields {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 14px 6px;
            margin: 0;
            width: 100%;
            min-width: 0;
        }
        .overview-balance-shell .balance-fields > div { display: grid; gap: 8px; min-width: 0; }
        .overview-balance-shell .balance-fields dt {
            margin: 0;
            font-size: clamp(11px, 1vw, 13px);
            font-weight: 550;
            color: var(--muted);
            line-height: 1.35;
        }
        .overview-balance-shell .balance-fields dd {
            margin: 0;
            font-size: clamp(10px, 0.95vw, 13px);
            font-weight: 600;
            line-height: 1.35;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        .amount-grid a, .amount-grid > div { display: grid; gap: 5px; min-width: 0; padding: 16px; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: inherit; text-decoration: none; }
        .amount-grid a:hover { border-color: var(--focus); }
        .amount-grid a[aria-current] { background: var(--accent-tint); border-color: var(--accent); }
        .amount-grid a[aria-current] strong { color: var(--accent); }
        .amount-grid strong { font-size: clamp(18px, 2.2vw, 25px); line-height: 1.25; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .amount-grid small { color: var(--muted); }
        .balance-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 16px; }
        .overview-balance-shell + .funds-block { margin-top: 8px; }
        .filter-bar a { align-self: center; }
        .order-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            gap: 12px 16px;
            align-items: start;
            border-bottom: 1px solid var(--border);
            padding: 12px 0;
        }
        .order-row:last-child { border-bottom: 0; padding-bottom: 0; }
        .order-row:first-child { padding-top: 0; }
        .order-row small { display: block; color: var(--muted); margin-top: 4px; font-size: 12px; line-height: 1.35; }
        .order-row small .tag { margin-top: 4px; }
        .order-row > div:first-child a {
            display: block;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            font-weight: 600;
        }
        .order-row > div:last-child { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .merchant-flow { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .merchant-flow-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-start; gap: 12px 16px; grid-column: 1 / -1; }
        .merchant-flow-toolbar p { margin: 0; font-size: 12px; color: var(--muted); }
        .merchant-flow-tabs { display: inline-flex; gap: 4px; padding: 3px; background: var(--raised); border-radius: 8px; }
        .merchant-flow-tabs button { border: 0; background: transparent; padding: 6px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; color: var(--muted); }
        .merchant-flow-tabs button[aria-selected="true"] { background: var(--surface); color: var(--accent); box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06); }
        .merchant-flow-card { min-width: 0; border: 1px solid var(--border); border-radius: 10px; padding: 16px 18px 12px; background: var(--surface); }
        .merchant-flow-card-title { margin: 0 0 4px; font-size: 14px; font-weight: 650; line-height: 1.35; }
        .merchant-flow-card .merchant-flow-sub { margin: 0 0 10px; font-size: 12px; color: var(--muted); }
        .merchant-flow-wrap { position: relative; height: 300px; width: 100%; }
        .merchant-flow-wrap canvas { display: block; width: 100% !important; height: 100% !important; }
        .merchant-flow-foot { margin-top: 10px; font-size: 12px; color: var(--muted); }
        @media (max-width: 920px) { .merchant-flow { grid-template-columns: 1fr; } }
        .merchant-recent-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .merchant-recent-row .merchant-recent-card {
            min-width: 0;
            margin: 0;
            padding: 16px 18px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--surface);
        }
        .merchant-recent-row .merchant-recent-card .section-heading { margin-bottom: 8px; }
        .merchant-recent-list { margin: 0; }
        @media (max-width: 920px) { .merchant-recent-row { grid-template-columns: 1fr; } }
    </style>
</head>
<body class="platform-team">
<div class="layout team-workspace"><main>
    <?php
        $overviewCurrencies = [];
        $overviewCurrencyCount = 0;
        if ($page === 'overview') {
            $overviewCurrencies = Money::accountOverviewCurrencies(array_keys($balances));
            $overviewCurrencyCount = count($overviewCurrencies);
            if ($overviewCurrencyCount > 0 && !isset($balances[$currency])) {
                $currency = $overviewCurrencies[0];
            }
        }
    ?>
    <div class="page-toolbar">
        <div class="page-toolbar-lead">
            <h1><?= $esc($title) ?></h1>
        </div>
        <?php if ($previewShops): ?>
            <form class="shop-picker" method="get">
                <input type="hidden" name="panel" value="1"><input type="hidden" name="page" value="<?= $esc($page) ?>">
                <label>当前商户<select name="shop"><?php foreach ($previewShops as $id => $name): ?><option value="<?= (int) $id ?>" <?= ((int) $id === $shop) ? 'selected' : '' ?>><?= $esc($name) ?></option><?php endforeach ?></select></label>
                <button class="button-secondary">查看</button>
            </form>
        <?php else: ?><span class="muted">当前商户 · <?= $esc($shopName) ?></span><?php endif ?>
    </div>
    <?php if ($error): ?><p class="error" role="alert"><?= $esc($error) ?></p><?php endif ?>
    <?php if ($notice): ?><p class="notice" role="status"><?= $esc($notice) ?></p><?php endif ?>
    <?php if ($page === 'overview'): ?>
        <section class="funds-shell" aria-label="账户余额">
            <div class="funds-panel">
                <?php
                $renderOverviewPane = static function (string $paneCurrency, array $componentRows) use ($esc, $amount): void {
                    ?>
                    <div class="overview-available">
                        <span>当前可用余额</span>
                        <strong><?= $esc($amount((int) ($componentRows['available'] ?? 0), $paneCurrency)) ?></strong>
                    </div>
                    <div class="overview-balance-compose">
                        <dl class="balance-fields">
                            <?php foreach (Finance::COMPONENTS as $field => $label): ?>
                                <div>
                                    <dt><?= $esc($label) ?></dt>
                                    <dd><?= $esc($amount((int) ($componentRows[$field] ?? 0), $paneCurrency)) ?></dd>
                                </div>
                            <?php endforeach ?>
                        </dl>
                    </div>
                    <?php
                };
                ?>
                <?php if ($overviewCurrencyCount > 0 && is_string($currency) && isset(Money::SYMBOLS[$currency])): ?>
                <div class="funds-block overview-balance-shell" data-overview-shell>
                    <div class="overview-balance-split">
                        <div class="overview-balance-pane" aria-label="原币种余额">
                            <div class="overview-pane-head overview-pane-head--tabs">
                                <h3>余额币种</h3>
                                <nav class="config-tabs overview-currency-tabs" role="tablist" aria-label="余额币种">
                                    <?php foreach ($overviewCurrencies as $code): ?>
                                        <?php if ($overviewCurrencyCount > 1): ?>
                                            <button type="button" role="tab" data-overview-balance-tab="<?= $esc($code) ?>" aria-selected="<?= $currency === $code ? 'true' : 'false' ?>" onclick="window.fizzpayOverviewPickBalance && fizzpayOverviewPickBalance(this.closest('[data-overview-shell]'), '<?= $esc($code) ?>')"><?= $esc($code) ?></button>
                                        <?php else: ?>
                                            <button type="button" role="tab" aria-selected="true" disabled><?= $esc($code) ?></button>
                                        <?php endif ?>
                                    <?php endforeach ?>
                                </nav>
                            </div>
                            <div class="overview-balance-pane-panels">
                                <?php foreach ($overviewCurrencies as $code): ?>
                                    <div data-overview-balance-panel="<?= $esc($code) ?>"<?= $currency !== $code ? ' hidden' : '' ?>>
                                        <?php $renderOverviewPane($code, $balances[$code]); ?>
                                    </div>
                                <?php endforeach ?>
                            </div>
                        </div>
                        <div class="overview-balance-pane" aria-label="换算币种余额">
                            <div class="overview-pane-head overview-pane-head--tabs">
                                <h3>换算币种</h3>
                                <div class="overview-convert-toolbar">
                                    <label class="overview-convert-select team-select">
                                        <select id="overview-convert-currency" aria-label="换算币种" onchange="window.fizzpayOverviewPickConvert && fizzpayOverviewPickConvert(this.closest('[data-overview-shell]'), this.value)">
                                            <?php foreach (Money::SYMBOLS as $code => $_symbol): ?>
                                                <option value="<?= $esc($code) ?>" <?= ($convertCurrency ?? 'CNY') === $code ? 'selected' : '' ?>><?= $esc($code) ?></option>
                                            <?php endforeach ?>
                                        </select>
                                    </label>
                                </div>
                            </div>
                            <div class="overview-convert-panels">
                                <?php foreach (Money::SYMBOLS as $code => $_symbol):
                                    $row = $convertedByTarget[$code] ?? ['components' => [], 'partial' => false];
                                    ?>
                                    <div data-overview-convert-panel="<?= $esc($code) ?>"<?= ($convertCurrency ?? 'CNY') !== $code ? ' hidden' : '' ?>>
                                        <?php $renderOverviewPane($code, $row['components'] ?? []); ?>
                                        <?php if (!empty($row['partial'])): ?>
                                            <p class="muted overview-convert-partial-hint" style="margin:12px 0 0;font-size:12px">部分币种暂无汇率（商户汇率或市场汇率），上表为可折算部分之和。</p>
                                        <?php endif ?>
                                    </div>
                                <?php endforeach ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif ?>
            </div>
        </section>
        <?php if (!empty($flowDirections)):
            $flowLabels = ['payin' => '收款', 'payout' => '付款'];
            $flowSubs = ['payin' => '成功入账金额（按日）', 'payout' => '有效出款金额（按日）'];
            $flowCurrencies = $flowChart['currencies'] ?? [];
            $flowDefault = in_array($currency, $flowCurrencies, true) ? $currency : ($flowCurrencies[0] ?? 'USDT');
            $flowJson = json_encode($flowChart, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
            ?>
        <section class="funds-shell" aria-label="收付款曲线">
            <div class="funds-panel">
                <div class="funds-block">
                    <div class="merchant-flow" data-merchant-flow>
                        <div class="merchant-flow-toolbar">
                            <?php if (count($flowCurrencies) > 1): ?>
                                <div class="merchant-flow-tabs" role="tablist" aria-label="图表币种">
                                    <?php foreach ($flowCurrencies as $code): ?>
                                        <button type="button" role="tab" data-flow-currency="<?= $esc($code) ?>" aria-selected="<?= $code === $flowDefault ? 'true' : 'false' ?>"><?= $esc($code) ?></button>
                                    <?php endforeach ?>
                                </div>
                            <?php elseif (count($flowCurrencies) === 1): ?>
                                <div class="merchant-flow-tabs" role="tablist" aria-label="图表币种">
                                    <button type="button" role="tab" data-flow-currency="<?= $esc($flowCurrencies[0]) ?>" aria-selected="true" disabled><?= $esc($flowCurrencies[0]) ?></button>
                                </div>
                            <?php endif ?>
                        </div>
                        <?php foreach ($flowDirections as $direction): ?>
                            <div class="merchant-flow-card">
                                <h2 class="merchant-flow-card-title"><?= $esc($flowLabels[$direction]) ?></h2>
                                <p class="merchant-flow-sub"><?= $esc($flowSubs[$direction]) ?></p>
                                <div class="merchant-flow-wrap">
                                    <canvas id="merchant-flow-<?= $esc($direction) ?>" aria-label="<?= $esc($flowLabels[$direction]) ?>趋势"></canvas>
                                </div>
                                <div class="merchant-flow-foot" data-flow-hint="<?= $esc($direction) ?>"></div>
                            </div>
                        <?php endforeach ?>
                    </div>
                </div>
            </div>
        </section>
        <textarea id="merchant-flow-data" hidden><?= $flowJson ?></textarea>
        <script>
        window.fizzpayDrawMerchantFlow = function (scope) {
            var root = (scope || document).querySelector('[data-merchant-flow]');
            var dataEl = document.getElementById('merchant-flow-data');
            if (!root || !dataEl || root.dataset.flowReady === '1' || root.dataset.flowLoading === '1') return;
            var payload;
            try { payload = JSON.parse(dataEl.value || dataEl.textContent || ''); } catch (e) { return; }
            root.dataset.flowLoading = '1';
            var labels = payload.labels || [];
            var selected = root.querySelector('[data-flow-currency][aria-selected="true"]');
            var currency = selected ? selected.getAttribute('data-flow-currency') : <?= json_encode($flowDefault, JSON_THROW_ON_ERROR) ?>;
            var lineColor = '#059669';
            var lineFill = 'rgba(5,150,105,0.1)';
            var series = { payin: { label: '收款' }, payout: { label: '付款' } };
            var charts = {};
            function pick(direction) {
                var bag = payload[direction] || {};
                return bag[currency] || labels.map(function () { return 0; });
            }
            function lineOptions() {
                return {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: { display: false },
                        tooltip: { callbacks: { label: function (ctx) { return ctx.formattedValue + ' ' + currency; } } }
                    },
                    scales: {
                        x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } },
                        y: { beginAtZero: true, grid: { color: 'rgba(148,163,184,0.2)' }, ticks: { maxTicksLimit: 5 } }
                    },
                    elements: {
                        line: { tension: 0.35, borderWidth: 2.5 },
                        point: { radius: 2.5, hoverRadius: 4 }
                    }
                };
            }
            function build() {
                if (typeof Chart !== 'function') return;
                Object.keys(series).forEach(function (direction) {
                    var canvas = document.getElementById('merchant-flow-' + direction);
                    if (!canvas) return;
                    var values = pick(direction);
                    var existing = typeof Chart.getChart === 'function' ? Chart.getChart(canvas) : null;
                    if (existing) existing.destroy();
                    if (charts[direction]) charts[direction].destroy();
                    charts[direction] = new Chart(canvas.getContext('2d'), {
                        type: 'line',
                        data: {
                            labels: labels,
                            datasets: [{
                                label: series[direction].label,
                                data: values,
                                borderColor: lineColor,
                                backgroundColor: lineFill,
                                fill: true,
                                pointBackgroundColor: lineColor
                            }]
                        },
                        options: lineOptions()
                    });
                    var hint = root.querySelector('[data-flow-hint="' + direction + '"]');
                    if (!hint) return;
                    var days = payload.days || [];
                    var range = days.length ? (days[0] + ' — ' + days[days.length - 1] + ' UTC') : '';
                    var peak = values.reduce(function (max, value) { return Math.max(max, value); }, 0);
                    hint.textContent = peak > 0
                        ? (range + ' · 峰值 ' + peak.toFixed(2) + ' ' + currency)
                        : (range + ' · 暂无数据');
                });
                root.dataset.flowReady = '1';
                root.dataset.flowLoading = '0';
            }
            root.querySelectorAll('[data-flow-currency]').forEach(function (button) {
                button.addEventListener('click', function () {
                    currency = button.getAttribute('data-flow-currency');
                    root.querySelectorAll('[data-flow-currency]').forEach(function (item) {
                        item.setAttribute('aria-selected', item === button ? 'true' : 'false');
                    });
                    build();
                });
            });
            if (typeof Chart === 'function') { build(); return; }
            var previousDefine = window.define;
            window.define = undefined;
            var loader = document.createElement('script');
            loader.src = '/static/chart.umd.min.js?v=2';
            loader.onload = function () {
                window.define = previousDefine;
                build();
            };
            loader.onerror = function () {
                window.define = previousDefine;
                root.dataset.flowLoading = '0';
            };
            document.head.appendChild(loader);
        };
        window.fizzpayDrawMerchantFlow(document);
        </script>
        <?php endif ?>
        <?php if (!empty($recentLists)): ?>
        <section class="funds-shell" aria-label="最近交易">
            <div class="funds-panel">
                <div class="merchant-recent-row">
                    <?php foreach (['payin', 'payout'] as $direction):
                        if (empty($recentLists[$direction])) {
                            continue;
                        }
                        $block = $recentLists[$direction];
                        $orders = $block['orders'];
                        $tradeUrl = '/fizzpay/trade/index.html?' . http_build_query(['panel' => 1, 'page' => $direction] + ($platform ? ['shop' => $shop] : ['merchant' => '1']));
                        ?>
                        <div class="merchant-recent-card">
                            <div class="section-heading">
                                <h2><?= $esc($block['heading']) ?></h2>
                                <button type="button" class="button-secondary" onclick='location.href=<?= json_encode($tradeUrl, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP) ?>'>查看全部</button>
                            </div>
                            <div class="merchant-recent-list">
                                <?php if (!$orders): ?><p class="muted" style="margin:0">暂无记录</p><?php endif ?>
                                <?php foreach ($orders as $order): ?>
                                    <div class="order-row">
                                        <div>
                                            <a href="<?= $esc($tradeUrl . '&trade=' . rawurlencode((string) $order['trade_no'])) ?>"><?= $esc($order['merchant_reference']) ?></a>
                                            <small><?= $esc($order['created_at']) ?> UTC</small>
                                        </div>
                                        <div>
                                            <?= $esc($amount($order['amount'], $order['currency'])) ?>
                                            <small><?= status_badge_code(strtoupper((string) $order['state']), Trades::STATE) ?></small>
                                        </div>
                                    </div>
                                <?php endforeach ?>
                            </div>
                        </div>
                    <?php endforeach ?>
                </div>
            </div>
        </section>
        <?php endif ?>
    <?php endif ?>
</main></div>
</body></html>
