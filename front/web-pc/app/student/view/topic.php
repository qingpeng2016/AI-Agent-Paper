<?php include __DIR__ . '/nav.php'; ?>
<div class="page-toolbar">
<h1>选题与查新</h1>
<div class="ops"><form method="post"><input type="hidden" name="act" value="generate"><button type="submit" class="paper-btn-generate">生成备选</button></form></div>
</div>
<section>
<h2>三个方向</h2>
<?php if (!$options): ?><p class="empty">还没有备选方向</p><?php endif; ?>
<?php foreach ($options as $o): ?>
<form method="post" class="row topic-pick">
<input type="hidden" name="act" value="select">
<input type="hidden" name="option_id" value="<?= (int) $o['id'] ?>">
<button type="submit" class="topic-btn"><?= htmlspecialchars($o['title']) ?></button>
<span class="muted"><?= htmlspecialchars((string) $o['note']) ?></span>
</form>
<?php endforeach; ?>
<form method="post" class="row">
<input type="hidden" name="act" value="select"><input type="hidden" name="option_id" value="0">
<label>自定标题<input name="title" placeholder="不用备选，自己写题目"></label>
<button class="button-secondary" type="submit">使用这个题目</button>
</form>
</section>
<section>
<h2>查新缺口</h2>
<?php if (!$gaps): ?><p class="empty">生成备选后会列出两条缺口，并指向当前版本里的文献。</p><?php endif; ?>
<?php foreach ($gaps as $g): ?>
<p>缺口：<?= htmlspecialchars($g['body']) ?> · 文献 [<?= (int) $g['ref_item_id'] ?>]</p>
<?php endforeach; ?>
</section>
