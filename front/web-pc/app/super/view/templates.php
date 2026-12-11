<?php
$itemsTplId = (int) ($itemsTplId ?? 0);
$templateItems = $templateItems ?? [];
?>
<div class="page-toolbar">
<h1>模板列表</h1>
<div class="ops"><button type="button" data-open="template-create-dialog">新建模板</button></div>
</div>
<dialog id="template-create-dialog" aria-labelledby="template-create-title">
<div class="section-heading ap-dialog-head">
<h2 id="template-create-title" style="margin:0">新建约束模板</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<p class="muted" style="margin:0 0 12px">新建时带一条篇幅上限。发布后条目复制进快照，不能再改已发布的那一版。</p>
<form method="post" class="stack" style="margin:0" action="/super/desk/templates.html">
<label>编码<input name="code" placeholder="school_rule" required></label>
<label>中文名<input name="name_zh" required></label>
<label>英文名<input name="name_en" required></label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">新建</button>
</div>
</form>
</dialog>
<?php foreach ($rows as $r):
    $items = $templateItems[(int) $r['id']] ?? [];
    $isPublished = ($r['status'] ?? '') === 'published';
    $dlgId = 'template-items-' . (int) $r['id'];
?>
<dialog id="<?= $dlgId ?>" class="dialog-wide" aria-labelledby="<?= $dlgId ?>-title"<?= $itemsTplId === (int) $r['id'] ? ' data-reopen' : '' ?>>
<div class="section-heading ap-dialog-head">
<h2 id="<?= $dlgId ?>-title" style="margin:0">编辑条目 · <?= htmlspecialchars($r['name_zh']) ?></h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<?php if ($isPublished): ?>
<p class="muted" style="margin:0 0 12px">这一版已经发布，条目只读。要改规则请新建模板再发布。</p>
<?php endif; ?>
<?php if (!$items): ?>
<p class="empty">这个模板还没有条目。</p>
<div class="dialog-actions"><button type="button" class="button-secondary" data-close>关闭</button></div>
<?php else: ?>
<form method="post" class="stack stack-wide" style="margin:0" action="/super/desk/items.html?id=<?= (int) $r['id'] ?>">
<?php foreach ($items as $item): ?>
<label><?= htmlspecialchars($item['item_key']) ?>
<input name="title_zh[<?= (int) $item['id'] ?>]" value="<?= htmlspecialchars($item['title_zh']) ?>" <?= $isPublished ? 'readonly' : '' ?>>
</label>
<label>English
<input name="title_en[<?= (int) $item['id'] ?>]" value="<?= htmlspecialchars($item['title_en']) ?>" <?= $isPublished ? 'readonly' : '' ?>>
</label>
<?php endforeach; ?>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<?php if (!$isPublished): ?><button type="submit">保存条目</button><?php endif; ?>
</div>
</form>
<?php endif; ?>
</dialog>
<?php endforeach; ?>
<section>
<div class="table-scroll"><table class="ap-table"><thead><tr><th>编码</th><th>名称</th><th>状态</th><th class="col-actions">操作</th></tr></thead>
<tbody>
<?php foreach ($rows as $r): ?>
<tr>
<td><?= htmlspecialchars($r['code']) ?></td>
<td><?= htmlspecialchars($r['name_zh']) ?></td>
<td><span class="tag"><?= htmlspecialchars($r['status']) ?></span></td>
<td class="col-actions">
<div class="table-actions">
<button type="button" class="button-secondary" data-open="template-items-<?= (int) $r['id'] ?>">编辑条目</button>
<?php if (($r['status'] ?? '') !== 'published'): ?>
<form method="post" action="/super/desk/templates.html"><input type="hidden" name="act" value="publish"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button type="submit" data-confirm data-confirm-title="发布模板" data-confirm-body="发布后条目将固化为快照，确定？">发布</button></form>
<?php endif; ?>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php if (!$rows): ?><p class="empty">还没有约束模板，点「新建模板」。</p><?php endif; ?>
</section>