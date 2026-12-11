<div class="page-toolbar"><h1>开关</h1></div>
<section>
<div class="table-scroll"><table class="ap-table"><thead><tr><th>开关</th><th>当前</th><th>改为</th></tr></thead>
<tbody>
<?php
$names = ['maintenance' => '维护模式：学生除登录外不可用', 'allow_register' => '允许注册', 'allow_wizard' => '允许一条龙'];
foreach ($flags as $f): ?>
<tr>
<td><?= htmlspecialchars($names[$f['flag_key']] ?? $f['flag_key']) ?></td>
<td><span class="tag <?= (int) $f['enabled'] ? 'tag-progress' : '' ?>"><?= (int) $f['enabled'] ? '开' : '关' ?></span></td>
<td>
<form method="post" class="row">
<input type="hidden" name="flag_key" value="<?= htmlspecialchars($f['flag_key']) ?>">
<select name="enabled"><option value="1">开</option><option value="0">关</option></select>
<button class="button-secondary" type="submit"<?= $f['flag_key'] === 'maintenance' ? ' data-confirm data-confirm-title="维护模式" data-confirm-body="开启后学生除登录外不可用，确定？"' : '' ?>>保存</button>
</form>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
</section>
