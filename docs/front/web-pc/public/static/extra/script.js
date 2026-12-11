// +----------------------------------------------------------------------
// | Static Plugin for ThinkAdmin
// +----------------------------------------------------------------------
// | 官方网站: https://thinkadmin.top
// +----------------------------------------------------------------------
// | 版权所有 2014~2023 Anyon <zoujingli@qq.com>
// +----------------------------------------------------------------------
// | 开源协议 ( https://mit-license.org )
// | 免责声明 ( https://thinkadmin.top/disclaimer )
// +----------------------------------------------------------------------
// | gitee 代码仓库：https://gitee.com/zoujingli/think-plugs-static
// | github 代码仓库：https://github.com/zoujingli/think-plugs-static
// +----------------------------------------------------------------------
// | 自定义后台扩展脚本，需要在加载 admin.js 后载入
// | 使用 composer require zoujingli/think-plugs-static 时不会更新此文件
// +----------------------------------------------------------------------

/*! 商户账户概览：前端切换币种（须在 DOMReady 前可用，供 AJAX 注入页内联 onclick 调用） */
window.fizzpayOverviewPickBalance = function (shell, code) {
    if (!shell || !code) return;
    shell.querySelectorAll('[data-overview-balance-panel]').forEach(function (panel) {
        panel.hidden = panel.getAttribute('data-overview-balance-panel') !== code;
    });
    shell.querySelectorAll('[data-overview-balance-tab]').forEach(function (tab) {
        tab.setAttribute('aria-selected', tab.getAttribute('data-overview-balance-tab') === code ? 'true' : 'false');
    });
};
window.fizzpayOverviewPickConvert = function (shell, code) {
    if (!shell || !code) return;
    shell.querySelectorAll('[data-overview-convert-panel]').forEach(function (panel) {
        panel.hidden = panel.getAttribute('data-overview-convert-panel') !== code;
    });
};

function fizzpayDataOpenLooksLikeRoute(open) {
    return !open || /^https?:/i.test(open) || open.charAt(0) === '#' || open.indexOf('/') >= 0 || open.indexOf('.html') >= 0;
}

