<?php
$en = ($uiLang ?? 'zh') === 'en';
$openManuscriptDialog = true;
?>
<div class="page-toolbar"><h1><?= $en ? 'New manuscript' : '新建稿件' ?></h1></div>
<p class="muted"><?= $en ? 'Choose pack and scene in the dialog. You can also use 新建 on the manuscript list.' : '在弹窗中选择学科包与场景。也可在稿件列表点「新建」。' ?></p>
<?php include __DIR__ . '/partials/manuscript-create-dialog.php'; ?>