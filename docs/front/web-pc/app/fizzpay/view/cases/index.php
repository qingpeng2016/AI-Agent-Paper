<?php
use app\fizzpay\service\Casebook;
use app\fizzpay\service\Money;

require __DIR__ . '/../status-badge.php';

$isDispute = $page === 'dispute';
$states = $isDispute ? Casebook::DISPUTE_STATES : Casebook::LATE_STATES;
$hidden = static function (string $op,int $id=0) use ($escape,$csrf): void { echo '<input type="hidden" name="csrf" value="'.$escape($csrf).'"><input type="hidden" name="op" value="'.$escape($op).'"><input type="hidden" name="id" value="'.$id.'">'; };
$scope = [];
parse_str(parse_url($url(),PHP_URL_QUERY) ?: '',$scope);
$recordDraft = $error !== '' && is_string($_POST['op'] ?? null) && $_POST['op'] === 'record';
$draft = static function (string $key, string $default = '') use ($recordDraft): string {
    if (!$recordDraft) {
        return $default;
    }
    $value = $_POST[$key] ?? $default;
    return is_string($value) || is_numeric($value) ? (string) $value : $default;
};
$orderSearchUrl = '/fizzpayadmin/cases/dispute.html?panel=1&lookup_orders=1';
$disputePostAction = $escape($url());
?>
<style>
    .cases-filter-row { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px 16px; margin-bottom: 16px; }
    .cases-filter-row .ops-filters { flex: 1 1 auto; margin-bottom: 0; min-width: min(100%, 520px); }
    #dispute-record-dialog form.stack-form { max-width: none; }
    #dispute-record-dialog label .field-hint {
        display: block;
        font-weight: 400;
        font-size: 12px;
        line-height: 1.45;
        margin: 0 0 4px;
        color: var(--muted);
    }
    #dispute-record-dialog .dispute-order-results { list-style: none; margin: 8px 0 0; padding: 0; border: 1px solid var(--border); border-radius: 8px; max-height: 180px; overflow: auto; background: var(--surface); }
    #dispute-record-dialog .dispute-order-results:empty { display: none; }
    #dispute-record-dialog .dispute-order-results li + li { border-top: 1px solid var(--border); }
    #dispute-record-dialog .dispute-order-results button { width: 100%; text-align: left; padding: 10px 12px; border: 0; background: transparent; cursor: pointer; font: inherit; color: inherit; }
    #dispute-record-dialog .dispute-order-results button:hover { background: color-mix(in srgb, var(--accent) 8%, transparent); }
    #dispute-record-dialog .dispute-order-results .order-meta { display: block; font-size: 12px; color: var(--muted); margin-top: 4px; }
    #dispute-record-dialog .dispute-order-hint { margin: 8px 0 0; font-size: 12px; color: var(--muted); line-height: 1.45; min-height: 0; }
    #dispute-record-dialog .dispute-order-hint:empty { display: none; }
    #dispute-record-dialog .dispute-order-hint.is-error { color: var(--danger, #c62828); font-weight: 500; }
    .dispute-evidence-list { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
    .dispute-evidence-list a { display: block; line-height: 0; border: 1px solid var(--border); border-radius: 6px; overflow: hidden; background: var(--surface); }
    .dispute-evidence-list img { width: 72px; height: 72px; object-fit: cover; display: block; }
    .dispute-evidence-empty { color: var(--muted); font-size: 12px; }
    .cases-dispute-actions.table-actions { flex-wrap: nowrap; flex-direction: row; align-items: center; justify-content: flex-end; }
    .cases-dispute-actions.table-actions > form { display: inline-flex; margin: 0; }
</style>
<?php
$evidenceImages = static function (array $row) use ($escape): void {
    $urls = \app\fizzpay\service\Casebook::decodeEvidenceImages($row['evidence_images'] ?? null);
    if (!$urls) {
        echo '<span class="dispute-evidence-empty">无</span>';
        return;
    }
    echo '<div class="dispute-evidence-list">';
    foreach ($urls as $url) {
        $safe = $escape($url);
        echo '<a href="' . $safe . '" target="_blank" rel="noopener noreferrer" title="查看证据原图"><img src="' . $safe . '" alt="争议证据" loading="lazy" width="72" height="72"></a>';
    }
    echo '</div>';
};
?>
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
<p class="muted"><?= $isDispute ? '运营录入后状态为待确认：开立时仅从可用余额冻结资金。运营提交或商户接受争议后，状态变为已完成，按扣除金额实扣，冻结余额扣除后剩余部分退回可用余额。' : '支持原路退回的来款按退款结果处理。其他来款与商户核对后记录凭证。' ?></p>
<div class="cases-filter-row">
<form class="ops-filters" method="get"><?php foreach ($scope as $name=>$value): if ($name==='shop' && $shopChoices) continue; ?><input type="hidden" name="<?= $escape($name) ?>" value="<?= $escape($value) ?>"><?php endforeach ?>
    <?php if ($shopChoices): ?><label>商户<select name="shop"><?php if ($operations): ?><option value="0">全部商户</option><?php endif ?><?php foreach ($shopChoices as $id=>$label): ?><option value="<?= (int) $id ?>" <?= $shop===(int) $id?'selected':'' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label><?php endif ?>
    <label>交易号<input name="trade" value="<?= $escape($trade) ?>"></label><label>状态<select name="state"><option value="">全部</option><?php foreach ($states as $code=>$label): ?><option value="<?= $code ?>" <?= $state===$code?'selected':'' ?>><?= $escape($label) ?></option><?php endforeach ?></select></label><button>查询</button>
</form>
<?php if ($isDispute && $operations && $canRecord): ?><button type="button" data-open="dispute-record-dialog">新增争议</button><?php endif ?>
</div>
<?php if ($isDispute && $operations && $canRecord): ?>
<dialog id="dispute-record-dialog" class="dialog-wide" aria-labelledby="dispute-record-title"<?= $recordDraft ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="dispute-record-title" style="margin:0">新增争议</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <form method="post" enctype="multipart/form-data" class="stack-form stack-form-grid-2" style="margin:0" onsubmit="var t=this.querySelector('[data-dispute-trade]');if(!t||!t.value){alert('请填写并确认平台订单号');return false;}var f=this.querySelector('[data-dispute-freeze]');var d=this.querySelector('[data-dispute-deduct]');var fv=f?parseFloat(f.value):0;var dv=d?parseFloat(d.value):0;if((!fv||fv<0)&&(!dv||dv<0)){alert('请填写冻结金额或扣除金额');return false;}var imgs=this.querySelector('[data-evidence-images]');if(!imgs||!imgs.files||!imgs.files.length){alert('请上传至少一张证据图片');return false;}">
        <?php $hidden('record'); ?>
        <input type="hidden" name="trade" value="<?= $escape($draft('trade')) ?>" data-dispute-trade required>
        <?php if ($shopChoices): ?>
        <label>商户<span class="field-hint">开立扣款使用订单币种</span><select name="shop_id" data-dispute-shop required>
            <option value="" disabled <?= $draft('shop_id', (string) ($shop ?: '')) === '' ? 'selected' : '' ?>>选择商户</option>
            <?php foreach ($shopChoices as $id => $label): $sid = (string) (int) $id; ?>
            <option value="<?= (int) $id ?>" <?= $draft('shop_id', $shop > 0 ? (string) $shop : '') === $sid ? 'selected' : '' ?>><?= $escape($label) ?></option>
            <?php endforeach ?>
        </select></label>
        <?php endif ?>
        <label>平台订单号<span class="field-hint">输入完整交易号，精确匹配</span>
            <input type="text" name="order_q" data-dispute-order-q placeholder="如 FPIN-PI-…" autocomplete="off" spellcheck="false" autocapitalize="off" value="<?= $escape($draft('trade')) ?>">
        </label>
        <div class="span-full">
            <ul class="dispute-order-results" data-order-results role="listbox" aria-label="订单号查询结果"></ul>
            <p class="dispute-order-hint" data-order-hint role="status"></p>
        </div>
        <label>冻结金额<span class="field-hint">从可用余额划入冻结余额（与订单币种一致的面额）</span>
            <input name="freeze_amount" type="number" min="0" step="0.01" value="<?= $escape($draft('freeze_amount')) ?>" placeholder="" data-dispute-freeze>
        </label>
        <label>扣除金额<span class="field-hint">不超过订单可争议捕获额</span>
            <input name="deduct_amount" type="number" min="0" step="0.01" value="<?= $escape($draft('deduct_amount')) ?>" placeholder="" data-dispute-deduct>
        </label>
        <label>录入原因<input name="note" value="<?= $escape($draft('note')) ?>" required></label>
        <label class="span-full">证据图片<span class="field-hint">支持 JPG / PNG / WebP / GIF，单张不超过 4MB，最多 8 张</span>
            <input type="file" name="evidence_images[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple required data-evidence-images>
        </label>
        <div class="dialog-actions span-full">
            <button type="button" class="button-secondary" data-close>取消</button>
            <button type="submit">录入争议</button>
        </div>
    </form>
</dialog>
<script>
(function () {
    var dialog = document.getElementById('dispute-record-dialog');
    if (!dialog) return;
    var searchUrl = <?= json_encode($orderSearchUrl, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) ?>;
    var shopSelect = dialog.querySelector('[data-dispute-shop]');
    var searchInput = dialog.querySelector('[data-dispute-order-q]');
    var results = dialog.querySelector('[data-order-results]');
    var tradeInput = dialog.querySelector('[data-dispute-trade]');
    var hint = dialog.querySelector('[data-order-hint]');
    var freezeInput = dialog.querySelector('[data-dispute-freeze]');
    var deductInput = dialog.querySelector('[data-dispute-deduct]');
    var timer = null;
    var seq = 0;
    function clearPick() {
        if (tradeInput) tradeInput.value = '';
        if (hint) hint.textContent = '';
        if (freezeInput) freezeInput.removeAttribute('max');
        if (deductInput) deductInput.removeAttribute('max');
    }
    function renderOrders(orders) {
        if (!results) return;
        results.innerHTML = '';
        if (!orders.length) {
            if (hint && searchInput && searchInput.value.trim() !== '') {
                hint.textContent = '未找到该平台订单号对应的已成功收款单';
            }
            return;
        }
        function pickOrder(order) {
            if (tradeInput) tradeInput.value = order.trade_no || '';
            if (searchInput) searchInput.value = order.trade_no || '';
            if (hint) {
                hint.textContent = '已选 ' + (order.trade_no || '') + '（' + (order.currency || '') + '）'
                    + ' · 可扣除 ' + (order.available_display || '') + ' · 可冻结上限（可用余额）' + (order.wallet_available_display || '');
            }
            if (deductInput) deductInput.max = String(order.available ?? '');
            if (freezeInput) freezeInput.max = String(order.wallet_available ?? 0);
            if (results) results.innerHTML = '';
        }
        if (orders.length === 1) {
            pickOrder(orders[0]);
            return;
        }
        orders.forEach(function (order) {
            var li = document.createElement('li');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('data-order-pick', '1');
            btn.dataset.trade = order.trade_no || '';
            btn.dataset.available = String(order.available ?? 0);
            var ref = order.merchant_reference ? ' · 商户单号 ' + order.merchant_reference : '';
            var payRef = order.payment_reference ? ' · 渠道 ' + order.payment_reference : '';
            btn.innerHTML = '<strong>' + (order.trade_no || '') + '</strong>'
                + '<span class="order-meta">' + (order.captured_display || '') + ' 已捕获 · 可扣除上限 ' + (order.available_display || '')
                + ' · 可用余额 ' + (order.wallet_available_display || '') + ref + payRef + '</span>';
            btn.addEventListener('click', function () { pickOrder(order); });
            li.appendChild(btn);
            results.appendChild(li);
        });
    }
    function runSearch() {
        var shop = shopSelect ? shopSelect.value : '';
        var q = searchInput ? searchInput.value.trim() : '';
        if (!shop || q === '') {
            if (results) results.innerHTML = '';
            if (hint && q === '') hint.textContent = shop ? '请输入完整平台订单号' : '请先选择商户';
            return;
        }
        var mySeq = ++seq;
        fetch(searchUrl + '&shop=' + encodeURIComponent(shop) + '&q=' + encodeURIComponent(q), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' }
        }).then(function (r) { return r.json(); }).then(function (payload) {
            if (mySeq !== seq) return;
            if (hint) {
                hint.classList.remove('is-error');
            }
            if (payload.code !== 1) {
                var msg = payload.error || payload.info || '查询失败';
                if (hint) {
                    hint.textContent = msg;
                    hint.classList.toggle('is-error', Boolean(payload.error || (payload.info && payload.info.indexOf('商户') >= 0)));
                }
                if (results) results.innerHTML = '';
                if (tradeInput) tradeInput.value = '';
                if (freezeInput) freezeInput.removeAttribute('max');
                if (deductInput) deductInput.removeAttribute('max');
                return;
            }
            var orders = (payload.data && payload.data.orders) || [];
            if (hint) {
                hint.textContent = orders.length ? '点击确认订单' : '未找到该平台订单号对应的已成功收款单';
                if (!orders.length) hint.classList.add('is-error');
            }
            renderOrders(orders);
        }).catch(function () {
            if (hint) {
                hint.textContent = '搜索失败，请稍后重试';
                hint.classList.add('is-error');
            }
        });
    }
    if (shopSelect) {
        shopSelect.addEventListener('change', function () {
            clearPick();
            if (results) results.innerHTML = '';
            if (searchInput) searchInput.value = '';
            if (hint) hint.textContent = shopSelect.value ? '请输入完整平台订单号' : '请先选择商户';
        });
    }
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            clearTimeout(timer);
            if (tradeInput && searchInput.value.trim() !== tradeInput.value) clearPick();
            timer = setTimeout(runSearch, 320);
        });
        searchInput.addEventListener('focus', function () {
            if (shopSelect && !shopSelect.value && hint) hint.textContent = '请先选择商户';
        });
    }
    dialog.addEventListener('close', function () {
        seq++;
        clearTimeout(timer);
    });
    if (tradeInput && tradeInput.value && hint) {
        hint.textContent = '已选订单 ' + tradeInput.value;
    }
})();
</script>
<?php endif ?>
<?php if ($isDispute && $operations && $canRecord): ?>
<dialog id="dispute-edit-dialog" class="dialog-wide" aria-labelledby="dispute-edit-title">
    <div class="section-heading">
        <h2 id="dispute-edit-title" style="margin:0">修改争议</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <form method="post" enctype="multipart/form-data" class="stack-form stack-form-grid-2" style="margin:0" id="dispute-edit-form">
        <?php $hidden('update'); ?>
        <input type="hidden" name="id" value="" data-dispute-edit-id>
        <label>冻结金额<span class="field-hint">调整后将按差额增减冻结余额</span>
            <input name="freeze_amount" type="number" min="0" step="0.01" required data-dispute-edit-freeze>
        </label>
        <label>扣除金额<span class="field-hint">商户接受争议时从商户实扣（优先占用冻结部分）</span>
            <input name="deduct_amount" type="number" min="0" step="0.01" required data-dispute-edit-deduct>
        </label>
        <div class="span-full" data-dispute-edit-keep-wrap></div>
        <label class="span-full">补充证据图片<span class="field-hint">可不上传新图，仅保留已有图片；单张 ≤4MB，合计最多 8 张</span>
            <input type="file" name="evidence_images[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
        </label>
        <div class="dialog-actions span-full">
            <button type="button" class="button-secondary" data-close>取消</button>
            <button type="submit">保存修改</button>
        </div>
    </form>
