<?php

use app\aipaper\support\WizardFlow;

$en = ($uiLang ?? 'zh') === 'en';
$current = (string) ($sess['step_key'] ?? '');
$msId = (int) $ms['id'];
$confirmed = json_decode((string) ($sess['confirmed_json'] ?? '{}'), true) ?: [];
$meta = WizardFlow::meta($current);
$moduleId = WizardFlow::moduleIdForStep($current);
$moduleSteps = WizardFlow::stepsForModule($moduleId, $steps);
$idx = array_search($current, $steps, true);
$stepNo = $idx === false ? 0 : (int) $idx + 1;
$stepTotal = max(1, count($steps));
$pct = (int) round(($stepNo / $stepTotal) * 100);
$editHref = '/student/work/' . ($meta['page'] ?? 'attr') . '.html?id=' . $msId;
$t = static function (string $zh, string $eng) use ($en): string {
    return $en ? $eng : $zh;
};
$title = $en ? ($meta['title_en'] ?? $current) : ($meta['title_zh'] ?? $current);
$summary = $en ? ($meta['summary_en'] ?? '') : ($meta['summary_zh'] ?? '');
$moduleMeta = null;
foreach (WizardFlow::MODULES as $m) {
    if ($m['id'] === $moduleId) {
        $moduleMeta = $m;
        break;
    }
}
$isExport = $current === 'export';
$iconFor = static function (string $status): string {
    return match ($status) {
        'completed' => '✓',
        'running' => '…',
        'waiting_human' => '⏸',
        'failed' => '!',
        default => '○',
    };
};
?>
<section class="wizard-panel wf-panel wizard-panel--page">
<?php if ($moduleMeta): ?>
<header class="wizard-module-head">
<h2 class="wf-title wf-title--module-head"><?= htmlspecialchars($en ? $moduleMeta['label_en'] : $moduleMeta['label_zh']) ?></h2>
<p class="wf-meta wizard-module-desc"><?= htmlspecialchars($en ? $moduleMeta['desc_en'] : $moduleMeta['desc_zh']) ?></p>
</header>
<?php endif; ?>
<div class="wizard-progress-head">
<div class="wizard-progress-meta">
<span class="wizard-progress-label"><?= $t('全稿进度', 'Manuscript progress') ?></span>
<span class="wizard-progress-fraction"><?= $stepNo ?> <span class="muted">/ <?= $stepTotal ?></span></span>
</div>
<div class="wizard-progress-bar" role="progressbar" aria-valuenow="<?= $stepNo ?>" aria-valuemin="1" aria-valuemax="<?= $stepTotal ?>">
<div class="wizard-progress-fill" style="width:<?= (int) $pct ?>%"></div>
</div>
</div>
<?php if (count($moduleSteps) > 1): ?>
<div class="wizard-track-wrap">
<ol class="wizard-track wizard-track--sub">
<?php foreach ($moduleSteps as $i => $step):
    $sm = WizardFlow::meta($step);
    $href = '/student/work/wizard.html?id=' . $msId . '&step=' . rawurlencode($step);
    $isCurrent = $current === $step;
    $st = WizardFlow::stepStatus($step, $current, $steps, $confirmed);
    $state = $isCurrent ? 'current' : ($st === 'completed' ? 'done' : 'todo');
    $label = $en ? ($sm['title_en'] ?? $step) : ($sm['title_zh'] ?? $step);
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
<?php endif; ?>
<?php include __DIR__ . '/partials/wizard/panel.php'; ?>
<section class="wf-panel paper-panel--flow wizard-flow-panel">
<div class="paper-flow-head">
<h3 class="wf-title paper-panel-title--tight"><?= $t('运行进度', 'Run progress') ?></h3>
<span class="paper-flow-badge paper-flow-badge--running"><?= $t('执行中', 'Running') ?></span>
</div>
<?php if ($current === 'intake'): ?>
<p class="wizard-boundary"><?= htmlspecialchars(WizardFlow::intakeBoundaryZh()) ?></p>
<?php endif; ?>
<?php if (WizardFlow::showTopicPhases($current)):
    $phases = WizardFlow::topicPhaseRows($current, $steps, $en);
?>
<ol class="paper-flow-steps">
<?php foreach ($phases as $row): ?>
<li class="paper-flow-step paper-flow-step--<?= htmlspecialchars($row['status'] === 'waiting_human' ? 'running' : ($row['status'] === 'pending' ? 'pending' : $row['status'])) ?>">
<span class="paper-flow-step-icon" aria-hidden="true"><?= htmlspecialchars($iconFor($row['status'])) ?></span>
<div class="paper-flow-step-body">
<span class="paper-flow-step-label"><?= htmlspecialchars($row['label']) ?></span>
<?php if ($row['status'] === 'running'): ?>
<span class="paper-flow-step-running"><?= $t('流水线处理中，完成后自动进入下一步', 'Pipeline running — advances automatically') ?></span>
<?php elseif ($row['status'] === 'waiting_human'): ?>
<span class="paper-flow-step-running"><?= $t('即将写入并进入下一步', 'Finishing this stage…') ?></span>
<?php endif; ?>
</div>
</li>
<?php endforeach; ?>
</ol>
<?php else: ?>
<ol class="paper-flow-steps">
<li class="paper-flow-step paper-flow-step--running">
<span class="paper-flow-step-icon" aria-hidden="true">…</span>
<div class="paper-flow-step-body">
<span class="paper-flow-step-label"><?= htmlspecialchars($title) ?></span>
<span class="paper-flow-step-running"><?= htmlspecialchars($summary) ?></span>
</div>
</li>
</ol>
<?php endif; ?>
<p class="wf-meta wizard-pipeline-note"><?= $t('一条龙按队列自动执行各技能；本步产出写入同一稿件，完成后自动进入下一步。', 'The wizard runs each skill in queue and advances when the step finishes.') ?></p>
<details class="wizard-mock-details">
<summary><?= $t('演示：Mock 自动填充', 'Demo: mock fill') ?></summary>
<div class="wizard-actions wizard-actions--mock">
<form method="post"><input type="hidden" name="act" value="mock_step"><button type="submit" class="paper-btn-generate"><?= $t('Mock 本步并下一步', 'Mock step & next') ?></button></form>
<form method="post"><input type="hidden" name="act" value="mock_all"><button type="submit" class="paper-btn-primary" data-confirm data-confirm-title="<?= $t('Mock 跑通全流程', 'Mock full pipeline') ?>" data-confirm-body="<?= $t('将从当前步自动演示到导出（不扣额度）。确定？', 'Auto-mock through export. No quota. Continue?') ?>"><?= $t('Mock 跑到导出', 'Mock through export') ?></button></form>
</div>
</details>
</section>
</section>