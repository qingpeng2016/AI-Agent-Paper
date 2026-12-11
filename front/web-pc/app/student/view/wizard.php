<?php
$en = ($uiLang ?? 'zh') === 'en';
$stepNames = [
    'intake' => $en ? 'Title' : '确认题目', 'guideline' => $en ? 'Guideline' : '规范', 'literature' => $en ? 'Literature' : '文献', 'matrix' => $en ? 'Matrix' : '矩阵',
    'topic' => $en ? 'Topic' : '选题', 'review' => $en ? 'Review' : '综述', 'plan' => $en ? 'Plan' : '方案', 'data' => $en ? 'Data' : '数据',
    'claims' => $en ? 'Claims' : '论点', 'write' => $en ? 'Write' : '写作', 'verify' => $en ? 'Verify' : '核对', 'export' => $en ? 'Export' : '导出',
];
$stepPages = [
    'intake' => 'attr', 'guideline' => 'guide', 'literature' => 'literature', 'matrix' => 'matrix',
    'topic' => 'topic', 'review' => 'review', 'plan' => 'plan', 'data' => 'data',
    'claims' => 'claims', 'write' => 'write', 'verify' => 'verify', 'export' => 'export',
];
$current = (string) ($sess['step_key'] ?? '');
$msId = (int) $ms['id'];
$currentLabel = $stepNames[$current] ?? $current;
$currentHref = '/student/work/' . ($stepPages[$current] ?? 'attr') . '.html?id=' . $msId;
$idx = array_search($current, $steps, true);
$stepNo = $idx === false ? 0 : (int) $idx + 1;
$stepTotal = max(1, count($steps));
$pct = (int) round(($stepNo / $stepTotal) * 100);
$t = static function (string $zh, string $eng) use ($en): string {
    return $en ? $eng : $zh;
};
?>
<div class="page-toolbar"><h1><?= $t('一条龙', 'Wizard') ?></h1></div>
<section class="wizard-panel">
<div class="wizard-progress-head">
<div class="wizard-progress-meta">
<span class="wizard-progress-label"><?= $t('进度', 'Progress') ?></span>
<span class="wizard-progress-fraction"><?= $stepNo ?> <span class="muted">/ <?= $stepTotal ?></span></span>
</div>
<div class="wizard-progress-bar" role="progressbar" aria-valuenow="<?= $stepNo ?>" aria-valuemin="1" aria-valuemax="<?= $stepTotal ?>" aria-label="<?= $t('流程进度', 'Workflow progress') ?>">
<div class="wizard-progress-fill" style="width:<?= (int) $pct ?>%"></div>
</div>
</div>
<div class="wizard-track-wrap">
<ol class="wizard-track">
<?php foreach ($steps as $i => $step):
    $href = '/student/work/' . ($stepPages[$step] ?? 'attr') . '.html?id=' . $msId;
    $isCurrent = $current === $step;
    $state = 'todo';
    if ($isCurrent) {
        $state = 'current';
    } elseif ($idx !== false && $i < $idx) {
        $state = 'done';
    }
    $label = $stepNames[$step] ?? $step;
?>
<li class="wizard-track-item wizard-track-item--<?= $state ?>">
<a class="wizard-track-link" href="<?= htmlspecialchars($href) ?>"<?= $isCurrent ? ' aria-current="step"' : '' ?>>
<span class="wizard-track-dot" aria-hidden="true"><?= (int) $i + 1 ?></span>
<span class="wizard-track-name"><?= htmlspecialchars($label) ?></span>
</a>
</li>
<?php endforeach; ?>
</ol>
</div>
<div class="wizard-focus">
<p class="wizard-focus-eyebrow"><?= $t('当前步骤', 'Current step') ?></p>
<h2 class="wizard-step-title"><?= htmlspecialchars($currentLabel) ?></h2>
<p class="muted wizard-hint"><?= $t('在左侧工作台对应页面完成编辑后，回到这里标记进入下一步。', 'Edit on the matching workbench page, then mark the step done here.') ?></p>
<div class="wizard-actions">
<a class="paper-btn-secondary atm-btn-ghost" href="<?= htmlspecialchars($currentHref) ?>"><?= $t('打开本步编辑页', 'Open this step') ?></a>
<form method="post"><input type="hidden" name="act" value="mock_step"><button type="submit" class="paper-btn-generate"><?= $t('Mock 本步并下一步', 'Mock step & next') ?></button></form>
<form method="post"><input type="hidden" name="act" value="next"><button type="submit" class="button-secondary"><?= $t('本步已完成，下一步', 'Step done — next') ?></button></form>
<form method="post"><input type="hidden" name="act" value="mock_all"><button type="submit" class="paper-btn-primary" data-confirm data-confirm-title="<?= $t('Mock 跑通全流程', 'Mock full pipeline') ?>" data-confirm-body="<?= $t('将从当前步自动演示到导出，并生成 Markdown/BibTeX（不扣额度）。确定？', 'Auto-mock through export with demo content. No quota charge. Continue?') ?>"><?= $t('Mock 跑到导出', 'Mock through export') ?></button></form>
</div>
<p class="wizard-footnote muted" style="margin-top:12px"><?= $t('Mock 按稿件标题动态生成文献、综述与分章正文；导出文件可在「导出」页下载。', 'Mock fills literature, review, sections from your title; download export from Export page.') ?></p>
</div>
</section>
<p class="muted wizard-footnote"><?= $t('上方时间线可点开任一步回看；左侧菜单与步骤一一对应。', 'Use the timeline to jump; the left menu lists the same steps.') ?></p>