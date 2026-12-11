<?php include __DIR__ . '/nav.php'; $en = ($uiLang ?? 'zh') === 'en'; ?>
<div class="page-toolbar">
<h1><?= $en ? 'Matrix' : '精读矩阵' ?></h1>
<div class="ops"><form method="post"><input type="hidden" name="act" value="generate"><button type="submit" class="paper-btn-generate"><?= $en ? 'Generate' : '生成矩阵' ?></button></form></div>
</div>
<p class="muted"><?= $en ? 'Question / Method / Data / Conclusion / Limitation' : '研究问题 / 方法 / 数据 / 结论 / 局限' ?></p>
<?php if (!$rows): ?><p class="empty"><?= $en ? 'Lock a literature version first.' : '先锁定文献版本，再生成矩阵。' ?></p><?php endif; ?>
<?php foreach ($rows as $row): ?>
<section>
<h2>文献行 <?= (int) $row['id'] ?> <?php if ($row['locked']): ?><span class="tag tag-progress">已锁定</span><?php endif; ?> <?php if (!empty($row['edited'])): ?><span class="tag">已手改</span><?php endif; ?></h2>
<form method="post" class="stack stack-wide">
<input type="hidden" name="act" value="patch"><input type="hidden" name="row_id" value="<?= (int) $row['id'] ?>">
<label><?= $en ? 'Question' : '研究问题' ?><textarea name="question"><?= htmlspecialchars((string) $row['question']) ?></textarea></label>
<label><?= $en ? 'Method' : '方法' ?><textarea name="method"><?= htmlspecialchars((string) ($row['method'] ?? '')) ?></textarea></label>
<label><?= $en ? 'Data' : '数据' ?><textarea name="data_text"><?= htmlspecialchars((string) ($row['data_text'] ?? '')) ?></textarea></label>
<label><?= $en ? 'Conclusion' : '结论' ?><textarea name="conclusion"><?= htmlspecialchars((string) ($row['conclusion'] ?? '')) ?></textarea></label>
<label><?= $en ? 'Limitation' : '局限' ?><textarea name="limitation"><?= htmlspecialchars((string) ($row['limitation'] ?? '')) ?></textarea></label>
<label><input type="checkbox" name="locked" value="1" <?= $row['locked'] ? 'checked' : '' ?>><?= $en ? 'Lock this row' : '锁定此行，再次生成时跳过' ?></label>
<div class="form-actions"><button class="button-secondary" type="submit"><?= $en ? 'Save cells' : '保存单元格' ?></button></div>
</form>
<p class="muted"><?= $en ? 'Excerpt' : '摘录' ?> p.<?= (int) $row['page_no'] ?> · <?= htmlspecialchars((string) $row['excerpt']) ?></p>
</section>
<?php endforeach; ?>
