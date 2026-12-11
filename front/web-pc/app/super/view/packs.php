<?php
$sceneNames = ['thesis' => '毕业论文', 'review' => '文献综述', 'proposal' => '开题报告', 'empirical' => '课程实证'];
$statusNames = ['draft' => '草稿', 'published' => '已发布', 'offline' => '已下线'];
$editPackId = (int) ($editPackId ?? 0);
$asList = static function ($value): string {
    if (is_array($value)) {
        $items = $value;
    } else {
        $decoded = json_decode((string) $value, true);
        $items = is_array($decoded) ? $decoded : preg_split('/\s*,\s*/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
    }
    return implode('、', array_map('strval', $items));
};
$packPayload = static function (array $p) use ($asList): string {
    $sources = $p['source_codes'] ?? [];
    if (!is_array($sources)) {
        $sources = json_decode((string) $sources, true) ?: [];
    }
    return json_encode([
        'id' => (int) $p['id'],
        'code' => (string) $p['code'],
        'name_zh' => (string) $p['name_zh'],
        'name_en' => (string) $p['name_en'],
        'sources' => array_values($sources),
        'sandbox_mode' => (string) $p['sandbox_mode'],
        'blurb_zh' => (string) ($p['blurb_zh'] ?? ''),
        'blurb_en' => (string) ($p['blurb_en'] ?? ''),
        '_dialogTitle' => '编辑草稿 · ' . ($p['name_zh'] ?? $p['code']),
    ], JSON_UNESCAPED_UNICODE);
};
?>
<div class="page-toolbar">
<h1>草稿列表</h1>
<div class="ops"><button type="button" data-open="pack-create-dialog">新建草稿</button></div>
</div>
<dialog id="pack-create-dialog" class="dialog-wide" aria-labelledby="pack-create-title">
<div class="section-heading ap-dialog-head">
<h2 id="pack-create-title" style="margin:0">新建草稿</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<form method="post" class="stack" style="margin:0" action="/super/desk/packs.html">
<label>编码 code<input name="code" placeholder="例如 edu_stats" pattern="[a-z0-9_]+" required></label>
<div class="checks">
<label>中文名<input name="name_zh" required></label>
<label>英文名<input name="name_en" required></label>
</div>
<div class="checks">
<label><input type="checkbox" name="sources[]" value="arxiv" checked>arxiv</label>
<label><input type="checkbox" name="sources[]" value="openalex" checked>openalex</label>
<label><input type="checkbox" name="sources[]" value="pubmed">pubmed</label>
<label><input type="checkbox" name="sources[]" value="crossref">crossref</label>
</div>
<label>沙箱
<select name="sandbox_mode"><option value="on">开启</option><option value="off">关闭</option></select>
</label>
<label>给学生看的说明<input name="blurb_zh" maxlength="500"></label>
<label>English blurb<input name="blurb_en" maxlength="500"></label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">保存草稿</button>
</div>
</form>
</dialog>
<dialog id="pack-edit-dialog" class="dialog-wide" aria-labelledby="pack-edit-title"<?= $editPackId > 0 ? ' data-reopen data-ap-autofill="' . (int) $editPackId . '"' : '' ?>>
<div class="section-heading ap-dialog-head">
<h2 id="pack-edit-title" data-ap-dialog-title style="margin:0">编辑草稿</h2>
<button type="button" class="button-secondary ap-dialog-close" data-close aria-label="关闭">×</button>
</div>
<p class="muted" style="margin:0 0 12px">改的是草稿内容；已发布快照不变，再次「发布」才会让学生选到新版本。</p>
<form method="post" class="stack" style="margin:0" action="/super/desk/packs.html">
<input type="hidden" name="id" value="">
<input type="hidden" name="code" value="">
<p class="muted ap-pack-code-line" style="margin:0"></p>
<div class="checks">
<label>中文名<input name="name_zh" required></label>
<label>英文名<input name="name_en" required></label>
</div>
<div class="checks">
<label><input type="checkbox" name="sources[]" value="arxiv">arxiv</label>
<label><input type="checkbox" name="sources[]" value="openalex">openalex</label>
<label><input type="checkbox" name="sources[]" value="pubmed">pubmed</label>
<label><input type="checkbox" name="sources[]" value="crossref">crossref</label>
</div>
<label>沙箱
<select name="sandbox_mode"><option value="on">开启</option><option value="off">关闭</option></select>
</label>
<label>给学生看的说明<input name="blurb_zh" maxlength="500"></label>
<label>English blurb<input name="blurb_en" maxlength="500"></label>
<div class="dialog-actions">
<button type="button" class="button-secondary" data-close>取消</button>
<button type="submit">保存草稿</button>
</div>
</form>
</dialog>
<section>
<div class="table-scroll"><table class="ap-table">
<thead><tr>
<th>名称</th><th>编码</th><th>状态</th><th>来源</th><th>沙箱</th><th>场景</th><th class="col-actions col-actions-wide">操作</th>
</tr></thead>
<tbody>
<?php foreach ($packs as $p):
    $scenesForPack = [];
    foreach ($scenes as $sc) {
        if ((int) $sc['pack_id'] === (int) $p['id']) {
            $scenesForPack[] = $sceneNames[$sc['scene_key']] ?? $sc['scene_key'];
        }
    }
    $payloadAttr = htmlspecialchars($packPayload($p), ENT_QUOTES, 'UTF-8');
?>
<tr data-pack-row="<?= (int) $p['id'] ?>" data-ap-payload="<?= $payloadAttr ?>">
<td><?= htmlspecialchars($p['name_zh']) ?></td>
<td><code class="inline-code"><?= htmlspecialchars($p['code']) ?></code></td>
<td><span class="tag"><?= htmlspecialchars($statusNames[$p['status']] ?? $p['status']) ?></span></td>
<td class="muted"><?= htmlspecialchars($asList($p['source_codes'])) ?></td>
<td><?= $p['sandbox_mode'] === 'on' ? '开启' : '关闭' ?></td>
<td class="col-scenes muted" title="<?= $scenesForPack ? htmlspecialchars(implode('、', $scenesForPack)) : '' ?>"><?= $scenesForPack ? htmlspecialchars(implode('、', $scenesForPack)) : '—' ?></td>
<td class="col-actions col-actions-wide">
<div class="table-actions">
<button type="button" class="button-secondary" data-open="pack-edit-dialog" data-ap-payload="<?= $payloadAttr ?>">编辑</button>
<?php
$st = (string) ($p['status'] ?? 'draft');
if ($st === 'published'): ?>
<form method="post" action="/super/desk/packs.html"><input type="hidden" name="act" value="publish"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button type="submit" data-confirm data-confirm-title="再发一版" data-confirm-body="将生成新快照供学生选用，确定发布？">再发布</button></form>
<form method="post" action="/super/desk/packs.html"><input type="hidden" name="act" value="offline"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="button-secondary" type="submit" data-confirm data-confirm-title="下线学科包" data-confirm-body="下线后学生无法选到新版本，确定？">下线</button></form>
<?php else: ?>
<form method="post" action="/super/desk/packs.html"><input type="hidden" name="act" value="publish"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button type="submit" data-confirm data-confirm-title="发布学科包" data-confirm-body="将生成新快照供学生选用，确定发布？">发布</button></form>
<?php endif; ?>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php if (!$packs): ?><p class="empty">还没有学科包草稿，点「新建草稿」。</p><?php endif; ?>
</section>
<script>
(function () {
    var dialog = document.getElementById('pack-edit-dialog');
    if (!dialog) return;
    var codeLine = dialog.querySelector('.ap-pack-code-line');
    var origOpen = dialog.showModal.bind(dialog);
    dialog.showModal = function () {
        var form = dialog.querySelector('form');
        if (form && codeLine) {
            var code = form.querySelector('[name="code"]');
            codeLine.textContent = code && code.value ? '编码 ' + code.value + '（创建后不可改）' : '';
        }
        return origOpen();
    };
    var autofillId = dialog.getAttribute('data-ap-autofill');
    if (autofillId) {
        var row = document.querySelector('[data-pack-row="' + autofillId + '"]');
        if (row) {
            var btn = row.querySelector('[data-open="pack-edit-dialog"]');
            if (btn) btn.click();
        }
    }
})();
</script>