<?php $en = ($uiLang ?? 'zh') === 'en'; ?>
<div class="page-toolbar"><h1><?= $en ? 'Balance' : '余额与流水' ?></h1></div>
<div class="metric-grid">
<div class="metric"><span><?= $en ? 'Remaining runs' : '剩余次数' ?></span><strong><?= (int) $balance ?></strong></div>
</div>
<p class="muted"><?= $en ? 'Each successful generate, verify, or sandbox run costs 1. Export and manual edits do not.' : '生成、核对、沙箱成功各扣 1 次。导出和手改不扣。余额为 0 时这些按钮不可用。' ?></p>
<section>
<?php if (!$rows): ?>
<p class="empty"><?= $en ? 'No ledger yet.' : '还没有流水。' ?></p>
<?php else: ?>
<div class="table-scroll"><table class="ap-table">
<thead><tr>
<th><?= $en ? 'Change' : '变动' ?></th>
<th><?= $en ? 'Balance' : '余额' ?></th>
<th><?= $en ? 'Reason' : '原因' ?></th>
<th><?= $en ? 'Note' : '备注' ?></th>
<th><?= $en ? 'Time' : '时间' ?></th>
</tr></thead>
<tbody>
<?php
$reasons = ['admin_grant' => '手工加额度', 'step_run' => '步骤扣次', 'signup_grant' => '注册赠送'];
$notes = [
    'literature_search' => '文献检索', 'literature_ingest' => '文献入库', 'guideline' => '规范清单',
    'matrix' => '精读矩阵', 'topic' => '选题与查新', 'review' => '综述', 'plan' => '方案',
    'sandbox' => '沙箱', 'claims' => '论点账本', 'write_section' => '写作', 'revise' => '修改', 'verify' => '核对',
];
foreach ($rows as $row):
    $reason = (string) $row['reason'];
    $note = (string) $row['note'];
?>
<tr>
<td><?= (int) $row['delta'] > 0 ? '+' . (int) $row['delta'] : (int) $row['delta'] ?></td>
<td><?= (int) $row['balance_after'] ?></td>
<td><?= htmlspecialchars($en ? $reason : ($reasons[$reason] ?? $reason)) ?></td>
<td><?= htmlspecialchars($en ? $note : ($notes[$note] ?? $note)) ?></td>
<td><?= htmlspecialchars(substr((string) $row['created_at'], 0, 19)) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php endif; ?>
</section>
