<?php
$sectionNames = ['abstract' => '摘要', 'intro' => '引言', 'review' => '文献综述', 'method' => '方法', 'result' => '结果', 'discussion' => '讨论', 'conclusion' => '结论'];
$resolutions = ['pending' => '待决定', 'accept' => '已接受', 'reject' => '已拒绝'];
$msId = (int) $ms['id'];
$baseUrl = '/student/work/write.html?id=' . $msId;
$litOk = $litVer > 0;
$active = $activeSection ?? '';
$activeSec = null;
foreach ($sections as $sec) {
    if ($sec['section_key'] === $active) {
        $activeSec = $sec;
        break;
    }
}
if ($activeSec === null && $sections !== []) {
    $activeSec = $sections[0];
    $active = (string) $activeSec['section_key'];
}
?>
<div class="wf-stack wf-paper-write-stack">
<section class="wf-panel wf-paper-write-shell">
<header class="wf-paper-write-shell-head">
<div class="wf-paper-write-head-row">
<div class="wf-paper-write-head-main">
<h2 class="wf-title wf-title--module-head wf-paper-write-ms-headline">
<span>当前稿件 · <?= htmlspecialchars((string) $ms['title']) ?></span>
<?php if ($litVer > 0): ?><span class="wf-paper-write-ms-version">文献 v<?= (int) $litVer ?></span><?php endif; ?>
</h2>
<p class="wf-meta wf-paper-write-sub">按章写作与保存；引用 <?= (int) $citeCount ?> 条锁定文献摘录（左文右证）。</p>
</div>
</div>
<div class="wf-paper-write-gates">
<div class="wf-paper-write-gate <?= $litOk ? 'wf-paper-write-gate--ok' : 'wf-paper-write-gate--warn' ?>">
<h3 class="wf-paper-write-gate-title">文献 · 引用门禁</h3>
<p class="wf-paper-write-gate-body"><?= $litOk ? '已锁定文献版本，可写入 [编号] 引用。' : '需先锁定文献版本再生成正文。' ?></p>
<?php if (!$litOk): ?><a class="wf-paper-write-gate-link" href="/student/work/literature.html?id=<?= $msId ?>">前往文献</a><?php endif; ?>
</div>
<div class="wf-paper-write-gate <?= $claimsOk ? 'wf-paper-write-gate--ok' : 'wf-paper-write-gate--warn' ?>">
<h3 class="wf-paper-write-gate-title">论点账本</h3>
<p class="wf-paper-write-gate-body"><?= $claimsOk ? '已有主张条目，写作可对齐论点。' : '建议先整理论点账本再写讨论/结论。' ?></p>
<?php if (!$claimsOk): ?><a class="wf-paper-write-gate-link" href="/student/work/claims.html?id=<?= $msId ?>">前往论点账本</a><?php endif; ?>
</div>
<div class="wf-paper-write-gate wf-paper-write-gate--ok">
<h3 class="wf-paper-write-gate-title">核对与导出</h3>
<p class="wf-paper-write-gate-body">保存章节后可在核对页跑证据检查，再导出。</p>
<a class="wf-paper-write-gate-link" href="/student/work/verify.html?id=<?= $msId ?>">前往核对</a>
</div>
</div>
</header>

<div class="wf-paper-write-layout">
<aside class="wf-paper-write-sidebar">
<div class="wf-paper-write-sidebar-inner">
<h3 class="wf-paper-write-sidebar-title">章节</h3>
<ul class="wf-paper-write-section-list">
<?php foreach ($sections as $sec):
    $key = (string) $sec['section_key'];
    $label = $sectionNames[$key] ?? $key;
    $hasBody = trim((string) $sec['body_md']) !== '';
?>
<li>
<a class="wf-paper-write-section-link<?= $key === $active ? ' wf-paper-write-section-link--active' : '' ?>" href="<?= htmlspecialchars($baseUrl . '&section=' . rawurlencode($key)) ?>">
<span><?= htmlspecialchars($label) ?></span>
<?php if ((int) $sec['placeholder'] === 1): ?><span class="wf-status-pill wf-status-pill--draft">待数据</span>
<?php elseif ($hasBody): ?><span class="wf-status-pill wf-status-pill--success">有稿</span>
<?php else: ?><span class="wf-status-pill wf-status-pill--muted">空</span><?php endif; ?>
</a>
</li>
<?php endforeach; ?>
</ul>
</div>
</aside>

