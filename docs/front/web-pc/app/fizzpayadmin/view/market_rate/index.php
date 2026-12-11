<?php

use app\fizzpay\service\Money;

$fmtRate = static function (?string $rate, string $currency): string {
    if ($rate === null || $rate === '') {
        return '—';
    }
    $v = (float) $rate;
    $prec = Money::minorUnitScale($currency) ? 6 : 8;

    return rtrim(rtrim(number_format($v, $prec, '.', ''), '0'), '.');
};
?>
<section class="merchant-panel">
    <div class="table-toolbar" style="align-items:center;margin-bottom:12px">
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <h2 class="panel-title" style="margin:0">目标币种</h2>
            <form method="get" style="margin:0">
                <input type="hidden" name="panel" value="1">
                <select name="base" onchange="this.form.submit()" aria-label="目标币种">
                    <?php foreach ($baseOptions as $code => $label): ?>
                        <option value="<?= $escape($code) ?>" <?= $code === $base ? 'selected' : '' ?>><?= $escape($code) ?></option>
                    <?php endforeach ?>
                </select>
            </form>
        </div>
        <div style="display:flex;align-items:center;gap:12px;margin-left:auto;flex-wrap:wrap">
            <form method="post" style="margin:0">
                <input type="hidden" name="panel" value="1">
                <input type="hidden" name="base" value="<?= $escape($base) ?>">
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="op" value="sync">
                <button type="submit" class="button-secondary">立即同步</button>
            </form>
            <?php if ($lastSync): ?>
                <span class="muted" style="white-space:nowrap">最近同步：<?= $escape($lastSync['started_at']) ?> UTC</span>
            <?php endif ?>
        </div>
    </div>
    <?php if ($notice): ?><p class="notice"><?= $escape($notice) ?></p><?php endif ?>
    <table class="team-table">
        <thead>
        <tr>
            <th>币种</th>
            <th class="num">1 <?= $escape($base) ?> =</th>
            <th class="num">1 单位币种 ≈ <?= $escape($base) ?></th>
            <th class="num">较前收盘</th>
            <th>观测 UTC</th>
            <th>拉取 UTC</th>
        </tr>
        </thead>
        <tbody>
        <?php if (!$rows): ?>
            <tr><td colspan="6" class="muted">暂无数据，请等待定时任务或点击「立即同步」。</td></tr>
        <?php else: ?>
            <?php foreach ($rows as $row):
                $code = $row['quote_currency'];
                $chg = $row['change_percent'];
                $missing = !empty($row['missing']);
                ?>
                <tr>
                    <td><strong><?= $escape($code) ?></strong></td>
                    <?php if ($missing): ?>
                        <td colspan="5" class="muted">暂无第三方市场数据</td>
                    <?php else: ?>
                        <td class="num"><?= $escape($fmtRate($row['rate'], $code)) ?> <?= $escape($code) ?></td>
                        <td class="num"><?= $escape($fmtRate($row['inverse'], $base)) ?> <?= $escape($base) ?></td>
                        <td class="num"><?php if ($chg !== null && $chg !== ''): ?><?= $escape(number_format((float) $chg, 4, '.', '')) ?>%<?php else: ?>—<?php endif ?></td>
                        <td><?= $row['observed_at'] ? $escape($row['observed_at']) : '—' ?></td>
                        <td><?= $row['fetched_at'] ? $escape($row['fetched_at']) : '—' ?></td>
                    <?php endif ?>
                </tr>
            <?php endforeach ?>
        <?php endif ?>
        </tbody>
    </table>
</section>