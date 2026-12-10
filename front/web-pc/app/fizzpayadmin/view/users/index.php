<?php
$hidden=static function (string $op) use($escape,$csrf): void { echo '<input type="hidden" name="csrf" value="'.$escape($csrf).'"><input type="hidden" name="op" value="'.$escape($op).'">'; };
$options=static function (int $selected=0) use($roles,$escape): void { foreach($roles as $role) echo '<option value="'.(int) $role['id'].'"'.($selected===(int) $role['id']?' selected':'').'>'.$escape($role['title']).'</option>'; };
$inviteDraft = $error !== '' && (($_POST['op'] ?? '') === 'invite');
?>
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
<?php if ($invitation): ?><section><h2>本次邀请链接</h2><a href="<?= $escape($invitation) ?>" target="_blank" rel="noopener noreferrer">打开运营邀请</a></section><?php endif ?>
<dialog id="user-invite" aria-labelledby="user-invite-title"<?= $inviteDraft ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="user-invite-title" style="margin:0">邀请平台用户</h2>
        <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
    </div>
    <form class="ops-filters stack-form" method="post" style="margin:0">
        <?php $hidden('invite'); ?>
        <label>登录账号<input name="username" required value="<?= $escape($_POST['username'] ?? '') ?>"></label>
        <label>昵称<input name="nickname" required value="<?= $escape($_POST['nickname'] ?? '') ?>"></label>
        <label>邮箱<input type="email" name="email" required value="<?= $escape($_POST['email'] ?? '') ?>"></label>
        <label>平台角色<select name="role"><?php $options((int) ($_POST['role'] ?? 0)); ?></select></label>
        <div class="dialog-actions" style="width:100%">
            <button type="button" class="button-secondary" data-close>取消</button>
            <button type="submit">创建邀请</button>
        </div>
    </form>
</dialog>
<section class="merchant-panel">
    <div class="table-toolbar">
        <h2 class="panel-title" style="margin:0">平台用户</h2>
        <button type="button" data-open="user-invite">创建邀请</button>
    </div>
    <table><thead><tr><th>账号</th><th>昵称</th><th>最近登录</th><th>角色 / 状态</th></tr></thead><tbody>
<?php foreach($users as $row): ?><tr><td><?= $escape($row['username']) ?></td><td><?= $escape($row['nickname']) ?></td><td><?= $escape($row['login_at'] ?: '—') ?></td><td><?php if ((int) $row['id']!==$actor): ?><form method="post"><?php $hidden('update'); ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><label>角色<select name="role"><?php $options((int) $row['authorize']); ?></select></label><label>状态<select name="active"><option value="1" <?= $row['status']?'selected':'' ?>>启用</option><option value="0" <?= !$row['status']?'selected':'' ?>>停用</option></select></label><button class="button-secondary">保存</button></form><?php else: ?>当前账号<?php endif ?></td></tr><?php endforeach ?>
</tbody></table>
</section>
<section class="merchant-panel">
    <h2 class="panel-title">邀请记录</h2>
    <table><thead><tr><th>账号</th><th>邮箱</th><th>状态</th><th>过期 UTC</th></tr></thead><tbody><?php foreach($invitations as $row): ?><tr><td><?= $escape($row['username']) ?></td><td><?= $escape($row['email']) ?></td><td><?= $escape($row['state']) ?></td><td><?= $escape($row['expires_at']) ?></td></tr><?php endforeach ?><?php if (!$invitations): ?><tr><td colspan="4">暂无邀请</td></tr><?php endif ?></tbody></table>
</section>