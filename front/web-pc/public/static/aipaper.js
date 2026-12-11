(function () {
    function fillDialogForm(dialog, payloadJson) {
        if (!payloadJson || !dialog) {
            return;
        }
        let data;
        try {
            data = JSON.parse(payloadJson);
        } catch (err) {
            return;
        }
        const form = dialog.querySelector('form');
        if (!form) {
            return;
        }
        form.querySelectorAll('input[type="checkbox"][name$="[]"]').forEach(function (box) {
            box.checked = false;
        });
        Object.keys(data).forEach(function (key) {
            const value = data[key];
            if (Array.isArray(value)) {
                value.forEach(function (item) {
                    const boxes = form.querySelectorAll('input[type="checkbox"][name="' + key + '[]"][value="' + item + '"]');
                    boxes.forEach(function (box) {
                        box.checked = true;
                    });
                });
                return;
            }
            const fields = form.querySelectorAll('[name="' + key + '"]');
            fields.forEach(function (field) {
                if (field.type === 'checkbox' || field.type === 'radio') {
                    field.checked = String(field.value) === String(value);
                    return;
                }
                field.value = value == null ? '' : String(value);
            });
        });
        const titleEl = dialog.querySelector('[data-ap-dialog-title]');
        if (titleEl && data._dialogTitle) {
            titleEl.textContent = data._dialogTitle;
        }
    }

    document.addEventListener('click', function (event) {
        const openBtn = event.target.closest('[data-open]');
        if (openBtn) {
            if (openBtn.disabled) {
                return;
            }
            const targetId = openBtn.getAttribute('data-open') || '';
            const target = document.getElementById(targetId);
            if (target && target.localName === 'dialog') {
                event.preventDefault();
                const payload = openBtn.getAttribute('data-ap-payload');
                if (payload) {
                    fillDialogForm(target, payload);
                }
                target.showModal();
            }
            return;
        }
        const closeBtn = event.target.closest('[data-close]');
        if (!closeBtn) {
            return;
        }
        const host = closeBtn.closest('dialog');
        if (host && host.id !== 'ap-confirm-dialog') {
            host.close();
        }
    });

    document.querySelectorAll('dialog[data-reopen]').forEach(function (dialog) {
        dialog.showModal();
    });

    document.querySelectorAll('[data-flash-dismiss]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const box = btn.closest('.flash');
            if (box) {
                box.remove();
            }
        });
    });

    const dlg = document.getElementById('ap-confirm-dialog');
    if (!dlg) {
        return;
    }
    const titleEl = dlg.querySelector('#ap-confirm-title');
    const bodyEl = dlg.querySelector('#ap-confirm-body');
    const okBtn = dlg.querySelector('[data-ap-confirm-ok]');
    let pendingHref = '';
    let pendingForm = null;
    let pendingSubmitter = null;

    function openDialog(title, body) {
        if (titleEl) {
            titleEl.textContent = title;
        }
        if (bodyEl) {
            bodyEl.textContent = body;
        }
        pendingHref = '';
        pendingForm = null;
        pendingSubmitter = null;
        dlg.showModal();
    }

    dlg.querySelectorAll('[data-close]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            dlg.close();
        });
    });

    okBtn.addEventListener('click', function () {
        dlg.close();
        if (pendingHref) {
            window.location.href = pendingHref;
            return;
        }
        if (pendingForm) {
            if (pendingSubmitter && typeof pendingForm.requestSubmit === 'function') {
                pendingForm.requestSubmit(pendingSubmitter);
            } else {
                pendingForm.submit();
            }
        }
    });

    document.addEventListener('click', function (event) {
        const trigger = event.target.closest('[data-confirm]');
        if (!trigger) {
            return;
        }
        event.preventDefault();
        const title = trigger.getAttribute('data-confirm-title') || '请确认';
        const body = trigger.getAttribute('data-confirm-body') || '确定继续？';
        const href = trigger.getAttribute('data-confirm-href') || trigger.getAttribute('href') || '';
        const formId = trigger.getAttribute('data-confirm-form');
        openDialog(title, body);
        if (formId) {
            pendingForm = document.getElementById(formId);
            pendingSubmitter = trigger.type === 'submit' ? trigger : null;
            return;
        }
        pendingHref = href;
    });

    document.addEventListener('submit', function (event) {
        const submitter = event.submitter;
        if (!submitter || !submitter.hasAttribute('data-confirm')) {
            return;
        }
        event.preventDefault();
        const title = submitter.getAttribute('data-confirm-title') || '请确认';
        const body = submitter.getAttribute('data-confirm-body') || '确定继续？';
        openDialog(title, body);
        pendingForm = event.target;
        pendingSubmitter = submitter;
    });
})();