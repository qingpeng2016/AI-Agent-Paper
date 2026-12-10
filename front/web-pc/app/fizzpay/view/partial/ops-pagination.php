<?php
declare(strict_types=1);

/**
 * 列表底部分页（筛选区仅保留「查询」，分页控件统一在表格下方）。
 *
 * @var callable $paginationUrl fn(array $params): string
 * @var array<string, scalar|null> $paginationQuery 保留的查询参数（不含 number、size）
 * @var int $paginationTotal
 * @var int $paginationPage
 * @var int|null $paginationSize 当前每页条数
 * @var int[]|null $paginationSizes 非空时展示每页条数选择器
 */
$paginationPage = max(1, (int) ($paginationPage ?? 1));
$paginationTotal = max(0, (int) ($paginationTotal ?? 0));
$paginationQuery = $paginationQuery ?? [];
$paginationSizes = $paginationSizes ?? null;
$paginationSize = isset($paginationSize) ? (int) $paginationSize : null;
$showSizePicker = is_array($paginationSizes) && $paginationSizes !== [] && $paginationSize !== null;
$perPage = $showSizePicker ? $paginationSize : (isset($paginationPerPage) ? (int) $paginationPerPage : null);
$hasMore = $perPage && $paginationPage * $perPage < $paginationTotal;

$buildUrl = static function (int $page, ?int $size = null) use ($paginationUrl, $paginationQuery, $paginationSize): string {
    $params = $paginationQuery + ['number' => $page];
    if ($size ?? $paginationSize) {
        $params['size'] = $size ?? $paginationSize;
    }

    return $paginationUrl($params);
};
?>
<footer class="ops-pagination" role="navigation" aria-label="列表分页">
    <div class="ops-pagination-bar">
        <span class="ops-pagination-summary">共 <?= (int) $paginationTotal ?> 条 · 第 <?= (int) $paginationPage ?> 页<?php if (!$showSizePicker && $perPage): ?> · 每页 <?= (int) $perPage ?> 条<?php endif ?></span>
        <?php if ($paginationPage > 1): ?><a href="<?= $escape($buildUrl($paginationPage - 1)) ?>">上一页</a><?php endif ?>
        <?php if ($hasMore): ?><a href="<?= $escape($buildUrl($paginationPage + 1)) ?>">下一页</a><?php endif ?>
        <?php if ($showSizePicker): ?>
            <form method="get" class="ops-pagination-size">
                <?php foreach ($paginationQuery as $name => $value): ?>
                    <?php if ($value === '' || $value === null) continue; ?>
                    <input type="hidden" name="<?= $escape((string) $name) ?>" value="<?= $escape((string) $value) ?>">
                <?php endforeach ?>
                <input type="hidden" name="number" value="1">
                <label>每页条数<select name="size" onchange="this.form.submit()"><?php foreach ($paginationSizes as $limit): ?>
                    <option value="<?= (int) $limit ?>" <?= $paginationSize === (int) $limit ? 'selected' : '' ?>><?= (int) $limit ?></option>
                <?php endforeach ?></select></label>
            </form>
        <?php endif ?>
    </div>
</footer>