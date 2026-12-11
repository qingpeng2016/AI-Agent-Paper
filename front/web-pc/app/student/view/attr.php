<?php
$en = ($uiLang ?? 'zh') === 'en';
$statusText = ['draft' => '草稿', 'in_progress' => '进行中', 'exported' => '已导出'];
$statusLabel = $statusText[$ms['status']] ?? $ms['status'];
$tplLabel = $templateName !== '' ? $templateName : ($en ? 'None' : '未绑定');
$litLabel = $litVer > 0 ? ($en ? 'v' : '第 ') . (int) $litVer . ($en ? '' : ' 版') : ($en ? 'Not locked' : '尚未锁定');
?>
<div class="page-toolbar"><h1><?= $en ? 'Attributes' : '稿件属性' ?></h1></div>
<section class="attr-panel">
<dl class="attr-summary">
    <div class="attr-summary-item"><dt><?= $en ? 'Status' : '稿件状态' ?></dt><dd><?= htmlspecialchars((string) $statusLabel) ?></dd></div>
    <div class="attr-summary-item"><dt><?= $en ? 'Literature' : '文献版本' ?></dt><dd><?= htmlspecialchars($litLabel) ?></dd></div>
    <div class="attr-summary-item"><dt><?= $en ? 'Last check' : '最近核对' ?></dt><dd><?= htmlspecialchars($verifyPass) ?></dd></div>
    <div class="attr-summary-item"><dt><?= $en ? 'Official spec' : '规范模板' ?></dt><dd><?= htmlspecialchars($tplLabel) ?></dd></div>
</dl>
<p class="attr-note muted"><?= $en ? 'Discipline pack is fixed for this manuscript. Start a new one to switch field.' : '本篇稿件的学科包与规范模板已固定；如需换学科或模板，请从「稿件列表」新建稿件。' ?></p>
<form method="post" class="stack attr-form">
<div class="field-grid field-grid--attr">
<label class="field-span"><?= $en ? 'Title' : '标题' ?><input name="title" maxlength="200" value="<?= htmlspecialchars((string) $ms['title']) ?>" required></label>
<label><?= $en ? 'Target words' : '目标字数' ?><input name="target_words" type="number" min="1" value="<?= (int) $ms['target_words'] ?>"></label>
<label><?= $en ? 'Writing language' : '写作语言' ?>
<select name="writing_lang"><option value="zh">中文</option><option value="en" <?= ($ms['writing_lang'] ?? '') === 'en' ? 'selected' : '' ?>>English</option></select>
</label>
<label class="label-inline field-check"><input type="checkbox" name="has_data" value="1" <?= (int) $ms['has_data'] === 1 ? 'checked' : '' ?>><?= $en ? 'I have data' : '我有数据' ?></label>
</div>
<div class="form-actions"><button type="submit"><?= $en ? 'Save' : '保存' ?></button></div>
</form>
</section>