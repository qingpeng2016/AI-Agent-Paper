<?php
$en = ($uiLang ?? 'zh') === 'en';
$scenes = ['thesis' => $en ? 'Thesis' : '毕业论文', 'review' => $en ? 'Review' : '文献综述', 'proposal' => $en ? 'Proposal' : '开题报告', 'empirical' => $en ? 'Empirical' : '课程实证'];
$statusText = ['draft' => $en ? 'Draft' : '草稿', 'in_progress' => $en ? 'In progress' : '进行中', 'exported' => $en ? 'Exported' : '已导出'];
?>
<div class="page-toolbar">
<h1><?= $en ? 'Manuscripts' : '稿件列表' ?></h1>
<div class="ops">
<?php if (!empty($packs)): ?>
<button type="button" class="paper-btn-primary" data-open="manuscript-create-dialog"><?= $en ? 'New' : '新建' ?></button>
<?php else: ?>
<a class="button" href="/student/home/fresh.html"><?= $en ? 'New' : '新建' ?></a>
<?php endif; ?>
<form method="post" class="row">
<input type="hidden" name="act" value="lang">
<label><?= $en ? 'Interface' : '界面' ?>
<select name="ui_lang"><option value="zh">中文</option><option value="en" <?= $en ? 'selected' : '' ?>>English</option></select>
</label>
<button class="button-secondary" type="submit"><?= $en ? 'Switch' : '切换' ?></button>
</form>
</div>
</div>
<p class="muted"><?= $en ? 'Only ingested literature is used. Numbers are not invented when there is no data.' : '只使用已入库文献。没有数据，不会编造结果数字。' ?></p>
<section>
<?php if (!$rows): ?><p class="empty"><?= $en ? 'No manuscripts yet.' : '还没有稿件' ?></p><?php else: ?>
<div class="table-scroll"><table class="ap-table">
<thead><tr>
<th><?= $en ? 'Title' : '标题' ?></th>
<th><?= $en ? 'Pack' : '学科包' ?></th>
<th><?= $en ? 'Scene' : '场景' ?></th>
<th><?= $en ? 'Status' : '状态' ?></th>
<th><?= $en ? 'Words' : '字数' ?></th>
<th><?= $en ? 'Updated' : '更新' ?></th>
<th class="col-actions col-actions-wide"><?= $en ? 'Actions' : '操作' ?></th>
</tr></thead>
<tbody>
<?php
$total = (int) ($totalRows ?? count($rows));
$shown = count($rows);
foreach ($rows as $row):
?>
<tr>
<td><?= htmlspecialchars($row['title']) ?></td>
<td><?= htmlspecialchars((string) ($row['pack_name'] ?? '')) ?></td>
<td><?= htmlspecialchars($scenes[$row['scene_key']] ?? $row['scene_key']) ?></td>
<td><span class="tag"><?= htmlspecialchars($statusText[$row['status']] ?? $row['status']) ?></span></td>
<td><?= (int) $row['target_words'] ?></td>
<td><?= htmlspecialchars((string) $row['updated_at']) ?></td>
<td class="col-actions col-actions-wide">
<div class="table-actions">
<a class="button-secondary" href="/student/work/<?= $row['entry_mode'] === 'wizard' ? 'wizard' : 'literature' ?>.html?id=<?= (int) $row['id'] ?>"><?= $en ? 'Continue' : '继续' ?></a>
<form method="post">
<input type="hidden" name="act" value="copy"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
<button class="button-secondary" type="submit"><?= $en ? 'Copy' : '复制' ?></button>
</form>
<a class="button-secondary" href="/student/work/attr.html?id=<?= (int) $row['id'] ?>"><?= $en ? 'Attrs' : '属性' ?></a>
<button type="button" class="button-danger" data-confirm data-confirm-href="/student/work/remove.html?id=<?= (int) $row['id'] ?>" data-confirm-title="<?= $en ? 'Delete manuscript' : '删除稿件' ?>" data-confirm-body="<?= $en ? 'This cannot be undone. Delete this manuscript?' : '删除后不可恢复，确定删除这篇稿件？' ?>"><?= $en ? 'Delete' : '删除' ?></button>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php if ($total > $shown): ?><p class="muted"><?= $en ? "Showing latest {$shown} of {$total}." : "仅显示最近 {$shown} 篇，共 {$total} 篇。" ?></p><?php endif; ?>
<?php endif; ?>
</section>
<?php if (isset($packs)): include __DIR__ . '/partials/manuscript-create-dialog.php'; endif; ?>