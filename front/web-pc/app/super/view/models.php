<?php
$only = (string) ($_GET['route'] ?? '');
if ($only !== 'writer' && $only !== 'verifier') {
    $only = '';
}
?>
<div class="page-toolbar"><h1><?= $only === 'verifier' ? '核对路由' : ($only === 'writer' ? '写作路由' : '模型路由') ?></h1></div>
<p class="muted">只保存配置，不调用模型，也不存放 API Key。写作和核对的模型名不能相同。</p>
<?php foreach ($routes as $r): if ($only !== '' && $r['route_key'] !== $only) continue; ?>
<section>
<h2><?= $r['route_key'] === 'verifier' ? '核对' : '写作' ?></h2>
<form method="post" class="stack">
<input type="hidden" name="route_key" value="<?= htmlspecialchars($r['route_key']) ?>">
<label>显示名<input name="display_name" value="<?= htmlspecialchars($r['display_name']) ?>"></label>
<label>供应商<input name="provider" value="<?= htmlspecialchars($r['provider']) ?>"></label>
<label>地址<input name="base_url" value="<?= htmlspecialchars($r['base_url']) ?>"></label>
<label>模型名<input name="model_name" value="<?= htmlspecialchars($r['model_name']) ?>"></label>
<div class="form-actions"><button type="submit">保存</button></div>
</form>
</section>
<?php endforeach; ?>
