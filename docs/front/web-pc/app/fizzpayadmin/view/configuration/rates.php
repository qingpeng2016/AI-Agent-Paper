<?php require __DIR__ . '/common.php';
$rateDraft = $error !== '' && (($_POST['op'] ?? '') === 'save');
?>
<dialog id="rate-create" class="dialog-wide" aria-labelledby="rate-create-title"<?= $rateDraft ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="rate-create-title" style="margin:0">新增汇率</h2>
        <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
    </div>
    <form method="post" class="ops-filters stack-form" style="margin:0">
        <?php $hidden('save'); ?>
        <label>基础币种<select name="sell"><?php $options($currencyOptions, $post['sell'] ?? 'BRL'); ?></select></label>
        <label>报价币种<select name="buy"><?php $options($currencyOptions, $post['buy'] ?? 'USD'); ?></select></label>
        <label>汇率<input name="rate" inputmode="decimal" required value="<?= $escape($post['rate'] ?? '') ?>"></label>
        <label>提现手续费（基点）<input type="number" min="0" max="9999" name="fee_bps" value="<?= $escape($post['fee_bps'] ?? '80') ?>" required></label>
        <label>生效时间 UTC<input type="datetime-local" name="effective_at" value="<?= $escape($post['effective_at'] ?? '') ?>"></label>
        <div class="dialog-actions" style="width:100%">
            <button type="button" class="button-secondary" data-close>取消</button>
            <button type="submit">保存</button>
        </div>
    </form>
</dialog>
<section class="merchant-panel">
    <div class="table-toolbar">
        <div>
            <h2 class="panel-title" style="margin:0">历史汇率</h2>
            <p class="muted" style="margin:4px 0 0">按币对与生效时间记录版本；新增后用于后续提现计价。</p>
        </div>
        <button type="button" data-open="rate-create">新增汇率</button>
    </div>
    <table><thead><tr><th>币对</th><th>汇率</th><th>手续费基点</th><th>生效 UTC</th></tr></thead><tbody>
    <?php if (!$rows): ?><tr><td colspan="4" class="muted">暂无汇率记录</td></tr><?php endif ?>
    <?php foreach ($rows as $row): ?>
        <tr>
            <td><?= $escape($row['sell_currency'] . ' / ' . $row['buy_currency']) ?></td>
            <td><?= $escape($row['rate']) ?></td>
            <td><?= (int) $row['fee_bps'] ?></td>
            <td><?= $escape($row['effective_at']) ?></td>
        </tr>
    <?php endforeach ?>
    </tbody></table>
</section>