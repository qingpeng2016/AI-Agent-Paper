<?php include __DIR__ . '/nav.php'; ?>
<div class="page-toolbar">
<h1>规范清单</h1>
<div class="ops">
<form method="post" class="inline-form"><input type="hidden" name="act" value="upload"><button type="submit" class="paper-btn-primary">解析规范</button></form>
</div>
</div>
<p class="muted">上传学院规范后返回待确认条目。未确认的清单不挡导出。</p>
<section>
<form method="post" class="stack">
<input type="hidden" name="act" value="confirm">
<?php if (!$items): ?><p class="empty">还没有规范条目，先点工具栏「解析规范」。</p><?php endif; ?>
<?php foreach ($items as $it): ?>
<label><input type="checkbox" name="item_ids[]" value="<?= (int) $it['id'] ?>" <?= $it['accepted'] ? 'checked' : '' ?>><?= htmlspecialchars($it['title']) ?></label>
<?php endforeach; ?>
<?php if ($items): ?>
<div class="form-actions"><button type="submit" data-confirm data-confirm-title="确认规范清单" data-confirm-body="未勾选的条目将保持未确认，确定？">确认清单</button></div>
<?php endif; ?>
</form>
</section>