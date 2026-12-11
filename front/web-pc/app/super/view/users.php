<div class="page-toolbar"><h1>用户</h1></div>
<p class="muted">只读名单。运营可以禁用账号，禁用后该学生不能登录。</p>
<section>
<div class="table-scroll"><table class="ap-table">
<thead><tr><th>编号</th><th>邮箱</th><th>手机</th><th>学位</th><th>余额</th><th>创建</th><th class="col-actions">操作</th></tr></thead>
<tbody>
<?php foreach ($rows as $u):
    $mail = (string) ($u['email'] ?? '');
    if ($mail !== '' && str_contains($mail, '@')) {
        [$name, $host] = explode('@', $mail, 2);
        $mail = mb_substr($name, 0, 2) . '***@' . $host;
    }
    $phone = (string) ($u['phone'] ?? '');
    if (strlen($phone) > 4) {
        $phone = str_repeat('*', strlen($phone) - 4) . substr($phone, -4);
    }
?>
<tr>
<td><?= (int) $u['user_id'] ?></td>
<td><?= htmlspecialchars($mail) ?></td>
<td><?= htmlspecialchars($phone) ?></td>
<td><?= htmlspecialchars((string) ($u['degree'] ?? '')) ?></td>
<td><?= (int) ($u['balance_runs'] ?? 0) ?></td>
<td><?= htmlspecialchars(substr((string) $u['created_at'], 0, 19)) ?></td>
<td class="col-actions">
<div class="table-actions">
<?php if (!(int) $u['disabled']): ?>
<form method="post"><input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>"><button class="button-secondary" type="submit" data-confirm data-confirm-title="禁用账号" data-confirm-body="禁用后该学生无法登录，确定？">禁用</button></form>
<?php else: ?><span class="muted">已禁用</span><?php endif; ?>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
</section>
