<?php include __DIR__ . '/nav.php'; ?>
<div class="page-toolbar">
<h1>核对</h1>
<div class="ops"><button type="button" class="paper-btn-primary" data-open="verify-run-dialog">运行核对</button></div>
</div>
<dialog id="verify-run-dialog" aria-labelledby="verify-run-title">
<div class="section-heading ap-dialog-head">
<h2 id="verify-run-title" style="margin:0">运行核对</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<form method="post" class="stack" style="margin:0">
<input type="hidden" name="act" value="run">
<label>范围（留空则核对全文）<input name="section_key" placeholder="例如 intro"></label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">开始核对</button>
</div>
</form>
</dialog>
<section>
<?php if ($report): ?>
<p>L1 · 写作 <?= htmlspecialchars($report['writer_model']) ?> · 核对 <?= htmlspecialchars($report['verifier_model']) ?></p>
<?php else: ?><p class="empty">还没有核对报告。点工具栏「运行核对」。</p><?php endif; ?>
</section>
<?php foreach ($issues as $issue): ?>
<section class="issue-card">
<p><span class="tag <?= $issue['severity'] === 'block' ? 'tag-bad' : 'tag-warn' ?>"><?= htmlspecialchars($issue['severity']) ?></span>
<?= htmlspecialchars($issue['issue_type']) ?> · <?= htmlspecialchars($issue['message']) ?>
<span class="muted"><?= htmlspecialchars($issue['resolution']) ?></span></p>
<p class="muted"><?= htmlspecialchars($issue['quote']) ?></p>
<form method="post" class="row">
<input type="hidden" name="act" value="waive"><input type="hidden" name="issue_id" value="<?= (int) $issue['id'] ?>">
<label class="field-grow">本人负责的理由<input name="reason" placeholder="我核对过原文"></label>
<button class="button-secondary" type="submit">担责</button>
</form>
</section>
<?php endforeach; ?>