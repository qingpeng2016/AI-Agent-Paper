<?php
$isAuth = str_contains((string) ($viewFile ?? ''), '/login.php');
$here = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$action = '';
if (preg_match('#/desk/([a-z0-9_]+)#', $here, $m)) {
    $action = $m[1];
}
$route = (string) ($_GET['route'] ?? '');
$groups = [
    ['看板', [
        ['index', '', '看板', '/super/desk/index.html'],
    ]],
    ['学科包', [
        ['packs', '', '草稿列表', '/super/desk/packs.html'],
    ]],
    ['约束模板', [
        ['templates', '', '模板列表', '/super/desk/templates.html'],
    ]],
    ['场景模板', [
        ['scenes', '', '场景列表', '/super/desk/scenes.html'],
    ]],
    ['模型路由', [
        ['models', 'writer', '写作', '/super/desk/models.html?route=writer'],
        ['models', 'verifier', '核对', '/super/desk/models.html?route=verifier'],
    ]],
    ['额度', [
        ['quota', '', '注册赠送', '/super/desk/quota.html'],
        ['adjust', '', '手工加额度', '/super/desk/adjust.html'],
    ]],
    ['开关', [
        ['flags', '', '全局开关', '/super/desk/flags.html'],
    ]],
    ['运维', [
        ['ops', '', '运维台', '/super/desk/ops.html'],
        ['users', '', '用户', '/super/desk/users.html'],
        ['papers', '', '稿件', '/super/desk/papers.html'],
        ['runs', '', '步骤运行', '/super/desk/runs.html'],
    ]],
    ['发布记录', [
        ['publishes', '', '记录列表', '/super/desk/publishes.html'],
    ]],
];
$on = static function (string $act, string $needRoute) use ($action, $route): bool {
    if ($act === 'index' && ($action === '' || $action === 'index')) {
        return $needRoute === '';
    }
    if ($act === 'ops' && $action === 'ops') {
        return $needRoute === '';
    }
    if ($action !== $act) {
        return false;
    }
    if ($act === 'models') {
        $current = $route === 'verifier' ? 'verifier' : 'writer';
        return $current === $needRoute;
    }
    return true;
};
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($title ?? '') ?> · 超管系统</title>
<link rel="stylesheet" href="/static/team.css?v=aipaper-nav26">
<link rel="stylesheet" href="/static/aipaper.css?v=aipaper-nav26">
<?php if ($isAuth): ?><link rel="stylesheet" href="/static/auth-studio.css?v=aipaper-nav26"><?php endif; ?>
</head>
<?php if ($isAuth): ?>
<body class="auth-studio">
<?php
$authPortal = $authPortal ?? 'super';
$authHomeHref = $authHomeHref ?? '/super/desk/index.html';
$authTitle = $authTitle ?? '超管登录';
$authSubtitle = $authSubtitle ?? '发布学科包、模板和额度；不改学生正文。';
include dirname(__DIR__, 2) . '/aipaper/view/partials/auth-shell.php';
?>
<?php if (!empty($error)): ?><div class="flash flash-err" role="alert"><span><?= htmlspecialchars($error) ?></span><button type="button" class="flash-dismiss" data-flash-dismiss aria-label="关闭">×</button></div><?php endif; ?>
<?php if (!empty($ok)): ?><div class="flash flash-ok" role="status"><span><?= htmlspecialchars($ok) ?></span><button type="button" class="flash-dismiss" data-flash-dismiss aria-label="关闭">×</button></div><?php endif; ?>
<?php include $viewFile; ?>
<?php include dirname(__DIR__, 2) . '/aipaper/view/partials/auth-shell-end.php'; ?>
<script src="/static/aipaper.js?v=aipaper-nav26"></script>
<?php else: ?>
<body class="platform-team">
<header class="team-header">
<b>科研智能体</b>
<span class="team-header-path"><?= htmlspecialchars($title ?? '超管系统') ?></span>
<div class="team-header-actions">
<?php if (!empty($user['role'])): ?><span class="ap-quota">角色 <b><?= htmlspecialchars((string) $user['role']) ?></b></span><?php endif; ?>
<?php if (!empty($user)): ?><a class="button-secondary" href="/super/login/out.html">退出</a><?php endif; ?>
</div>
</header>
<div class="layout team-workspace">
<nav class="ap-side" aria-label="超管系统">
<?php foreach ($groups as [$group, $links]): ?>
<?php
    // 仅「看板」单页入口可点一级；其余分组名只做标题，必须点二级菜单
    $singleL1 = count($links) === 1 && $links[0][1] === '' && ($links[0][0] ?? '') === 'index';
?>
<?php if ($singleL1): ?>
<a class="ap-l1 ap-link<?= $on($links[0][0], '') ? ' current' : '' ?>" href="<?= $links[0][3] ?>"><?= htmlspecialchars($group) ?></a>
<?php else: ?>
<p class="ap-l1"><?= htmlspecialchars($group) ?></p>
<?php foreach ($links as [$act, $need, $label, $href]): ?>
<a class="ap-l2<?= $on($act, $need) ? ' current' : '' ?>" href="<?= htmlspecialchars($href) ?>"><?= htmlspecialchars($label) ?></a>
<?php endforeach; ?>
<?php endif; ?>
<?php endforeach; ?>
</nav>
<main class="ap-main">
<?php if (!empty($error)): ?><div class="flash flash-err" role="alert"><span><?= htmlspecialchars($error) ?></span><button type="button" class="flash-dismiss" data-flash-dismiss aria-label="关闭">×</button></div><?php endif; ?>
<?php if (!empty($ok)): ?><div class="flash flash-ok" role="status"><span><?= htmlspecialchars($ok) ?></span><button type="button" class="flash-dismiss" data-flash-dismiss aria-label="关闭">×</button></div><?php endif; ?>
<?php include $viewFile; ?>
</main>
</div>
<?php include __DIR__ . '/../../aipaper/view/dialogs.php'; ?>
<script src="/static/aipaper.js?v=aipaper-nav26"></script>
<?php endif; ?>
</body>
</html>
