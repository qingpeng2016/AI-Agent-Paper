<?php
use app\fizzpay\service\Credentials;
use app\fizzpay\service\PaymentConfiguration;

require __DIR__ . '/../status-badge.php';

$hidden = static function (string $op) use ($escape, $csrf): void {
    echo '<input type="hidden" name="csrf" value="' . $escape($csrf) . '"><input type="hidden" name="op" value="' . $escape($op) . '">';
};
$pageUrl = static function (string $target) use ($url, $scope, $escape): string {
    $query = ['panel' => '1', 'page' => $target] + $scope;
    return $escape('/fizzpay/developer/index.html?' . http_build_query($query));
};
$selected = static fn (array $data = []): string => $url($data + ['credential' => $id]);
$descriptions = [
    'credentials' => '管理收款 / 出款凭证与密钥版本',
    'methods' => '支付能力与收银台展示',
    'webhook' => '配置通知地址与订阅事件',
    'docs' => '按凭证业务范围查看可用接口',
];
?>
<div class="developer-workspace">
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
<?php if ($secret): ?><section class="secret-callout"><div class="section-heading"><h2 class="detail-subhead" style="margin:0">新密钥（仅此一次）</h2></div><p class="muted">请立即复制并写入安全的凭证库；刷新或离开本页后将无法再次查看。</p><code><?= $escape($secret) ?></code></section><?php endif ?>

<?php if ($page === 'home'): ?>
    <section class="merchant-panel">
        <h2 class="panel-title">开始对接</h2>
        <ol class="onboarding-steps">
            <li>接受商户邀请并完成账号安全设置</li>
            <li>确认支付能力、费率与收银台展示</li>
            <li>创建 API 凭证并保存密钥</li>
            <li>配置 Webhook 接收地址与事件</li>
            <li>在联调台或按接口文档完成测试</li>
        </ol>
    </section>
    <div class="ops-links developer-nav-cards"><?php foreach ($visiblePages as $key => $name):
        if ($key === 'home') {
            continue;
        } ?>
        <a href="<?= $pageUrl($key) ?>"><strong><?= $escape($name) ?> →</strong><small><?= $escape($descriptions[$key] ?? '进入配置') ?></small></a>
    <?php endforeach ?></div>

