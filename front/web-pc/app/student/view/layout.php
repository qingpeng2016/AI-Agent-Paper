<?php
$isAuth = str_contains((string) ($viewFile ?? ''), '/login.php');
$en = ($uiLang ?? 'zh') === 'en';
$here = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$t = static function (string $zh, string $english) use ($en): string {
    return $en ? $english : $zh;
};
$navId = (int) ($ms['id'] ?? 0);
if ($navId < 1 && !empty($user['id'])) {
    $navId = (int) \think\facade\Db::name('mvp_manuscripts')
        ->where('user_id', (int) $user['id'])
        ->whereNull('deleted_at')
        ->order('updated_at', 'desc')
        ->value('id');
}
if (!isset($showData) && $navId > 0 && !empty($user['id'])) {
    try {
        $navPaper = new \app\aipaper\service\Paper();
        $navMs = $navPaper->manuscript((int) $user['id'], $navId);
        $navSnap = $navPaper->snapshot((int) $navMs['pack_snapshot_id']);
        $showData = ($navSnap['sandbox_mode'] ?? '') === 'on' && (int) $navMs['has_data'] === 1;
    } catch (\Throwable) {
        $showData = false;
    }
}
$q = $navId > 0 ? '?id=' . $navId : '';
$work = static function (string $action) use ($q, $navId): string {
    return $navId > 0 ? '/student/work/' . $action . '.html' . $q : '/student/home/fresh.html';
};
$groups = [
    [$t('稿件', 'Manuscripts'), [
        ['list', $t('稿件列表', 'List'), '/student/home/index.html'],
    ]],
    [$t('工作台', 'Workbench'), [
        ['wizard', $t('一条龙', 'Wizard'), $work('wizard')],
        ['attr', $t('稿件属性', 'Attributes'), $work('attr')],
        ['guide', $t('规范清单', 'Guideline'), $work('guide')],
        ['literature', $t('文献', 'Literature'), $work('literature')],
        ['matrix', $t('精读矩阵', 'Matrix'), $work('matrix')],
        ['topic', $t('选题与查新', 'Topic'), $work('topic')],
        ['review', $t('综述', 'Review'), $work('review')],
        ['plan', $t('方案', 'Plan'), $work('plan')],
        ['claims', $t('论点账本', 'Claims'), $work('claims')],
        ['write', $t('写作', 'Write'), $work('write')],
        ['verify', $t('核对', 'Verify'), $work('verify')],
        ['export', $t('导出', 'Export'), $work('export')],
    ]],
    [$t('额度', 'Quota'), [
        ['billing', $t('余额与流水', 'Ledger'), '/student/home/billing.html'],
    ]],
];
if (!empty($showData)) {
    array_splice($groups[1][1], 8, 0, [['data', $t('数据与沙箱', 'Data'), $work('data')]]);
}
$on = static function (string $key) use ($here): bool {
    if ($key === 'list') {
        return (bool) preg_match('#/student/home/(index\\.html)?$#', $here);
    }
    if ($key === 'fresh' || $key === 'billing') {
        return str_contains($here, '/home/' . $key);
    }
    return str_contains($here, '/work/' . $key);
};
?>
<!doctype html>
<html lang="<?= $en ? 'en' : 'zh-CN' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($title ?? '') ?> · <?= $t('学生系统', 'Student') ?></title>
<link rel="stylesheet" href="/static/team.css?v=aipaper-nav32">
<link rel="stylesheet" href="/static/aipaper.css?v=aipaper-nav32">
<link rel="stylesheet" href="/static/paper-workflow.css?v=aipaper-nav32">
<link rel="stylesheet" href="/static/airs-workbench.css?v=aipaper-nav32">
<?php if ($isAuth): ?><link rel="stylesheet" href="/static/auth-studio.css?v=aipaper-nav32"><?php endif; ?>
</head>
<?php if ($isAuth): ?>
<body class="auth-studio">
<?php
$authPortal = $authPortal ?? 'student';
$authHomeHref = $authHomeHref ?? '/student/home/index.html';
$authSubtitle = $authSubtitle ?? '';
$isRegister = ($mode ?? '') === 'register';
$authTitle = $authTitle ?? ($isRegister ? $t('创建账号', 'Create account') : $t('欢迎回来', 'Welcome back'));
include dirname(__DIR__, 2) . '/aipaper/view/partials/auth-shell.php';
?>
<?php if (!empty($error)): ?><div class="flash flash-err" role="alert"><span><?= htmlspecialchars($error) ?></span><button type="button" class="flash-dismiss" data-flash-dismiss aria-label="<?= $t('关闭', 'Dismiss') ?>">×</button></div><?php endif; ?>
<?php if (!empty($ok)): ?><div class="flash flash-ok" role="status"><span><?= htmlspecialchars($ok) ?></span><button type="button" class="flash-dismiss" data-flash-dismiss aria-label="<?= $t('关闭', 'Dismiss') ?>">×</button></div><?php endif; ?>
<?php include $viewFile; ?>
<?php include dirname(__DIR__, 2) . '/aipaper/view/partials/auth-shell-end.php'; ?>
<script src="/static/aipaper.js?v=aipaper-nav32"></script>
<?php else: ?>
<body class="platform-team airs-workbench">
<header class="team-header">
<b><?= $t('科研智能体', 'Research Agent') ?></b>
<span class="team-header-path"><?= htmlspecialchars($title ?? $t('学生系统', 'Student')) ?></span>
<div class="team-header-actions">
<?php if (isset($balance)): ?><span class="ap-quota"><?= $t('剩余额度', 'Runs') ?> <b><?= (int) $balance ?></b></span><?php endif; ?>
<?php if (!empty($user)): ?>
<a class="button-secondary" href="/student/login/out.html"><?= $t('退出', 'Sign out') ?></a>
<?php endif; ?>
</div>
</header>
<div class="layout team-workspace">
<nav class="ap-side" aria-label="<?= $t('学生系统', 'Student') ?>">
<?php foreach ($groups as [$group, $links]): ?>
<p class="ap-l1"><?= htmlspecialchars($group) ?></p>
<?php foreach ($links as [$key, $label, $href]): ?>
<a class="ap-l2<?= $on($key) ? ' current' : '' ?>" href="<?= htmlspecialchars($href) ?>"><?= htmlspecialchars($label) ?></a>
<?php endforeach; ?>
<?php endforeach; ?>
</nav>
<main class="ap-main">
<div class="wf-root">
<?php if (!empty($error)): ?><div class="flash flash-err" role="alert"><span><?= htmlspecialchars($error) ?></span><button type="button" class="flash-dismiss" data-flash-dismiss aria-label="<?= $t('关闭', 'Dismiss') ?>">×</button></div><?php endif; ?>
<?php if (!empty($ok)): ?><div class="flash flash-ok" role="status"><span><?= htmlspecialchars($ok) ?></span><button type="button" class="flash-dismiss" data-flash-dismiss aria-label="<?= $t('关闭', 'Dismiss') ?>">×</button></div><?php endif; ?>
<?php include $viewFile; ?>
</div>
</main>
</div>
<?php include __DIR__ . '/../../aipaper/view/dialogs.php'; ?>
<script src="/static/aipaper.js?v=aipaper-nav32"></script>
<?php if (isset($balance) && (int) $balance < 1): ?>
<script>
document.querySelectorAll('main button').forEach(function (btn) {
    if (/生成|核对|运行统计|检索/.test(btn.textContent)) {
        btn.disabled = true;
        btn.textContent = '额度不足';
    }
});
</script>
<?php endif; ?>
<?php endif; ?>
</body>
</html>
