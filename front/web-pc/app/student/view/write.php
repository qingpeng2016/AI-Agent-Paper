<?php include __DIR__ . '/nav.php';
$sectionNames = ['abstract' => '摘要', 'intro' => '引言', 'review' => '文献综述', 'method' => '方法', 'result' => '结果', 'discussion' => '讨论', 'conclusion' => '结论'];
$resolutions = ['pending' => '待决定', 'accept' => '已接受', 'reject' => '已拒绝'];
$secIndex = 0;
?>
<div class="page-toolbar"><h1>写作</h1></div>
<p class="muted">按章节展开编辑；右侧为锁定文献摘录。生成与保存消耗额度规则见「余额与流水」。</p>
<div class="split">
<div class="write-main">
<?php foreach ($sections as $sec): ?>
<?php $open = $secIndex === 0; $secIndex++; ?>
<details class="write-block section-fold"<?= $open ? ' open' : '' ?>>
<summary class="section-head section-fold-summary">
<span class="section-fold-title"><?= htmlspecialchars($sectionNames[$sec['section_key']] ?? $sec['section_key']) ?>
<?php if ((int) $sec['placeholder'] === 1): ?><span class="tag tag-warn">待作者补充数据</span><?php endif; ?>
</span>
<form method="post" class="inline-form fold-action" onclick="event.stopPropagation()">
<input type="hidden" name="act" value="generate"><input type="hidden" name="section_key" value="<?= htmlspecialchars($sec['section_key']) ?>">
<button type="submit">生成本章</button>
</form>
</summary>
<div class="section-fold-body">
<?php $saveFormId = 'save-' . htmlspecialchars($sec['section_key'], ENT_QUOTES); ?>
<form method="post" class="stack stack-wide write-editor" id="<?= $saveFormId ?>">
<input type="hidden" name="act" value="save"><input type="hidden" name="section_key" value="<?= htmlspecialchars($sec['section_key']) ?>">
<label class="field-grow">正文<textarea name="body_md" rows="8" <?= (int) $sec['placeholder'] === 1 ? 'readonly' : '' ?>><?= htmlspecialchars($sec['body_md']) ?></textarea></label>
<?php if (preg_match_all('/\[(\d+)\]/', (string) $sec['body_md'], $cites)): ?>
<p class="cite-row"><?php foreach (array_unique($cites[1]) as $citeId): ?><a href="#ev-<?= (int) $citeId ?>">[<?= (int) $citeId ?>]</a><?php endforeach; ?></p>
<?php endif; ?>
</form>
<div class="form-actions">
<button class="button-secondary" type="submit" form="<?= $saveFormId ?>">保存</button>
<form method="post" class="inline-form">
<input type="hidden" name="act" value="lock"><input type="hidden" name="section_key" value="<?= htmlspecialchars($sec['section_key']) ?>"><input type="hidden" name="span_id" value="p1">
<button class="button-secondary" type="submit">锁段</button>
</form>
</div>
<form method="post" class="row diff-row">
<input type="hidden" name="act" value="diff"><input type="hidden" name="section_key" value="<?= htmlspecialchars($sec['section_key']) ?>">
<label class="field-grow">修改说明<input name="instruction" placeholder="例如：缩短这一段"></label>
<button class="button-secondary" type="submit">生成 Diff</button>
</form>
</div>
</details>
<?php endforeach; ?>
<?php foreach ($diffs as $d): ?>
<section class="write-block">
<h2>修改建议 <span class="tag"><?= htmlspecialchars($resolutions[$d['resolution']] ?? $d['resolution']) ?></span></h2>
<p class="muted"><?= htmlspecialchars((string) $d['instruction']) ?></p>
<pre class="diff-preview"><?= htmlspecialchars((string) $d['after_md']) ?></pre>
<div class="form-actions">
<form method="post" class="inline-form">
<input type="hidden" name="act" value="resolve"><input type="hidden" name="diff_id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="how" value="accept">
<button type="submit">接受</button>
</form>
<form method="post" class="inline-form">
<input type="hidden" name="act" value="resolve"><input type="hidden" name="diff_id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="how" value="reject">
<button class="button-secondary" type="submit">拒绝</button>
</form>
</div>
</section>
<?php endforeach; ?>
<section class="write-block">
<h2>术语表</h2>
<form method="post" class="row">
<input type="hidden" name="act" value="terms">
<label>中文<input name="term_zh"></label>
<label>英文<input name="term_en"></label>
<button class="button-secondary" type="submit">保存术语</button>
</form>
<?php if (!$terms): ?><p class="empty">还没有术语</p><?php endif; ?>
<ul class="term-list">
<?php foreach ($terms as $term): ?><li><?= htmlspecialchars($term['term_zh']) ?> / <?= htmlspecialchars($term['term_en']) ?></li><?php endforeach; ?>
</ul>
</section>
</div>
<aside class="evidence">
<section>
<h2>左文右证</h2>
<?php if (!$items): ?><p class="empty">锁定文献后，这里显示摘录和页码。</p><?php endif; ?>
<?php foreach ($items as $it): ?>
<article class="ev-item" id="ev-<?= (int) $it['id'] ?>">
<p class="ev-title"><b>[<?= (int) $it['id'] ?>]</b> <?= htmlspecialchars($it['title']) ?></p>
<p class="muted">p.<?= (int) $it['page_no'] ?> <?= htmlspecialchars((string) $it['excerpt']) ?></p>
</article>
<?php endforeach; ?>
</section>
</aside>
</div>