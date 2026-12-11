<div class="page-toolbar">
<h1>手工加额度</h1>
<div class="ops"><button type="button" data-open="quota-adjust-dialog">加额度</button></div>
</div>
<dialog id="quota-adjust-dialog" aria-labelledby="quota-adjust-title">
<div class="section-heading ap-dialog-head">
<h2 id="quota-adjust-title" style="margin:0">手工加额度</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<p class="muted" style="margin:0 0 12px">流水记为手工加额度。次数为负时不能把余额减成负数。</p>
<form method="post" class="stack" style="margin:0">
<div class="checks">
<label>用户 ID<input name="user_id" type="number" min="1" required></label>
<label>增加次数<input name="delta" type="number" value="5"></label>
<label>备注<input name="note" value="手工补额度"></label>
</div>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">确认加额度</button>
</div>
</form>
</dialog>
<section>
<div class="table-scroll"><table class="ap-table">
<thead><tr><th>用户</th><th>余额</th></tr></thead>
<tbody>
<?php foreach ($users as $u): ?>
<tr><td><?= (int) $u['user_id'] ?></td><td><?= (int) $u['balance_runs'] ?></td></tr>
<?php endforeach; ?>
</tbody>
</table></div>
</section>