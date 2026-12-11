<?php
$en = ($uiLang ?? 'zh') === 'en';
$statusText = ['draft' => '草稿', 'in_progress' => '进行中', 'exported' => '已导出'];
?>
<div class="page-toolbar"><h1><?= $en ? 'Attributes' : '稿件属性' ?></h1></div>
<section>
<p class="meta-line">状态 <?= htmlspecialchars($statusText[$ms['status']] ?? $ms['status']) ?> · 文献版本 <?= (int) $litVer ?> · 最近核对 <?= htmlspecialchars($verifyPass) ?> · 官方模板 <?= $templateName !== '' ? htmlspecialchars($templateName) : '未绑定' ?></p>
<p class="muted">学科包快照已绑定，不能在这里更换。要换学科请新建稿。</p>
<form method="post" class="stack">
<div class="field-grid field-grid--attr">
<label class="field-span"><?= $en ? 'Title' : '标题' ?><input name="title" maxlength="200" value="<?= htmlspecialchars((string) $ms['title']) ?>" required></label>
<label><?= $en ? 'Target words' : '目标字数' ?><input name="target_words" type="number" min="1" value="<?= (int) $ms['target_words'] ?>"></label>
<label><?= $en ? 'Writing language' : '写作语言' ?>
<select name="writing_lang"><option value="zh">中文</option><option value="en" <?= ($ms['writing_lang'] ?? '') === 'en' ? 'selected' : '' ?>>English</option></select>
</label>
<label class="label-inline field-check"><input type="checkbox" name="has_data" value="1" <?= (int) $ms['has_data'] === 1 ? 'checked' : '' ?>><?= $en ? 'I have data' : '我有数据' ?></label>
</div>
<div class="form-actions"><button type="submit">保存</button></div>
</form>
</section>