<?php include __DIR__ . '/nav.php';
$parseLabels = ['parsed' => '已解析', 'needs_manual' => '待手补'];
?>
<div class="page-toolbar">
<h1>文献</h1>
<div class="ops">
<span class="tag">当前版本 <?= (int) ($ms['literature_version_id'] ?? 0) ?></span>
<button type="button" class="paper-btn-primary" data-open="lit-search-dialog">检索文献</button>
<button type="button" class="button-secondary" data-open="lit-upload-dialog">上传 PDF</button>
<form method="post" class="inline-form"><input type="hidden" name="act" value="freeze"><button class="button-secondary" type="submit" data-confirm data-confirm-title="锁定文献版本" data-confirm-body="锁定后矩阵与写作将绑定此版本，确定？">锁定为新版本</button></form>
</div>
</div>
<dialog id="lit-search-dialog" aria-labelledby="lit-search-title">
<div class="section-heading ap-dialog-head">
<h2 id="lit-search-title" style="margin:0">检索文献</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<form method="post" class="stack" style="margin:0">
<input type="hidden" name="act" value="search">
<label>关键词<input name="q" value="agent" required></label>
<div class="checks">
<label>起始年<input name="year_from" type="number" value="2020"></label>
<label>结束年<input name="year_to" type="number" value="2026"></label>
</div>
<div class="checks">
<?php foreach ($sources as $s): ?><label><input type="checkbox" name="sources[]" value="<?= htmlspecialchars($s) ?>" checked><?= htmlspecialchars($s) ?></label><?php endforeach; ?>
</div>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">检索</button>
</div>
</form>
</dialog>
<dialog id="lit-upload-dialog" aria-labelledby="lit-upload-title">
<div class="section-heading ap-dialog-head">
<h2 id="lit-upload-title" style="margin:0">上传 PDF</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<p class="muted" style="margin:0 0 12px">单个 PDF。文件名含 bad 时需要手填标题和年份后才会纳入。</p>
<form method="post" enctype="multipart/form-data" class="stack" style="margin:0">
<input type="hidden" name="act" value="upload">
<label>PDF<input type="file" name="pdf" accept="application/pdf" required></label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">上传并解析</button>
</div>
</form>
</dialog>
<section>
<h2>命中，尚未入库</h2>
<?php if (!$hits): ?><p class="empty">还没有检索结果</p><?php else: ?>
<div class="table-scroll"><table class="ap-table ap-table--literature">
<thead><tr><th>题名</th><th class="col-src">来源</th><th class="col-year">年份</th><th class="col-actions">操作</th></tr></thead>
<tbody>
<?php foreach ($hits as $h): ?>
<tr>
<td class="lit-title"><?= htmlspecialchars($h['title']) ?></td>
<td class="col-src"><?= htmlspecialchars($h['source_code']) ?></td>
<td class="col-year num"><?= (int) $h['year'] ?></td>
<td class="col-actions">
<div class="table-actions"><form method="post"><input type="hidden" name="act" value="include"><input type="hidden" name="hit_id" value="<?= (int) $h['id'] ?>"><button type="submit">纳入</button></form></div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php endif; ?>
</section>
<section>
<h2>已入库</h2>
<p class="muted">「待手补」的文献在下一行填写标题与年份后点保存；已解析的可直接参与写作。</p>
<?php if (!$items): ?><p class="empty">还没有纳入文献</p><?php else: ?>
<div class="table-scroll"><table class="ap-table ap-table--literature">
<thead>
<tr>
<th class="lit-col-title">文献</th>
<th class="col-year">年份</th>
<th class="col-status">状态</th>
<th class="col-inc">纳入</th>
<th class="col-actions">操作</th>
</tr>
</thead>
<tbody>
<?php foreach ($items as $it):
    $status = (string) ($it['parse_status'] ?? '');
    $statusLabel = $parseLabels[$status] ?? $status;
    $needsManual = $status === 'needs_manual';
?>
<tr>
<td class="lit-title"><span class="lit-id">#<?= (int) $it['id'] ?></span><?= htmlspecialchars($it['title']) ?></td>
<td class="col-year num"><?= (int) $it['year'] ?: '—' ?></td>
<td class="col-status"><span class="tag <?= $needsManual ? 'tag-warn' : 'tag-progress' ?>"><?= htmlspecialchars($statusLabel) ?></span></td>
<td class="col-inc"><?= (int) $it['included'] ? '是' : '否' ?></td>
<td class="col-actions">
<div class="table-actions">
<?php if (!$needsManual): ?>
<form method="post"><input type="hidden" name="act" value="exclude"><input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>"><button class="button-secondary" type="submit">排除</button></form>
<?php else: ?>
<span class="muted lit-muted">先补录</span>
<?php endif; ?>
</div>
</td>
</tr>
<?php if ($needsManual): ?>
<tr class="lit-patch-row">
<td colspan="5">
<div class="lit-patch-bar">
<form method="post" class="lit-patch-form">
<input type="hidden" name="act" value="patch"><input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>">
<label>标题<input name="title" value="<?= htmlspecialchars($it['title']) ?>" required></label>
<label>年份<input name="year" type="number" min="1900" max="2100" value="<?= (int) $it['year'] ?: '' ?>" required></label>
<button class="button-secondary" type="submit">保存补录</button>
</form>
<form method="post" class="inline-form">
<input type="hidden" name="act" value="exclude"><input type="hidden" name="item_id" value="<?= (int) $it['id'] ?>">
<button class="button-secondary" type="submit">排除</button>
</form>
</div>
</td>
</tr>
<?php endif; ?>
<?php endforeach; ?>
</tbody>
</table></div>
<?php endif; ?>
</section>