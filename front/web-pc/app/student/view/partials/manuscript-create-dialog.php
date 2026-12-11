<?php
$en = ($uiLang ?? 'zh') === 'en';
$scenes = ['thesis' => $en ? 'Thesis' : '毕业论文', 'review' => $en ? 'Review' : '文献综述', 'proposal' => $en ? 'Proposal' : '开题报告', 'empirical' => $en ? 'Empirical' : '课程实证'];
$dialogOpen = !empty($openManuscriptDialog);
?>
<dialog id="manuscript-create-dialog" class="dialog-wide" aria-labelledby="manuscript-create-title"<?= $dialogOpen ? ' data-reopen' : '' ?>>
<div class="section-heading ap-dialog-head">
<h2 id="manuscript-create-title" style="margin:0"><?= $en ? 'New manuscript' : '新建稿件' ?></h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="<?= $en ? 'Close' : '关闭' ?>">×</button>
</div>
<p class="muted" style="margin:0 0 12px"><?= $en ? 'Only published packs are listed. The snapshot stays bound to this manuscript.' : '只列出已发布的学科包。提交后本稿绑定这一版快照。' ?></p>
<?php if (empty($packs)): ?>
<p class="empty"><?= $en ? 'No published pack. Ask an operator to publish one.' : '还没有已发布的学科包。' ?></p>
<div class="dialog-actions"><button type="button" class="button-secondary" data-close><?= $en ? 'Close' : '关闭' ?></button></div>
<?php else: ?>
<form method="post" action="/student/home/fresh.html" class="stack">
<label><?= $en ? 'Published pack' : '已发布学科包' ?>
<select name="pack_snapshot_id" required>
<?php foreach ($packs as $p): ?>
<option value="<?= (int) $p['id'] ?>"><?= htmlspecialchars($p['name_zh']) ?> · v<?= (int) $p['version_no'] ?></option>
<?php endforeach; ?>
</select>
</label>
<div class="checks">
<?php foreach ($scenes as $key => $label): ?>
<label><input type="radio" name="scene_key" value="<?= $key ?>" <?= $key === 'thesis' ? 'checked' : '' ?>><?= htmlspecialchars($label) ?></label>
<?php endforeach; ?>
</div>
<label><?= $en ? 'Title' : '标题' ?><input name="title" value="<?= $en ? 'Untitled' : '未命名' ?>" maxlength="200" required></label>
<div class="checks">
<label><?= $en ? 'Writing language' : '写作语言' ?>
<select name="writing_lang"><option value="zh">中文</option><option value="en">English</option></select>
</label>
<label><?= $en ? 'Entry' : '入口' ?>
<select name="entry_mode">
<?php if (!empty($allowWizard)): ?><option value="wizard"><?= $en ? 'Wizard' : '一条龙' ?></option><?php endif; ?>
<option value="workbench"><?= $en ? 'Workbench' : '精细工作台' ?></option>
</select>
</label>
<label><?= $en ? 'Target words' : '目标字数' ?><input name="target_words" type="number" min="1" value="8000"></label>
</div>
<label class="label-inline ap-ms-has-data"><input type="checkbox" name="has_data" value="1" checked><?= $en ? 'I have data' : '我有数据' ?></label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close><?= $en ? 'Cancel' : '取消' ?></button>
<button type="submit"><?= $en ? 'Create' : '新建' ?></button>
</div>
</form>
<?php endif; ?>
</dialog>
<script>
(function () {
    var dialog = document.getElementById('manuscript-create-dialog');
    if (!dialog) return;
    var box = dialog.querySelector('.ap-ms-has-data');
    if (!box) return;
    var sync = function () {
        var picked = dialog.querySelector('input[name=scene_key]:checked');
        var hide = picked && picked.value === 'review';
        box.hidden = hide;
        if (hide) box.querySelector('input').checked = false;
    };
    dialog.querySelectorAll('input[name=scene_key]').forEach(function (el) { el.addEventListener('change', sync); });
    sync();
})();
</script>