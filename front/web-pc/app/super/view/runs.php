<div class="page-toolbar"><h1>步骤运行</h1></div>
<p class="muted">失败行看错误字符串和 engine=mock。这里没有提示词。</p>
<section>
<div class="table-scroll"><table class="ap-table"><thead><tr><th>编号</th><th>稿件</th><th>步骤</th><th>状态</th><th>引擎</th><th>错误</th><th>时间</th></tr></thead>
<tbody>
<?php foreach ($rows as $r): ?>
<tr>
<td><?= (int) $r['id'] ?></td>
<td><?= (int) $r['manuscript_id'] ?></td>
<td><?= htmlspecialchars($r['step_key']) ?></td>
<td><?= htmlspecialchars($r['status']) ?></td>
<td><?= htmlspecialchars($r['engine']) ?></td>
<td><?= htmlspecialchars((string) $r['error_message']) ?></td>
<td><?= htmlspecialchars((string) $r['created_at']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php if (!$rows): ?><p class="empty">还没有步骤运行。</p><?php endif; ?>
</section>
