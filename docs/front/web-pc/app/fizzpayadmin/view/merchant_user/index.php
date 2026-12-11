<?php
/** @var callable(array): string $url */
?>
<form class="ops-filters" method="get">
    <input type="hidden" name="panel" value="1">
    <label>商户
        <select name="shop">
            <option value="0" <?= $shopId === 0 ? 'selected' : '' ?>>全部商户</option>
            <?php foreach ($shopChoices as $id => $label): ?>
                <option value="<?= (int) $id ?>" <?= $shopId === (int) $id ? 'selected' : '' ?>><?= $escape($label) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>用户 ID / 姓名 / 邮箱 / 商户号<input name="q" value="<?= $escape($query) ?>" placeholder="merchantUserId"></label>
    <button>查询</button>
</form>
<section>
    <table class="team-table">
        <thead>
        <tr>
            <th>商户</th>
            <th>商户用户 ID</th>
            <th>姓名</th>
            <th>邮箱</th>
            <th>手机</th>
            <th>证件类型</th>
            <th>证件号</th>
            <th>更新时间 UTC</th>
        </tr>
        </thead>
        <tbody>
        <?php if ($result['rows'] === []): ?>
            <tr><td colspan="8" class="muted">暂无用户档案</td></tr>
        <?php endif ?>
        <?php foreach ($result['rows'] as $row): ?>
            <tr>
                <td><?= $escape($row['shop_name']) ?> <span class="muted">(<?= $escape($row['shop_code']) ?>)</span></td>
                <td><code><?= $escape($row['merchant_user_id']) ?></code></td>
                <td><?= $escape($row['name'] !== '' ? $row['name'] : '—') ?></td>
                <td><?= $escape($row['email']) ?></td>
                <td><?= $escape($row['phone']) ?></td>
                <td><?= $escape($row['document_type'] !== '' ? $row['document_type'] : '—') ?></td>
                <td><?= $escape($row['document_number']) ?></td>
                <td><?= $escape($row['updated_at']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <?php
    $paginationTotal = (int) $result['total'];
    $paginationPage = $number;
    $paginationPerPage = (int) $result['limit'];
    $paginationQuery = array_filter(['shop' => $shopId ?: null, 'q' => $query, 'panel' => 1], static fn ($v): bool => $v !== '' && $v !== null);
    $paginationUrl = $url;
    require dirname(__DIR__, 2) . '/../fizzpay/view/partial/ops-pagination.php';
    ?>
</section>