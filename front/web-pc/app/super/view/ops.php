<div class="page-toolbar"><h1>运维</h1></div>
<div class="metric-grid">
<div class="metric"><span>稿件</span><strong><?= (int) $summary['manuscripts'] ?></strong></div>
<div class="metric"><span>失败步骤</span><strong><?= (int) $summary['failed_runs'] ?></strong></div>
</div>
<section>
<h2>用户</h2>
<div class="table-scroll"><table class="ap-table">
<thead><tr><th>用户</th><th>邮箱</th><th>学位</th><th>状态</th><th class="col-actions">操作</th></tr></thead>
<tbody>
<?php foreach ($users as $u): ?>
<tr>
<td><?= (int) $u['user_id'] ?></td>
<td><?= htmlspecialchars((string) $u['email']) ?></td>
<td><?= htmlspecialchars((string) ($u['degree'] ?? '')) ?></td>
<td><?= (int) $u['disabled'] ? '已禁用' : '正常' ?></td>
<td class="col-actions">
<div class="table-actions">
<?php if (!(int) $u['disabled']): ?>
<form method="post"><input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>"><button class="button-secondary" type="submit" data-confirm data-confirm-title="禁用账号" data-confirm-body="禁用后无法登录，确定？">禁用</button></form>
<?php endif; ?>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
</section>
<section>
<h2>稿件</h2>
<p class="muted">这里只有标题、状态和场景，没有正文。</p>
<div class="table-scroll"><table class="ap-table">
<thead><tr><th>编号</th><th>标题</th><th>场景</th><th>状态</th></tr></thead>
<tbody>
<?php foreach ($manuscripts as $m): ?>
<tr>
<td><?= (int) $m['id'] ?></td>
<td><?= htmlspecialchars($m['title']) ?></td>
<td><?= htmlspecialchars($m['scene_key']) ?></td>
<td><?= htmlspecialchars($m['status']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
</section>
<section>
<h2>步骤运行</h2>
<div class="table-scroll"><table class="ap-table">
<thead><tr><th>步骤</th><th>状态</th><th>引擎</th><th>错误</th><th>时间</th></tr></thead>
<tbody>
<?php foreach ($runs as $r): ?>
<tr>
<td><?= htmlspecialchars($r['step_key']) ?></td>
<td><?= htmlspecialchars($r['status']) ?></td>
<td><?= htmlspecialchars($r['engine']) ?></td>
<td><?= htmlspecialchars((string) $r['error_message']) ?></td>
<td><?= htmlspecialchars((string) $r['created_at']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
</section>