</dialog>
<?php endif ?>
<?php if ($isDispute): ?>
<dialog id="dispute-confirm-dialog" aria-labelledby="dispute-confirm-title">
    <div class="section-heading">
        <h2 id="dispute-confirm-title" style="margin:0">请确认</h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <p id="dispute-confirm-message" class="muted" style="margin:12px 0 0"></p>
    <div class="dialog-actions">
        <button type="button" class="button-secondary" data-close>取消</button>
        <button type="button" id="dispute-confirm-ok">确认</button>
    </div>
</dialog>
<?php endif ?>
<section><table class="team-table"><thead><tr><?php if (!$isDispute): ?><th>到账时间 UTC</th><?php endif ?><?php if ($operations): ?><th>商户</th><?php endif ?><th>交易</th><th>金额</th><th><?= $isDispute?'录入原因':'渠道流水 / 原路退回' ?></th><?php if ($isDispute): ?><th>证据图片</th><?php endif ?><th>状态</th><th class="col-actions">操作</th></tr></thead><tbody>
    <?php if (!$result['rows']): ?><tr><td colspan="<?= ($isDispute ? 5 : 6) + (int) $operations + ($isDispute ? 1 : 0) ?>" class="muted"><?= $isDispute?'暂无争议':'暂无迟到付款记录' ?></td></tr><?php endif ?>
    <?php foreach ($result['rows'] as $row): ?><tr><?php if (!$isDispute): ?><td><?= $escape($row['arrived_at']) ?></td><?php endif ?><?php if ($operations): ?><td><?= $escape($row['shop_name']) ?></td><?php endif ?><td><?= $escape($row['trade_no']) ?></td><td><?php if ($isDispute): ?><?= $escape('冻结 '.Money::display((int) ($row['frozen_amount'] ?? 0),$row['currency']).' · 扣除 '.Money::display((int) $row['amount'],$row['currency'])) ?><?php else: ?><?= $escape(Money::display((int) $row['amount'],$row['currency'])) ?><?php endif ?></td>
        <td><?php if ($isDispute): ?><?= $escape($row['note']) ?><?php else: ?><?= $escape($row['channel_reference'].' / '.($row['can_refund']?'支持':'人工核对')) ?><?php endif ?></td>
        <?php if ($isDispute): ?><td><?php $evidenceImages($row); ?></td><?php endif ?><td><?= status_badge_code((string) $row['state'], $states) ?></td><td class="col-actions"><div class="table-actions<?= $isDispute ? ' cases-dispute-actions' : '' ?>">
        <?php if ($isDispute && Casebook::isPendingDisputeState((string) $row['state'])): ?>
            <?php
            $freezeMajor = Money::toApiValue((int) ($row['frozen_amount'] ?? 0), (string) $row['currency']);
            $deductMajor = Money::toApiValue((int) $row['amount'], (string) $row['currency']);
            $imageJson = json_encode(Casebook::decodeEvidenceImages($row['evidence_images'] ?? null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            ?>
            <?php if ($operations && $canRecord): ?>
            <button type="button" class="button-secondary" data-dispute-edit-open data-id="<?= (int) $row['id'] ?>" data-freeze="<?= $escape((string) $freezeMajor) ?>" data-deduct="<?= $escape((string) $deductMajor) ?>" data-images="<?= $escape($imageJson) ?>">修改</button>
            <form method="post" action="<?= $disputePostAction ?>" style="display:inline"><?php $hidden('audit', (int) $row['id']); ?><button type="button" data-dispute-confirm-trigger data-confirm-message="确认提交该争议？状态将变为已完成，按扣除金额实扣，冻结余额扣除后剩余部分退回可用余额。">提交</button></form>
            <?php endif ?>
            <?php if ($canAccept): ?><form method="post" action="<?= $disputePostAction ?>" style="display:inline"><?php $hidden('accept',(int) $row['id']); ?><button type="button" data-dispute-confirm-trigger data-confirm-message="确认接受争议？状态将变为已完成，按扣除金额实扣，冻结余额扣除后剩余部分退回可用余额。">接受争议</button></form><?php endif ?>
        <?php elseif (!$isDispute && $row['state']!=='RESOLVED'): ?><form method="post"><?php $hidden($row['can_refund'] && $row['state']==='PENDING'?'refund':'finish',(int) $row['id']); ?><label>处理说明<input name="note" required></label><label>凭据编号<input name="evidence" required></label><button><?= $row['can_refund'] && $row['state']==='PENDING'?'模拟原路退回':'确认已处理' ?></button></form>
        <?php elseif (!$isDispute && $row['reason']): ?><span class="muted"><?= $escape($row['reason'].' · '.$row['bank_evidence']) ?></span><?php endif ?>
    </div></td></tr><?php endforeach ?>
</tbody></table>
<?php
    $paginationTotal = (int) $result['total'];
    $paginationPage = $number;
    $paginationPerPage = (int) $result['limit'];
    $paginationQuery = array_filter(['trade' => $trade, 'state' => $state, 'panel' => 1], static fn ($value): bool => $value !== '' && $value !== null);
    $paginationUrl = $url;
    require dirname(__DIR__) . '/partial/ops-pagination.php';
?></section>
