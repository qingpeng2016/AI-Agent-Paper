<div class="page-toolbar"><h1>发布记录</h1></div>
<section>
<div class="table-scroll"><table class="ap-table"><thead><tr><th>编号</th><th>对象</th><th>对象编号</th><th>快照</th><th>动作</th><th>管理员</th><th>时间</th></tr></thead>
<tbody>
<?php
$types = ['pack' => '学科包', 'template' => '约束模板', 'scene' => '场景'];
$actions = ['publish' => '发布', 'offline' => '下线'];
foreach ($rows as $r): ?>
<tr>
<td><?= (int) $r['id'] ?></td>
<td><?= htmlspecialchars($types[$r['target_type']] ?? $r['target_type']) ?></td>
<td><?= (int) $r['target_id'] ?></td>
<td><?= (int) $r['snapshot_id'] ?></td>
<td><span class="tag"><?= htmlspecialchars($actions[$r['action']] ?? $r['action']) ?></span></td>
<td><?= (int) $r['admin_id'] ?></td>
<td><?= htmlspecialchars(substr((string) $r['created_at'], 0, 19)) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php if (!$rows): ?><p class="empty">还没有发布记录。</p><?php endif; ?>
</section>
