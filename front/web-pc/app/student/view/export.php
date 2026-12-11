<?php include __DIR__ . '/nav.php';
$en = ($uiLang ?? 'zh') === 'en';
$gates = ['passed' => $en ? 'Passed' : '已通过', 'blocked' => $en ? 'Blocked' : '未通过核对', 'open' => $en ? 'Open' : '未核对'];
$openExportDialog = !empty($_GET['new']);
?>
<div class="page-toolbar">
<h1><?= $en ? 'Export' : '导出' ?></h1>
<div class="ops"><button type="button" class="paper-btn-primary" data-open="export-create-dialog"><?= $en ? 'New export' : '新建导出' ?></button></div>
</div>
<dialog id="export-create-dialog" aria-labelledby="export-create-title"<?= $openExportDialog ? ' data-reopen' : '' ?>>
<div class="section-heading ap-dialog-head">
<h2 id="export-create-title" style="margin:0"><?= $en ? 'Choose formats' : '选择导出格式' ?></h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="<?= $en ? 'Close' : '关闭' ?>">×</button>
</div>
<p class="muted" style="margin:0 0 12px"><?= $en ? 'If verify did not pass, files are still downloadable with a notice at the top.' : '未通过核对时仍可下载，文首会写明「未通过核对」，并附 AI 使用说明。' ?></p>
<form method="post" class="stack export-form" style="margin:0">
<div class="chip-row" role="group" aria-label="<?= $en ? 'Formats' : '导出格式' ?>">
<label class="chip"><input type="checkbox" name="formats[]" value="md" checked><span>Markdown</span></label>
<label class="chip"><input type="checkbox" name="formats[]" value="bibtex" checked><span>BibTeX</span></label>
<label class="chip"><input type="checkbox" name="formats[]" value="docx"><span>Word</span></label>
<label class="chip"><input type="checkbox" name="formats[]" value="latex"><span>LaTeX</span></label>
</div>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close><?= $en ? 'Cancel' : '取消' ?></button>
<button type="submit"><?= $en ? 'Start export' : '开始导出' ?></button>
</div>
</form>
</dialog>
<section>
<div class="section-head">
<h2 style="margin:0"><?= $en ? 'Export history' : '导出历史' ?></h2>
</div>
<?php if (!$exports): ?>
<p class="empty"><?= $en ? 'No exports yet. Use “New export” above.' : '还没有导出文件，点工具栏「新建导出」。' ?></p>
<?php else: ?>
<div class="table-scroll">
<table class="ap-table">
<thead>
<tr><th><?= $en ? 'Status' : '状态' ?></th><th><?= $en ? 'Time' : '时间' ?></th><th class="col-actions"><?= $en ? 'File' : '文件' ?></th></tr>
</thead>
<tbody>
<?php foreach ($exports as $e): ?>
<tr>
<td><span class="tag <?= $e['gate_status'] === 'blocked' ? 'tag-bad' : 'tag-progress' ?>"><?= htmlspecialchars($gates[$e['gate_status']] ?? $e['gate_status']) ?></span></td>
<td class="nowrap"><?= htmlspecialchars(substr((string) $e['created_at'], 0, 19)) ?></td>
<td class="col-actions"><div class="table-actions"><a class="button-secondary" href="/student/work/download.html?id=<?= (int) $ms['id'] ?>&export_id=<?= (int) $e['id'] ?>"><?= $en ? 'Download' : '下载' ?></a></div></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</section>