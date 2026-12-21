/* Review is a separate, server-rendered step. This script never sends a message. */
(() => {
    'use strict';
    const ui = JSON.parse(document.getElementById('messaging-ui').textContent);
    const feedback = document.getElementById('messaging-feedback');
    for (const button of document.querySelectorAll('[data-copy-reference]')) {
        button.addEventListener('click', async () => {
            const text = document.getElementById(button.dataset.copyReference).textContent;
            try {
                await navigator.clipboard.writeText(text);
                feedback.textContent = ui.copied;
            } catch {
                feedback.textContent = ui.copyFailed;
            }
            button.after(feedback);
            feedback.hidden = false;
        });
    }
    function reveal() {
        const row = document.getElementById(location.hash.slice(1));
        if (!row?.matches('details.messaging-attempt')) return;
        row.open = true;
        row.querySelector('summary').focus();
        row.scrollIntoView({block:'start'});
    }
    window.addEventListener('hashchange', reveal);
    window.addEventListener('pageshow', event => {
        if (event.persisted) return;
        const error = document.querySelector('[data-console-error]');
        const result = document.getElementById('message-result');
        if (result) result.focus();
        else if (error) {
            const link = error.querySelector('a');
            const target = link && document.getElementById(link.hash.slice(1));
            if (target && !target.disabled && target.getClientRects().length) {
                // A clinic error can point to the fixed clinic or its availability notice.
                if (target.form) target.setAttribute('aria-invalid', 'true');
                target.setAttribute('aria-describedby', error.id);
                target.focus();
            } else error.focus();
        }
        else if (form?.hasAttribute('data-recovered') && form.elements.send_mode) {
            const field = form.elements.send_mode.value === 'template' ? 'template_source' : 'message';
            form.elements[field].focus();
        } else reveal();
    });

    const form = document.getElementById('messaging-test-form');
    if (!form?.elements.send_mode) return;
    // Studio allows the rotated language link only while the recovered fields are unchanged.
    // Include fresh drafts and console exits, leaving validation links within the page alone.
    for (const link of document.querySelectorAll('a.language-switch, #main a[href]:not([href^="#"])')) {
        link.setAttribute('data-form-cancel', '');
    }
    const discard = document.getElementById('form-discard-dialog');
    discard.querySelector('[data-discard-stay]').autofocus = true;

    const fields = form.elements;
    const mappings = [...form.querySelectorAll('[data-mapping]')];
    function sync() {
        const template = fields.send_mode.value === 'template';
        const source = fields.template_source.value;
        const trigger = source === 'trigger_template';
        const selected = trigger ? fields.trigger_key.value : source;
        const mapping = mappings.find(el => el.dataset.mapping === selected);
        mappings.forEach(el => { el.hidden = !template || el !== mapping; });
        const guided = template && (trigger || !fields.template_components_json.value.trim());
        const groups = {
            text: !template, template,
            explicit: template && source === 'explicit',
            trigger_template: template && trigger,
            custom: template && !trigger,
            guided,
            header: guided && (!trigger || mapping?.dataset.header === '1'),
            button: guided && (!trigger || mapping?.dataset.button === '1'),
            'button-options': guided && !trigger && !!fields.template_button_value.value.trim()
        };
        for (const group of form.querySelectorAll('[data-show]')) {
            group.hidden = !groups[group.dataset.show];
            group.querySelectorAll('input,select,textarea').forEach(control => { control.disabled = group.hidden; });
        }
        fields.message.required = !template;
        fields.trigger_key.required = groups.trigger_template;
        fields.template_name.required = groups.explicit;
    }
    form.addEventListener('change', sync);
    fields.template_components_json.addEventListener('input', sync);
    fields.template_button_value.addEventListener('input', sync);
    window.addEventListener('pageshow', sync);
    sync();
})();