function fizzpayDialogIdFromHash(hash) {
    var raw = String(hash || '').replace(/^#/, '').split('?')[0];
    if (!raw) return '';
    var last = raw.split('/').pop().replace(/\.html$/i, '');
    var candidates = last && last !== raw ? [last, raw] : [raw];
    for (var i = 0; i < candidates.length; i++) {
        var dialog = document.getElementById(candidates[i]);
        if (dialog && dialog.localName === 'dialog') return candidates[i];
    }
    return '';
}

/*! 抢在 ThinkAdmin data-open 之前：页内 <dialog id> 勿走 $.form.href */
document.addEventListener('click', function (event) {
    var body = document.body;
    if (!body.classList.contains('fizzpay-merchant-console') && !body.classList.contains('fizzpay-operations-console')) return;
    var trigger = event.target.closest('[data-fizzpay-dialog], [data-open]');
    if (!trigger) return;
    var openId = trigger.getAttribute('data-fizzpay-dialog') || trigger.dataset.open || '';
    if (!trigger.hasAttribute('data-fizzpay-dialog') && fizzpayDataOpenLooksLikeRoute(openId)) return;
    if (!fizzpayOpenDialogFromTrigger(trigger, openId)) return;
    event.preventDefault();
    event.stopImmediatePropagation();
}, true);

function fizzpayOpenDialogFromTrigger(trigger, openId) {
    var dialog = document.getElementById(openId);
    if (!dialog || dialog.localName !== 'dialog') return false;
    if (trigger.dataset.memberAccount !== undefined) {
        var account = dialog.querySelector('[data-member-account]');
        var password = dialog.querySelector('[data-member-password]');
        if (account) account.value = trigger.dataset.memberAccount;
        if (password) password.value = trigger.dataset.memberPassword || '';
        var recover = dialog.querySelector('[data-member-recover]');
        var recoverUser = dialog.querySelector('[data-member-user-id]');
        var showRecover = trigger.dataset.memberRecover === '1';
        if (recover) {
            recover.hidden = !showRecover;
            if (recoverUser) recoverUser.value = showRecover ? trigger.dataset.memberUserId || '' : '';
        }
    }
    if (typeof dialog.showModal === 'function') dialog.showModal();
    if (openId === 'withdraw-quote-dialog') fizzpayRefreshWithdrawFx();
    return true;
}

window.fizzpayStripWithdrawVerifyFromRoute = function fizzpayStripWithdrawVerifyFromRoute() {
    function stripParams(urlObj) {
        if (!urlObj.searchParams.has('quote') && urlObj.searchParams.get('verify') !== '1') return false;
        urlObj.searchParams.delete('quote');
        urlObj.searchParams.delete('verify');
        return true;
    }
    try {
        if (location.hash && location.hash.length > 1) {
            var hashed = new URL(location.hash.replace(/^#/, ''), location.origin);
            if (stripParams(hashed)) {
                var next = '#' + hashed.pathname + hashed.search + hashed.hash;
                history.replaceState(null, '', location.pathname + location.search + next);
                try { sessionStorage.setItem('fizzpay_last_route_hash', next); } catch (err) {}
            }
        }
        if (location.search) {
            var here = new URL(location.href);
            if (stripParams(here)) {
                history.replaceState(null, '', here.pathname + here.search + here.hash);
            }
        }
        if (window.top && window.top !== window) {
            var topWin = window.top;
            var th = topWin.location.hash;
            if (th && th.length > 1) {
                var tu = new URL(th.replace(/^#/, ''), location.origin);
                if (stripParams(tu)) {
                    var rebuilt = '#' + tu.pathname + tu.search + tu.hash;
                    topWin.history.replaceState(null, '', topWin.location.pathname + topWin.location.search + rebuilt);
                    try { topWin.sessionStorage.setItem('fizzpay_last_route_hash', rebuilt); } catch (err) {}
                }
            }
        }
    } catch (err) {}
}

function fizzpayBindPageDialogs(root) {
    var scope = root && root.querySelectorAll ? root : document;
    scope.querySelectorAll('dialog[data-reopen]').forEach(function (dialog) {
        if (typeof dialog.showModal === 'function') dialog.showModal();
        if (dialog.id === 'withdraw-quote-dialog') fizzpayRefreshWithdrawFx();
    });
}

document.addEventListener('close', function (event) {
    var dialog = event.target;
    if (!dialog || dialog.id !== 'withdraw-verify-dialog') return;
    fizzpayStripWithdrawVerifyFromRoute();
}, true);

var fizzpayWithdrawFxSeq = 0;
function fizzpayRefreshWithdrawFx() {
    var form = document.querySelector('#withdraw-quote-dialog [data-withdraw-quote-form]');
    if (!form) return;
    var sell = form.querySelector('[name="sell_currency"]');
    var buy = form.querySelector('[name="buy_currency"]');
    var rateEl = document.getElementById('withdraw-quote-rate-text');
    var netEl = document.getElementById('withdraw-quote-net-text');
    if (!sell || !buy) return;
    var action = form.getAttribute('action') || '';
    var requestUrl;
    try {
        var u = new URL(action, location.origin);
        u.searchParams.set('preview', 'fx');
        u.searchParams.set('sell', sell.value);
        u.searchParams.set('buy', buy.value);
        requestUrl = u.toString();
    } catch (err) {
        return;
    }
    var seq = ++fizzpayWithdrawFxSeq;
    var apply = function (data) {
        if (seq !== fizzpayWithdrawFxSeq) return;
        if (data && data.error) {
            if (rateEl) rateEl.textContent = '—';
            if (netEl) netEl.textContent = data.error;
            return;
        }
        if (rateEl) rateEl.textContent = (data && data.rate_label) || '—';
        if (netEl) netEl.textContent = (data && data.net_label) || '—';
    };
    var fail = function () {
        if (seq !== fizzpayWithdrawFxSeq) return;
        if (rateEl) rateEl.textContent = '—';
        if (netEl) netEl.textContent = '暂无该币对的有效汇率';
    };
    fetch(requestUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (res) { return res.json(); })
        .then(apply)
        .catch(fail);
}

var _fizzpayOpsRejectPendingForm = null;
var _fizzpayOpsApprovePendingForm = null;

function fizzpayOpsReviewSubmitForm(form, decision, note) {
    if (!form) return;
    var hidden = form.querySelector('input[name="review_note"]');
    if (hidden) hidden.value = note || '';
    form.querySelectorAll('input[data-ops-review-decision]').forEach(function (el) { el.remove(); });
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'decision';
    input.value = decision;
    input.setAttribute('data-ops-review-decision', '1');
    form.appendChild(input);
    if (typeof form.requestSubmit === 'function') form.requestSubmit();
    else form.submit();
}

function fizzpayEnsureOpsRejectDialog() {
    var dialog = document.getElementById('ops-review-reject-dialog');
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.id = 'ops-review-reject-dialog';
    dialog.className = 'dialog-wide';
    dialog.setAttribute('aria-labelledby', 'ops-review-reject-title');
    dialog.innerHTML =
        '<div class="section-heading"><h2 id="ops-review-reject-title" style="margin:0">驳回原因</h2>'
        + '<button type="button" class="button-secondary" data-close aria-label="关闭">×</button></div>'
        + '<label style="display:flex;flex-direction:column;gap:6px;margin:12px 0 0">请填写驳回原因'
        + '<textarea id="ops-review-reject-note" name="review_note" maxlength="255" rows="3" required'
        + ' style="width:100%;resize:vertical"></textarea></label>'
        + '<div class="dialog-actions" style="margin-top:16px">'
        + '<button type="button" class="button-secondary" data-close>取消</button>'
        + '<button type="button" id="ops-review-reject-confirm">确认驳回</button></div>';
    document.body.appendChild(dialog);
    dialog.querySelector('#ops-review-reject-confirm').addEventListener('click', function () {
        var noteEl = document.getElementById('ops-review-reject-note');
        var form = _fizzpayOpsRejectPendingForm;
        if (!noteEl || !form) return;
        var text = (noteEl.value || '').trim();
        if (!text) {
            noteEl.focus();
            return;
        }
        if (typeof dialog.close === 'function') dialog.close();
        fizzpayOpsReviewSubmitForm(form, 'reject', text);
        _fizzpayOpsRejectPendingForm = null;
    });
    return dialog;
}

function fizzpayEnsureOpsApproveDialog() {
    var dialog = document.getElementById('ops-review-approve-dialog');
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.id = 'ops-review-approve-dialog';
    dialog.className = 'dialog-wide';
    dialog.setAttribute('aria-labelledby', 'ops-review-approve-title');
    dialog.innerHTML =
        '<div class="section-heading"><h2 id="ops-review-approve-title" style="margin:0">确认通过</h2>'
        + '<button type="button" class="button-secondary" data-close aria-label="关闭">×</button></div>'
        + '<p class="muted" style="margin:12px 0 0">确认通过该条审核？</p>'
        + '<div class="dialog-actions" style="margin-top:16px">'
        + '<button type="button" class="button-secondary" data-close>取消</button>'
        + '<button type="button" id="ops-review-approve-confirm">确认通过</button></div>';
    document.body.appendChild(dialog);
    dialog.querySelector('#ops-review-approve-confirm').addEventListener('click', function () {
        var form = _fizzpayOpsApprovePendingForm;
        if (!form) return;
        if (typeof dialog.close === 'function') dialog.close();
        fizzpayOpsReviewSubmitForm(form, 'approve', '');
        _fizzpayOpsApprovePendingForm = null;
    });
    return dialog;
}

function fizzpayBindOpsReviewActions() {}

document.addEventListener('click', function (event) {
    var approveBtn = event.target.closest && event.target.closest('[data-ops-review-approve]');
    var rejectBtn = event.target.closest && event.target.closest('[data-ops-review-reject]');
    if (!approveBtn && !rejectBtn) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    if (approveBtn) {
        _fizzpayOpsApprovePendingForm = approveBtn.closest('form');
        var approveDialog = fizzpayEnsureOpsApproveDialog();
        if (approveDialog && typeof approveDialog.showModal === 'function') approveDialog.showModal();
        return;
    }
    _fizzpayOpsRejectPendingForm = rejectBtn.closest('form');
    var rejectDialog = fizzpayEnsureOpsRejectDialog();
    var noteEl = document.getElementById('ops-review-reject-note');
    if (noteEl) noteEl.value = '';
    if (rejectDialog && typeof rejectDialog.showModal === 'function') rejectDialog.showModal();
    if (noteEl) noteEl.focus();
}, true);

/*! 提现账号「查看」：叠层打开详情，列表弹窗保持不关（须在捕获阶段抢在 Hash 导航前） */
async function fizzpayOpenBankAccountView(link) {
    var href = link && link.getAttribute('href');
    if (!href) return;
    var list = document.getElementById('bank-account-dialog');
    if (list && typeof list.showModal === 'function') list.showModal();
    try {
        var response = await fetch(href, { credentials: 'same-origin', headers: { Accept: 'text/html' } });
        if (!response.ok) return;
        var html = await response.text();
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var fresh = doc.getElementById('bank-account-view-dialog');
        if (!fresh) return;
        document.getElementById('bank-account-view-dialog')?.remove();
        fresh.removeAttribute('data-reopen');
        document.body.appendChild(fresh);
        var view = document.getElementById('bank-account-view-dialog');
        if (view && typeof view.showModal === 'function') view.showModal();
        if (list && typeof list.showModal === 'function') list.showModal();
    } catch (err) {
        if (typeof window.jQuery !== 'undefined' && jQuery.menu && typeof jQuery.menu.href === 'function') {
            jQuery.menu.href(href.charAt(0) === '#' ? href : '#' + href);
        } else {
            location.href = href;
        }
    }
}

document.addEventListener('change', function (event) {
    var dialog = event.target && event.target.closest && event.target.closest('#withdraw-quote-dialog');
    if (!dialog) return;
    var field = event.target;
    if (field && field.matches && field.matches('select[name="account"]')) {
        var opt = field.selectedOptions && field.selectedOptions[0];
        var cur = opt && opt.getAttribute('data-currency');
        var buy = dialog.querySelector('select[name="buy_currency"]');
        if (cur && buy) buy.value = cur;
    }
    if (field && field.matches && field.matches('select[name="account"], select[name="sell_currency"], select[name="buy_currency"]')) {
        fizzpayRefreshWithdrawFx();
    }
}, true);

document.addEventListener('click', function (event) {
    var body = document.body;
    if (!body.classList.contains('fizzpay-merchant-console') && !body.classList.contains('fizzpay-operations-console')) return;
    var link = event.target.closest && event.target.closest('a[data-bank-view-open]');
    if (!link || !link.closest('#bank-account-dialog')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    fizzpayOpenBankAccountView(link);
}, true);

$(function () {
    window.$body = $('body');

    /*! 初始化异步加载的内容扩展动作 */
    // $body.on('reInit', function (evt, $dom) {
    //     console.log('Event.reInit', $dom);
    // });

    /*! 追加 require 配置参数
    /*! 加载的文件不能与主配置重复 */
    // require.config({
    //     paths: {
    //         'vue': ['plugs/vue/vue.min'],
    //     },
    //     shim: {
    //         'vue': ['json']
    //     },
    // });
    // // 基于 Require 加载测试
    // require(['vue', 'md5'], function (vue, md5) {
    //     console.log(vue)
    //     console.log(md5.hash('content'))
    // });

    /*! 其他 javascript 脚本代码 */

    // 显示表格图片
    window.showTableImage = function (image, circle, size, title) {
        if (typeof image !== 'string' || image.length < 5) {
            return '<span class="color-desc">-</span>' + (title ? laytpl('<span class="margin-left-5">{{d.title}}</span>').render({title: title}) : '');
        }
        return laytpl('<div class="headimg {{d.class}} headimg-{{d.size}}" data-tips-image data-tips-hover data-lazy-src="{{d.image}}" style="{{d.style}}"></div>').render({
            size: size || 'ss', class: circle ? 'shadow-inset' : 'headimg-no', image: image, style: 'background-image:url(' + image + ');margin-right:0'
        }) + (title ? laytpl('<span class="margin-left-5">{{d.title}}</span>').render({title: title}) : '');
    };

    /*! 回测详情页局部自动刷新（SPA 注入内容，内联脚本不执行，故在此常驻处理） */
    var _bfTimer = null;
    var _bfSeq = 0; // 请求代次：页面切换/停止刷新时自增，使已发出的 $.get 回调失效

    /*! 体育市场盘口方向切换：事件委托保证 SPA 注入、自动刷新替换 DOM 后仍然可用。 */
    var _sportsBookDir = 'yes';
    function _sportsApplyBookDir() {
        var $root = $('.sports-detail, .sports-placement-detail').first();
        if (!$root.length) return;
        $root.find('.dir-btn').each(function () {
            var $btn = $(this), active = $btn.attr('data-dir') === _sportsBookDir;
            $btn.toggleClass('active', active).toggleClass('layui-btn-primary', !active);
        });
        $root.find('.book-dir').each(function () {
            $(this).toggle($(this).attr('data-dir') === _sportsBookDir);
        });
    }
    $(document).off('click.sportsBook').on('click.sportsBook', '.sports-detail .dir-btn, .sports-placement-detail .dir-btn', function () {
        _sportsBookDir = $(this).attr('data-dir') || 'yes';
        _sportsApplyBookDir();
    });

    /*! 体育市场库存与微观参数编辑。 */
    var _sportsParamSaving = false;
    $(document).off('click.sportsParamEdit').on('click.sportsParamEdit', '.sports-detail .edit-param-btn', function () {
        var $btn = $(this);
        var $cell = $btn.closest('td');
        var field = $btn.attr('data-field');
        var label = $btn.attr('data-label') || field;
        var current = $.trim($cell.find('.param-value').first().text());
        var isDistribution = field === 'micro_position_distribution' || /^\s*\[/.test(current);
        layui.use(['layer'], function () {
            var layer = layui.layer;
            layer.prompt({
                title: '编辑 ' + label,
                value: current,
                formType: isDistribution ? 2 : 0,
                area: isDistribution ? ['420px', '240px'] : ['320px', '180px']
            }, function (value, index) {
                value = $.trim(value);
                if (isDistribution) {
                    var distribution;
                    try {
                        distribution = JSON.parse(value);
                    } catch (e) {
                        layer.msg('请输入合法 JSON 数组，例如 [0.5,0.3,0.2]', {icon: 2});
                        return;
                    }
                    if (!Array.isArray(distribution) || distribution.length === 0 || distribution.some(function (item) {
                        return typeof item !== 'number' || !isFinite(item) || item < 0;
                    })) {
                        layer.msg('仓位分布必须是非空的非负数值数组', {icon: 2});
                        return;
                    }
                    value = JSON.stringify(distribution);
                } else if (value === '' || isNaN(value)) {
                    layer.msg('请输入数值', {icon: 2});
                    return;
                }
                if (_sportsParamSaving) {
                    layer.msg('正在保存，请稍候…', {icon: 0});
                    return;
                }
                _sportsParamSaving = true;
                $.ajax({
                    url: '/backtest/sports_market/saveparam.html',
                    type: 'POST',
                    dataType: 'json',
                    data: {id: $btn.attr('data-id'), field: field, value: value},
                    success: function (res) {
                        _sportsParamSaving = false;
                        if (res && parseInt(res.code, 10) === 1) {
                            layer.close(index);
                            $cell.find('.param-value').first().text(value);
                            layer.msg(res.info || '已更新，下一轮铺单生效', {icon: 1});
                        } else {
                            layer.msg((res && res.info) || '更新失败', {icon: 2});
                        }
                    },
                    error: function (xhr) {
                        _sportsParamSaving = false;
                        layer.msg('请求失败（HTTP ' + xhr.status + '）', {icon: 2});
                    }
                });
            });
        });
    });

    /*! 体育市场铺单历史保存开关。 */
    var _sportsHistorySaving = false;
    $(document).off('click.sportsHistorySetting').on('click.sportsHistorySetting', '.sports-detail .history-setting-btn', function () {
        var $btn = $(this);
        var enabled = parseInt($btn.attr('data-enabled'), 10) === 1 ? 1 : 0;
        layui.use(['layer'], function () {
            var layer = layui.layer;
            var save = function () {
                if (_sportsHistorySaving) {
                    layer.msg('正在保存，请稍候…', {icon: 0});
                    return;
                }
                _sportsHistorySaving = true;
                $btn.prop('disabled', true).addClass('layui-btn-disabled');
                $.ajax({
                    url: '/backtest/sports_market/savehistorysetting.html',
                    type: 'POST',
                    dataType: 'json',
                    data: {id: $btn.attr('data-id'), enabled: enabled},
                    success: function (res) {
                        if (res && parseInt(res.code, 10) === 1) {
                            var $setting = $('.sports-detail .history-setting').first();
                            var $currentBtn = $setting.find('.history-setting-btn');
                            $setting.find('.history-setting-state').text(enabled ? '已开启' : '已关闭');
                            $currentBtn.attr('data-enabled', enabled ? '0' : '1')
                                .text(enabled ? '停止保存' : '开启保存')
                                .toggleClass('layui-btn-danger', enabled === 1)
                                .toggleClass('layui-btn-normal', enabled === 0);
                            layer.msg(res.info || '设置已更新', {icon: 1});
                        } else {
                            layer.msg((res && res.info) || '更新失败', {icon: 2});
                        }
                    },
                    error: function (xhr) {
                        layer.msg('请求失败（HTTP ' + xhr.status + '）', {icon: 2});
                    },
                    complete: function () {
                        _sportsHistorySaving = false;
                        $('.sports-detail .history-setting-btn').prop('disabled', false).removeClass('layui-btn-disabled');
                    }
                });
            };
            if (enabled === 0) {
                layer.confirm('停止后将不再生成新铺单历史，已有历史不会删除。确认停止保存？', {title: '确认操作'}, function (index) {
                    layer.close(index);
                    save();
                });
            } else {
                save();
            }
        });
    });

    function _bfStop() {
        if (_bfTimer) { clearInterval(_bfTimer); _bfTimer = null; }
        _bfSeq++; // 作废所有在途刷新请求，避免旧盘口响应晚到覆盖当前详情页
    }
    function _bfStart() {
        _bfStop();
        var $box = $('#detail-content');
        if (!$box.length) return;
        var ms = parseInt($box.attr('data-refresh-ms') || '1000', 10);
        if (!(ms >= 1000)) ms = 1000;
        var seq = _bfSeq; // 本代次刷新请求标识
        _bfTimer = setInterval(function () {
            var route = (location.hash || '').replace(/^#/, '');
            if (!route) return;
            var mySeq = seq;
            $.get(route, function (html) {
                /*! 过期响应丢弃：页面已切换（_bfStop 已使 _bfSeq 自增）或 hash 已变更，
                    说明这次返回的不是当前详情页数据（如切换详情/返回列表后旧请求晚到），
                    若继续 diff/整块替换会把当前详情页覆盖成别的盘口。 */
                if (mySeq !== _bfSeq) return;
                if (((location.hash || '').replace(/^#/, '')) !== route) return;
                try {
                    var tmp = document.createElement('div');
                    tmp.innerHTML = html;
                    var nc = tmp.querySelector('#detail-content');
                    var oc = document.getElementById('detail-content');
                    if (!nc || !oc) return;
                    var oKv = oc.querySelectorAll('.kv-grid .kv-v');
                    var nKv = nc.querySelectorAll('.kv-grid .kv-v');
                    var oTds = oc.querySelectorAll('.module-table td');
                    var nTds = nc.querySelectorAll('.module-table td');
                    var payloads = oc.querySelectorAll('[data-quick-market-payload]');
                    for (var k = 0; k < payloads.length; k++) {
                        var oldPayload = payloads[k];
                        var kind = oldPayload.getAttribute('data-quick-market-payload');
                        var newPayload = nc.querySelector('[data-quick-market-payload="' + kind + '"]');
                        if (!newPayload) continue;
                        newPayload.open = oldPayload.open;
                        var oldText = oldPayload.querySelector('pre');
                        var newText = newPayload.querySelector('pre');
                        if (oldText && newText && oldText.textContent !== newText.textContent) {
                            oldText.textContent = newText.textContent;
                        }
                    }
                    /*! 行结构变化时（如档位条数变动）退化为整块替换 */
                    if (oKv.length !== nKv.length || oTds.length !== nTds.length) {
                        oc.innerHTML = nc.innerHTML;
                    } else {
                        /*! 局部刷新：结构固定，按位置 diff，只替换变动的单元格，避免整块闪烁 */
                        for (var i = 0; i < oKv.length; i++) {
                            if (oKv[i].textContent !== nKv[i].textContent) oKv[i].innerHTML = nKv[i].innerHTML;
                        }
                        for (var j = 0; j < oTds.length; j++) {
                            if (oTds[j].textContent !== nTds[j].textContent) oTds[j].innerHTML = nTds[j].innerHTML;
                        }
                    }
                    _sportsApplyBookDir();
                    /*! 配置的计算间隔若变化，动态切换定时器频率 */
                    var nms = parseInt(nc.getAttribute('data-refresh-ms') || '1000', 10);
                    if (nms >= 1000 && nms !== ms) {
                        oc.setAttribute('data-refresh-ms', nms);
                        _bfStop(); _bfStart();
                    }
                } catch (e) {}
            });
        }, ms);
    }
    $(document).on('reInit', function () {
        _bfStop();
        if ($('#detail-content').length) {
            _bfStart();
            _sportsBookDir = 'yes';
            _sportsApplyBookDir();
            var ms = parseInt($('#detail-content').attr('data-refresh-ms') || '1000', 10);
            if (!(ms >= 1000)) ms = 1000;
            var $btn = $('#btn-auto');
            if ($btn.length) $btn.text('自动刷新：' + (ms / 1000) + 's').addClass('layui-btn-warm').removeClass('layui-btn-primary');
        }
    });
    $(document).on('click', '#btn-auto', function () {
        if (_bfTimer) {
            _bfStop();
            $(this).text('自动刷新：关').removeClass('layui-btn-warm').addClass('layui-btn-primary');
        } else {
            _bfStart();
            var ms = parseInt($('#detail-content').attr('data-refresh-ms') || '1000', 10);
            if (!(ms >= 1000)) ms = 1000;
            $(this).text('自动刷新：' + (ms / 1000) + 's').addClass('layui-btn-warm').removeClass('layui-btn-primary');
        }
    });

    /*! 列表页点击单元格复制（左键）：含 data-copy 的由框架处理，这里复制普通文本 */
    function _copyText(t) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(t).catch(function () {});
        } else {
            var ta = document.createElement('textarea');
            ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); } catch (e) {}
            document.body.removeChild(ta);
        }
    }
    $(document).on('click', '.table-block .layui-table td', function (e) {
        if ($(e.target).closest('a,button,input,select,textarea,.layui-badge').length) return;
        var td = $(this);
        if (td.find('[data-copy]').length) return; // 含 data-copy 的 json 单元格交给框架处理
        var text = (td.text() || '').trim();
        if (!text) return;
        _copyText(text);
        if (window.layer) window.layer.msg('已复制：' + (text.length > 50 ? text.slice(0, 50) + '…' : text), {time: 900});
    });

    $body.on('reInit', function (_evt, $dom) {
        var root = $dom && $dom[0] ? $dom[0] : document.querySelector('.think-page-body');
        fizzpayBindPageDialogs(root);
        fizzpayBindOpsReviewActions(root);
        if (typeof window.fizzpayDrawMerchantFlow === 'function') window.fizzpayDrawMerchantFlow(root || document);
    });
    fizzpayBindOpsReviewActions(document.querySelector('.think-page-body'));

    /*! 覆盖 ThinkAdmin data-open：同源 <dialog id> 用 showModal，勿写成 /console/xxx 路由 */
    $body.off('click', '[data-open]');
    $body.on('click', '[data-open]', function (e) {
        var open = this.dataset.open || '';
        if (!open) return;
        if (!fizzpayDataOpenLooksLikeRoute(open) && fizzpayOpenDialogFromTrigger(this, open)) {
            e.preventDefault();
            return false;
        }
        if (/^https?:/i.test(open)) {
            $.form.goto(open);
        } else {
            $.form.href(open, this);
        }
    });

    function fizzpayIsFizzpayShell() {
        return $body.hasClass('fizzpay-merchant-console') || $body.hasClass('fizzpay-operations-console');
    }
    function fizzpayRememberRouteHash() {
        var h = location.hash;
        if (h && (h.indexOf('.html') >= 0 || h.indexOf('/fizzpay/') >= 0)) {
            try { sessionStorage.setItem('fizzpay_last_route_hash', h); } catch (err) {}
        }
    }
    function fizzpayRecoverDialogHash() {
        if (!fizzpayIsFizzpayShell()) return;
        var h = location.hash;
        if (!h || h.length < 2) return;
        var id = h.slice(1).split('?')[0];
        if (!id || fizzpayDataOpenLooksLikeRoute(id)) return;
        var dialog = document.getElementById(id);
        if (!dialog || dialog.localName !== 'dialog') return;
        dialog.showModal();
        var prev = '';
        try { prev = sessionStorage.getItem('fizzpay_last_route_hash') || ''; } catch (err) {}
        history.replaceState(null, '', location.pathname + location.search + (prev && prev !== h ? prev : ''));
    }
    $(window).on('hashchange', function () {
        fizzpayRememberRouteHash();
        fizzpayRecoverDialogHash();
    });
    fizzpayRememberRouteHash();
    fizzpayRecoverDialogHash();

    function fizzpayPanelRouteFromHash() {
        var hash = location.hash || '';
        if (hash.length < 2) return null;
        try {
            return new URL(hash.replace(/^#/, ''), location.origin);
        } catch (err) {
            return null;
        }
    }
    function fizzpayResolvePanelFormAction(form) {
        var action = form.getAttribute('action') || '';
        if (action) return action;
        var route = fizzpayPanelRouteFromHash();
        if (!route || route.searchParams.get('panel') !== '1') return '';
        return route.pathname + route.search;
    }
    function fizzpayIsPanelFizzpayAction(action) {
        if (!action) return false;
        try {
            var u = new URL(action, location.origin);
            var path = u.pathname || '';
            if (u.origin !== location.origin || (path.indexOf('/fizzpay/') !== 0 && path.indexOf('/fizzpayadmin/') !== 0)) return false;
            return u.searchParams.get('panel') === '1';
        } catch (err) {
            return false;
        }
    }
    function fizzpaySyncHashFromPanelUrl(urlStr) {
        try {
            var u = new URL(urlStr, location.origin);
            var path = u.pathname || '';
            if (u.origin !== location.origin || (path.indexOf('/fizzpay/') !== 0 && path.indexOf('/fizzpayadmin/') !== 0)) return;
            var hash = '#' + u.pathname + u.search;
            history.replaceState(null, '', location.pathname + location.search + hash);
            try { sessionStorage.setItem('fizzpay_last_route_hash', hash); } catch (err) {}
        } catch (err) {}
    }
    function fizzpayApplyWithdrawQuoteHtml(html) {
        var live = document.getElementById('withdraw-quote-dialog');
        if (!live) return false;
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var fresh = doc.getElementById('withdraw-quote-dialog');
        var liveErr = live.querySelector('#withdraw-quote-error');
        var pageErr = doc.querySelector('p.error[role="alert"], p.error');
        var quoteErr = fresh ? fresh.querySelector('#withdraw-quote-error') : null;
        var errText = '';
        if (quoteErr && quoteErr.textContent.trim() && !quoteErr.hidden) errText = quoteErr.textContent.trim();
        else if (pageErr && pageErr.textContent.trim()) errText = pageErr.textContent.trim();
        if (liveErr) {
            if (errText) {
                liveErr.hidden = false;
                liveErr.textContent = errText;
            } else {
                liveErr.hidden = true;
                liveErr.textContent = '';
            }
        }
        if (typeof live.showModal === 'function' && !live.open) live.showModal();
        return true;
    }
    function fizzpayWithdrawResponseIsVerify(html, loc) {
        try {
            var next = new URL(loc || '', location.origin);
            if (next.searchParams.get('quote') && next.searchParams.get('verify') === '1') return true;
        } catch (err) {}
        return typeof html === 'string' && (html.indexOf('name="op" value="withdraw"') !== -1 || html.indexOf('确认提现') !== -1);
    }
    function fizzpayShowWithdrawVerify(html, loc) {
        var live = document.getElementById('withdraw-quote-dialog');
        if (live && live.open) live.close();
        if ($.form && typeof $.form.show === 'function') $.form.show(html);
        fizzpaySyncHashFromPanelUrl(loc);
    }
    function fizzpaySubmitWithdrawQuote(form) {
        if (!form || form.getAttribute('data-withdraw-submitting') === '1') return;
        form.setAttribute('data-withdraw-submitting', '1');
        var action = form.action || form.getAttribute('action') || '';
        var loadidx = $.msg && typeof $.msg.loading === 'function' ? $.msg.loading() : 0;
        $.ajax({
            url: action,
            type: 'POST',
            data: $(form).serializeArray(),
            success: function (res, _status, xhr) {
                if (typeof res === 'object') {
                    if ($.msg && typeof $.msg.auto === 'function') $.msg.auto(res);
                    return;
                }
                var loc = xhr && xhr.responseURL ? xhr.responseURL : action;
                if (fizzpayWithdrawResponseIsVerify(res, loc)) {
                    fizzpayShowWithdrawVerify(res, loc);
                    return;
                }
                var doc = new DOMParser().parseFromString(res, 'text/html');
                if (!doc.getElementById('withdraw-quote-dialog')) {
                    fizzpayShowWithdrawVerify(res, loc);
                    return;
                }
                fizzpayApplyWithdrawQuoteHtml(res);
            },
            error: function () {
                if ($.msg && typeof $.msg.tips === 'function') $.msg.tips('提交失败，请稍后重试');
            },
            complete: function () {
                form.removeAttribute('data-withdraw-submitting');
                if ($.msg && typeof $.msg.close === 'function') $.msg.close(loadidx);
            }
        });
    }
    function fizzpaySubmitWithdrawVerify(form) {
        if (!form || form.getAttribute('data-withdraw-submitting') === '1') return;
        form.setAttribute('data-withdraw-submitting', '1');
        var action = form.action || form.getAttribute('action') || '';
        var loadidx = $.msg && typeof $.msg.loading === 'function' ? $.msg.loading() : 0;
        $.ajax({
            url: action,
            type: 'POST',
            data: $(form).serializeArray(),
            success: function (res, _status, xhr) {
                if (typeof res === 'object') {
                    if ($.msg && typeof $.msg.auto === 'function') $.msg.auto(res);
                    return;
                }
                var loc = xhr && xhr.responseURL ? xhr.responseURL : action;
                if ($.form && typeof $.form.show === 'function') $.form.show(res);
                fizzpaySyncHashFromPanelUrl(loc);
            },
            error: function () {
                if ($.msg && typeof $.msg.tips === 'function') $.msg.tips('提交失败，请稍后重试');
            },
            complete: function () {
                form.removeAttribute('data-withdraw-submitting');
                if ($.msg && typeof $.msg.close === 'function') $.msg.close(loadidx);
            }
        });
    }
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || !form.closest) return;
        var quoteOp = form.querySelector('input[name="op"]');
        if (form.hasAttribute('data-withdraw-verify-form') || form.closest('#withdraw-verify-dialog')) {
            if (quoteOp && quoteOp.value === 'withdraw') {
                event.preventDefault();
                event.stopImmediatePropagation();
                fizzpaySubmitWithdrawVerify(form);
            }
            return;
        }
        if (!form.hasAttribute('data-withdraw-quote-form') && !form.closest('#withdraw-quote-dialog')) return;
        if (!quoteOp || quoteOp.value !== 'quote') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        fizzpaySubmitWithdrawQuote(form);
    }, true);
    document.addEventListener('click', function (event) {
        var verifyBtn = event.target.closest && event.target.closest('#withdraw-verify-dialog button[type="submit"]');
        if (verifyBtn) {
            var verifyForm = verifyBtn.form || verifyBtn.closest('form');
            if (verifyForm && verifyForm.hasAttribute('data-withdraw-verify-form')) {
                event.preventDefault();
                event.stopImmediatePropagation();
                if (typeof verifyForm.reportValidity === 'function' && !verifyForm.reportValidity()) return;
                fizzpaySubmitWithdrawVerify(verifyForm);
            }
            return;
        }
        var btn = event.target.closest && event.target.closest('#withdraw-quote-dialog button[type="submit"]');
        if (!btn) return;
        var form = btn.form || btn.closest('form');
        if (!form || !form.hasAttribute('data-withdraw-quote-form')) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (typeof form.reportValidity === 'function' && !form.reportValidity()) return;
        fizzpaySubmitWithdrawQuote(form);
    }, true);
    function fizzpaySubmitPanelForm(form) {
        if (!form || !fizzpayIsFizzpayShell()) return false;
        var target = (form.getAttribute('target') || '_self').toLowerCase();
        if (target && target !== '_self') return false;
        var action = fizzpayResolvePanelFormAction(form);
        if (!fizzpayIsPanelFizzpayAction(action)) return false;
        var $form = $(form);
        var method = ($form.attr('method') || 'get').toLowerCase();
        var data = method === 'get' ? $form.serialize() : $form.serializeArray();
        var ajaxUrl = $.menu && typeof $.menu.parseUri === 'function' ? $.menu.parseUri(action) : action;
        var loadidx = $.msg.loading();
        $.ajax({
            url: ajaxUrl,
            type: method.toUpperCase(),
            data: data,
            success: function (res, _status, xhr) {
                if (typeof res === 'object') {
                    $.msg.auto(res);
                    return;
                }
                $.form.show(res);
                fizzpaySyncHashFromPanelUrl(xhr && xhr.responseURL ? xhr.responseURL : action);
            },
            error: function () {
                $.msg.tips('提交失败，请稍后重试');
            },
            complete: function () {
                $.msg.close(loadidx);
            }
        });
        return true;
    }
    window.fizzpaySubmitPanelForm = fizzpaySubmitPanelForm;
    /*! 商户控制台：panel 表单 AJAX 提交，避免整页跳转裸 panel 页导致菜单消失 */
    $body.on('submit', '.layui-layout-admin>.layui-body>.think-page-body form', function (e) {
        if (!fizzpayIsFizzpayShell()) return;
        var form = this;
        var method = (form.getAttribute('method') || 'get').toLowerCase();
        if (method === 'post' && !form.getAttribute('action')) {
            var inferred = fizzpayResolvePanelFormAction(form);
            if (inferred) form.setAttribute('action', inferred);
        }
        if (form.hasAttribute('data-withdraw-quote-form') || form.closest('#withdraw-quote-dialog')) {
            var quoteOp = form.querySelector('input[name="op"]');
            if (quoteOp && quoteOp.value === 'quote') {
                e.preventDefault();
                fizzpaySubmitWithdrawQuote(form);
                return;
            }
        }
        var run = function () {
            if (method === 'post' && fizzpayResolvePanelFormAction(form)) {
                e.preventDefault();
                if (!fizzpaySubmitPanelForm(form)) $.msg.tips('提交失败，请刷新后重试');
                return;
            }
            if (fizzpaySubmitPanelForm(form)) e.preventDefault();
        };
        var msg = form.getAttribute('data-confirm');
        if (msg && $.base && typeof $.base.onConfirm === 'function') {
            e.preventDefault();
            $.base.onConfirm(msg, run);
            return;
        }
        if (msg && !confirm(msg)) {
            e.preventDefault();
            return;
        }
        run();
    });

    /*! 商户控制台：panel=1 内链走 Hash 局部刷新，避免整页跳出导致左侧菜单消失 */
    $body.on('click', 'a[href^="/fizzpay/"]', function (e) {
        if (!fizzpayIsFizzpayShell()) return;
        if (this.hasAttribute('data-bank-view-open') || this.hasAttribute('data-open') || this.hasAttribute('data-load') || this.hasAttribute('data-modal')) return;
        var href = this.getAttribute('href') || '';
        if (!href || href.indexOf('panel=1') < 0) return;
        if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || this.target === '_blank') return;
        e.preventDefault();
        if ($.menu && typeof $.menu.href === 'function') {
            $.menu.href(href.charAt(0) === '#' ? href : '#' + href);
        }
    });

});

/*! 须在 admin.js DOMReady/首次 hashchange 之前执行（本文件在 admin.js 之后同步加载） */
(function fizzpayPatchAdminRouting() {
    if (typeof window.jQuery === 'undefined') {
        return setTimeout(fizzpayPatchAdminRouting, 0);
    }
    var $ = window.jQuery;
    if (!$.menu || typeof $.menu.href !== 'function' || $.menu.__fizzpayPatched) return;
    $.menu.__fizzpayPatched = true;
    var origMenuHref = $.menu.href;
    $.menu.href = function (hash, node) {
        var body = document.body;
        if (body.classList.contains('fizzpay-merchant-console') || body.classList.contains('fizzpay-operations-console')) {
            var id = fizzpayDialogIdFromHash(hash);
            if (id) {
                fizzpayOpenDialogFromTrigger({ dataset: {} }, id);
                return;
            }
            var raw = String(hash || '').replace(/^#/, '').split('?')[0];
            if (raw && !fizzpayDataOpenLooksLikeRoute(raw)) {
                var prev = '';
                try { prev = sessionStorage.getItem('fizzpay_last_route_hash') || ''; } catch (err) {}
                if (location.hash && location.hash.slice(1).split('?')[0] === raw) {
                    history.replaceState(null, '', location.pathname + location.search + prev);
                }
                return;
            }
        }
        return origMenuHref.apply(this, arguments);
    };
    if ($.form && typeof $.form.href === 'function' && !$.form.__fizzpayPatched) {
        $.form.__fizzpayPatched = true;
        var origFormHref = $.form.href;
        $.form.href = function (url, elem, hash) {
            var body = document.body;
            if (body.classList.contains('fizzpay-merchant-console') || body.classList.contains('fizzpay-operations-console')) {
                var id = fizzpayDialogIdFromHash(url);
                if (id) {
                    fizzpayOpenDialogFromTrigger(elem || { dataset: {} }, id);
                    return;
                }
            }
            return origFormHref.apply(this, arguments);
        };
    }
    if ($.form && typeof $.form.load === 'function' && !$.form.__fizzpayLoadPatched) {
        $.form.__fizzpayLoadPatched = true;
        var origFormLoad = $.form.load;
        $.form.load = function (url) {
            var body = document.body;
            if (body.classList.contains('fizzpay-merchant-console') || body.classList.contains('fizzpay-operations-console')) {
                if (fizzpayDialogIdFromHash(url)) return;
            }
            return origFormLoad.apply(this, arguments);
        };
    }
})();
