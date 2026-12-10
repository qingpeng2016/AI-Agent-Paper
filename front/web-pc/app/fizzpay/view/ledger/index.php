<?php
use app\fizzpay\service\Ledger;
use app\fizzpay\service\Money;

$signed = static function (int $amount, string $currency): string {
    $text = Money::display($amount, $currency);

    return $amount > 0 ? '+' . $text : $text;
};
?>
<style>
    .ledger-table th.num,
    .ledger-table td.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .ledger-delta-up { color: var(--ok, #1b7f4a); }
    .ledger-delta-down { color: var(--danger, #c62828); }
    .ledger-delta-flat { color: inherit; }
    .ledger-ref { word-break: break-all; }
</style>
<p class="muted"><?= $operations ? '汇总全部商户的余额变动。可用、冻结、应收、滚动保证金与固定保证金都会记在这里，时间均为 UTC。' : '本店全部余额变动：可用、冻结、应收、滚动保证金与固定保证金。时间均为 UTC。' ?></p>
<form class="ops-filters" method="get" action="<?= $escape($formAction) ?>">
    <input type="hidden" name="panel" value="1">
    <?php if (!$operations && empty($platform)): ?><input type="hidden" name="merchant" value="1"><?php endif ?>
    <?php if ($operations): ?>
        <label>商户<select name="shop"><option value="0">全部商户</option><?php foreach ($shopChoices as $id => $label): ?><option value="<?= (int) $id ?>" <?= (int) $shop === (int) $id ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label>
    <?php elseif (!empty($platform) && $shopChoices): ?>
        <input type="hidden" name="shop" value="<?= (int) $shop ?>">
    <?php endif ?>
    <label>币种<select name="currency"><option value="">全部</option><?php foreach ($currencies as $code): ?><option value="<?= $escape($code) ?>" <?= $currency === $code ? 'selected' : '' ?>><?= $escape($code) ?></option><?php endforeach ?></select></label>
    <label>余额类型<select name="component"><option value="">全部</option><?php foreach ($components as $code => $label): ?><option value="<?= $escape($code) ?>" <?= $component === $code ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label>
    <label>单号 / 业务<input name="q" value="<?= $escape($keyword) ?>" placeholder="关联单号或业务"></label>
    <label>开始<input type="date" name="start" value="<?= $escape($start) ?>"></label>
    <label>结束<input type="date" name="end" value="<?= $escape($end) ?>"></label>
    <button>查询</button>
</form>
<section><table class="team-table ledger-table"><thead><tr>
    <th>时间 UTC</th>
    <?php if ($operations): ?><th>商户</th><?php endif ?>
    <th>余额类型</th>
    <th>业务</th>
    <th>关联单号</th>
    <th class="num">变动</th>
    <th class="num">变动前</th>
    <th class="num">变动后</th>
</tr></thead><tbody>
<?php if (!$result['rows']): ?><tr><td colspan="<?= $operations ? 8 : 7 ?>" class="muted">暂无资金流水</td></tr><?php endif ?>
<?php foreach ($result['rows'] as $row):
    $delta = (int) $row['delta'];
    $deltaClass = $delta > 0 ? 'ledger-delta-up' : ($delta < 0 ? 'ledger-delta-down' : 'ledger-delta-flat');
    $currencyCode = (string) $row['currency'];
?>
<tr>
    <td><?= $escape($row['created_at']) ?></td>
    <?php if ($operations): ?><td><?= $escape($row['shop_name']) ?></td><?php endif ?>
    <td><?= $escape(Ledger::COMPONENTS[$row['component']] ?? (string) $row['component']) ?></td>
    <td><?= $escape($row['event']) ?></td>
    <td class="ledger-ref"><?= $escape($row['reference']) ?></td>
    <td class="num <?= $deltaClass ?>"><?= $escape($signed($delta, $currencyCode)) ?></td>
    <td class="num"><?= $escape(Money::display((int) $row['before_amount'], $currencyCode)) ?></td>
    <td class="num"><?= $escape(Money::display((int) $row['after_amount'], $currencyCode)) ?></td>
</tr>
<?php endforeach ?>
</tbody></table>
<?php
    $paginationTotal = (int) $result['total'];
    $paginationPage = $number;
    $paginationPerPage = (int) $result['limit'];
    $paginationQuery = array_filter([
        'shop' => $operations ? $shop : (!empty($platform) ? $shop : null),
        'currency' => $currency,
        'component' => $component,
        'q' => $keyword,
        'start' => $start,
        'end' => $end,
        'panel' => 1,
        'merchant' => (!$operations && empty($platform)) ? 1 : null,
    ], static fn ($value): bool => $value !== '' && $value !== null);
    $paginationUrl = $url;
    require dirname(__DIR__) . '/partial/ops-pagination.php';
?>
</section>
