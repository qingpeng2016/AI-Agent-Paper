<div class="page-toolbar"><h1>条目编辑</h1></div>
<?php if (!$tpl): ?>
<p class="empty">还没有约束模板。先到模板列表新建。</p>
<?php else: ?>
<section>
<form method="get" class="row" action="/super/desk/items.html">
<label>模板
<select name="id" onchange="this.form.submit()">
<?php foreach ($templates as $t): ?>
<option value="<?= (int) $t['id'] ?>" <?= (int) $t['id'] === (int) $tpl['id'] ? 'selected' : '' ?>><?= htmlspecialchars($t['name_zh']) ?> · <?= htmlspecialchars($t['status']) ?></option>
<?php endforeach; ?>
</select>
</label>
</form>
<?php if (($tpl['status'] ?? '') === 'published'): ?>
<p class="muted">这一版已经发布，条目只读。要改规则请新建模板再发布。</p>
<?php endif; ?>
<form method="post" class="stack stack-wide">
<?php foreach ($items as $item): ?>
<label><?= htmlspecialchars($item['item_key']) ?>
<input name="title_zh[<?= (int) $item['id'] ?>]" value="<?= htmlspecialchars($item['title_zh']) ?>" <?= ($tpl['status'] ?? '') === 'published' ? 'readonly' : '' ?>>
</label>
<label>English
<input name="title_en[<?= (int) $item['id'] ?>]" value="<?= htmlspecialchars($item['title_en']) ?>" <?= ($tpl['status'] ?? '') === 'published' ? 'readonly' : '' ?>>
</label>
<?php endforeach; ?>
<?php if (!$items): ?><p class="empty">这个模板还没有条目。</p><?php endif; ?>
<?php if (($tpl['status'] ?? '') !== 'published' && $items): ?><div class="form-actions"><button type="submit">保存条目</button></div><?php endif; ?>
</form>
</section>
<?php endif; ?>
