<?php include __DIR__ . '/nav.php'; ?>
<div class="page-toolbar">
<h1>综述</h1>
<div class="ops"><form method="post"><input type="hidden" name="act" value="generate"><button type="submit" class="paper-btn-generate">生成综述</button></form></div>
</div>
<section>
<form method="post" class="stack stack-wide">
<input type="hidden" name="act" value="save">
<label>正文<textarea name="body_md" rows="10"><?= htmlspecialchars((string) ($review['body_md'] ?? '')) ?></textarea></label>
<div class="form-actions"><button class="button-secondary" type="submit">保存修改</button></div>
</form>
<div class="form-actions"><form method="post" class="inline-form"><input type="hidden" name="act" value="confirm"><button type="submit" data-confirm data-confirm-title="确认综述" data-confirm-body="确认后将进入下一阶段，确定？">确认综述</button></form></div>
<?php if (!empty($review['confirmed_at'])): ?><p class="muted">已确认 <?= htmlspecialchars((string) $review['confirmed_at']) ?></p><?php endif; ?>
</section>
