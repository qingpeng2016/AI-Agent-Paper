<div class="page-toolbar"><h1>看板</h1></div>
<div class="metric-grid">
<div class="metric"><span>今日注册</span><strong><?= (int) $summary['users_today'] ?></strong></div>
<div class="metric"><span>稿件</span><strong><?= (int) $summary['manuscripts'] ?></strong></div>
<div class="metric"><span>近 24 小时失败</span><strong><?= (int) $summary['failed_runs'] ?></strong></div>
<div class="metric"><span>额度为 0 的用户</span><strong><?= (int) $summary['zero_quota'] ?></strong></div>
</div>
<section>
<?php $roles = ['operator' => '运营', 'editor' => '编辑', 'viewer' => '只读']; ?>
<p class="muted">运维页只看到稿件标题和状态，不返回正文、矩阵或 PDF 地址。当前角色 <?= htmlspecialchars($roles[$role ?? ''] ?? (string) ($role ?? '')) ?>。</p>
</section>
