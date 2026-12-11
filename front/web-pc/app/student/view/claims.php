<?php include __DIR__ . '/nav.php'; ?>
<div class="page-toolbar">
<h1>论点账本</h1>
<div class="ops"><form method="post"><input type="hidden" name="act" value="generate"><button type="submit" class="paper-btn-generate">生成论点</button></form></div>
</div>
<section>
<p class="muted">支持、部分支持、被推翻、证据不足各有位置。被推翻的论点不能写进正文。</p>
<form method="post" id="claims" class="stack stack-wide">
<input type="hidden" name="act" value="save">
<?php if (!$claims): ?><p class="empty">还没有论点</p><?php endif; ?>
<?php foreach ($claims as $c): ?>
<div class="checks claim-block">
<label>编号<input name="code[]" value="<?= htmlspecialchars($c['code']) ?>"></label>
<label>标题<input name="title[]" value="<?= htmlspecialchars($c['title']) ?>"></label>
<label>状态
<select name="status[]">
<?php foreach (['supported', 'partial', 'rejected', 'missing'] as $st): ?>
<option value="<?= $st ?>" <?= $c['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
<?php endforeach; ?>
</select>
</label>
<label>矩阵行<input name="matrix_row_id[]" value="<?= (int) $c['matrix_row_id'] ?>"></label>
<label>统计<input name="sandbox_run_id[]" value="<?= (int) $c['sandbox_run_id'] ?>"></label>
</div>
<?php endforeach; ?>
<div class="checks claim-block">
<label>新编号<input name="code[]" value="C4"></label>
<label>新论点<input name="title[]" placeholder="留空则不新增"></label>
<label>状态
<select name="status[]"><option>supported</option><option>partial</option><option>rejected</option><option selected>missing</option></select>
</label>
<label>矩阵行<input name="matrix_row_id[]" value="<?= (int) ($claims[0]['matrix_row_id'] ?? 0) ?>"></label>
<label>统计<input name="sandbox_run_id[]" value="0"></label>
</div>
<div class="form-actions"><button class="button-secondary" type="submit">保存论点</button></div>
</form>
<div class="form-actions"><form method="post" class="inline-form"><input type="hidden" name="act" value="confirm"><button type="submit" data-confirm data-confirm-title="确认口径" data-confirm-body="确认后论点账本锁定用于写作，确定？">确认口径</button></form></div>
<?php if (!empty($ms['claims_confirmed_at'])): ?><p class="muted">已确认 <?= htmlspecialchars((string) $ms['claims_confirmed_at']) ?></p><?php endif; ?>
</section>
