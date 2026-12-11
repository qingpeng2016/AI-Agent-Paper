<?php include __DIR__ . '/nav.php';
$latest = $latestFile ?? null;
$columns = [];
$preview = [];
if ($latest) {
    $columns = is_array($latest['columns_json'] ?? null)
        ? $latest['columns_json']
        : (json_decode((string) ($latest['columns_json'] ?? ''), true) ?: []);
    $preview = is_array($latest['preview_json'] ?? null)
        ? $latest['preview_json']
        : (json_decode((string) ($latest['preview_json'] ?? ''), true) ?: []);
    $preview = array_slice($preview, 0, 30);
}
$isNumericCol = static function (array $rows, int $colIndex): bool {
    if ($rows === []) {
        return true;
    }
    foreach ($rows as $row) {
        $v = trim((string) ($row[$colIndex] ?? ''));
        if ($v !== '' && !is_numeric($v)) {
            return false;
        }
    }
    return true;
};
?>
<div class="page-toolbar">
<h1>数据与沙箱</h1>
<div class="ops">
<button type="button" class="paper-btn-primary" data-open="data-upload-dialog">上传 CSV</button>
<?php if ($latest): ?><button type="button" class="button-secondary" data-open="data-run-dialog">运行统计</button><?php endif; ?>
<form method="post" class="inline-form">
<input type="hidden" name="act" value="load_demo">
<button class="button-secondary" type="submit">载入示例数据</button>
</form>
</div>
</div>
<dialog id="data-run-dialog" aria-labelledby="data-run-title">
<div class="section-heading ap-dialog-head">
<h2 id="data-run-title" style="margin:0">运行统计</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<p class="muted" style="margin:0 0 12px">按当前数据跑 Mock 统计（扣 1 次额度）。结果供「结果」章与论点账本引用。</p>
<form method="post" class="stack" style="margin:0">
<input type="hidden" name="act" value="run">
<label>图类型
<select name="chart"><option>bar</option><option>line</option><option>box</option><option>scatter</option></select>
</label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">运行</button>
</div>
</form>
</dialog>
<p class="muted">上传实验或调查用的 CSV，在沙箱里跑描述统计；结果会供「结果」章与论点账本引用，不会凭空编数字。</p>
<dialog id="data-upload-dialog" class="dialog-wide" aria-labelledby="data-upload-title">
<div class="section-heading ap-dialog-head">
<h2 id="data-upload-title" style="margin:0">上传 CSV</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<p class="muted" style="margin:0 0 12px">第一行是表头。方案里写了「分数」时，表头必须包含 <code>score</code> 列。</p>
<form method="post" class="stack stack-wide upload-csv" style="margin:0">
<input type="hidden" name="act" value="upload">
<label>粘贴 CSV<textarea name="csv" rows="10" class="mono wide-csv" placeholder="participant_id,group,score…"><?= htmlspecialchars(trim((string) ($demoCsv ?? ''))) ?></textarea></label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">上传并替换当前数据</button>
</div>
</form>
</dialog>

<section class="dataset-panel">
<div class="section-head">
<h2>数据预览</h2>
<?php if ($latest): ?><span class="tag tag-progress">当前版本 #<?= (int) $latest['id'] ?></span><?php endif; ?>
</div>
<?php if (!$latest || !$columns): ?>
<p class="empty">还没有数据。可点工具栏「载入示例数据」或「上传 CSV」；这里会显示列名和<strong>前 30 行</strong>。</p>
<?php else: ?>
<dl class="meta-grid">
<div><dt>列数</dt><dd><?= count($columns) ?></dd></div>
<div><dt>预览行数</dt><dd><?= count($preview) ?> / 最多 30</dd></div>
<div><dt>上传时间</dt><dd><?= htmlspecialchars(substr((string) ($latest['created_at'] ?? ''), 0, 19)) ?></dd></div>
<div><dt>校验</dt><dd class="mono"><?= htmlspecialchars(substr((string) ($latest['sha256'] ?? ''), 0, 10)) ?>…</dd></div>
</dl>
<p class="muted dataset-hint">下表第一列 <b>#</b> 是预览序号；<b><?= htmlspecialchars((string) $columns[0]) ?></b> 等列才是你的数据值。</p>
<div class="dataset-table-wrap table-scroll">
<table class="ap-table ap-table--data">
<thead>
<tr>
<th class="col-idx">#</th>
<?php foreach ($columns as $col): ?><th><?= htmlspecialchars((string) $col) ?></th><?php endforeach; ?>
</tr>
</thead>
<tbody>
<?php foreach ($preview as $rowIndex => $line): ?>
<tr>
<td class="col-idx"><?= (int) $rowIndex + 1 ?></td>
<?php foreach ($columns as $colIndex => $col): ?>
<?php $cell = (string) ($line[$colIndex] ?? ''); ?>
<td class="<?= $isNumericCol($preview, (int) $colIndex) ? 'num' : '' ?>"><?= htmlspecialchars($cell) ?></td>
<?php endforeach; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php if (count($files ?? []) > 1): ?>
<p class="muted">历史上传 <?= count($files) ?> 次；预览始终对应当前最新一次上传。</p>
<?php endif; ?>
<?php endif; ?>
</section>

<section>
<div class="section-head"><h2 style="margin:0">统计结果</h2></div>
<?php if (!$runs): ?><p class="empty">还没有成功的统计。先上传数据，再点工具栏「运行统计」。</p><?php endif; ?>
<ul class="run-list">
<?php foreach ($runs as $r): ?>
<li>
<span class="tag"><?= htmlspecialchars($r['chart']) ?></span>
<span class="run-time muted"><?= htmlspecialchars(substr((string) ($r['created_at'] ?? ''), 0, 19)) ?></span>
<code class="run-stats"><?= htmlspecialchars((string) $r['stats_json']) ?></code>
</li>
<?php endforeach; ?>
</ul>
</section>