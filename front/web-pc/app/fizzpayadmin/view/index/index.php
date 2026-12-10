<?php

use app\fizzpay\service\Money;
use app\fizzpay\service\PlatformProfit;

$summary = $platformProfit['summary'] ?? ['today' => [], 'month' => [], 'all' => []];
$rollup = $platformProfit['rollup'] ?? ['orders_today' => 0, 'orders_month' => 0, 'orders_all' => 0, 'currencies' => []];
$chart = $platformProfit['chart'] ?? ['days' => [], 'labels' => [], 'currencies' => [], 'merchant_fee' => [], 'channel_fee' => [], 'profit' => []];
$currencies = $rollup['currencies'] ?? [];
$hasProfit = $currencies !== [];
$defaultChartCurrency = $chart['currencies'][0] ?? ($currencies[0] ?? 'USDT');
$chartJson = json_encode($chart, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

$fmtCell = static function (?array $row, string $code) use ($escape): string {
    if ($row === null) {
        return '—';
    }

    return $escape(Money::formatMajor((int) $row['profit'], $code));
};
?>
<script src="/static/chart.umd.min.js?v=1"></script>
<section class="funds-shell" aria-label="运营工作台">
    <div class="funds-panel">
        <div class="funds-block profit-dash">
            <div class="pd-head">
                <h2>平台利润（手续费）</h2>
                <p>商户手续费 − 渠道成本 = 平台毛利（分币种，不做汇兑合计）。</p>
            </div>

            <?php if (!$hasProfit): ?>
                <p style="margin:0;color:#6b7280">暂无已结算手续费数据。</p>
            <?php else: ?>
                <div class="pd-kpi-row">
                    <?php foreach ($summary['all'] as $row): ?>
                        <div class="pd-kpi">
                            <label>累计利润 · <?= $escape($row['currency']) ?></label>
                            <strong><?= $escape(Money::formatMajor((int) $row['profit'], $row['currency'])) ?></strong>
                        </div>
                    <?php endforeach ?>
                    <div class="pd-kpi pd-kpi-neutral">
                        <label>累计笔数</label>
                        <strong><?= (int) $rollup['orders_all'] ?></strong>
                    </div>
                </div>

                <div class="pd-charts-row" data-profit-charts>
                    <div class="pd-charts-toolbar">
                        <p>近 <?= count($chart['labels']) ?> 日 · 分币种曲线（左：商户手续费，右：总流水）</p>
                        <?php if (count($chart['currencies']) > 1): ?>
                            <div class="pd-tabs" role="tablist" aria-label="图表币种">
                                <?php foreach ($chart['currencies'] as $code): ?>
                                    <button type="button" role="tab" data-currency="<?= $escape($code) ?>" aria-selected="<?= $code === $defaultChartCurrency ? 'true' : 'false' ?>"><?= $escape($code) ?></button>
                                <?php endforeach ?>
                            </div>
                        <?php endif ?>
                    </div>
                    <div class="pd-chart-card">
                        <h3>商户手续费</h3>
                        <p class="pd-chart-sub">向商户收取（按日）</p>
                        <div class="pd-chart-wrap">
                            <canvas id="profit-chart-fee" aria-label="商户手续费趋势"></canvas>
                        </div>
                        <div class="pd-chart-foot"><span data-fee-hint></span></div>
                    </div>
                    <div class="pd-chart-card">
                        <h3>总流水</h3>
                        <p class="pd-chart-sub">收款入账 + 有效出款金额（按日）</p>
                        <div class="pd-chart-wrap">
                            <canvas id="profit-chart-volume" aria-label="总流水趋势"></canvas>
                        </div>
                        <div class="pd-chart-foot"><span data-volume-hint></span></div>
                    </div>
                </div>

                <div class="pd-table-card">
                    <h3>分时段汇总</h3>
                    <table class="pd-table">
                        <thead>
                        <tr>
                            <th>时段</th>
                            <th>币种</th>
                            <th class="num">平台利润</th>
                            <th class="num">商户手续费</th>
                            <th class="num">渠道成本</th>
                            <th class="num">笔数</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php
                        $periods = [
                            ['今日 UTC', $summary['today'], (int) $rollup['orders_today']],
                            ['近 30 日', $summary['month'], (int) $rollup['orders_month']],
                            ['累计', $summary['all'], (int) $rollup['orders_all']],
                        ];
                        foreach ($periods as [$plabel, $rows, $orders]):
                            $by = PlatformProfit::indexByCurrency($rows);
                            foreach ($currencies as $ci => $code):
                                $row = $by[$code] ?? null;
                                ?>
                                <tr>
                                    <?php if ($ci === 0): ?>
                                        <td rowspan="<?= count($currencies) ?>"><?= $escape($plabel) ?><br><small style="color:#6b7280"><?= $orders ?> 笔</small></td>
                                    <?php endif ?>
                                    <td><?= $escape($code) ?></td>
                                    <td class="num profit-col"><?= $fmtCell($row, $code) ?></td>
                                    <td class="num"><?= $row ? $escape(Money::formatMajor((int) $row['merchant_fee'], $code)) : '—' ?></td>
                                    <td class="num"><?= $row ? $escape(Money::formatMajor((int) $row['channel_fee'], $code)) : '—' ?></td>
                                    <td class="num"><?= $row ? (int) $row['orders'] : '—' ?></td>
                                </tr>
                            <?php endforeach;
                        endforeach ?>
                        </tbody>
                    </table>
                </div>

                <script type="application/json" id="profit-chart-data"><?= $chartJson ?></script>
                <script>
                (function () {
                    if (typeof Chart === 'undefined') return;
                    const root = document.querySelector('[data-profit-charts]');
                    const dataEl = document.getElementById('profit-chart-data');
                    const canvasFee = document.getElementById('profit-chart-fee');
                    const canvasVol = document.getElementById('profit-chart-volume');
                    if (!root || !dataEl || !canvasFee || !canvasVol) return;
                    let payload;
                    try { payload = JSON.parse(dataEl.textContent); } catch (e) { return; }
                    const labels = payload.labels || [];
                    if (!labels.length) return;

                    let currency = <?= json_encode($defaultChartCurrency, JSON_THROW_ON_ERROR) ?>;
                    const feeHint = root.querySelector('[data-fee-hint]');
                    const volHint = root.querySelector('[data-volume-hint]');
                    let chartFee;
                    let chartVol;

                    function pick(key) {
                        return (payload[key] && payload[key][currency]) ? payload[key][currency] : labels.map(() => 0);
                    }

                    function lineOptions(color, fill) {
                        return {
                            responsive: true,
                            maintainAspectRatio: false,
                            interaction: { mode: 'index', intersect: false },
                            plugins: {
                                legend: { display: false },
                                tooltip: {
                                    callbacks: {
                                        label(ctx) {
                                            return ctx.formattedValue + ' ' + currency;
                                        },
                                    },
                                },
                            },
                            scales: {
                                x: {
                                    grid: { display: false },
                                    ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 },
                                },
                                y: {
                                    beginAtZero: true,
                                    grid: { color: 'rgba(148,163,184,0.2)' },
                                    ticks: { maxTicksLimit: 5 },
                                },
                            },
                            elements: {
                                line: { tension: 0.35, borderWidth: 2.5 },
                                point: { radius: 2.5, hoverRadius: 4 },
                            },
                        };
                    }

                    function build() {
                        const fees = pick('merchant_fee');
                        const volume = pick('volume');
                        if (chartFee) chartFee.destroy();
                        if (chartVol) chartVol.destroy();
                        chartFee = new Chart(canvasFee.getContext('2d'), {
                            type: 'line',
                            data: {
                                labels,
                                datasets: [{
                                    label: '商户手续费',
                                    data: fees,
                                    borderColor: '#059669',
                                    backgroundColor: 'rgba(5,150,105,0.1)',
                                    fill: true,
                                    pointBackgroundColor: '#059669',
                                }],
                            },
                            options: lineOptions('#059669'),
                        });
                        chartVol = new Chart(canvasVol.getContext('2d'), {
                            type: 'line',
                            data: {
                                labels,
                                datasets: [{
                                    label: '总流水',
                                    data: volume,
                                    borderColor: '#2563eb',
                                    backgroundColor: 'rgba(37,99,235,0.1)',
                                    fill: true,
                                    pointBackgroundColor: '#2563eb',
                                }],
                            },
                            options: lineOptions('#2563eb'),
                        });
                        const days = payload.days || [];
                        const range = days.length ? (days[0] + ' — ' + days[days.length - 1] + ' UTC') : '';
                        const maxFee = Math.max(...fees, 0);
                        const maxVol = Math.max(...volume, 0);
                        if (feeHint) {
                            feeHint.textContent = maxFee > 0
                                ? (range + ' · 峰值 ' + maxFee.toFixed(2) + ' ' + currency)
                                : range + ' · 暂无手续费';
                        }
                        if (volHint) {
                            volHint.textContent = maxVol > 0
                                ? (range + ' · 峰值 ' + maxVol.toFixed(2) + ' ' + currency)
                                : range + ' · 暂无流水';
                        }
                    }

                    root.querySelectorAll('.pd-tabs button').forEach((btn) => {
                        btn.addEventListener('click', () => {
                            currency = btn.getAttribute('data-currency');
                            root.querySelectorAll('.pd-tabs button').forEach((b) => {
                                b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
                            });
                            build();
                        });
                    });

                    build();
                })();
                </script>
            <?php endif ?>
        </div>
        <div class="funds-block">
            <h2>冻结中的资金</h2>
            <p class="muted" style="margin:0 0 12px">交易资金超过 30 分钟仍未结算或释放时显示在此处。</p>
            <?php if (!$alerts): ?><p style="margin:0">当前没有达到告警阈值的冻结资金。</p><?php else: ?>
                <table><thead><tr><th>商户</th><th>币种</th><th>冻结金额</th><th>最近变动 UTC</th></tr></thead><tbody>
                <?php foreach ($alerts as $row): ?><tr><td><?= $escape($row['name']) ?></td><td><?= $escape($row['currency']) ?></td><td><?= $escape(Money::display((int) $row['frozen'], $row['currency'])) ?></td><td><?= $escape($row['changed_at']) ?></td></tr><?php endforeach ?>
                </tbody></table>
            <?php endif ?>
        </div>
        <?php if ($links): ?>
        <div class="funds-block">
            <h2>快捷入口</h2>
            <div class="ops-links"><?php foreach ($links as $link): ?>
                <a href="<?= $escape($link['url']) ?>" target="_top"><strong><?= $escape($link['name']) ?> →</strong><small><?= $escape($link['description']) ?></small></a>
            <?php endforeach ?></div>
        </div>
        <?php endif ?>
    </div>
</section>