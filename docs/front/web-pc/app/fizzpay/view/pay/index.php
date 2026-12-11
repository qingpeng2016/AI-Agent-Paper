<?php
use app\fizzpay\service\Money;
use app\fizzpay\service\PayCashier;
use app\fizzpay\service\PaymentConfiguration;

$hidden = static function () use ($session, $escape): void {
    echo '<input type="hidden" name="csrf" value="' . $escape($session['submitted_csrf']) . '">';
};
$color = preg_match('/^#[0-9a-f]{6}$/iD', $brand['color'] ?? '') ? $brand['color'] : '#176b57';
$merchantLabel = (string) ($brand['display_name'] ?? $session['shop_name'] ?? '商户');
$hosted = $payFlow === PaymentConfiguration::FLOW_HOSTED_CHECKOUT;
$paid = in_array($orderState, ['SUCCEEDED', 'CANCELED', 'CANCELLED', 'FAILED'], true);
$orderStatusLabel = match ($orderState) {
    'SUCCEEDED' => '支付已完成',
    'CANCELED', 'CANCELLED' => '订单已关闭',
    'FAILED' => '支付失败',
    default => '',
};
$infoType = (string) ($paymentInfo['type'] ?? '');
$isCrypto = $infoType === 'crypto' || ($infoType === '' && PayCashier::isCrypto((string) $session['currency']));
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>FizzPay · 收银台</title>
    <link rel="stylesheet" href="/static/team.css?v=workspace-ui-2">
    <style>
        body{background:linear-gradient(160deg,#eef5f2 0%,#f8faf9 45%,#fff 100%);min-height:100vh}
        main{margin:0 auto;max-width:960px;padding:28px 16px 56px}
        .pay-shell{background:#fff;border-radius:16px;box-shadow:0 18px 50px rgba(15,45,37,.08);overflow:hidden;border:1px solid rgba(23,107,87,.1)}
        .pay-top{display:flex;align-items:center;justify-content:space-between;padding:18px 22px;border-bottom:1px solid var(--line);background:#fafcfb}
        .pay-brand{font-weight:800;letter-spacing:.06em;color:<?= $escape($color) ?>;font-size:18px}
        .pay-badge{font-size:12px;padding:4px 10px;border-radius:999px;background:rgba(23,107,87,.1);color:<?= $escape($color) ?>}
        .pay-body{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.1fr);gap:0;align-items:stretch}
        .pay-order{padding:24px 22px;margin-bottom:0;border-right:1px solid var(--line)}
        .pay-method{padding:24px 22px;margin-bottom:0;background:linear-gradient(180deg,#fff 0%,#f9fcfb 100%)}
        .pay-amount{font-size:32px;font-weight:800;margin:6px 0 18px;color:#0f1f1a}
        .pay-order dl{margin:18px 0 0;display:grid;gap:10px}
        .pay-order dt{font-size:12px;color:var(--muted)}
        .pay-order dd{margin:0;font-size:14px}
        .pay-chip{display:inline-block;padding:4px 10px;border-radius:8px;background:var(--raised);font-size:13px;font-weight:600}
        .pay-qr-wrap{text-align:center;margin:0 0 18px}
        .pay-qr-wrap img{width:220px;height:220px;border-radius:12px;border:1px solid var(--line);padding:10px;background:#fff}
        .pay-field{margin:14px 0}
        .pay-field label{display:block;font-size:12px;color:var(--muted);margin-bottom:6px}
        .pay-value{font-family:ui-monospace,monospace;font-size:13px;line-height:1.5;padding:12px 14px;background:#fff;border:1px solid var(--line);border-radius:10px;word-break:break-all}
        .pay-value-row{display:flex;align-items:center;gap:8px}
        .pay-value-row .pay-value{flex:1;min-width:0}
        .pay-value-row #copy-address{flex-shrink:0;white-space:nowrap;padding:6px 10px;font-size:12px;line-height:1.2;border-radius:8px}
        .pay-actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:16px}
        .pay-note{font-size:13px;color:var(--muted);line-height:1.55;margin:0 0 16px}
        .payment-status{padding:40px 12px;text-align:center}
        .pay-status{margin:0 0 12px;padding:10px 14px;border-radius:10px;background:rgba(23,107,87,.1);color:<?= $escape($color) ?>;font-weight:600;font-size:15px}
        .pay-status--closed{background:rgba(100,116,139,.12);color:#475569}
        .pay-status--failed{background:rgba(220,38,38,.08);color:#b91c1c}
        @media(max-width:760px){.pay-body{grid-template-columns:1fr}.pay-order{border-right:none;border-bottom:1px solid var(--line)}}
    </style>
</head>
<body>
<main>
    <div class="pay-shell">
        <div class="pay-top">
            <span class="pay-brand">FizzPay</span>
            <span class="pay-badge"><?= $isSandbox ? '沙盒收银台' : '安全付款' ?></span>
        </div>
        <div class="pay-body">
            <section class="pay-order">
                <p class="muted" style="margin:0">付款给</p>
                <h1 style="margin:4px 0 0;font-size:22px"><?= $escape($merchantLabel) ?></h1>
                <p class="pay-amount"><?= $escape(Money::display((int) $session['amount'], $session['currency'])) ?></p>
                <span class="pay-chip"><?= $isCrypto ? '链上支付' : '法币转账' ?> · <?= $escape($session['currency']) ?></span>
                <dl>
                    <div><dt>商户订单号</dt><dd><?= $escape($session['merchant_reference']) ?></dd></div>
                    <div><dt>交易号</dt><dd><code><?= $escape($session['trade_no']) ?></code></dd></div>
                    <?php if ($paid && $orderStatusLabel !== ''): ?>
                        <div><dt>订单状态</dt><dd><strong><?= $escape($orderStatusLabel) ?></strong></dd></div>
                    <?php elseif (!$paid && $session['expires_at']): ?>
                        <div><dt>剩余支付时间</dt><dd id="clock" data-expiry="<?= $escape(str_replace(' ', 'T', $session['expires_at']) . 'Z') ?>">—</dd></div>
                    <?php endif ?>
                </dl>
            </section>
            <section class="pay-method">
                <?php if ($error !== ''): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
                <?php if ($hosted): ?>
                    <?php if ($state === 'OPEN'): ?>
                        <h2 style="margin-top:0">银行卡 / 模拟支付</h2>
                        <p class="pay-note">选择模拟方式完成托管收银台付款（沙盒演示）。</p>
                        <form method="post">
                            <?php $hidden(); ?>
                            <label style="flex-direction:row;margin:12px 0"><input type="radio" name="method" value="mock" checked> 模拟支付</label>
                            <label style="flex-direction:row;margin:12px 0"><input type="checkbox" name="challenge" value="1"> 模拟 3DS 验证</label>
                            <div class="pay-actions">
                                <button name="action" value="confirm" type="submit">确认支付</button>
                                <button name="action" value="cancel" class="button-secondary" type="submit">取消</button>
                            </div>
                        </form>
                    <?php elseif ($state === 'CHALLENGE'): ?>
                        <h2>银行验证</h2>
                        <form method="post"><?php $hidden(); ?>
                            <button name="action" value="challenge">完成验证</button>
                            <button name="action" value="cancel" class="button-secondary" type="submit">中断</button>
                        </form>
                    <?php elseif ($state === 'PROCESSING'): ?>
                        <div class="payment-status">
                            <h2>支付处理中</h2>
                            <form method="post" id="finish"><?php $hidden(); ?><input type="hidden" name="action" value="settle"><button class="button-secondary">刷新结果</button></form>
                        </div>
                        <script>setTimeout(() => document.getElementById('finish')?.requestSubmit(), 2200)</script>
                    <?php elseif ($state === 'SUCCEEDED' || $state === 'CANCELLED'): ?>
                        <?php $target = $state === 'SUCCEEDED' ? $session['success_url'] : $session['cancel_url']; ?>
                        <div class="payment-status"><h2><?= $state === 'SUCCEEDED' ? '支付成功' : '已取消' ?></h2><a href="<?= $escape($target) ?>">返回商户</a></div>
                    <?php else: ?>
                        <div class="payment-status"><h2>链接已过期</h2></div>
                    <?php endif ?>
                <?php else: ?>
                    <?php if ($paid && $orderStatusLabel !== ''): ?>
                        <?php
                        $statusClass = match ($orderState) {
                            'SUCCEEDED' => 'pay-status',
                            'FAILED' => 'pay-status pay-status--failed',
                            default => 'pay-status pay-status--closed',
                        };
                        ?>
                        <p class="<?= $statusClass ?>" role="status"><?= $escape($orderStatusLabel) ?></p>
                    <?php endif ?>
                    <h2 style="margin-top:0"><?= $escape((string) ($paymentInfo['methodLabel'] ?? ($isCrypto ? '链上收款' : '转账付款'))) ?></h2>
                    <p class="pay-note"><?= $escape($paid ? '如有疑问请联系商户客服。' : (string) ($paymentInfo['instructions'] ?? '请按以下信息完成付款，到账后订单将自动更新。')) ?></p>
                    <?php if ($qrUrl !== ''): ?>
                        <div class="pay-qr-wrap">
                            <img src="<?= $escape($qrUrl) ?>" width="220" height="220" alt="付款二维码">
                            <p class="muted" style="margin:10px 0 0;font-size:12px">使用手机银行或钱包扫码</p>
                        </div>
                    <?php endif ?>
                    <?php if ($isCrypto): ?>
                        <?php if (!empty($paymentInfo['networkLabel']) || !empty($paymentInfo['chain'])): ?>
                            <div class="pay-field"><label>网络</label><div class="pay-value"><?= $escape((string) ($paymentInfo['networkLabel'] ?? $paymentInfo['chain'])) ?></div></div>
                        <?php endif ?>
                        <?php if (!empty($paymentInfo['address'])): ?>
                            <div class="pay-field"><label>收款地址</label><div class="pay-value-row"><div class="pay-value" id="pay-address"><?= $escape((string) $paymentInfo['address']) ?></div><button type="button" class="button-secondary" id="copy-address">复制地址</button></div></div>
                        <?php endif ?>
                        <?php if (!empty($paymentInfo['amountDisplay'])): ?>
                            <div class="pay-field"><label>应付数量</label><div class="pay-value"><?= $escape((string) ($paymentInfo['amountDisplay'] ?? Money::display((int) ($paymentInfo['amount'] ?? 0), (string) ($paymentInfo['currency'] ?? $session['currency'])))) ?></div></div>
                        <?php endif ?>
                        <?php if (!empty($paymentInfo['memo']) && PayCashier::chainRequiresMemo((string) ($paymentInfo['chain'] ?? ''))): ?>
                            <div class="pay-field"><label>Memo / Tag</label><div class="pay-value"><?= $escape((string) $paymentInfo['memo']) ?></div></div>
                        <?php endif ?>
                    <?php else: ?>
                        <?php if (!empty($paymentInfo['payee'])): ?>
                            <div class="pay-field"><label>收款方</label><div class="pay-value"><?= $escape((string) $paymentInfo['payee']) ?></div></div>
                        <?php endif ?>
                        <?php if (!empty($paymentInfo['pixKey'])): ?>
                            <div class="pay-field"><label>Pix 钥</label><div class="pay-value" id="pay-pix"><?= $escape((string) $paymentInfo['pixKey']) ?></div><button type="button" class="button-secondary" id="copy-pix">复制 Pix</button></div>
                        <?php endif ?>
                        <?php if (!empty($paymentInfo['bankName'])): ?>
                            <div class="pay-field"><label>收款银行</label><div class="pay-value"><?= $escape((string) $paymentInfo['bankName']) ?></div></div>
                        <?php endif ?>
                        <?php if (!empty($paymentInfo['accountName'])): ?>
                            <div class="pay-field"><label>账户名</label><div class="pay-value"><?= $escape((string) $paymentInfo['accountName']) ?></div></div>
                        <?php endif ?>
                        <?php if (!empty($paymentInfo['accountNumber']) || !empty($paymentInfo['clabe'])): ?>
                            <div class="pay-field"><label><?= !empty($paymentInfo['clabe']) ? 'CLABE' : '账号' ?></label><div class="pay-value" id="pay-account"><?= $escape((string) ($paymentInfo['clabe'] ?? $paymentInfo['accountNumber'])) ?></div><button type="button" class="button-secondary" id="copy-account">复制</button></div>
                        <?php endif ?>
                        <?php if (!empty($paymentInfo['reference'])): ?>
                            <div class="pay-field"><label>转账参考号（必填）</label><div class="pay-value" id="pay-ref"><?= $escape((string) $paymentInfo['reference']) ?></div><button type="button" class="button-secondary" id="copy-ref">复制参考号</button></div>
                        <?php endif ?>
                    <?php endif ?>
                    <?php if ($isSandbox && !$paid): ?>
                        <form method="post" class="pay-actions" style="margin-top:2px;padding-top:18px;border-top:1px solid var(--line)">
                            <?php $hidden(); ?>
                            <input type="hidden" name="action" value="sandbox_simulate">
                            <button type="submit">模拟付款（沙盒）</button>
                        </form>
                    <?php endif ?>
                <?php endif ?>
            </section>
        </div>
    </div>
</main>
<script>
(() => {
    const clock = document.getElementById('clock');
    if (clock) {
        const tick = () => {
            const s = Math.max(0, Math.floor((Date.parse(clock.dataset.expiry) - Date.now()) / 1000));
            clock.textContent = `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
        };
        tick();
        setInterval(tick, 1000);
    }
    const bindCopy = (btnId, sourceId) => {
        const btn = document.getElementById(btnId);
        const el = document.getElementById(sourceId);
        if (!btn || !el || !navigator.clipboard) return;
        btn.addEventListener('click', async () => {
            await navigator.clipboard.writeText(el.textContent.trim());
            btn.textContent = '已复制';
        });
    };
    bindCopy('copy-address', 'pay-address');
    bindCopy('copy-pix', 'pay-pix');
    bindCopy('copy-account', 'pay-account');
    bindCopy('copy-ref', 'pay-ref');
})();
</script>
</body>
</html>