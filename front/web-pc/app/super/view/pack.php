<div class="page-toolbar"><h1>编辑草稿</h1></div>
<?php if (!$pack): ?>
<p class="empty">还没有学科包。先到草稿列表新建。</p>
<?php else:
$sources = $pack['source_codes'];
if (is_string($sources)) { $sources = json_decode($sources, true) ?: []; }
$has = static fn (string $code) => in_array($code, $sources, true);
?>
<section>
<div class="page-toolbar">
<h2><?= htmlspecialchars($pack['name_zh']) ?> <span class="tag"><?= htmlspecialchars($pack['code']) ?></span> <span class="tag"><?= htmlspecialchars($pack['status']) ?></span></h2>
</div>
<form method="post" class="stack">
<input type="hidden" name="id" value="<?= (int) $pack['id'] ?>">
<input type="hidden" name="code" value="<?= htmlspecialchars($pack['code']) ?>">
<div class="checks">
<label>中文名<input name="name_zh" value="<?= htmlspecialchars($pack['name_zh']) ?>" required></label>
<label>英文名<input name="name_en" value="<?= htmlspecialchars($pack['name_en']) ?>" required></label>
</div>
<div class="checks">
<label><input type="checkbox" name="sources[]" value="arxiv" <?= $has('arxiv') ? 'checked' : '' ?>>arxiv</label>
<label><input type="checkbox" name="sources[]" value="openalex" <?= $has('openalex') ? 'checked' : '' ?>>openalex</label>
<label><input type="checkbox" name="sources[]" value="pubmed" <?= $has('pubmed') ? 'checked' : '' ?>>pubmed</label>
<label><input type="checkbox" name="sources[]" value="crossref" <?= $has('crossref') ? 'checked' : '' ?>>crossref</label>
</div>
<label>沙箱
<select name="sandbox_mode"><option value="on" <?= $pack['sandbox_mode'] === 'on' ? 'selected' : '' ?>>开启</option><option value="off" <?= $pack['sandbox_mode'] === 'off' ? 'selected' : '' ?>>关闭</option></select>
</label>
<label>给学生看的说明<input name="blurb_zh" maxlength="500" value="<?= htmlspecialchars((string) $pack['blurb_zh']) ?>"></label>
<label>English blurb<input name="blurb_en" maxlength="500" value="<?= htmlspecialchars((string) $pack['blurb_en']) ?>"></label>
<div class="form-actions"><button type="submit">保存草稿</button></div>
</form>
<?php foreach ($scenes as $sc): ?>
<p class="muted">场景 <?= htmlspecialchars($sc['scene_key']) ?> · <?= htmlspecialchars($sc['name_zh']) ?></p>
<?php endforeach; ?>
<p class="muted">已发布快照不能改。这里改的是草稿，发布后才会成为学生能选的新版本。</p>
</section>
<?php endif; ?>
