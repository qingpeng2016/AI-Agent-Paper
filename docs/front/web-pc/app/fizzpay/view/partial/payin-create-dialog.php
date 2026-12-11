<?php
/** @var callable $escape */
/** @var string $csrf */
/** @var string $payinCreateFormAction */
/** @var bool $payinCreateReady */
/** @var string $payinCreateError */
/** @var string $payinCreateChannelsJson */
/** @var string $payinCreateRequestKey */
$payinCreateHint = $payinCreateHint ?? '填写信息后创建收款单，创建成功将进入「收款交易」列表，通过「付款链接」打开 FizzPay 收银台。';
$payinCreateDialogTitle = $payinCreateDialogTitle ?? '创建收款单';
$payinCreateSubmitLabel = $payinCreateSubmitLabel ?? '创建收款单';
$payinCreateReopen = !empty($payinCreateReopen);
?>
<dialog id="payin-create-dialog" class="dialog-wide" aria-labelledby="payin-create-title"<?= $payinCreateReopen ? ' data-reopen' : '' ?>>
    <div class="section-heading">
        <h2 id="payin-create-title" style="margin:0"><?= $escape($payinCreateDialogTitle) ?></h2>
        <button type="button" class="button-secondary" data-close aria-label="关闭">×</button>
    </div>
    <?php if (empty($payinCreateReady)): ?>
        <p class="error" role="alert" style="margin:0 0 14px"><?= $escape($payinCreateError !== '' ? $payinCreateError : '暂无法创建收款单，请完成渠道路由配置。') ?></p>
        <ul class="muted" style="margin:0 0 16px;padding-left:1.2em;line-height:1.55">
            <li>运营后台为商户配置可路由收款渠道</li>
            <li>托管收银台形态须在运营后台配置商户收银台品牌</li>
        </ul>
        <div class="dialog-actions"><button type="button" class="button-secondary" data-close>关闭</button></div>
    <?php else: ?>
        <p class="muted" style="margin:0 0 14px"><?= $escape($payinCreateHint) ?></p>
        <form id="payin-create-form" class="stack-form stack-form-grid-2" method="post" action="<?= $escape($payinCreateFormAction) ?>">
            <input type="hidden" name="op" value="create_payin">
            <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="request_key" value="<?= $escape($payinCreateRequestKey) ?>">
            <label class="span-full">集成形态<select name="flow" data-payin-flow required><?php foreach (json_decode($payinCreateChannelsJson, true, 512, JSON_THROW_ON_ERROR) as $i => $ch): ?><option value="<?= $escape($ch['flow']) ?>"<?= $i === 0 ? ' selected' : '' ?>><?= $escape($ch['label']) ?></option><?php endforeach ?></select></label>
            <label>币种<select name="currency" data-payin-currency required></select></label>
            <label>金额<input name="amount" inputmode="decimal" required placeholder="如 1.00" value="<?= $escape($payinCreateAmount ?? '') ?>"></label>
            <label data-payin-chain-wrap hidden>链 / 网络<select name="chain" data-payin-chain></select></label>
            <label data-payin-country-wrap hidden>国家代码<input name="country" data-payin-country maxlength="2" placeholder="BR" value="<?= $escape($payinCreateCountry ?? '') ?>"></label>
            <label>商户订单号<input name="merchant_reference" maxlength="64" placeholder="留空则自动生成" value="<?= $escape($payinCreateMerchantReference ?? '') ?>"></label>
            <label>商品名称<input name="goods_name" maxlength="120" placeholder="收款订单" value="<?= $escape($payinCreateGoodsName ?? '') ?>"></label>
            <label class="span-full">商品说明<input name="goods_detail" maxlength="255" placeholder="可选" value="<?= $escape($payinCreateGoodsDetail ?? '') ?>"></label>
            <label class="span-full" data-payin-url-wrap hidden>支付成功跳转 URL<input name="success_url" type="url" placeholder="托管收银台可选，默认回到收款列表"></label>
            <label class="span-full" data-payin-url-wrap hidden>支付取消跳转 URL<input name="cancel_url" type="url" placeholder="可选"></label>
            <div class="dialog-actions span-full">
                <button type="button" class="button-secondary" data-close>取消</button>
                <button type="submit"><?= $escape($payinCreateSubmitLabel) ?></button>
            </div>
        </form>
    <?php endif ?>
</dialog>
<?php if (!empty($payinCreateReady)): ?>
<script>
(() => {
    const channels = <?= $payinCreateChannelsJson ?>;
    const form = document.getElementById('payin-create-form');
    const dialog = document.getElementById('payin-create-dialog');
    if (!form || !dialog || !channels.length) return;
    const flowEl = form.querySelector('[data-payin-flow]');
    const currencyEl = form.querySelector('[data-payin-currency]');
    const chainWrap = form.querySelector('[data-payin-chain-wrap]');
    const chainEl = form.querySelector('[data-payin-chain]');
    const countryWrap = form.querySelector('[data-payin-country-wrap]');
    const countryEl = form.querySelector('[data-payin-country]');
    const urlWraps = form.querySelectorAll('[data-payin-url-wrap]');
    const channel = () => channels.find(c => c.flow === flowEl.value) || channels[0];
    const chainsForCurrency = (ch, currency) => {
        const map = ch.chainsByCurrency || {};
        if (currency && Array.isArray(map[currency]) && map[currency].length) {
            return map[currency];
        }
        return ch.chains || [];
    };
    const syncChains = () => {
        const ch = channel();
        if (!ch) return;
        const chains = chainsForCurrency(ch, currencyEl.value);
        chainWrap.hidden = ch.flow !== 'payment_info' || chains.length === 0;
        if (!chainWrap.hidden) {
            const keepChain = chainEl.value;
            chainEl.replaceChildren(...chains.map(code => {
                const o = document.createElement('option');
                o.value = code;
                o.textContent = code;
                return o;
            }));
            chainEl.value = chains.includes(keepChain) ? keepChain : (chains[0] || '');
            chainEl.required = true;
        } else {
            chainEl.required = false;
            chainEl.value = '';
        }
    };
    const sync = () => {
        const ch = channel();
        if (!ch) return;
        const keep = currencyEl.value;
        currencyEl.replaceChildren(...(ch.currencies || []).map(code => {
            const o = document.createElement('option');
            o.value = code;
            o.textContent = code;
            return o;
        }));
        currencyEl.value = (ch.currencies || []).includes(keep) ? keep : (ch.currencies?.[0] || '');
        syncChains();
        const needCountry = !ch.countryOpen && (ch.countries || []).length > 0;
        countryWrap.hidden = !needCountry;
        countryEl.required = needCountry;
        if (needCountry) countryEl.placeholder = (ch.countries || []).join(' / ');
        const hosted = ch.flow === 'hosted_checkout';
        urlWraps.forEach(el => { el.hidden = !hosted; });
    };
    flowEl.addEventListener('change', sync);
    currencyEl.addEventListener('change', syncChains);
    sync();
})();
</script>
<?php endif ?>