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

    document.querySelectorAll('[data-auth-pills]').forEach(function (group) {
        const prefix = group.getAttribute('data-auth-field-prefix') || 'login';
        const form = group.closest('form') || document.querySelector('.auth-form');
        group.querySelectorAll('[data-auth-mode]').forEach(function (pill) {
            pill.addEventListener('click', function () {
                const mode = pill.getAttribute('data-auth-mode') || '';
                group.querySelectorAll('.auth-mode-pill').forEach(function (p) {
                    p.classList.toggle('active', p === pill);
                });
                document.querySelectorAll('[data-auth-panel^="' + prefix + '-"]').forEach(function (panel) {
                    const panelMode = panel.getAttribute('data-auth-panel').slice(prefix.length + 1);
                    panel.hidden = panelMode !== mode;
                    panel.querySelectorAll('input, select, textarea').forEach(function (field) {
                        if (field.type === 'hidden') {
                            return;
                        }
                        field.required = panelMode === mode && field.getAttribute('data-always-required') === 'true';
                    });
                });
                if (prefix === 'login' && form) {
                    const hidden = form.querySelector('input[name="login_mode"]');
                    if (hidden) {
                        hidden.value = mode;
                    }
                }
                if (prefix === 'reg' && form) {
                    const hidden = form.querySelector('input[name="reg_mode"]');
                    if (hidden) {
                        hidden.value = mode;
                    }
                    ['reg-email', 'reg-phone'].forEach(function (id) {
                        const panel = document.querySelector('[data-auth-panel="' + id + '"]');
                        if (!panel) {
                            return;
                        }
                        const isActive = (id === 'reg-email' && mode === 'email') || (id === 'reg-phone' && mode === 'phone');
                        panel.hidden = !isActive;
                        panel.querySelectorAll('input').forEach(function (field) {
                            field.required = isActive;
                        });
                    });
                }
                const activePanel = document.querySelector('[data-auth-panel="' + prefix + '-' + mode + '"]');
                if (activePanel) {
                    activePanel.querySelectorAll('input:not([type="hidden"])').forEach(function (field) {
                        if (mode === 'account' || mode === 'email' || mode === 'phone') {
                            field.required = true;
                        }
                    });
                }
            });
        });
    });
})();