<div class="wf-paper-write-main">
<?php if ($activeSec): ?>
<?php $key = (string) $activeSec['section_key']; $saveFormId = 'save-' . $key; ?>
<header class="wf-paper-write-main-head">
<h3 class="wf-title"><?= htmlspecialchars($sectionNames[$key] ?? $key) ?></h3>
<form method="post" class="inline-form">
<input type="hidden" name="act" value="generate"><input type="hidden" name="section_key" value="<?= htmlspecialchars($key) ?>">
<button type="submit" class="atm-btn-primary">生成本章</button>
</form>
</header>
<div class="wf-paper-write-main-body">
<div class="wf-paper-write-write-grid">
<div class="wf-paper-write-editor">
<form method="post" id="<?= htmlspecialchars($saveFormId) ?>">
<input type="hidden" name="act" value="save"><input type="hidden" name="section_key" value="<?= htmlspecialchars($key) ?>">
<label class="wf-paper-write-subhead">正文（Markdown）</label>
<textarea name="body_md" rows="14" <?= (int) $activeSec['placeholder'] === 1 ? 'readonly' : '' ?>><?= htmlspecialchars((string) $activeSec['body_md']) ?></textarea>
</form>
<?php if (preg_match_all('/\[(\d+)\]/', (string) $activeSec['body_md'], $cites)): ?>
<p class="cite-row"><?php foreach (array_unique($cites[1]) as $citeId): ?><a href="#ev-<?= (int) $citeId ?>">[<?= (int) $citeId ?>]</a><?php endforeach; ?></p>
<?php endif; ?>
<div class="wf-paper-write-actions">
<button class="atm-btn-ghost" type="submit" form="<?= htmlspecialchars($saveFormId) ?>">保存本章</button>
<form method="post" class="inline-form">
<input type="hidden" name="act" value="lock"><input type="hidden" name="section_key" value="<?= htmlspecialchars($key) ?>"><input type="hidden" name="span_id" value="p1">
<button class="atm-btn-ghost" type="submit">锁段</button>
</form>
</div>
<form method="post" class="row diff-row wf-paper-write-diff-panel">
<input type="hidden" name="act" value="diff"><input type="hidden" name="section_key" value="<?= htmlspecialchars($key) ?>">
<label class="field-grow">修改说明<input name="instruction" placeholder="例如：缩短这一段"></label>
<button class="atm-btn-ghost" type="submit">生成 Diff</button>
</form>
</div>
<aside class="wf-paper-write-evidence">
<h3 class="wf-paper-write-subhead">左文右证</h3>
<?php if (!$items): ?><p class="empty">锁定文献后显示摘录。</p><?php endif; ?>
<?php foreach ($items as $it): ?>
<article class="ev-item" id="ev-<?= (int) $it['id'] ?>">
<p class="ev-title"><b>[<?= (int) $it['id'] ?>]</b> <?= htmlspecialchars($it['title']) ?></p>
<p class="muted">p.<?= (int) $it['page_no'] ?> <?= htmlspecialchars((string) $it['excerpt']) ?></p>
</article>
<?php endforeach; ?>
</aside>
</div>
</div>
<?php else: ?>
<p class="empty">还没有章节骨架，请从一条龙或规范清单推进。</p>
<?php endif; ?>
</div>
</div>
</section>

<?php foreach ($diffs as $d): ?>
<section class="wf-panel wf-paper-write-diff-panel">
<h2 class="wf-title">修改建议 <span class="wf-status-pill wf-status-pill--<?= $d['resolution'] === 'accept' ? 'success' : ($d['resolution'] === 'reject' ? 'muted' : 'draft') ?>"><?= htmlspecialchars($resolutions[$d['resolution']] ?? $d['resolution']) ?></span></h2>
<p class="wf-meta"><?= htmlspecialchars((string) $d['instruction']) ?></p>
<pre class="diff-preview"><?= htmlspecialchars((string) $d['after_md']) ?></pre>
<div class="wf-paper-write-actions">
<form method="post" class="inline-form">
<input type="hidden" name="act" value="resolve"><input type="hidden" name="diff_id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="how" value="accept">
<button type="submit" class="atm-btn-primary">接受</button>
</form>
<form method="post" class="inline-form">
<input type="hidden" name="act" value="resolve"><input type="hidden" name="diff_id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="how" value="reject">
<button type="submit" class="atm-btn-ghost">拒绝</button>
</form>
</div>
</section>
<?php endforeach; ?>

<section class="wf-panel">
<h2 class="wf-title">术语表</h2>
<form method="post" class="row">
<input type="hidden" name="act" value="terms">
<label>中文<input name="term_zh"></label>
<label>英文<input name="term_en"></label>
<button class="atm-btn-ghost" type="submit">保存术语</button>
</form>
<?php if (!$terms): ?><p class="empty">还没有术语</p><?php endif; ?>
<ul class="term-list">
<?php foreach ($terms as $term): ?><li><?= htmlspecialchars($term['term_zh']) ?> / <?= htmlspecialchars($term['term_en']) ?></li><?php endforeach; ?>
</ul>
</section>
</div>