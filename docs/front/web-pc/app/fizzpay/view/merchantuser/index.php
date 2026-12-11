<?php
$scope = [];
parse_str(parse_url($url(), PHP_URL_QUERY) ?: '', $scope);
$importDraft = $importDraft ?? false;
?>
<?php if (!empty($viewDenied)): ?><p class="error" role="alert"><?= $escape($viewDenied) ?></p><?php endif ?>
<?php if (!empty($error)): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if (!empty($notice)): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
<div class="table-toolbar">
    <form class="ops-filters" method="get" style="margin:0;flex:1;min-width:0">
        <?php foreach ($scope as $name => $value): ?>
            <?php if ($name === 'shop' && $shopChoices) {
                continue;
            } ?>
            <?php if (in_array($name, ['imported', 'created', 'updated'], true)) {
                continue;
            } ?>
            <input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>">
        <?php endforeach ?>
        <?php if ($shopChoices): ?>
            <label>商户<select name="shop">
                <?php foreach ($shopChoices as $id => $label): ?>
                    <option value="<?= (int) $id ?>" <?= $shop === (int) $id ? 'selected' : '' ?>><?= $escape($label) ?></option>
                <?php endforeach ?>
            </select></label>
        <?php endif ?>
        <label>用户 ID / 姓名 / 邮箱<input name="q" value="<?= $escape($query) ?>" placeholder="merchantUserId"></label>
        <button>查询</button>
    </form>
    <?php if (!empty($canImport)): ?>
        <button type="button" data-open="merchant-user-import-dialog">批量导入</button>
    <?php endif ?>
</div>
<?php if (!empty($canImport)): ?>
<dialog id="merchant-user-import-dialog" class="dialog-wide" aria-labelledby="merchant-user-import-title"<?= $importDraft ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="merchant-user-import-title" style="margin:0">批量导入用户</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <p class="muted" style="margin:0 0 14px">下载 CSV 模板，按列填写后上传。单次最多 <?= (int) \app\fizzpay\service\MerchantUserDirectory::IMPORT_MAX_ROWS ?> 条；已存在的 <code>merchant_user_id</code> 将更新资料。</p>
    <form method="post" enctype="multipart/form-data" class="stack-form" style="margin:0;max-width:none">
        <input type="hidden" name="op" value="import_csv">
        <?php if (!empty($csrf)): ?><input type="hidden" name="csrf" value="<?= $escape($csrf) ?>"><?php endif ?>
        <p style="margin:0"><a class="button-secondary" href="<?= $escape($templateUrl) ?>">下载 CSV 模板</a></p>
        <label>上传 CSV 文件<input type="file" name="import_file" accept=".csv,text/csv" required></label>
        <div class="dialog-actions" style="width:100%">
            <button type="button" class="button-secondary" data-close>取消</button>
            <button type="submit">开始导入</button>
        </div>
    </form>
</dialog>
<?php endif ?>
<section>
    <table class="team-table">
        <thead>
        <tr>
            <th>商户用户 ID</th>
            <th>姓名</th>
            <th>邮箱</th>
            <th>手机</th>
            <th>证件类型</th>
            <th>证件号</th>
            <th>地址</th>
            <th>更新时间 UTC</th>
        </tr>
        </thead>
        <tbody>
        <?php if ($result['rows'] === []): ?>
            <tr><td colspan="8" class="muted">暂无用户档案</td></tr>
        <?php endif ?>
        <?php foreach ($result['rows'] as $row): ?>
            <tr>
                <td><code><?= $escape($row['merchant_user_id']) ?></code></td>
                <td><?= $escape($row['name'] !== '' ? $row['name'] : '—') ?></td>
                <td><?= $escape($row['email']) ?></td>
                <td><?= $escape($row['phone']) ?></td>
                <td><?= $escape($row['document_type'] !== '' ? $row['document_type'] : '—') ?></td>
                <td><?= $escape($row['document_number']) ?></td>
                <td><?= $escape($row['address'] !== '' ? $row['address'] : '—') ?></td>
                <td><?= $escape($row['updated_at']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <?php
    $paginationTotal = (int) $result['total'];
    $paginationPage = $number;
    $paginationPerPage = (int) $result['limit'];
    $paginationQuery = array_filter(['q' => $query, 'panel' => 1], static fn ($value): bool => $value !== '' && $value !== null);
    $paginationUrl = $url;
    require dirname(__DIR__) . '/partial/ops-pagination.php';
    ?>
</section>