<?php elseif ($page === 'methods'):
    $flowSummariesPayin ??= [];
    $flowSummariesPayout ??= [];
    $methodsById ??= [];
    $payerFieldLabels = ['name' => '姓名', 'email' => '邮箱', 'document' => '证件号', 'address' => '地址'];
    $flowCell = static function (array $row) use ($escape): void {
        $label = $escape(PaymentConfiguration::flowLabel((string) $row['flow']));
        echo '<span class="method-flow-list">' . $label . ($row['flow_default'] ? '<span class="method-flow-default-tag">默认</span>' : '') . '</span>';
    };
    $summaryCountries = static function (array $row) use ($escape): string {
        if ($row['country_open']) {
            return '不限';
        }

        return $row['countries'] === [] ? '—' : $escape(implode('、', $row['countries']));
    };
    $summaryCurrencies = static function (array $row) use ($escape): string {
        return $row['currencies'] === [] ? '—' : $escape(implode('、', $row['currencies']));
    };
    $summaryAmount = static function (array $row) use ($escape): string {
        if ($row['amount_min'] === null) {
            return '—';
        }
        $max = $row['amount_max_open'] ? '不限' : (string) $row['amount_max'];

        return $escape($row['amount_min'] . ' / ' . $max);
    };
    $summaryFees = static function (array $row): void {
        $lines = PaymentConfiguration::formatMerchantFeeCurrencyLines($row['fees']);
        if ($lines === []) {
            echo '<span class="muted">未配置</span>';

            return;
        }
        foreach ($lines as $i => $line) {
            if ($i > 0) {
                echo '<br>';
            }
            echo htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    };
    $summaryPayer = static function (array $row) use ($payerFieldLabels, $escape): string {
        $parts = [];
        if (($row['payer_fields'] ?? []) !== []) {
            $parts[] = implode('、', array_map(static fn (string $f): string => $payerFieldLabels[$f] ?? $f, $row['payer_fields']));
        }
        if (($row['document_types'] ?? []) !== []) {
            $parts[] = '证件 ' . implode('、', $row['document_types']);
        }
        if ($parts === []) {
            return '—';
        }

        return $escape(implode('；', $parts));
    };
    $checkoutDisplayCell = static function (array $method) use ($hidden, $platform, $rights): void {
        if (!$platform && in_array('methods', $rights, true)): ?>
            <form method="post" class="table-inline-form"><?php $hidden('save'); ?>
                <input type="hidden" name="method_id" value="<?= (int) $method['id'] ?>">
                <label>展示<select name="visible"><option value="1" <?= $method['visible'] ? 'selected' : '' ?>>展示</option><option value="0" <?= !$method['visible'] ? 'selected' : '' ?>>隐藏</option></select></label>
                <label>排序<input type="number" name="sort" min="0" max="100000" value="<?= (int) $method['merchant_sort'] ?>" required></label>
                <button type="submit" class="button-secondary">保存</button>
            </form>
        <?php else: ?><span class="muted"><?= $method['visible'] ? '展示' : '隐藏' ?> · 排序 <?= (int) $method['merchant_sort'] ?></span><?php endif;
    };
    $summaryCheckout = static function (array $row) use ($methodsById, $checkoutDisplayCell): void {
        $shown = 0;
        foreach ($row['method_ids'] as $mid) {
            $method = $methodsById[(int) $mid] ?? null;
            if ($method === null) {
                continue;
            }
            if ($shown > 0) {
                echo '<div style="margin:8px 0;border-top:1px solid var(--border)" aria-hidden="true"></div>';
            }
            $checkoutDisplayCell($method);
            ++$shown;
        }
        if ($shown === 0) {
            echo '<span class="muted">—</span>';
        }
    };
    $renderFlowSection = static function (string $title, array $summaries, string $partyLabel) use (
        $escape, $flowCell, $summaryCountries, $summaryCurrencies, $summaryAmount, $summaryFees, $summaryPayer, $summaryCheckout
    ): void {
        ?>
        <section class="merchant-panel" style="margin-top:16px">
            <h3 class="detail-subhead" style="margin:0 0 8px"><?= $escape($title) ?></h3>
            <div style="overflow-x:auto;-webkit-overflow-scrolling:touch">
            <table><thead><tr>
                <th>集成形态</th><th>适用国家</th><th>适用币种</th><th>最小/最大（金额）</th>
                <th>费率</th><th><?= $escape($partyLabel) ?></th><th title="托管结账页是否展示及排序；API 直连不受影响">收银台</th>
            </tr></thead><tbody>
            <?php if ($summaries === []): ?>
                <tr><td colspan="7" class="muted">暂无可路由<?= $escape($title) ?>能力（请确认已订阅方案且上游渠道已启用并配置路由）</td></tr>
            <?php endif ?>
            <?php foreach ($summaries as $row): ?>
                <tr>
                    <td><?php $flowCell($row); ?></td>
                    <td><?= $summaryCountries($row) ?></td>
                    <td><?= $summaryCurrencies($row) ?></td>
                    <td><?= $summaryAmount($row) ?></td>
                    <td><?php $summaryFees($row); ?></td>
                    <td><?= $summaryPayer($row) ?></td>
                    <td><?php $summaryCheckout($row); ?></td>
                </tr>
            <?php endforeach ?>
            </tbody></table>
            </div>
        </section>
        <?php
    };
    ?>
    <?php $renderFlowSection('收款', $flowSummariesPayin, '付款人资料'); ?>
    <?php $renderFlowSection('付款', $flowSummariesPayout, '收款方资料'); ?>
    <?php if (!$methods): ?>
        <section class="merchant-panel">
            <p class="muted" style="margin:0">尚未订阅支付方案，请联系平台运营。</p>
        </section>
    <?php endif ?>

<?php else: ?>
    <?php if ($page === 'credentials'): ?>
        <div class="credential-toolbar">
            <p class="muted">管理 API 签名密钥、报文加密与收款 / 出款范围</p>
            <?php if ($isOwner && in_array('aes', $rights, true) && !$platform): ?>
                <button type="button" data-open="credential-create">新建凭证</button>
            <?php elseif ($platform): ?>
                <span class="muted">运营只读</span>
            <?php endif ?>
        </div>
    <?php endif ?>

    <?php if (!$items && in_array($page, ['credentials', 'webhook', 'docs'], true)): ?>
        <section class="merchant-panel credential-zero">
            <p class="credential-zero-lead">尚未创建 API 凭证</p>
            <?php if ($page === 'credentials'): ?>
                <p class="muted">创建后用于请求签名与 AES 加密。首期密钥仅在生成时展示一次，请务必妥善保存。请使用上方「新建凭证」。</p>
            <?php elseif ($page === 'docs'): ?>
                <p class="muted">接口说明按<strong>凭证</strong>展示：收款与出款能力不同，网关会拒绝越权调用。请先前往 <a href="<?= $pageUrl('credentials') ?>">API 凭证</a> 创建并勾选业务范围。</p>
            <?php else: ?>
                <p class="muted">Webhook 按 API 凭证绑定。创建后用于请求签名与 AES 加密；首期密钥仅在生成时展示一次，请务必妥善保存。请前往 <a href="<?= $pageUrl('credentials') ?>">API 凭证</a> 新建。</p>
            <?php endif ?>
            <ol class="credential-zero-steps muted">
                <li>填写名称并勾选收款或出款范围</li>
                <li>由 Owner 确认后保存 AES 密钥，必要时配置 RSA 与 Webhook</li>
            </ol>
        </section>
    <?php else: ?>
    <?php
    $docsActiveKey = null;
    if ($page === 'docs' && $item) {
        foreach ($keys as $kRow) {
            if (($kRow['state'] ?? '') === 'ACTIVE') {
                $docsActiveKey = $kRow;
                break;
            }
        }
        if ($docsActiveKey === null && $keys) {
            $docsActiveKey = $keys[0];
        }
    }
    ?>
    <?php if ($page === 'docs' && $item): ?>
        <section class="merchant-panel sandbox-config-bar" id="sandbox-config-panel"
            data-debug-url="<?= $escape($selected()) ?>"
            data-csrf="<?= $escape($csrf) ?>"
            data-credential-id="<?= (int) $id ?>"
            data-merchant-no="<?= $escape($shopCode) ?>"
            data-key-id="<?= $escape((string) ($docsActiveKey['key_id'] ?? '')) ?>"
            data-default-base="<?= $escape($sandboxBaseUrl ?? 'http://127.0.0.1:8886') ?>">
            <div class="section-heading" style="margin-bottom:10px">
                <div>
                    <h2 class="panel-title" style="margin:0">沙盒接口联调配置</h2>
                    <p class="muted" style="margin:4px 0 0">AES 密钥由服务端直接从当前选中凭证读取，无需手动填写；仅需粘贴你的商户 RSA 私钥（仅暂存本标签页 sessionStorage，平台不入库）。</p>
                </div>
                <div class="table-actions">
                    <button type="button" class="button-secondary" id="sandbox-reset-base">恢复默认地址</button>
                    <button type="button" class="button-secondary" id="sandbox-clear-secrets">清空本页私钥</button>
                </div>
            </div>
            <div class="sandbox-config-grid">
                <label class="sandbox-field-base">沙盒服务地址（Go OpenAPI）
                    <input type="url" id="sandbox-base-url" value="<?= $escape($sandboxBaseUrl ?? 'http://127.0.0.1:8886') ?>" placeholder="http://127.0.0.1:8886" autocomplete="off">
                </label>
                <label>写请求正文模式
                    <select id="sandbox-body-mode">
                        <option value="aes" selected>AES-256-GCM 密文（标准）</option>
                        <option value="json">沙盒明文 JSON（仅验 RSA 签名）</option>
                    </select>
                </label>
            </div>
            <div class="sandbox-meta-strip">
                <span>商户号：<code class="inline-code"><?= $escape($shopCode) ?></code></span>
                <span>Key ID：<code class="inline-code"><?= $escape((string) ($docsActiveKey['key_id'] ?? '无 ACTIVE Key')) ?></code></span>
                <?php if ($docsActiveKey): ?>
                    <span class="tag tag-state-on">AES 密钥自动读取</span>
                <?php else: ?>
                    <span class="tag tag-state-off">缺少 ACTIVE 密钥</span>
                <?php endif ?>
                <?php if ($docsActiveKey && !empty($docsActiveKey['rsa_public'])): ?>
                    <span class="tag tag-state-on">已配置 RSA 公钥</span>
                <?php else: ?>
                    <span class="tag tag-state-off">未上传 RSA 公钥</span>
                    <a href="<?= $pageUrl('credentials') ?>">前往「API 凭证」上传 →</a>
                <?php endif ?>
            </div>
            <?php if ($platform): ?>
                <p class="muted" style="margin:10px 0 0">当前为平台只读视角，无法发起沙盒调试请求。</p>
            <?php else: ?>
                <div class="sandbox-secrets-grid">
                    <label>
                        <span>商户 RSA 私钥（PEM，所有需签名接口必填；平台仅保存公钥）</span>
                        <textarea id="sandbox-rsa-private" rows="4" autocomplete="off" spellcheck="false" placeholder="-----BEGIN PRIVATE KEY-----&#10;...&#10;-----END PRIVATE KEY-----"></textarea>
                    </label>
                </div>
        <?php endif ?>
        </section>
    <?php endif ?>
    <div class="developer-layout<?= $page === 'credentials' ? ' developer-layout--credentials' : '' ?>">
        <aside class="developer-aside">
            <section class="<?= $page === 'credentials' ? 'credential-nav' : 'merchant-panel credential-sidebar' ?>">
                <?php if ($page === 'docs'): ?>
                    <h3 class="detail-subhead">本商户接入</h3>
                    <div class="meta-grid profile-meta" style="margin-bottom:12px">
                        <div><div class="meta-label">商户号</div><div><code class="inline-code"><?= $escape($shopCode) ?></code></div></div>
                    </div>
                    <h3 class="detail-subhead credential-nav-title">凭证</h3>
                    <?php if (!$items): ?>
                        <p class="muted" style="margin:0">尚未创建 API 凭证。</p>
                    <?php else: ?>
                    <ul class="credential-list"><?php foreach ($items as $entry): ?>
                        <li><a class="<?= $id === (int) $entry['id'] ? 'is-active' : '' ?>" href="<?= $escape($url(['credential' => $entry['id'], 'page' => 'docs'])) ?>">
                            <?= $escape($entry['name']) ?>
                            <span class="credential-meta"><?= $entry['payin'] ? '收款' : '' ?><?= $entry['payin'] && $entry['payout'] ? ' · ' : '' ?><?= $entry['payout'] ? '出款' : '' ?></span>
                        </a></li>
                    <?php endforeach ?></ul>
                    <?php endif ?>
                <?php else: ?>
                    <h3 class="detail-subhead credential-nav-title"><?= $page === 'credentials' ? '凭证' : '凭证列表' ?></h3>
                    <ul class="credential-list"><?php foreach ($items as $entry): ?>
                        <li><a class="<?= $id === (int) $entry['id'] ? 'is-active' : '' ?>" href="<?= $escape($url(['credential' => $entry['id']])) ?>">
                            <?= $escape($entry['name']) ?>
                            <span class="credential-meta"><?= $entry['payin'] ? '收款' : '' ?><?= $entry['payin'] && $entry['payout'] ? ' · ' : '' ?><?= $entry['payout'] ? '出款' : '' ?> · <?= $escape($entry['state']) ?></span>
                        </a></li>
                    <?php endforeach ?></ul>
                <?php endif ?>
            </section>
        </aside>
        <div class="developer-main">
            <?php if ($item):
                $activeKey = null;
                foreach ($keys as $key) {
                    if (($key['state'] ?? '') === 'ACTIVE') {
                        $activeKey = $key;
                        break;
                    }
                }
                if ($activeKey === null && $keys) {
                    $activeKey = $keys[0];
                }
            ?>
                <section class="merchant-panel">
                    <div class="section-heading">
                        <div>
                            <h2 class="panel-title" style="margin:0"><?= $escape($item['name']) ?></h2>
    <?php if ($page === 'docs'): ?>
                                <?php
                                $scopeParts = [];
                                if (!empty($item['payin'])) {
                                    $scopeParts[] = '收款';
                                }
                                if (!empty($item['payout'])) {
                                    $scopeParts[] = '出款';
                                }
                                $scopeLabel = $scopeParts === [] ? '未勾选业务范围' : implode(' · ', $scopeParts);
                                ?>
                                <p class="muted hero-meta">本页接口与能力按此凭证过滤 · 业务范围 <?= $escape($scopeLabel) ?> · <?= $escape($item['state']) ?></p>
                            <?php elseif ($page !== 'credentials' && $page !== 'webhook'): ?>
                                <p class="muted hero-meta">通知 <?= $escape($item['webhook_url'] ?: '未配置') ?> · <?= $escape($item['state']) ?></p>
                            <?php endif ?>
                        </div>
                        <?php if ($page === 'credentials'): ?>
                            <?= status_badge_bool($item['state'] === 'ACTIVE') ?>
                        <?php endif ?>
                        <?php if ($page === 'webhook'): ?>
                            <span class="tag"><?= $item['webhook_tail'] ? '签名尾号 ' . $escape($item['webhook_tail']) : '未配置签名' ?></span>
                        <?php endif ?>
                    </div>
                    <?php if ($page === 'credentials' && !$platform && in_array('aes', $rights, true)): ?>
                        <form method="post" action="<?= $escape($selected()) ?>" class="stack-form credential-form"><?php $hidden('save'); ?>
                            <div class="capability-group" role="group" aria-labelledby="credential-scope-label">
                                <div class="capability-group-label" id="credential-scope-label">业务范围</div>
                                <div class="capability-choices">
                                    <label><input type="checkbox" name="payin" value="1" <?= $item['payin'] ? 'checked' : '' ?>>收款（Pay-in）</label>
                                    <label><input type="checkbox" name="payout" value="1" <?= $item['payout'] ? 'checked' : '' ?>>出款（Payout）</label>
                                </div>
                            </div>
                            <label>状态<select name="active"><option value="1" <?= $item['state'] === 'ACTIVE' ? 'selected' : '' ?>>启用</option><option value="0" <?= $item['state'] !== 'ACTIVE' ? 'selected' : '' ?>>停用</option></select></label>
                            <details class="section-edit credential-rename" open><summary>修改凭证名称</summary>
                                <label>凭证名称<input name="name" value="<?= $escape($item['name']) ?>" maxlength="100" required autocomplete="off"></label>
                            </details>
                            <div class="form-actions"><button type="submit">保存配置</button></div>
                        </form>
                        <?php if ($isOwner): ?>
                            <div class="credential-danger">
                                <p class="muted" style="margin:0 0 10px">删除将撤销全部密钥，已发出的 API 请求将失效。</p>
                                <form method="post" action="<?= $escape($selected()) ?>" class="stack-form" style="max-width:none;margin:0" onsubmit="return confirm('确认删除并撤销该凭证的全部密钥？')"><?php $hidden('delete'); ?>
                                    <button type="submit" class="button-danger">删除凭证</button>
                                </form>
                            </div>
                        <?php endif ?>
                    <?php elseif ($page === 'webhook' && !$platform): ?>
                        <form method="post" action="<?= $escape($selected()) ?>" id="webhook-config-form" class="webhook-url-row"><?php $hidden('save'); ?>
                            <label class="webhook-url-label">接收 URL<input type="url" name="url" value="<?= $escape($item['webhook_url']) ?>" placeholder="https://…"></label>
                            <button type="submit">保存地址</button>
                        </form>
                    <?php elseif ($page !== 'credentials'): ?>
                        <p class="muted" style="margin:0">通知地址 <?= $escape($item['webhook_url'] ?: '未配置') ?> · 签名密钥 <?= $item['webhook_tail'] ? '尾号 ' . $escape($item['webhook_tail']) : '未配置' ?></p>
                    <?php endif ?>
                </section>

                <?php if ($page === 'credentials'):
                    $rsaReady = $activeKey && (!empty($activeKey['rsa_public']) || !empty($activeKey['fingerprint']));
                ?>
                    <section class="merchant-panel credential-crypto-panel">
                        <h3 class="detail-subhead">Key ID（加密报文）</h3>
                        <p class="muted credential-crypto-lead">创建凭证时下发的 AES 密钥保存在你本地；每次请求在头里带上 Key ID，平台用来找到对应 AES。此处不是 AES 明文。</p>
                        <?php if ($activeKey): ?>
                            <div class="mfa-enroll-secret credential-key-copy">
                                <code class="mfa-enroll-code"><?= $escape($activeKey['key_id']) ?></code>
                                <button type="button" class="button-secondary" data-mfa-copy="<?= $escape($activeKey['key_id']) ?>" data-copy-label="复制">复制</button>
                            </div>
                        <?php else: ?>
                            <p class="muted" style="margin:0">尚未初始化密钥。</p>
                        <?php endif ?>
                    </section>
                    <?php if (!$platform && $isOwner && in_array('rsa', $rights, true)): ?>
                        <section class="merchant-panel credential-crypto-panel">
                            <div class="section-heading credential-crypto-head">
                                <h3 class="detail-subhead" style="margin:0">RSA 签名公钥</h3>
                                <?= $rsaReady ? status_badge('已配置', 'ACTIVE') : status_badge('未配置', 'DISABLED') ?>
                            </div>
                            <p class="muted credential-crypto-lead">用商户 RSA 私钥对请求签名；此处仅上传公钥 PEM。与上方 Key ID / AES 加密是分开的两步。</p>
                            <?php if ($rsaReady): ?>
                                <dl class="credential-rsa-meta">
                                    <div><dt class="muted">公钥指纹</dt><dd><code class="inline-code"><?= $escape($activeKey['fingerprint'] ?? '—') ?></code></dd></div>
                                </dl>
                            <?php else: ?>
                                <form method="post" action="<?= $escape($selected()) ?>" class="stack-form credential-form" style="margin-top:0"><?php $hidden('rotate'); ?>
                                    <label>RSA 公钥<textarea name="rsa_public" rows="6" required placeholder="-----BEGIN PUBLIC KEY-----"></textarea></label>
                                    <div class="form-actions"><button type="submit" name="type" value="rsa">保存公钥</button></div>
                                </form>
                            <?php endif ?>
                        </section>
                    <?php endif ?>
                <?php endif ?>

                <?php if ($page === 'webhook' && !$platform):
                    $events = json_decode($item['subscriptions'], true); ?>
                    <section class="merchant-panel webhook-events-panel">
                        <h3 class="detail-subhead">订阅事件</h3>
                        <p class="muted credential-crypto-lead">勾选需要推送的事件。首次保存有效接收地址时会生成验签密钥，页顶仅展示一次。</p>
                        <div class="webhook-events"><?php foreach (Credentials::EVENTS as $prefix => $suffixes): ?>
                            <fieldset><legend><?= $escape(Credentials::webhookEventGroupLabel($prefix)) ?></legend>
                                <?php foreach ($suffixes as $suffix):
                                    $event = $prefix . '.' . $suffix; ?>
                                    <label><input type="checkbox" form="webhook-config-form" name="events[]" value="<?= $escape($event) ?>" <?= in_array($event, $events, true) ? 'checked' : '' ?>><span class="webhook-event-name"><code><?= $escape($event) ?></code><span class="muted"> · <?= $escape(Credentials::webhookEventLabel($event)) ?></span></span></label>
                                <?php endforeach ?>
                            </fieldset>
                        <?php endforeach ?></div>
                        <button type="submit" form="webhook-config-form">保存事件</button>
                    </section>
                <?php endif ?>

                <?php if ($page === 'webhook'):
                    $webhookEvents ??= []; ?>
                    <section class="merchant-panel">
                        <div class="section-heading" style="margin-bottom:10px">
                            <div>
                                <h3 class="detail-subhead" style="margin:0">Webhook 通知记录</h3>
                                <p class="muted" style="margin:4px 0 0">展示当前凭证最近 50 条异步通知及投递状态，点击任意一条可展开查看推送报文。</p>
                            </div>
                            <a class="button-secondary" href="<?= $escape($selected()) ?>">刷新</a>
                        </div>
                        <?php if (!$webhookEvents): ?>
                            <p class="muted" style="margin:0">当前凭证暂无已生成的 Webhook 通知记录。</p>
                        <?php else: ?>
                            <div class="docs-stack">
                                <?php foreach ($webhookEvents as $ev):
                                    $evState = strtoupper((string) ($ev['state'] ?? 'PENDING'));
                                    $evTone = $evState === 'DELIVERED' ? 'tag-state-on' : 'tag-state-draft';
                                    $prettyPayload = json_encode(json_decode((string) ($ev['payload'] ?? '{}'), true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                    if (!is_string($prettyPayload)) {
                                        $prettyPayload = (string) ($ev['payload'] ?? '');
                                    }
                                ?>
                                    <details class="sandbox-endpoint">
                                        <summary class="sandbox-endpoint-summary">
                                            <span class="tag <?= $evTone ?>"><?= $escape($evState) ?></span>
                                            <code class="sandbox-endpoint-path"><?= $escape((string) $ev['event_type']) ?></code>
                                            <span class="sandbox-endpoint-title"><?= $escape(($ev['trade_no'] ? (string) $ev['trade_no'] . ' · ' : '') . (string) $ev['created_at'] . ' UTC · 尝试 ' . (int) $ev['attempts'] . ' 次') ?></span>
                                        </summary>
                                        <div class="sandbox-endpoint-body">
                                            <p class="muted" style="margin:0 0 8px">
                                                事件 ID：<code><?= $escape((string) $ev['event_id']) ?></code>
                                                <?php if (!empty($ev['merchant_reference'])): ?> · 商户单号：<code><?= $escape((string) $ev['merchant_reference']) ?></code><?php endif ?>
                                            </p>
                                            <p class="muted" style="margin:0 0 10px">推送目标：<code><?= $escape((string) $ev['destination']) ?></code></p>
                                            <pre style="margin:0 0 10px"><?= $escape($prettyPayload) ?></pre>
                                            <?php if (!$platform): ?>
                                                <form method="post" action="<?= $escape($selected()) ?>" style="margin:0">
                                                    <?php $hidden('retry'); ?>
                                                    <input type="hidden" name="event_id" value="<?= $escape((string) $ev['event_id']) ?>">
                                                    <button type="submit" class="button-secondary">立即重推</button>
                                                </form>
                                            <?php endif ?>
                                        </div>
                                    </details>
                                <?php endforeach ?>
                            </div>
                        <?php endif ?>
                    </section>
                <?php endif ?>
            <?php elseif ($page === 'credentials'): ?>
                <p class="credential-pick-hint muted">选择左侧凭证，查看密钥、轮换 AES/RSA 或修改配置</p>
            <?php elseif ($page === 'docs'): ?>
                <p class="credential-pick-hint muted">请从左侧选择一套 API 凭证；不同凭证的收款 / 出款范围不同，可见接口与能力表亦不同。</p>
            <?php else: ?>
                <p class="credential-pick-hint muted">请从左侧选择凭证后继续配置</p>
            <?php endif ?>

            <?php if ($page === 'docs' && $item): ?>
                <?php
                $credPayin = !empty($item['payin']);
                $credPayout = !empty($item['payout']);
                $credStatements = $credPayin && $credPayout;
                $sandboxGroups ??= [];
                ?>
                <section class="merchant-panel docs-stack">
                    <div class="section-heading" style="margin-bottom:8px">
                        <div class="table-actions" style="margin-left:auto">
                            <button type="button" class="button-secondary" id="sandbox-expand-all">全部展开</button>
                            <button type="button" class="button-secondary" id="sandbox-collapse-all">全部收起</button>
                        </div>
                    </div>

                    <?php foreach ($sandboxGroups as $groupIndex => $group): ?>
                        <div class="sandbox-group">
                            <h4 class="sandbox-group-title"><?= $escape($group['title']) ?></h4>
                            <div class="sandbox-endpoint-list">
                                <?php foreach ($group['items'] as $epIndex => $ep):
                                    $epId = (string) $ep['id'];
                                    $epMethod = strtoupper((string) $ep['method']);
                                    $epMethodClass = strtolower($epMethod);
                                    $defaultBodyJson = $ep['default_body'] !== null
                                        ? json_encode($ep['default_body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                                        : '';
                                    $implTone = match ($ep['impl']) {
                                        'real' => 'tag-state-on',
                                        'public' => 'tag-state-on',
                                        default => 'tag-state-draft',
                                    };
                                ?>
                                    <details class="sandbox-endpoint" data-endpoint-card data-endpoint-id="<?= $escape($epId) ?>" data-method="<?= $escape($epMethod) ?>" data-path="<?= $escape((string) $ep['path']) ?>" data-auth="<?= !empty($ep['auth']) ? '1' : '0' ?>">
                                        <summary class="sandbox-endpoint-summary">
                                            <span class="http-method http-method--<?= $escape($epMethodClass) ?>"><?= $escape($epMethod) ?></span>
                                            <code class="sandbox-endpoint-path"><?= $escape((string) $ep['path']) ?></code>
                                            <span class="sandbox-endpoint-title"><?= $escape((string) $ep['title']) ?></span>
                                            <span class="tag <?= $implTone ?> sandbox-impl-tag"><?= $escape((string) $ep['impl_label']) ?></span>
                                        </summary>
                                        <div class="sandbox-endpoint-body">
                                            <div class="sandbox-doc-section">
                                                <div class="sandbox-section-kicker">接口说明</div>
                                                <p class="muted sandbox-endpoint-desc"><?= $escape((string) $ep['description']) ?></p>
                                            <?php
                                            $reqFields = is_array($ep['request_fields'] ?? null) ? $ep['request_fields'] : [];
                                            $respFields = is_array($ep['response_fields'] ?? null) ? $ep['response_fields'] : [];
                                            $respContentType = (string) ($ep['response_content_type'] ?? 'application/json; charset=utf-8');
                                            $respExample = $ep['response_example'] ?? null;
                                            $respExampleText = is_string($respExample)
                                                ? $respExample
                                                : ($respExample !== null ? (string) json_encode($respExample, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '');
                                            ?>
                                            <?php if ($reqFields || $respFields): ?>
                                                <details class="sandbox-schema-doc">
                                                    <summary>字段文档（输入 <?= count($reqFields) ?> 项 · 输出 <?= count($respFields) ?> 项与响应示例）</summary>
                                                    <div class="sandbox-schema-body">
                                                        <?php if ($reqFields): ?>
                                                            <h4 class="sandbox-schema-title">请求参数（输入）</h4>
                                                            <div class="sandbox-schema-table-wrap">
                                                                <table class="sandbox-schema-table">
                                                                    <thead><tr><th>字段</th><th>位置</th><th>类型</th><th>必填</th><th>说明</th></tr></thead>
                                                                    <tbody>
                                                                    <?php foreach ($reqFields as $rf): ?>
                                                                        <tr>
                                                                            <td><code><?= $escape((string) $rf['name']) ?></code></td>
                                                                            <td><code><?= $escape((string) $rf['in']) ?></code></td>
                                                                            <td><code><?= $escape((string) $rf['type']) ?></code></td>
                                                                            <td><?= !empty($rf['required']) ? '<strong>是</strong>' : '否' ?></td>
                                                                            <td><?= $escape((string) $rf['desc']) ?></td>
                                                                        </tr>
                                                                    <?php endforeach ?>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        <?php endif ?>

                                                        <?php if ($respFields): ?>
                                                            <h4 class="sandbox-schema-title">响应字段（输出 · <code><?= $escape($respContentType) ?></code>）</h4>
                                                            <div class="sandbox-schema-table-wrap">
                                                                <table class="sandbox-schema-table">
                                                                    <thead><tr><th>字段</th><th>类型</th><th>说明</th></tr></thead>
                                                                    <tbody>
                                                                    <?php foreach ($respFields as $of): ?>
                                                                        <tr>
                                                                            <td><code><?= $escape((string) $of['name']) ?></code></td>
                                                                            <td><code><?= $escape((string) $of['type']) ?></code></td>
                                                                            <td><?= $escape((string) $of['desc']) ?></td>
                                                                        </tr>
                                                                    <?php endforeach ?>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        <?php endif ?>

                                                        <?php if ($respExampleText !== ''): ?>
                                                            <h4 class="sandbox-schema-title">响应示例（HTTP 200）</h4>
                                                            <pre class="sandbox-schema-example"><?= $escape($respExampleText) ?></pre>
                                                        <?php endif ?>
                                                    </div>
                                                </details>
                                            <?php endif ?>
                                            </div>

                                            <div class="sandbox-try-section">
                                                <div class="sandbox-section-kicker">在线联调</div>
                                            <div class="sandbox-url-preview">
                                                <span class="muted">请求地址：</span>
                                                <code data-url-preview><?= $escape(rtrim((string) ($sandboxBaseUrl ?? 'http://127.0.0.1:8886'), '/') . (string) $ep['path']) ?></code>
                                            </div>

                                            <?php if (!empty($ep['path_params'])): ?>
                                                <div class="sandbox-params-grid">
                                                    <?php foreach ($ep['path_params'] as $pParam): ?>
                                                        <label>
                                                            <span>路径参数 <code>{<?= $escape((string) $pParam['name']) ?>}</code> · <?= $escape((string) $pParam['label']) ?></span>
                                                            <input type="text" data-path-param="<?= $escape((string) $pParam['name']) ?>" placeholder="<?= $escape((string) ($pParam['placeholder'] ?? '')) ?>" autocomplete="off" spellcheck="false">
                                                        </label>
                                                    <?php endforeach ?>
                                                </div>
                                            <?php endif ?>

                                            <?php if (!empty($ep['query_params'])): ?>
                                                <div class="sandbox-params-grid">
                                                    <?php foreach ($ep['query_params'] as $qParam): ?>
                                                        <label>
                                                            <span>Query <code><?= $escape((string) $qParam['name']) ?></code> · <?= $escape((string) $qParam['label']) ?></span>
                                                            <input type="text" data-query-param="<?= $escape((string) $qParam['name']) ?>" value="<?= $escape((string) ($qParam['default'] ?? '')) ?>" placeholder="<?= $escape((string) ($qParam['placeholder'] ?? '')) ?>" autocomplete="off" spellcheck="false">
                                                        </label>
                                                    <?php endforeach ?>
                                                </div>
                                            <?php endif ?>

                                            <?php if ($epMethod !== 'GET'): ?>
                                                <div class="sandbox-idempotency-row">
                                                    <label style="flex:1;margin:0">
                                                        <span>Idempotency-Key（留空则发送时自动生成）</span>
                                                        <input type="text" data-idempotency placeholder="留空即可，发送前会自动填入 dbg-…" autocomplete="off" spellcheck="false">
                                                    </label>
                                                </div>
                                                <div class="sandbox-body-editor">
                                                    <div class="sandbox-label-row">
                                                        <span>请求体 JSON（发送时自动按顶部模式加密或明文提交）</span>
                                                        <span class="sandbox-editor-actions">
                                                            <button type="button" class="button-link" data-format-json>格式化</button>
                                                            <button type="button" class="button-link" data-reset-body>重置示例</button>
                                                        </span>
                                                    </div>
                                                    <textarea rows="<?= $epId === 'payment_orders_create' ? 12 : 5 ?>" data-body-input data-default-body="<?= $escape($defaultBodyJson) ?>" spellcheck="false"><?= $escape($defaultBodyJson) ?></textarea>
                                                </div>
                                            <?php endif ?>

                                            <div class="sandbox-run-bar">
                                                <button type="button" data-send-request<?= $platform ? ' disabled' : '' ?>>发送请求</button>
                                                <span class="muted sandbox-run-hint" data-run-status></span>
                                            </div>

                                            <div class="sandbox-result" data-result hidden>
                                                <div class="sandbox-result-head">
                                                    <span class="tag" data-res-status></span>
                                                    <span class="muted" data-res-time></span>
                                                    <span class="sandbox-result-actions" data-res-actions></span>
                                                </div>
                                                <p class="error" data-res-error hidden></p>
                                                <pre class="sandbox-result-json" data-res-body hidden></pre>
                                                <details class="sandbox-debug-trace" data-res-trace-wrap hidden>
                                                    <summary>查看本次发出的请求详情（URL / 签名头 / Canonical / 密文 / 响应头）</summary>
                                                    <pre data-res-trace></pre>
                                                </details>
                                            </div>
                                            </div>
                                        </div>
                                    </details>
                                <?php endforeach ?>
                            </div>
                        </div>
                    <?php endforeach ?>

                    <?php if (!$credStatements && ($credPayin || $credPayout)): ?>
                        <p class="muted" style="margin:6px 0 0">说明：账单类对接接口需凭证<strong>同时</strong>勾选收款与出款后显示。</p>
                    <?php endif ?>
                </section>

                <dialog id="sandbox-order-id-dialog" class="dialog-wide" aria-labelledby="sandbox-order-id-title">
                    <div class="section-heading">
                        <h2 id="sandbox-order-id-title" style="margin:0">收款单已创建（待支付）</h2>
                        <button type="button" class="button-secondary" data-close-order-dialog aria-label="关闭">×</button>
                    </div>
                    <p class="muted" style="margin:0 0 12px">平台收款单号：</p>
                    <p style="margin:0 0 16px"><code id="sandbox-order-id-display" class="inline-code"></code></p>
                    <p class="muted" style="margin:0 0 16px">沙盒默认创建后不会入账。点击「一键填入」写入各接口的 <code>{id}</code>，并展开「沙盒：模拟支付成功」——调用后即可入账并自动推送 <code>payment_intent.succeeded</code> Webhook。</p>
                    <div class="dialog-actions">
                        <button type="button" class="button-secondary" data-close-order-dialog>稍后手动填写</button>
                        <button type="button" id="sandbox-fill-pi-btn">一键填入到其他接口</button>
                    </div>
                </dialog>

                <section class="merchant-panel docs-stack">
                    <h3 class="detail-subhead">对接参考信息</h3>
                    <?php if ($methods):
                        $flowSummariesPayin ??= [];
                        $flowSummariesPayout ??= [];
                        $payerFieldLabels = ['name' => '姓名', 'email' => '邮箱', 'document' => '证件号', 'address' => '地址'];
                        $docCapRows = static function (string $title, array $summaries, string $partyLabel) use ($escape, $payerFieldLabels): void {
                            $flowCell = static function (array $row) use ($escape): void {
                                $label = $escape(PaymentConfiguration::flowLabel((string) $row['flow']));
                                echo '<span class="method-flow-list">' . $label . ($row['flow_default'] ? '<span class="method-flow-default-tag">默认</span>' : '') . '</span>';
                            };
                            $countries = static function (array $row) use ($escape): string {
                                if ($row['country_open']) {
                                    return '不限';
                                }

                                return $row['countries'] === [] ? '—' : $escape(implode('、', $row['countries']));
                            };
                            $currencies = static function (array $row) use ($escape): string {
                                return $row['currencies'] === [] ? '—' : $escape(implode('、', $row['currencies']));
                            };
                            $amount = static function (array $row) use ($escape): string {
                                if ($row['amount_min'] === null) {
                                    return '—';
                                }
                                $max = $row['amount_max_open'] ? '不限' : (string) $row['amount_max'];

                                return $escape($row['amount_min'] . ' / ' . $max);
                            };
                            $party = static function (array $row) use ($payerFieldLabels, $escape): string {
                                $parts = [];
                                if (($row['payer_fields'] ?? []) !== []) {
                                    $parts[] = implode('、', array_map(static fn (string $f): string => $payerFieldLabels[$f] ?? $f, $row['payer_fields']));
                                }
                                if (($row['document_types'] ?? []) !== []) {
                                    $parts[] = '证件 ' . implode('、', $row['document_types']);
                                }
                                if ($parts === []) {
                                    return '—';
                                }

                                return $escape(implode('；', $parts));
                            };
                            ?>
                            <h4 class="detail-subhead" style="margin:12px 0 8px;font-size:14px"><?= $escape($title) ?></h4>
                            <div style="overflow-x:auto;-webkit-overflow-scrolling:touch;margin-bottom:8px">
                            <table><thead><tr>
                                <th>集成形态</th><th>适用国家</th><th>适用币种</th><th>最小/最大（金额）</th><th><?= $escape($partyLabel) ?></th>
                            </tr></thead><tbody>
                            <?php if ($summaries === []): ?><tr><td colspan="5" class="muted">暂无</td></tr><?php endif ?>
                            <?php foreach ($summaries as $row): ?>
                                <tr>
                                    <td><?php $flowCell($row); ?></td>
                                    <td><?= $countries($row) ?></td>
                                    <td><?= $currencies($row) ?></td>
                                    <td><?= $amount($row) ?></td>
                                    <td><?= $party($row) ?></td>
                                </tr>
                            <?php endforeach ?>
                            </tbody></table>
                            </div>
                            <?php
                        };
                    ?>
                    <details id="shop-capabilities"><summary>本凭证可用能力（对接参考）</summary>
                        <p class="muted" style="margin:0 0 8px">下表在商户已开通方案基础上，按<strong>本凭证业务范围</strong>展示；「付款人资料」列为合并后的必填可能（支付方式 + 上游渠道）。开单前请用 <code>GET /v1/payment_capabilities</code> 按实际币种/国家/金额再确认。</p>
                        <?php if ($credPayin): ?>
                            <?php $docCapRows('收款', $flowSummariesPayin, '付款人资料'); ?>
                        <?php else: ?>
                            <p class="muted">本凭证未勾选收款，不包含收款接口。</p>
                        <?php endif ?>
                        <?php if ($credPayout): ?>
                            <?php $docCapRows('付款', $flowSummariesPayout, '收款方资料'); ?>
                        <?php elseif ($credPayin): ?>
                            <p class="muted" style="margin-top:8px">本凭证未勾选出款，出款类接口不可用。</p>
                        <?php endif ?>
                    </details>
                    <?php else: ?>
                    <details id="shop-capabilities"><summary>本商户已开通能力</summary>
                        <p class="muted" style="margin:0">暂未开通，请联系平台运营订阅支付方案。</p>
                    </details>
                    <?php endif ?>

                    <details><summary>本凭证密钥版本与公钥指纹</summary>
                        <?php if ($activeKey): ?>
                            <div class="mfa-enroll-secret credential-key-copy" style="margin-bottom:12px">
                                <code class="mfa-enroll-code"><?= $escape($activeKey['key_id']) ?></code>
                                <button type="button" class="button-secondary" data-mfa-copy="<?= $escape($activeKey['key_id']) ?>" data-copy-label="复制">复制</button>
                            </div>
                        <?php endif ?>
                        <?php if (!$keys): ?><p class="muted">尚未初始化密钥</p><?php endif ?>
                        <?php foreach ($keys as $key): ?>
                            <div class="key-card">
                                <dl style="margin:0"><dt><?= $escape($key['state']) ?> · <?= $escape($key['created_at']) ?> UTC</dt>
                                    <dd><code class="inline-code"><?= $escape($key['key_id']) ?></code></dd>
                                    <dd class="muted">SHA-256 <?= $escape($key['fingerprint'] ?? '尚无 RSA 公钥') ?></dd>
                                </dl>
                                <?php if ($key['rsa_public']): ?><details class="section-edit" style="margin-top:12px"><summary>查看 RSA 公钥</summary><pre><?= $escape($key['rsa_public']) ?></pre></details><?php endif ?>
                            </div>
                        <?php endforeach ?>
                    </details>

                    <details><summary>签名与加密规范</summary>
                        <p>标准写请求正文为 <code>Base64(12 字节 IV + AES-256-GCM 密文 + 16 字节认证标签)</code>，Content-Type 为 <code>text/plain</code>（沙盒环境亦支持 <code>application/json</code> 明文）。GET 正文留空。写请求须带 <code>Idempotency-Key</code>。</p>
                        <p>按以下顺序以换行符拼接（结尾无换行），用商户 RSA 私钥做 RSA-SHA256 签名，Base64 放入 <code>X-Finconnectx-Signature</code>：</p>
                <pre>HTTP 方法大写
请求路径（不含域名与 Query，固定 /v1/... 前缀）
X-Finconnectx-Merchant-No
X-Finconnectx-Key-Id
X-Finconnectx-Timestamp（UTC 秒）
X-Finconnectx-Nonce（24 至 64 位十六进制）
Idempotency-Key（GET 留空）
原始请求正文的 SHA-256 小写十六进制摘要</pre>
            </details>

                    <details><summary>通用响应头与错误码规范</summary>
                        <p><strong>成功响应头：</strong>除 <code>GET /v1/platform-keys</code> 外，所有业务响应均携带 <code>Cache-Control: no-store</code>；配置平台签名私钥后自动附带 <code>X-Finconnectx-Platform-Key-Id</code> 与 <code>X-Finconnectx-Signature</code>（对原始响应字节做 SHA-256 + RSA PKCS#1 v1.5 签名后的 Base64，可用 <code>GET /v1/platform-keys</code> 获取的公钥验签）。幂等重放响应额外携带 <code>X-Idempotency-Replayed: true</code>。</p>
                        <p><strong>错误响应结构：</strong>非 2xx 错误统一返回 JSON：<code>error</code>（错误码）、<code>message</code>（说明文案）、可选 <code>details</code>（如 <code>PAYER_FIELDS_REQUIRED</code> 时的 <code>missingFields</code> / <code>requiredFields</code>）。常见状态码与错误码：</p>
                        <div class="sandbox-schema-table-wrap">
                            <table class="sandbox-schema-table">
                                <thead><tr><th>HTTP 状态码</th><th>常见 error 值</th><th>说明</th></tr></thead>
                                <tbody>
                                    <tr><td><code>400</code></td><td><code>INVALID_AMOUNT</code> / <code>INVALID_CURRENCY</code> / <code>INVALID_MERCHANT_REFERENCE</code> / <code>INVALID_REFUND_REASON</code></td><td>请求参数缺失或格式不符合规范</td></tr>
                                    <tr><td><code>400</code></td><td><code>PAYER_FIELDS_REQUIRED</code> / <code>INVALID_PAYER_DOCUMENT_TYPE</code></td><td>未满足 payment_capabilities 要求的付款人字段或证件类型（空字符串视为未填）</td></tr>
                                    <tr><td><code>401</code></td><td><code>MISSING_AUTH_HEADERS</code> / <code>INVALID_SIGNATURE</code> / <code>TIMESTAMP_OUT_OF_WINDOW</code> / <code>DECRYPT_FAILED</code></td><td>鉴权头缺失、时间戳超时、RSA 验签或 AES 解密失败</td></tr>
                                    <tr><td><code>403</code></td><td><code>FORBIDDEN_CREDENTIAL_SCOPE</code></td><td>当前 API 凭证未勾选对应业务范围（收款 / 出款）</td></tr>
                                    <tr><td><code>404</code></td><td><code>NOT_FOUND</code></td><td>订单、退款、付款人、争议或对账单不存在（或不属于当前凭证）</td></tr>
                                    <tr><td><code>409</code></td><td><code>MERCHANT_REFERENCE_CONFLICT</code> / <code>IDEMPOTENCY_CONFLICT</code> / <code>PAYER_ALREADY_EXISTS</code> / <code>ORDER_ALREADY_SUCCEEDED</code></td><td>单号重复、同 Idempotency-Key 请求体不一致、或状态冲突</td></tr>
                                    <tr><td><code>422</code></td><td><code>INSUFFICIENT_BALANCE</code> / <code>REFUND_EXCEEDS_CAPTURED</code> / <code>NO_AVAILABLE_CHANNEL</code></td><td>可用余额不足、超额退款或无可用上游路由通道</td></tr>
                                    <tr><td><code>502 / 503</code></td><td><code>GATEPAY_*</code> / <code>SIGNING_KEY_UNAVAILABLE</code></td><td>上游通道调用失败或平台签名密钥未就绪</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </details>
        </section>

                <script>
                (() => {
                    const panel = document.getElementById('sandbox-config-panel');
                    if (!panel) return;
                    const debugUrl = panel.dataset.debugUrl || '';
                    const csrf = panel.dataset.csrf || '';
                    const credId = Number(panel.dataset.credentialId || 0);
                    const defaultBase = panel.dataset.defaultBase || 'http://127.0.0.1:8886';

                    const baseInput = document.getElementById('sandbox-base-url');
                    const modeSelect = document.getElementById('sandbox-body-mode');
                    const rsaInput = document.getElementById('sandbox-rsa-private');
                    const resetBaseBtn = document.getElementById('sandbox-reset-base');
                    const clearSecretsBtn = document.getElementById('sandbox-clear-secrets');
                    const expandAllBtn = document.getElementById('sandbox-expand-all');
                    const collapseAllBtn = document.getElementById('sandbox-collapse-all');

                    const storeKeyBase = 'fizzpay_dbg_base';
                    const storeKeyMode = 'fizzpay_dbg_mode';
                    const storeKeyRsa = 'fizzpay_dbg_rsa_' + credId;

                    try {
                        const savedBase = sessionStorage.getItem(storeKeyBase);
                        if (savedBase && baseInput) baseInput.value = savedBase;
                        const savedMode = sessionStorage.getItem(storeKeyMode);
                        if (savedMode && modeSelect) modeSelect.value = savedMode;
                        const savedRsa = sessionStorage.getItem(storeKeyRsa);
                        if (savedRsa && rsaInput) rsaInput.value = savedRsa;
                    } catch (_) {}

                    const normalizePrefix = (raw) => {
                        let u = (raw || defaultBase).trim().replace(/\/+$/, '');
                        if (u.endsWith('/v1')) u = u.slice(0, -3);
                        return u;
                    };

                    const updateCardPreview = (card) => {
                        const previewEl = card.querySelector('[data-url-preview]');
                        if (!previewEl) return;
                        let path = card.dataset.path || '';
                        card.querySelectorAll('[data-path-param]').forEach((inp) => {
                            const name = inp.dataset.pathParam;
                            const val = inp.value.trim();
                            if (val) path = path.replace('{' + name + '}', encodeURIComponent(val));
                        });
                        const qs = new URLSearchParams();
                        card.querySelectorAll('[data-query-param]').forEach((inp) => {
                            const val = inp.value.trim();
                            if (val) qs.set(inp.dataset.queryParam, val);
                        });
                        const prefix = normalizePrefix(baseInput ? baseInput.value : defaultBase);
                        previewEl.textContent = prefix + path + (qs.toString() ? '?' + qs.toString() : '');
                    };

                    const updateAllPreviews = () => {
                        document.querySelectorAll('[data-endpoint-card]').forEach(updateCardPreview);
                    };

                    if (baseInput) {
                        baseInput.addEventListener('input', () => {
                            try { sessionStorage.setItem(storeKeyBase, baseInput.value.trim()); } catch (_) {}
                            updateAllPreviews();
                        });
                    }
                    if (modeSelect) {
                        modeSelect.addEventListener('change', () => {
                            try { sessionStorage.setItem(storeKeyMode, modeSelect.value); } catch (_) {}
                        });
                    }
                    if (rsaInput) {
                        rsaInput.addEventListener('input', () => {
                            try { sessionStorage.setItem(storeKeyRsa, rsaInput.value); } catch (_) {}
                        });
                    }
                    if (resetBaseBtn && baseInput) {
                        resetBaseBtn.addEventListener('click', () => {
                            baseInput.value = defaultBase;
                            try { sessionStorage.removeItem(storeKeyBase); } catch (_) {}
                            updateAllPreviews();
                        });
                    }
                    if (clearSecretsBtn) {
                        clearSecretsBtn.addEventListener('click', () => {
                            if (rsaInput) rsaInput.value = '';
                            try {
                                sessionStorage.removeItem(storeKeyRsa);
                            } catch (_) {}
                        });
                    }
                    if (expandAllBtn) {
                        expandAllBtn.addEventListener('click', () => {
                            document.querySelectorAll('[data-endpoint-card]').forEach((d) => { d.open = true; });
                        });
                    }
                    if (collapseAllBtn) {
                        collapseAllBtn.addEventListener('click', () => {
                            document.querySelectorAll('[data-endpoint-card]').forEach((d) => { d.open = false; });
                        });
                    }

                    const randHex = (bytes) => {
                        const arr = new Uint8Array(bytes);
                        crypto.getRandomValues(arr);
                        return Array.from(arr, (b) => b.toString(16).padStart(2, '0')).join('');
                    };

                    const ensureIdempotencyKey = (input, card) => {
                        if (!input) return '';
                        const epId = card?.dataset?.endpointId || '';
                        const freshEachSend = epId === 'payment_orders_create' || epId === 'payouts_create';
                        let v = input.value.trim();
                        if (freshEachSend || !v) {
                            v = 'dbg-' + randHex(8);
                            input.value = v;
                        }
                        return v;
                    };

                    const bumpWritableOrderRefs = (card, bodyInput) => {
                        if (!bodyInput) return;
                        const epId = card.dataset.endpointId || '';
                        let obj;
                        try {
                            obj = JSON.parse(bodyInput.value || '{}');
                        } catch (_) {
                            return;
                        }
                        if (!obj || typeof obj !== 'object') return;
                        const suffix = Date.now() + '-' + randHex(2).toUpperCase();
                        if (epId === 'payment_orders_create') {
                            obj.merchantReference = 'DBG-' + suffix;
                        } else if (epId === 'payouts_create') {
                            obj.merchantOrderNo = 'PO-DBG-' + suffix;
                            if (typeof obj.merchantReference === 'string') {
                                obj.merchantReference = obj.merchantOrderNo;
                            }
                        } else {
                            return;
                        }
                        bodyInput.value = JSON.stringify(obj, null, 2);
                        updateCardPreview(card);
                    };

                    const orderIdDialog = document.getElementById('sandbox-order-id-dialog');
                    const orderIdDisplay = document.getElementById('sandbox-order-id-display');
                    const fillPiBtn = document.getElementById('sandbox-fill-pi-btn');
                    document.querySelectorAll('[data-close-order-dialog]').forEach((btn) => {
                        btn.addEventListener('click', () => orderIdDialog?.close());
                    });

                    const fillParamAcrossCards = (prefix, value) => {
                        let count = 0;
                        document.querySelectorAll('[data-endpoint-card]').forEach((card) => {
                            const epId = card.dataset.endpointId || '';
                            const matchPI = prefix === 'PI-' && epId.startsWith('payment_intents_') && epId !== 'payment_intents_list';
                            const matchRF = prefix === 'RF-' && (epId === 'refunds_get' || epId.startsWith('payment_intents_refunds'));
                            if (!matchPI && !matchRF) return;
                            const inp = card.querySelector('[data-path-param="id"]');
                            if (!inp) return;
                            inp.value = value;
                            updateCardPreview(card);
                            card.classList.add('sandbox-endpoint--filled');
                            window.setTimeout(() => card.classList.remove('sandbox-endpoint--filled'), 2400);
                            count++;
                        });
                        return count;
                    };

                    const showOrderIdDialog = (orderId) => {
                        if (!orderIdDialog || !orderIdDisplay || !fillPiBtn) return;
                        orderIdDisplay.textContent = orderId;
                        fillPiBtn.textContent = '一键填入到其他接口';
                        fillPiBtn.onclick = () => {
                            const n = fillParamAcrossCards('PI-', orderId);
                            fillPiBtn.textContent = n > 0 ? '已填入 ' + n + ' 个接口' : '未找到可填入的接口';
                            const next = document.querySelector('[data-endpoint-id="payment_intents_sandbox_complete"]')
                                || document.querySelector('[data-endpoint-id="payment_intents_get"]');
                            if (next) {
                                next.open = true;
                                next.scrollIntoView({ behavior: 'smooth', block: 'start' });
                            }
                            window.setTimeout(() => orderIdDialog.close(), n > 0 ? 600 : 0);
                        };
                        orderIdDialog.showModal();
                    };

                    document.querySelectorAll('[data-endpoint-card]').forEach((card) => {
                        card.querySelectorAll('[data-path-param],[data-query-param]').forEach((inp) => {
                            inp.addEventListener('input', () => updateCardPreview(card));
                        });

                        const idemInput = card.querySelector('[data-idempotency]');
                        const bodyInput = card.querySelector('[data-body-input]');
                        const formatBtn = card.querySelector('[data-format-json]');
                        const resetBtn = card.querySelector('[data-reset-body]');
                        if (formatBtn && bodyInput) {
                            formatBtn.addEventListener('click', () => {
                                try {
                                    const obj = JSON.parse(bodyInput.value || '{}');
                                    bodyInput.value = JSON.stringify(obj, null, 2);
                                } catch (e) {
                                    alert('JSON 格式有误：' + e.message);
                                }
                            });
                        }
                        if (resetBtn && bodyInput) {
                            resetBtn.addEventListener('click', () => {
                                let text = bodyInput.dataset.defaultBody || '{}';
                                if (card.dataset.endpointId === 'payment_orders_create') {
                                    try {
                                        const obj = JSON.parse(text);
                                        obj.merchantReference = 'DBG-' + Date.now() + '-' + randHex(2).toUpperCase();
                                        text = JSON.stringify(obj, null, 2);
                                    } catch (_) {}
                                }
                                bodyInput.value = text;
                            });
                        }

                        const sendBtn = card.querySelector('[data-send-request]');
                        if (!sendBtn) return;
                        sendBtn.addEventListener('click', async () => {
                            const statusHint = card.querySelector('[data-run-status]');
                            const resultBox = card.querySelector('[data-result]');
                            const resStatus = card.querySelector('[data-res-status]');
                            const resTime = card.querySelector('[data-res-time]');
                            const resActions = card.querySelector('[data-res-actions]');
                            const resError = card.querySelector('[data-res-error]');
                            const resBody = card.querySelector('[data-res-body]');
                            const resTraceWrap = card.querySelector('[data-res-trace-wrap]');
                            const resTrace = card.querySelector('[data-res-trace]');

                            const pathParams = {};
                            card.querySelectorAll('[data-path-param]').forEach((inp) => {
                                pathParams[inp.dataset.pathParam] = inp.value.trim();
                            });
                            const queryParams = {};
                            card.querySelectorAll('[data-query-param]').forEach((inp) => {
                                queryParams[inp.dataset.queryParam] = inp.value.trim();
                            });

                            bumpWritableOrderRefs(card, bodyInput);
                            const idempotencyKey = ensureIdempotencyKey(idemInput, card);

                            sendBtn.disabled = true;
                            if (statusHint) statusHint.textContent = '请求发送中…';
                            try {
                                const resp = await fetch(debugUrl, {
                                    method: 'POST',
                                    headers: {
                                        'Content-Type': 'application/json',
                                        'Accept': 'application/json',
                                    },
                                    credentials: 'same-origin',
                                    body: JSON.stringify({
                                        op: 'sandbox_debug',
                                        csrf,
                                        credential_id: credId,
                                        endpoint_id: card.dataset.endpointId,
                                        base_url: baseInput ? baseInput.value.trim() : defaultBase,
                                        body_mode: modeSelect ? modeSelect.value : 'aes',
                                        rsa_private: rsaInput ? rsaInput.value.trim() : '',
                                        path_params: pathParams,
                                        query_params: queryParams,
                                        idempotency_key: idempotencyKey,
                                        body: bodyInput ? bodyInput.value : '',
                                    }),
                                });
                                const data = await resp.json();
                                if (resultBox) resultBox.hidden = false;
                                if (resActions) resActions.innerHTML = '';

                                const code = Number(data.httpStatus || 0);
                                if (resStatus) {
                                    resStatus.textContent = code > 0 ? 'HTTP ' + code : '请求未发出';
                                    resStatus.className = 'tag ' + (data.ok ? 'tag-state-on' : 'tag-state-off');
                                }
                                if (resTime) {
                                    resTime.textContent = typeof data.durationMs === 'number' ? data.durationMs + ' ms' : '';
                                }
                                if (resError) {
                                    const errJson = data.response && data.response.json && typeof data.response.json === 'object'
                                        ? data.response.json : null;
                                    const errLine = errJson && errJson.error
                                        ? (errJson.message
                                            ? errJson.error + '：' + errJson.message
                                            : String(errJson.error))
                                        : (data.error || '');
                                    if (errLine) {
                                        resError.textContent = errLine;
                                        resError.hidden = false;
                                    } else {
                                        resError.textContent = '';
                                        resError.hidden = true;
                                    }
                                }
                                if (resBody) {
                                    if (data.response && data.response.json !== null && data.response.json !== undefined) {
                                        resBody.textContent = JSON.stringify(data.response.json, null, 2);
                                        resBody.hidden = false;
                                    } else if (data.response && data.response.rawBody) {
                                        resBody.textContent = data.response.rawBody;
                                        resBody.hidden = false;
                                    } else {
                                        resBody.textContent = '';
                                        resBody.hidden = true;
                                    }
                                }
                                if (resActions && data.response && data.response.json && typeof data.response.json === 'object') {
                                    const j = data.response.json;
                                    if (
                                        data.ok
                                        && card.dataset.endpointId === 'payment_orders_create'
                                        && typeof j.id === 'string'
                                        && j.id.startsWith('PI-')
                                    ) {
                                        showOrderIdDialog(j.id);
                                    }
                                    if (typeof j.checkoutUrl === 'string' && j.checkoutUrl) {
                                        const a = document.createElement('a');
                                        a.href = j.checkoutUrl;
                                        a.target = '_blank';
                                        a.rel = 'noopener noreferrer';
                                        a.className = 'button-secondary';
                                        a.textContent = '打开收银台 ↗';
                                        resActions.appendChild(a);
                                    }
                                    if (typeof j.id === 'string' && (j.id.startsWith('PI-') || j.id.startsWith('RF-'))) {
                                        const btn = document.createElement('button');
                                        btn.type = 'button';
                                        btn.className = 'button-secondary';
                                        const pref = j.id.startsWith('PI-') ? 'PI-' : 'RF-';
                                        btn.textContent = pref === 'PI-' ? '填入查单/退款接口 (' + j.id + ')' : '填入查退款接口 (' + j.id + ')';
                                        btn.addEventListener('click', () => {
                                            const n = fillParamAcrossCards(pref, j.id);
                                            btn.textContent = '已填入 ' + n + ' 个接口';
                                        });
                                        resActions.appendChild(btn);
                                    }
                                }
                                if (resTraceWrap && resTrace) {
                                    if (data.request) {
                                        const trace = {
                                            request: data.request,
                                            responseHeaders: data.response ? data.response.headers : null,
                                        };
                                        resTrace.textContent = JSON.stringify(trace, null, 2);
                                        resTraceWrap.hidden = false;
                                    } else {
                                        resTrace.textContent = '';
                                        resTraceWrap.open = false;
                                        resTraceWrap.hidden = true;
                                    }
                                }
                                if (statusHint) {
                                    if (data.ok) {
                                        statusHint.textContent = '调用成功';
                                    } else {
                                        const ej = data.response && data.response.json;
                                        statusHint.textContent = (ej && ej.message) ? ej.message : (data.error || '返回非 2xx');
                                    }
                                }
                            } catch (err) {
                                if (resultBox) resultBox.hidden = false;
                                if (resTraceWrap && resTrace) {
                                    resTrace.textContent = '';
                                    resTraceWrap.open = false;
                                    resTraceWrap.hidden = true;
                                }
                                if (resStatus) {
                                    resStatus.textContent = '调用异常';
                                    resStatus.className = 'tag tag-state-off';
                                }
                                if (resError) {
                                    resError.textContent = '调试代理异常：' + (err?.message || String(err));
                                    resError.hidden = false;
                                }
                                if (statusHint) statusHint.textContent = '调用异常';
                            } finally {
                                sendBtn.disabled = false;
                            }
                        });
                    });

                    updateAllPreviews();
                })();
                </script>
            <?php endif ?>
        </div>
    </div>
    <?php endif ?>
<?php endif ?>
<?php if ($page === 'credentials' && $isOwner && in_array('aes', $rights, true) && !$platform):
    $createDraft = $error !== '' && (($_POST['op'] ?? '') === 'create');
    $draftName = (string) ($_POST['name'] ?? '');
    $draftPayin = isset($_POST['payin']);
    $draftPayout = isset($_POST['payout']);
?>
<dialog id="credential-create" aria-labelledby="credential-create-title"<?= $createDraft ? ' data-reopen' : '' ?>>
    <div class="section-heading"><h2 id="credential-create-title">新建 API 凭证</h2><button type="button" class="button-secondary" aria-label="关闭" data-close>×</button></div>
    <p class="muted" style="margin:0 0 14px">创建后将生成首期 AES 密钥（仅展示一次）。需至少勾选一项业务范围，并由 Owner 确认。</p>
    <form method="post" action="<?= $escape($url()) ?>" class="stack-form credential-dialog-form"><?php $hidden('create'); ?>
        <label>凭证名称<input name="name" maxlength="100" required autocomplete="off" placeholder="例如 生产环境 · 收款" value="<?= $escape($draftName) ?>"></label>
        <div class="capability-group" role="group" aria-labelledby="credential-create-scope-label">
            <div class="capability-group-label" id="credential-create-scope-label">业务范围</div>
            <div class="capability-choices">
                <label><input type="checkbox" name="payin" value="1" <?= $draftPayin ? 'checked' : '' ?>>收款（Pay-in）</label>
                <label><input type="checkbox" name="payout" value="1" <?= $draftPayout ? 'checked' : '' ?>>出款（Payout）</label>
            </div>
        </div>
        <div class="dialog-actions"><button class="button-secondary" type="button" data-close>取消</button><button type="submit">生成凭证</button></div>
    </form>
</dialog>
<?php endif ?>
</div>