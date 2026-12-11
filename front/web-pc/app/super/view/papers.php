<div class="page-toolbar"><h1>稿件</h1></div>
<p class="muted">只显示编号、用户、标题前 20 字、场景和状态。没有正文。</p>
<form method="get" class="row" action="/super/desk/papers.html">
<label>状态
<select name="status">
<option value="">全部</option>
<?php foreach (['draft' => '草稿', 'in_progress' => '进行中', 'exported' => '已导出'] as $key => $label): ?>
<option value="<?= $key ?>" <?= $status === $key ? 'selected' : '' ?>><?= $label ?></option>
<?php endforeach; ?>
</select>
</label>
<button class="button-secondary" type="submit">筛选</button>
</form>
<section>
<div class="table-scroll"><table class="ap-table"><thead><tr><th>编号</th><th>用户</th><th>标题</th><th>场景</th><th>状态</th><th>更新</th></tr></thead>
<tbody>
<?php
$sceneNames = ['thesis' => '毕业论文', 'review' => '文献综述', 'proposal' => '开题报告', 'empirical' => '课程实证'];
$statusNames = ['draft' => '草稿', 'in_progress' => '进行中', 'exported' => '已导出'];
foreach ($rows as $m): ?>
<tr>
<td><?= (int) $m['id'] ?></td>
<td><?= (int) $m['user_id'] ?></td>
<td><?= htmlspecialchars($m['title']) ?></td>
<td><?= htmlspecialchars($sceneNames[$m['scene_key']] ?? $m['scene_key']) ?></td>
<td><?= htmlspecialchars($statusNames[$m['status']] ?? $m['status']) ?></td>
<td><?= htmlspecialchars(substr((string) $m['updated_at'], 0, 19)) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php if (!$rows): ?><p class="empty">没有符合条件的稿件。</p><?php endif; ?>
</section>
