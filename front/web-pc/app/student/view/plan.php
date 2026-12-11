<?php include __DIR__ . '/nav.php'; ?>
<div class="page-toolbar">
<h1>方案</h1>
<div class="ops"><form method="post"><input type="hidden" name="act" value="generate"><button type="submit" class="paper-btn-generate">生成方案</button></form></div>
</div>
<section>
<form method="post" class="stack stack-wide">
<input type="hidden" name="act" value="save">
<label>研究问题<textarea name="question"><?= htmlspecialchars((string) ($plan['question'] ?? '')) ?></textarea></label>
<label>设计<textarea name="design_text"><?= htmlspecialchars((string) ($plan['design_text'] ?? '')) ?></textarea></label>
<label>指标<textarea name="metrics_text"><?= htmlspecialchars((string) ($plan['metrics_text'] ?? '')) ?></textarea></label>
<label>数据清单<textarea name="data_needs"><?= htmlspecialchars((string) ($plan['data_needs'] ?? '')) ?></textarea></label>
<div class="form-actions">
<button class="button-secondary" type="submit">保存</button>
</div>
</form>
<div class="form-actions">
<form method="post" class="inline-form"><input type="hidden" name="act" value="confirm"><button type="submit" data-confirm data-confirm-title="冻结方案" data-confirm-body="冻结后修改需重新走确认流程，确定冻结？">冻结方案</button></form>
</div>
<?php if (!empty($ms['plan_frozen_at'])): ?><p class="muted">已冻结 <?= htmlspecialchars((string) $ms['plan_frozen_at']) ?></p><?php endif; ?>
<?php if (empty($ms['has_data'])): ?><p class="muted">结果章待补。这篇稿没有数据，不出现沙箱入口。</p><?php endif; ?>
</section>
