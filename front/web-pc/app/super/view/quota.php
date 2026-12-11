<div class="page-toolbar">
<h1>注册赠送</h1>
<div class="ops">
<span class="muted">当前新注册赠送 <b><?= (int) $grant ?></b> 次</span>
<button type="button" data-open="quota-grant-dialog">修改赠送</button>
</div>
</div>
<dialog id="quota-grant-dialog" aria-labelledby="quota-grant-title">
<div class="section-heading ap-dialog-head">
<h2 id="quota-grant-title" style="margin:0">修改注册赠送</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<p class="muted" style="margin:0 0 12px">只影响之后的新账号，不会改已有用户余额。</p>
<form method="post" class="stack" style="margin:0">
<input type="hidden" name="act" value="setting">
<label>赠送次数<input name="runs" type="number" min="0" value="<?= (int) $grant ?>" required></label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">更新赠送</button>
</div>
</form>
</dialog>
<section>
<div class="table-scroll"><table class="ap-table"><thead><tr><th>用户</th><th>余额</th></tr></thead>
<tbody>
<?php foreach ($users as $u): ?>
<tr><td><?= (int) $u['user_id'] ?></td><td><?= (int) $u['balance_runs'] ?></td></tr>
<?php endforeach; ?>
</tbody>
</table></div>
</section>