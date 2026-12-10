<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $escape($title) ?> · FizzPay</title>
    <link rel="stylesheet" href="/static/team.css?v=workspace-ui-65">
</head>
<body class="platform-team">
<div class="layout team-workspace"><main><div class="page-toolbar"><h1><?= $escape($title) ?></h1>
    <?php if (!empty($shopName)): ?><span class="muted">当前商户 · <?= $escape($shopName) ?></span><?php endif ?>
</div>
