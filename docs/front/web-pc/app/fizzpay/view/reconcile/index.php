<?php
use app\fizzpay\service\Finance;
use app\fizzpay\service\Money;
use app\fizzpay\service\Statements;

require __DIR__ . '/../status-badge.php';

$money = static fn (int|string $v, string $code): string => Money::display((int) $v, $code);
$query = parse_url($url(), PHP_URL_QUERY);
parse_str($query ?: '', $formScope);
$statusLabels = ['FINAL' => '正式账单', 'PROVISIONAL' => '临时账单'];
$scopeInputs = static function () use ($formScope, $shopChoices, $escape): void {
    foreach ($formScope as $name => $value) {
        if ($name !== 'shop' || !$shopChoices) {
            echo '<input type="hidden" name="' . $escape($name) . '" value="' . $escape($value) . '">';
        }
    }
};
?>
<?php
    $detailView = $detailView ?? false;
    $listUrl = $url([]);
?>
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($detailView): ?>
    <div class="section-heading" style="margin-bottom:16px">
        <a class="button-secondary" href="<?= $escape($listUrl) ?>">← 返回账单列表</a>
        <span class="muted">账单 #<?= (int) $statement['id'] ?> · <?= $escape(Statements::CYCLES[$statement['cycle']] ?? $statement['cycle']) ?></span>
    </div>
<?php else: ?>
<form method="get" class="ops-filters">
    <?php $scopeInputs(); ?>
    <?php if ($shopChoices): ?><label>商户<select name="shop" required><option value="">请选择商户</option><?php foreach ($shopChoices as $id => $label): ?><option value="<?= (int) $id ?>" <?= $shop === (int) $id ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label><?php endif ?>
    <label>币种<select name="currency"><?php foreach (Money::SYMBOLS as $code => $symbol): ?><option <?= $currency === $code ? 'selected' : '' ?>><?= $escape($code) ?></option><?php endforeach ?></select></label>
    <label>账单周期<select name="cycle"><?php foreach (Statements::CYCLES as $key => $label): ?><option value="<?= $escape($key) ?>" <?= $key === $cycle ? 'selected' : '' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label>
    <label>开始日期 UTC<input type="date" name="start" value="<?= $escape($start) ?>" required></label>
    <label>自定义结束日期 UTC<input type="date" name="end" value="<?= $escape($end) ?>"></label><button>查询</button>
</form>
<?php endif ?>
<?php if ($shop): ?>
    <?php if ($statement): $content = $statement['data']; $code = $statement['currency']; ?>
        <section><div class="section-heading"><h2><?= $escape($statement['starts']) ?> 至 <?= $escape($statement['ends']) ?> · <?= $escape($code) ?> · <?= $escape($statusLabels[$statement['status']]) ?></h2><a class="button-secondary" href="<?= $escape($url(['bill' => $statement['id'], 'file' => 'csv'])) ?>">下载此版本 CSV</a></div>
            <p class="muted">截止 <?= $escape($statement['cutoff']) ?> UTC · 版本 <?= (int) $statement['version'] ?> · 覆盖起点 <?= $escape($content['coverage'] ?? '暂无') ?></p>
            <table><thead><tr><th>余额类别</th><th>期初余额</th><th>本期增加</th><th>本期减少</th><th>期末余额</th></tr></thead><tbody>
                <?php foreach ($content['totals'] as $field => $total): ?><tr><td><?= $escape(Finance::COMPONENTS[$field]) ?></td><?php foreach (['opening','increase','decrease','closing'] as $key): ?><td><?= $escape($money($total[$key], $code)) ?></td><?php endforeach ?></tr><?php endforeach ?>
            </tbody></table>
        </section>
        <section><nav style="display:flex;width:auto;padding:0 0 12px;border:0"><a href="#entries">资金流水</a><a href="#references">订单汇总</a><a href="#checks">截止时核对</a></nav>
            <h2 id="entries">资金流水</h2><table><thead><tr><th>时间 UTC</th><th>订单或凭证</th><th>类型</th><th>变动前</th><th>变动</th><th>变动后</th></tr></thead><tbody>
                <?php if (!$content['entries']): ?><tr><td colspan="6" class="muted">本期暂无资金流水</td></tr><?php endif ?>
                <?php foreach ($content['entries'] as $entry): ?><tr><td><?= $escape($entry['created_at']) ?></td><td><?= $escape($entry['reference']) ?></td><td><?= $escape($entry['event']) ?> · <?= $escape(Finance::COMPONENTS[$entry['component']]) ?></td><td><?= $escape($money($entry['before_amount'], $code)) ?></td><td><?= $escape($money($entry['delta'], $code)) ?></td><td><?= $escape($money($entry['after_amount'], $code)) ?></td></tr><?php endforeach ?>
            </tbody></table>
        </section>
        <section id="references"><h2>订单汇总</h2><table><thead><tr><th>订单或凭证参考号</th><th>可用余额净变动</th></tr></thead><tbody><?php foreach ($content['references'] as $reference => $net): ?><tr><td><?= $escape($reference) ?></td><td><?= $escape($money($net, $code)) ?></td></tr><?php endforeach ?><?php if (!$content['references']): ?><tr><td colspan="2">暂无记录</td></tr><?php endif ?></tbody></table></section>
        <section id="checks"><h2>截止时核对</h2><table><thead><tr><th>余额类别</th><th>状态</th></tr></thead><tbody><?php foreach ($content['totals'] as $field => $total): ?><?php $checkLabel = !($content['coverage'] && $content['coverage'] <= $statement['starts']) ? '覆盖不足' : ($total['consistent'] ? '余额连续' : '余额不连续'); ?><tr><td><?= $escape(Finance::COMPONENTS[$field]) ?></td><td><?= status_badge_plain_label($checkLabel) ?></td></tr><?php endforeach ?></tbody></table></section>
    <?php endif ?>
    <?php if (!$detailView): ?>
    <section>
        <div class="section-heading">
            <h2>已生成账单 · <?= $escape($currency) ?></h2>
            <?php if ($csrf !== ''): ?>
                <form method="post" action="<?= $escape($url(['currency' => $currency, 'cycle' => $cycle, 'start' => $start, 'end' => $end])) ?>">
                    <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                    <button type="submit" class="button-secondary" name="generate" value="1">生成所选周期账单</button>
                </form>
            <?php endif ?>
        </div>
        <table class="team-table"><thead><tr><th>账单 ID</th><th>周期 UTC</th><th>类型</th><th>版本</th><th>状态</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$versions): ?><tr><td colspan="6" class="muted">暂无已生成账单</td></tr><?php endif ?>
        <?php foreach ($versions as $row): ?><tr><td><?= (int) $row['id'] ?></td><td><?= $escape($row['starts']) ?> 至 <?= $escape($row['ends']) ?></td><td><?= $escape(Statements::CYCLES[$row['cycle']]) ?></td><td><?= (int) $row['version'] ?></td><td><?= status_badge_code((string) $row['status'], $statusLabels) ?></td><td class="col-actions"><div class="table-actions"><a class="button-secondary" href="<?= $escape($url(['bill' => $row['id']])) ?>">查看</a></div></td></tr><?php endforeach ?>
    </tbody></table></section>
    <?php endif ?>
<?php endif ?>
