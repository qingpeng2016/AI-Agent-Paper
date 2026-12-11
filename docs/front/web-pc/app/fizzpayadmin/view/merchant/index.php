<?php
use app\fizzpay\service\Finance;
use app\fizzpay\service\Money;

require dirname(__DIR__, 3) . '/fizzpay/view/status-badge.php';
$hidden = static function (string $op) use ($escape,$csrf): void { echo '<input type="hidden" name="csrf" value="'.$escape($csrf).'"><input type="hidden" name="op" value="'.$escape($op).'">'; };
?>
<?php if ($error): ?><p class="error" role="alert"><?= $escape($error) ?></p><?php endif ?>
<?php if ($notice): ?><p class="notice" role="status"><?= $escape($notice) ?></p><?php endif ?>
<?php if ($shop):
    $shopCurrencies = implode('、', json_decode($profile['currencies'] ?? '[]', true) ?: []) ?: '不限';
    $brandColor = $brand['color'] ?? '#196e5c';
    $related = [
        ['/fizzpayadmin/treasury/withdraw.html', '提现管理', '提现记录与提现账号'],
    ];
?>
    <div class="merchant-detail">
    <section class="merchant-panel">
        <p class="detail-back"><a href="<?= $escape($url(['q' => $search])) ?>">← 返回商户列表</a></p>
        <div class="section-heading merchant-title">
            <div>
                <h2><?= $escape($shop['name']) ?></h2>
                <p class="muted hero-meta">商户号 <code><?= $escape($shop['code']) ?></code></p>
            </div>
            <div class="detail-title-actions">
                <?= status_badge('启用', 'ACTIVE') ?>
                <a class="button-secondary" href="<?= $escape($url(['shop' => (int) $shop['id']])) ?>">刷新</a>
            </div>
        </div>
        <?php if ($inviteUrl): ?>
            <div class="invite-callout">
                <h3 class="detail-subhead">Owner 邀请</h3>
                <p class="muted">请把邀请链接交给 Owner。对方在链接页完成密码设置/验证后，才会成为该商户成员。</p>
                <p><a href="<?= $escape($inviteUrl) ?>" target="_blank" rel="noopener noreferrer">打开接受邀请页面</a></p>
            </div>
        <?php endif ?>
        <h3 class="detail-subhead">账户余额</h3>
        <table><thead><tr><th>币种</th><?php foreach (Finance::COMPONENTS as $label): ?><th><?= $escape($label) ?></th><?php endforeach ?></tr></thead><tbody>
        <?php if (!$balances): ?><tr><td colspan="6" class="muted">暂无账户余额</td></tr><?php endif ?>
        <?php foreach ($balances as $code => $row): ?><tr><td><?= $escape($code) ?></td><?php foreach (array_keys(Finance::COMPONENTS) as $field): ?><td><?= $escape(Money::display((int) $row[$field], $code)) ?></td><?php endforeach ?></tr><?php endforeach ?>
        </tbody></table>
        <hr class="detail-split">
        <h3 class="detail-subhead">关联入口</h3>
        <div class="ops-links ops-links-compact"><?php foreach ($related as [$path, $name, $desc]): ?>
            <a href="<?= $escape($path . '?panel=1&shop=' . (int) $shop['id']) ?>"><strong><?= $escape($name) ?> →</strong><small><?= $escape($desc) ?></small></a>
        <?php endforeach ?></div>
    </section>
    <section class="merchant-panel">
        <h2 class="panel-title">配置与收银台</h2>
        <div class="detail-columns">
            <div class="detail-column">
                <h3 class="detail-subhead">商户配置</h3>
                <div class="meta-grid">
                    <div><div class="meta-label">API 凭证</div><div><?= status_badge_bool((bool) ($profile['credentials_enabled'] ?? 1), '启用', '停用') ?></div></div>
                    <div><div class="meta-label">换汇加点</div><div><?= (int) ($profile['fx_markup'] ?? 0) ?> 基点</div></div>
                    <div><div class="meta-label">支持币种</div><div><?= $escape($shopCurrencies) ?></div></div>
                    <div><div class="meta-label">收款 IP</div><div><?= $escape(($profile['payin_ip'] ?? '') ?: '不限') ?></div></div>
                    <div><div class="meta-label">出款 IP</div><div><?= $escape(($profile['payout_ip'] ?? '') ?: '不限') ?></div></div>
                </div>
                <details class="section-edit"><summary>编辑配置</summary>
                    <form method="post" action="<?= $escape($url(['shop' => $shop['id']])) ?>" class="ops-filters" style="margin-bottom:0"><?php $hidden('profile'); ?>
                        <label>换汇加点（基点）<input type="number" name="fx_markup" min="0" max="9999" required value="<?= (int) ($profile['fx_markup'] ?? 0) ?>"></label>
                        <label>支持币种<input name="currencies" value="<?= $escape(implode(',', json_decode($profile['currencies'] ?? '[]', true) ?: [])) ?>"></label>
                        <label>收款 IP 白名单<input name="payin_ip" value="<?= $escape($profile['payin_ip'] ?? '') ?>"></label>
                        <label>出款 IP 白名单<input name="payout_ip" value="<?= $escape($profile['payout_ip'] ?? '') ?>"></label>
                        <label style="flex-direction:row;align-items:center"><input type="checkbox" name="credentials_enabled" <?= ($profile['credentials_enabled'] ?? 1) ? 'checked' : '' ?>>启用 API 凭证</label>
                        <label style="flex-direction:row;align-items:center"><input type="checkbox" name="redact_webhook" <?= ($profile['redact_webhook'] ?? 1) ? 'checked' : '' ?>>Webhook 个人信息脱敏</label>
                        <button>保存配置</button>
                    </form>
                </details>
            </div>
            <div class="detail-column">
                <h3 class="detail-subhead">托管收银台品牌</h3>
                <?php if ($brand): ?>
                    <div class="brand-summary">
                        <span class="brand-swatch" style="background:<?= $escape($brandColor) ?>" aria-hidden="true"></span>
                        <div>
                            <strong><?= $escape($brand['display_name']) ?></strong>
                            <p class="muted"><?= $escape($brand['locale']) ?> · 最近更新 <?= $escape($brand['changed_at']) ?> UTC</p>
                        </div>
                    </div>
                <?php else: ?>
                    <p class="muted">尚未配置品牌，可在下方完成首次配置。</p>
                <?php endif ?>
                <details class="section-edit"><summary><?= $brand ? '编辑品牌' : '配置品牌' ?></summary>
                    <form method="post" enctype="multipart/form-data" class="ops-filters" style="margin-bottom:0" action="<?= $escape($url(['shop' => $shop['id']])) ?>"><?php $hidden('brand'); ?>
                        <label>展示名<input name="display_name" required value="<?= $escape($brand['display_name'] ?? $shop['name']) ?>"></label>
                        <label>主色<input type="color" name="color" value="<?= $escape($brandColor) ?>"></label>
                        <label>语言<select name="locale"><?php foreach (['zh-CN', 'en-US'] as $locale): ?><option <?= ($brand['locale'] ?? '') === $locale ? 'selected' : '' ?>><?= $locale ?></option><?php endforeach ?></select></label>
                        <label>Logo<input type="file" name="logo" accept="image/png,image/jpeg"></label>
                        <label>客服邮箱<input type="email" name="support_email" value="<?= $escape($brand['support_email'] ?? '') ?>"></label>
                        <label>客服页面<input type="url" name="support_url" value="<?= $escape($brand['support_url'] ?? '') ?>"></label>
                        <button>保存品牌</button>
                    </form>
                </details>
            </div>
        </div>
    </section>
    <section class="merchant-panel">
        <h2 class="panel-title">成员与费率</h2>
        <h3 class="detail-subhead">商户用户</h3>
        <table class="team-table"><thead><tr><th>邮箱</th><th>角色</th><th>成员状态</th><th>身份状态</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php foreach ($members as $person):
            $memberPassword = $person['has_password'] ? '••••••••' : '尚未设置';
            $memberRecover = $canRecover && $person['active'] && $person['status'] && !$person['is_deleted'];
        ?><tr>
            <td><?= $escape($person['email']) ?></td>
            <td><?= $escape($person['role']) ?><?= $person['role'] === 'OWNER' ? ' <span class="tag">Owner</span>' : '' ?></td>
            <td><?= $person['active'] ? status_badge('有效', 'ACTIVE') : status_badge('已移除', 'DISABLED') ?></td>
            <td><?= $person['status'] && !$person['is_deleted'] ? status_badge('启用', 'ACTIVE') : status_badge('已停用', 'DISABLED') ?></td>
            <td class="col-actions"><div class="table-actions"><button type="button" class="button-secondary" data-open="merchant-member-view" data-member-account="<?= $escape($person['email']) ?>" data-member-password="<?= $escape($memberPassword) ?>" data-member-user-id="<?= (int) $person['user_id'] ?>" data-member-recover="<?= $memberRecover ? '1' : '0' ?>">查看</button></div></td>
        </tr><?php endforeach ?>
        <?php if (!$members): ?><tr><td colspan="5" class="muted">暂无成员</td></tr><?php endif ?>
        </tbody></table>
        <dialog id="merchant-member-view" aria-labelledby="merchant-member-view-title">
            <div class="section-heading">
                <h2 id="merchant-member-view-title" style="margin:0">商户登录信息</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <form class="stack-form" style="margin:0" onsubmit="return false">
                <label>账号<input type="text" readonly data-member-account autocomplete="off"></label>
                <label>密码<input type="text" readonly data-member-password autocomplete="off"></label>
                <p class="muted" data-member-password-hint style="margin:0">登录密码由成员自行设置，系统仅存加密摘要，运营后台无法查看明文。</p>
            </form>
            <?php if ($canRecover): ?>
            <form method="post" class="ops-filters stack-form" style="margin:12px 0 0" data-member-recover action="<?= $escape($url(['shop' => $shop['id']])) ?>" hidden>
                <input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="user_id" value="" data-member-user-id>
                <hr class="detail-split" style="margin:0 0 12px">
                <p class="muted" style="margin:0 0 8px">向该成员邮箱发送密码重置邮件。</p>
                <div class="dialog-actions" style="width:100%;margin:0">
                    <button class="button-secondary" name="op" value="recover_password" type="submit">恢复密码</button>
                </div>
            </form>
            <?php endif ?>
        </dialog>
        <?php if (!array_filter($members, static fn (array $person): bool => $person['role'] === 'OWNER' && $person['active'])): ?>
            <div class="sub-panel sub-panel-inline">
                <p class="muted">当前没有生效中的 Owner。重新邀请后，对方仍需通过邮件/链接接受邀请并设置或验证密码。</p>
                <form method="post" class="ops-filters" style="margin-bottom:0" action="<?= $escape($url(['shop' => $shop['id']])) ?>"><?php $hidden('resend'); ?>
                    <label>Owner 邮箱<input type="email" name="email" required></label>
                    <button>重新邀请 Owner</button>
                </form>
            </div>
        <?php endif ?>
        <hr class="detail-split">
        <?php $feeDraft = $error !== '' && (($_POST['op'] ?? '') === 'fee'); ?>
        <?php if ($canManageFees): ?>
        <dialog id="merchant-fee-create" class="dialog-wide" aria-labelledby="merchant-fee-create-title"<?= $feeDraft ? ' data-reopen' : '' ?>>
            <div class="section-heading">
                <h2 id="merchant-fee-create-title" style="margin:0">新增费率版本</h2>
                <button type="button" class="button-secondary" aria-label="关闭" data-close>×</button>
            </div>
            <form method="post" action="<?= $escape($url(['shop' => $shop['id']])) ?>" class="ops-filters stack-form" style="margin:0"><?php $hidden('fee'); ?>
                <label>支付方式<select name="method_id"><?php foreach ($methods as $method): ?><option value="<?= (int) $method['id'] ?>"<?= (int) ($_POST['method_id'] ?? 0) === (int) $method['id'] ? ' selected' : '' ?>><?= $escape(\app\fizzpay\service\PaymentConfiguration::methodDisplayLabel($method)) ?></option><?php endforeach ?></select></label>
                <label>渠道<select name="channel_id"><option value="0">通用</option><?php foreach ($channels as $channel): ?><option value="<?= (int) $channel['id'] ?>"<?= (int) ($_POST['channel_id'] ?? 0) === (int) $channel['id'] ? ' selected' : '' ?>><?= $escape(\app\fizzpay\service\PaymentConfiguration::channelDisplayLabel($channel)) ?></option><?php endforeach ?></select></label>
                <?php foreach (['currency' => '交易币种', 'fixed_currency' => '固定费币种'] as $name => $label): ?>
                    <label><?= $escape($label) ?><select name="<?= $escape($name) ?>"><?php foreach (Money::SYMBOLS as $code => $symbol): ?><option <?= $code === ($_POST[$name] ?? 'USD') ? 'selected' : '' ?>><?= $escape($code) ?></option><?php endforeach ?></select></label>
                <?php endforeach ?>
                <label>比例（基点）<input type="number" name="bps" min="0" max="10000" value="<?= (int) ($_POST['bps'] ?? 0) ?>" required></label>
                <label>固定费<input name="fixed" inputmode="decimal" value="<?= $escape($_POST['fixed'] ?? '0.00') ?>" required></label>
                <label>生效时间 UTC<input name="starts_at" type="datetime-local" value="<?= $escape($_POST['starts_at'] ?? '') ?>"></label>
                <div class="dialog-actions" style="width:100%">
                    <button type="button" class="button-secondary" data-close>取消</button>
                    <button type="submit">保存费率版本</button>
                </div>
            </form>
        </dialog>
        <?php endif ?>
        <div class="table-toolbar">
            <h3 class="detail-subhead" style="margin:0">商户费率</h3>
            <?php if ($canManageFees): ?>
                <button type="button" data-open="merchant-fee-create">新增费率版本</button>
            <?php endif ?>
        </div>
        <table><thead><tr><th>支付方式</th><th>渠道</th><th>计价币种</th><th>费率</th><th>固定费</th><th>生效 UTC</th><th>状态</th></tr></thead><tbody>
        <?php $effective = []; foreach ($fees as $fee):
            $key = $fee['method_id'] . '/' . $fee['channel_id'] . '/' . $fee['currency'];
            $state = $fee['starts_at'] > gmdate('Y-m-d H:i:s') ? '待生效' : (isset($effective[$key]) ? '历史' : '当前');
            if ($state === '当前') {
                $effective[$key] = true;
            }
        ?><tr><td><?= $escape(\app\fizzpay\service\PaymentConfiguration::methodDisplayLabel($fee)) ?></td><td><?= $escape($fee['channel']) ?></td><td><?= $escape($fee['currency']) ?></td><td><?= (int) $fee['bps'] ?> 基点</td><td><?= $escape(Money::display((int) $fee['fixed_minor'], $fee['fixed_currency'])) ?></td><td><?= $escape($fee['starts_at']) ?></td><td><?= $state === '当前' ? status_badge('当前', 'ACTIVE') : status_badge($state, 'DRAFT') ?></td></tr><?php endforeach ?>
        <?php if (!$fees): ?><tr><td colspan="7" class="muted">暂无商户费率</td></tr><?php endif ?>
        </tbody></table>
    </section>
    </div>
