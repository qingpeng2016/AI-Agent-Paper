function teamLooksLikeRoute(open) {
  return !open || /^https?:/i.test(open) || open.charAt(0) === '#' || open.includes('/') || open.includes('.html');
}
document.addEventListener('click', event => {
  const button = event.target.closest('button');
  if (!button) return;
  if (button.dataset.confirm && !confirm(button.dataset.confirm)) {
    event.preventDefault();
    event.stopImmediatePropagation();
    return;
  }
  if (button.dataset.open && !teamLooksLikeRoute(button.dataset.open)) {
    const dialog = document.getElementById(button.dataset.open);
    if (dialog && dialog.localName === 'dialog') {
      if (button.dataset.memberAccount !== undefined) {
        const account = dialog.querySelector('[data-member-account]');
        const password = dialog.querySelector('[data-member-password]');
        if (account) account.value = button.dataset.memberAccount;
        if (password) password.value = button.dataset.memberPassword || '';
        const recover = dialog.querySelector('[data-member-recover]');
        const recoverUser = dialog.querySelector('[data-member-user-id]');
        const showRecover = button.dataset.memberRecover === '1';
        if (recover) {
          recover.hidden = !showRecover;
          if (recoverUser) recoverUser.value = showRecover ? button.dataset.memberUserId || '' : '';
        }
      }
      dialog.showModal();
      event.preventDefault();
      event.stopImmediatePropagation();
    }
  }
  if (button.hasAttribute('data-close')) {
    const closeDlg = button.closest('dialog');
    if (closeDlg) closeDlg.close();
  }
  if (event.defaultPrevented) return;
  const secret = button.dataset.mfaCopy;
  if (secret && navigator.clipboard) {
    event.preventDefault();
    const label = button.dataset.copyLabel || '复制密钥';
    navigator.clipboard.writeText(secret).then(() => {
      button.textContent = '已复制';
      window.setTimeout(() => { button.textContent = label; }, 2000);
    }).catch(() => {});
  }
}, true);
for (const dialog of document.querySelectorAll('dialog')) {
  const count = dialog.querySelector('.count');
  if (count) {
    const update = () => {
      count.textContent = '已选 ' + dialog.querySelectorAll(':checked').length + ' / ' + dialog.querySelectorAll('[type=checkbox]').length;
    };
    update();
    dialog.addEventListener('change', update);
  }
  if (dialog.hasAttribute('data-reopen')) dialog.showModal();
}
document.addEventListener('close', (event) => {
  if (!event.target || event.target.id !== 'withdraw-verify-dialog') return;
  if (typeof window.fizzpayStripWithdrawVerifyFromRoute === 'function') {
    window.fizzpayStripWithdrawVerifyFromRoute();
    return;
  }
  const strip = (urlObj) => {
    if (!urlObj.searchParams.has('quote') && urlObj.searchParams.get('verify') !== '1') return false;
    urlObj.searchParams.delete('quote');
    urlObj.searchParams.delete('verify');
    return true;
  };
  try {
    if (location.hash.length > 1) {
      const hashed = new URL(location.hash.replace(/^#/, ''), location.origin);
      if (strip(hashed)) {
        history.replaceState(null, '', location.pathname + location.search + '#' + hashed.pathname + hashed.search + hashed.hash);
      }
    }
    if (location.search) {
      const here = new URL(location.href);
      if (strip(here)) history.replaceState(null, '', here.pathname + here.search + here.hash);
    }
    if (window.top && window.top !== window) {
      const th = window.top.location.hash;
      if (th.length > 1) {
        const tu = new URL(th.replace(/^#/, ''), location.origin);
        if (strip(tu)) {
          window.top.history.replaceState(null, '', window.top.location.pathname + window.top.location.search + '#' + tu.pathname + tu.search + tu.hash);
        }
      }
    }
  } catch {
  }
}, true);
(function () {
  const syncPanelRoute = () => {
    const here = new URL(location.href);
    if (here.searchParams.get('panel') !== '1') return;
    let topWin;
    try {
      topWin = window.top;
      if (topWin === window) return;
      if (topWin.location.origin !== here.origin) return;
    } catch {
      return;
    }
    const hash = topWin.location.hash;
    if (!hash || hash.length < 2) return;
    let route;
    try {
      route = new URL(hash.slice(1), here.origin);
    } catch {
      return;
    }
    if (route.pathname !== here.pathname) return;
    const next = new URL(route);
    here.searchParams.forEach((value, key) => {
      if (key === 'panel') return;
      next.searchParams.set(key, value);
    });
    for (const key of [...next.searchParams.keys()]) {
      if (key === 'spm') continue;
      if (!here.searchParams.has(key)) next.searchParams.delete(key);
    }
    next.hash = here.hash || route.hash;
    const rebuilt = '#' + next.pathname + next.search + next.hash;
    if (rebuilt !== hash) {
      topWin.history.replaceState(null, '', topWin.location.pathname + topWin.location.search + rebuilt);
    }
  };
  syncPanelRoute();
  window.addEventListener('hashchange', syncPanelRoute);
})();

(function () {
  let pendingApprove = null;
  let pendingReject = null;

  function submitReview(form, decision, note) {
    if (!form) return;
    const hidden = form.querySelector('input[name="review_note"]');
    if (hidden) hidden.value = note || '';
    form.querySelectorAll('input[data-ops-review-decision]').forEach((el) => el.remove());
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'decision';
    input.value = decision;
    input.setAttribute('data-ops-review-decision', '1');
    form.appendChild(input);
    if (typeof form.requestSubmit === 'function') form.requestSubmit();
    else form.submit();
  }

  function ensureDialog(id, html) {
    let dialog = document.getElementById(id);
    if (dialog) return dialog;
    dialog = document.createElement('dialog');
    dialog.id = id;
    dialog.className = 'dialog-wide';
    dialog.innerHTML = html;
    document.body.appendChild(dialog);
    return dialog;
  }

  function approveDialog() {
    const dialog = ensureDialog(
      'ops-review-approve-dialog',
      '<div class="section-heading"><h2 style="margin:0">确认通过</h2>'
        + '<button type="button" class="button-secondary" data-close aria-label="关闭">×</button></div>'
        + '<p class="muted" style="margin:12px 0 0">确认通过该条审核？</p>'
        + '<div class="dialog-actions" style="margin-top:16px">'
        + '<button type="button" class="button-secondary" data-close>取消</button>'
        + '<button type="button" id="ops-review-approve-confirm">确认通过</button></div>',
    );
    const confirm = dialog.querySelector('#ops-review-approve-confirm');
    if (confirm && confirm.dataset.bound !== '1') {
      confirm.dataset.bound = '1';
      confirm.addEventListener('click', () => {
        const form = pendingApprove;
        pendingApprove = null;
        if (typeof dialog.close === 'function') dialog.close();
        submitReview(form, 'approve', '');
      });
    }
    return dialog;
  }

  function rejectDialog() {
    const dialog = ensureDialog(
      'ops-review-reject-dialog',
      '<div class="section-heading"><h2 style="margin:0">驳回原因</h2>'
        + '<button type="button" class="button-secondary" data-close aria-label="关闭">×</button></div>'
        + '<label style="display:flex;flex-direction:column;gap:6px;margin:12px 0 0">请填写驳回原因'
        + '<textarea id="ops-review-reject-note" maxlength="255" rows="3" required style="width:100%;resize:vertical"></textarea></label>'
        + '<div class="dialog-actions" style="margin-top:16px">'
        + '<button type="button" class="button-secondary" data-close>取消</button>'
        + '<button type="button" id="ops-review-reject-confirm">确认驳回</button></div>',
    );
    const confirm = dialog.querySelector('#ops-review-reject-confirm');
    if (confirm && confirm.dataset.bound !== '1') {
      confirm.dataset.bound = '1';
      confirm.addEventListener('click', () => {
        const noteEl = document.getElementById('ops-review-reject-note');
        const text = (noteEl && noteEl.value ? noteEl.value : '').trim();
        if (!text) {
          if (noteEl) noteEl.focus();
          return;
        }
        const form = pendingReject;
        pendingReject = null;
        if (typeof dialog.close === 'function') dialog.close();
        submitReview(form, 'reject', text);
      });
    }
    return dialog;
  }

  document.addEventListener('click', (event) => {
    const approveBtn = event.target.closest && event.target.closest('[data-ops-review-approve]');
    if (approveBtn) {
      event.preventDefault();
      event.stopImmediatePropagation();
      pendingApprove = approveBtn.closest('form');
      const dialog = approveDialog();
      if (dialog && typeof dialog.showModal === 'function') dialog.showModal();
      return;
    }
    const rejectBtn = event.target.closest && event.target.closest('[data-ops-review-reject]');
    if (rejectBtn) {
      event.preventDefault();
      event.stopImmediatePropagation();
      pendingReject = rejectBtn.closest('form');
      const dialog = rejectDialog();
      const noteEl = document.getElementById('ops-review-reject-note');
      if (noteEl) noteEl.value = '';
      if (dialog && typeof dialog.showModal === 'function') dialog.showModal();
      if (noteEl) noteEl.focus();
    }
  }, true);
})();

(function () {
  let pendingDisputeForm = null;

  function submitDisputeForm(form) {
    if (!form) return;
    if (typeof window.fizzpaySubmitPanelForm === 'function' && window.fizzpaySubmitPanelForm(form)) {
      return;
    }
    if (typeof form.requestSubmit === 'function') form.requestSubmit();
    else form.submit();
  }

  function bindDisputeConfirmOk(dialog) {
    const ok = dialog.querySelector('#dispute-confirm-ok');
    if (!ok || ok.dataset.bound === '1') return;
    ok.dataset.bound = '1';
    ok.addEventListener('click', () => {
      const form = pendingDisputeForm;
      pendingDisputeForm = null;
      submitDisputeForm(form);
      if (typeof dialog.close === 'function') dialog.close();
    });
  }

  function disputeConfirmDialog() {
    let dialog = document.getElementById('dispute-confirm-dialog');
    if (!dialog) {
      dialog = document.createElement('dialog');
      dialog.id = 'dispute-confirm-dialog';
      dialog.setAttribute('aria-labelledby', 'dispute-confirm-title');
      dialog.innerHTML =
        '<div class="section-heading"><h2 id="dispute-confirm-title" style="margin:0">请确认</h2>'
        + '<button type="button" class="button-secondary" data-close aria-label="关闭">×</button></div>'
        + '<p id="dispute-confirm-message" class="muted" style="margin:12px 0 0"></p>'
        + '<div class="dialog-actions"><button type="button" class="button-secondary" data-close>取消</button>'
        + '<button type="button" id="dispute-confirm-ok">确认</button></div>';
      document.body.appendChild(dialog);
    }
    bindDisputeConfirmOk(dialog);
    return dialog;
  }

  function openDisputeEditDialog(btn) {
    const editDialog = document.getElementById('dispute-edit-dialog');
    if (!editDialog) return;
    const idInput = editDialog.querySelector('[data-dispute-edit-id]');
    const freezeInput = editDialog.querySelector('[data-dispute-edit-freeze]');
    const deductInput = editDialog.querySelector('[data-dispute-edit-deduct]');
    const keepWrap = editDialog.querySelector('[data-dispute-edit-keep-wrap]');
    if (idInput) idInput.value = btn.getAttribute('data-id') || '';
    if (freezeInput) freezeInput.value = btn.getAttribute('data-freeze') || '';
    if (deductInput) deductInput.value = btn.getAttribute('data-deduct') || '';
    if (keepWrap) {
      keepWrap.innerHTML = '';
      let urls = [];
      try {
        urls = JSON.parse(btn.getAttribute('data-images') || '[]');
      } catch {
        urls = [];
      }
      if (urls.length) {
        const title = document.createElement('p');
        title.className = 'muted';
        title.style.margin = '0 0 8px';
        title.textContent = '保留已有证据（取消勾选将从本条争议中移除）';
        keepWrap.appendChild(title);
        const list = document.createElement('div');
        list.className = 'dispute-evidence-list';
        urls.forEach((url) => {
          const label = document.createElement('label');
          label.style.display = 'inline-flex';
          label.style.alignItems = 'center';
          label.style.gap = '6px';
          const cb = document.createElement('input');
          cb.type = 'checkbox';
          cb.name = 'evidence_keep[]';
          cb.value = url;
          cb.checked = true;
          const img = document.createElement('img');
          img.src = url;
          img.alt = '证据';
          img.width = 56;
          img.height = 56;
          label.appendChild(cb);
          label.appendChild(img);
          list.appendChild(label);
        });
        keepWrap.appendChild(list);
      }
    }
    if (typeof editDialog.showModal === 'function') editDialog.showModal();
  }

  document.addEventListener('click', (event) => {
    const editBtn = event.target.closest && event.target.closest('[data-dispute-edit-open]');
    if (editBtn) {
      event.preventDefault();
      event.stopImmediatePropagation();
      openDisputeEditDialog(editBtn);
      return;
    }
    const confirmBtn = event.target.closest && event.target.closest('[data-dispute-confirm-trigger]');
    if (confirmBtn) {
      event.preventDefault();
      event.stopImmediatePropagation();
      pendingDisputeForm = confirmBtn.closest('form');
      const dialog = disputeConfirmDialog();
      const msgEl = dialog.querySelector('#dispute-confirm-message');
      const msg = confirmBtn.getAttribute('data-confirm-message') || confirmBtn.dataset.confirmMessage || '';
      if (msgEl) msgEl.textContent = msg;
      if (typeof dialog.showModal === 'function') dialog.showModal();
    }
  }, true);

  const existingConfirm = document.getElementById('dispute-confirm-dialog');
  if (existingConfirm) bindDisputeConfirmOk(existingConfirm);
})();
