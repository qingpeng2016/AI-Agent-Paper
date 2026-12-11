<div class="page-toolbar">
<h1>场景列表</h1>
<div class="ops"><button type="button" data-open="scene-create-dialog">新建场景</button></div>
</div>
<dialog id="scene-create-dialog" class="dialog-wide" aria-labelledby="scene-create-title">
<div class="section-heading ap-dialog-head">
<h2 id="scene-create-title" style="margin:0">新建场景模板</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<form method="post" class="stack stack-wide" style="margin:0">
<label>学科包
<select name="pack_id"><?php foreach ($packs as $p): ?><option value="<?= (int) $p['id'] ?>"><?= htmlspecialchars($p['code']) ?></option><?php endforeach; ?></select>
</label>
<label>场景键
<select name="scene_key"><option>thesis</option><option>review</option><option>proposal</option><option>empirical</option></select>
</label>
<div class="checks">
<label>中文名<input name="name_zh" value="课程实证"></label>
<label>英文名<input name="name_en" value="Empirical"></label>
</div>
<label>步骤，逗号分隔<input name="steps" value="intake,literature,matrix,plan,data,claims,write,verify,export"></label>
<label>章节<input name="sections" value="abstract,intro,method,result"></label>
<label>必须确认的步骤<input name="confirm" value="plan,claims"></label>
<label>约束模板
<select name="requirement_template_id"><option value="0">无</option><?php foreach ($templates as $t): ?><option value="<?= (int) $t['id'] ?>"><?= htmlspecialchars($t['code']) ?></option><?php endforeach; ?></select>
</label>
<label>默认字数<input name="default_target_words" type="number" value="8000"></label>
<div class="checks">
<label><input type="checkbox" name="export_block" value="1">核对未过则挡导出</label>
<label><input type="checkbox" name="allow_has_data" value="1" checked>允许学生声明有数据</label>
</div>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">保存场景</button>
</div>
</form>
</dialog>
<section>
<div class="table-scroll"><table class="ap-table"><thead><tr><th>包</th><th>场景</th><th>名称</th></tr></thead>
<tbody>
<?php foreach ($scenes as $s): ?>
<tr><td><?= (int) $s['pack_id'] ?></td><td><?= htmlspecialchars($s['scene_key']) ?></td><td><?= htmlspecialchars($s['name_zh']) ?></td></tr>
<?php endforeach; ?>
</tbody>
</table></div>
</section>