<?php else:
    $createDraft = $error !== '' && (($_POST['op'] ?? '') === 'create');
    $createCode = $_POST['code'] ?? ('M-' . strtoupper(bin2hex(random_bytes(4))));
?>
    <dialog id="merchant-create" aria-labelledby="merchant-create-title"<?= $createDraft ? ' data-reopen' : '' ?>>
        <div class="section-heading"><h2 id="merchant-create-title">新建商户</h2><button type="button" class="button-secondary" aria-label="关闭" data-close>×</button></div>
        <p class="muted" style="margin:0 0 14px">运营侧<strong>不设置</strong> Owner 登录密码。系统将向下方邮箱发送邀请；Owner 打开邀请链接后，<strong>新用户自行设置密码</strong>（至少 10 个字符），已有 FizzPay 账号则验证当前密码即可加入该商户。</p>
        <form method="post" class="ops-filters stack-form" style="margin:0"><?php $hidden('create'); ?>
            <label>商户名称<input name="name" maxlength="120" required value="<?= $escape($_POST['name'] ?? '') ?>"></label>
            <label>商户号<span class="muted" style="display:block;font-weight:normal;font-size:12px;margin:4px 0 6px">系统自动生成，创建后不可改</span><input name="code" maxlength="48" required readonly value="<?= $escape($createCode) ?>"></label>
            <label>Owner 邀请邮箱<input type="email" name="email" required value="<?= $escape($_POST['email'] ?? '') ?>" autocomplete="off"></label>
            <div class="dialog-actions" style="width:100%"><button class="button-secondary" type="button" data-close>取消</button><button>新建商户</button></div>
        </form>
    </dialog>
    <section class="merchant-panel">
        <div class="table-toolbar">
            <form class="ops-filters" method="get" style="margin:0;flex:1;min-width:0">
                <input type="hidden" name="panel" value="1">
                <label class="label-inline">商户名称或商户号<input name="q" value="<?= $escape($search) ?>"></label>
                <button>查询</button>
            </form>
            <button type="button" data-open="merchant-create">新建商户</button>
        </div>
        <table class="team-table"><thead><tr><th>商户名称</th><th>商户号</th><th>状态</th><th class="col-actions">操作</th></tr></thead><tbody>
        <?php if (!$shops): ?><tr><td colspan="4" class="muted">暂无匹配商户</td></tr><?php endif ?>
        <?php foreach ($shops as $row): ?><tr><td><?= $escape($row['name']) ?></td><td><?= $escape($row['code']) ?></td><td><?= status_badge('启用', 'ACTIVE') ?></td><td class="col-actions"><div class="table-actions"><a class="button-secondary" href="<?= $escape($url(['shop' => $row['id'], 'q' => $search])) ?>">查看</a></div></td></tr><?php endforeach ?>
    </tbody></table>
    <?php
        $paginationTotal = $total;
        $paginationPage = $page;
        $paginationSize = $size;
        $paginationSizes = [10, 20, 50];
        $paginationQuery = ['q' => $search, 'panel' => 1];
        $paginationUrl = $url;
        require dirname(__DIR__, 3) . '/fizzpay/view/partial/ops-pagination.php';
    ?></section>
<?php endif ?>
