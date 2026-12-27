/* Accessible presentation decisions; never sends requests or changes business records. */
(() => {
    'use strict';
    const dialog = document.getElementById('studio-action-dialog');
    if (!dialog) return;
    const form = dialog.querySelector('form');
    const title = dialog.querySelector('h2');
    const message = document.getElementById('action-dialog-message');
    const reasonWrap = dialog.querySelector('.action-dialog-reason');
    const reason = document.getElementById('action-dialog-reason');
    const reasonLabel = reasonWrap.querySelector('label');
    const confirm = dialog.querySelector('[data-action-dialog-confirm]');
    const cancel = dialog.querySelector('[data-action-dialog-cancel]');
    const defaultCancelLabel = cancel.textContent;
    let settle = null, trigger = null;

    // Suggestions fill the editable reason. Keep any detail the operator has already typed.
    function reasonField(field) {
        const group = document.createElement('div');
        group.className = 'reason-choices';
        field.before(group);
        let choices = [], requiredMessage = '';
        const validate = () => {
            group.hidden = !choices.length || (!!field.value.trim() && !choices.includes(field.value));
            field.setCustomValidity(requiredMessage && !/[^\s\p{C}]/u.test(field.value) ? requiredMessage : '');
        };
        field.addEventListener('input', validate);
        field.form.addEventListener('reset', () => queueMicrotask(validate));
        return (options, message) => {
            choices = options;
            requiredMessage = message;
            field.required = !!message;
            group.replaceChildren();
            for (const label of choices) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'button secondary';
                button.textContent = label;
                button.addEventListener('click', () => {
                    field.value = label;
                    field.dispatchEvent(new Event('input', {bubbles:true}));
                    field.focus();
                });
                group.append(button);
            }
            validate();
        };
    }
    const setReason = reasonField(reason);
    for (const field of document.querySelectorAll('textarea[data-reason-choices],input[data-reason-choices]')) {
        reasonField(field)(JSON.parse(field.dataset.reasonChoices), field.dataset.requiredMessage);
    }

    function request(options) {
        if (dialog.open) return Promise.resolve(null);
        if (settle) return new Promise(resolve => dialog.addEventListener('close', () => resolve(request(options)), {once:true}));
        trigger = document.activeElement;
        title.textContent = options.title || dialog.dataset[options.notice ? 'noticeTitle' : 'reviewTitle'];
        dialog.querySelector('#action-dialog-context').textContent = options.subject || dialog.dataset.context;
        message.textContent = String(options.message ?? '');
        reason.value = '';
        reason.disabled = !options.reasonLabel;
        reasonWrap.hidden = reason.disabled;
        reasonLabel.textContent = options.reasonLabel || '';
        setReason(options.reasonChoices || [], reason.disabled ? '' : options.requiredMessage);
        if (options.reasonLimit) reason.maxLength = options.reasonLimit;
        else reason.removeAttribute('maxlength');
        cancel.hidden = !!options.notice;
        cancel.textContent = options.cancelLabel || defaultCancelLabel;
        confirm.textContent = options.confirmLabel || dialog.dataset[options.notice ? 'understood' : 'continue'];
        dialog.dataset.tone = options.destructive ? 'danger' : 'review';
        dialog.returnValue = 'cancel';
        return new Promise(resolve => {
            settle = resolve;
            dialog.showModal();
            requestAnimationFrame(() => {
                if (!reason.disabled) reason.focus();
                else if (!options.notice) cancel.focus();
                else confirm.focus();
            });
        });
    }
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (form.reportValidity()) dialog.close('confirm');
    });
    dialog.querySelector('[data-action-dialog-close]').addEventListener('click', () => dialog.close('cancel'));
    cancel.addEventListener('click', () => dialog.close('cancel'));
    dialog.addEventListener('close', () => {
        const resolve = settle;
        settle = null;
        resolve?.(dialog.returnValue === 'confirm' ? {value:reason.value} : null);
        const target = trigger;
        trigger = null;
        requestAnimationFrame(() => target?.isConnected && target.focus());
    });
    window.StudioDialogs = {
        confirm: async (message, options = {}) => !!(await request({...options, message})),
        reason: async (message, label, options = {}) => {
            const result = await request({...options, message, reasonLabel:label});
            return result ? result.value : null;
        },
        notice: (message, options = {}) => request({...options, message, notice:true}),
        submitConfirm: event => {
            event.preventDefault();
            const button = event.currentTarget, form = button.closest('form');
            if (!form || button.disabled) return false;
            request({message:button.dataset.confirmMessage, title:button.textContent.trim(), destructive:true}).then(result => {
                if (result && button.isConnected && !button.disabled) form.requestSubmit(button);
            });
            return false;
        }
    };
})();
