/* Platform forms submit only their own section, after any required review. */
(() => {
    'use strict';
    const ui = JSON.parse(document.getElementById('settings-ui').textContent);
    const dialog = document.getElementById('settings-confirm');
    const proceed = dialog.querySelector('[data-settings-proceed]');
    const feedback = document.getElementById('settings-feedback');
    const forms = [...document.querySelectorAll('form[data-settings-form]')];
    let pending = null, leaving = false, accepted = null;

    function showEditor() {
        const editor = document.getElementById(location.hash.slice(1));
        if (!editor?.matches('details.platform-disclosure')) return;
        editor.open = true;
        editor.querySelector('summary').focus();
        editor.scrollIntoView({block:'start'});
    }
    window.addEventListener('hashchange', showEditor);
    const error = document.querySelector('[data-settings-error]');
    if (error) {
        error.querySelectorAll('a[href^="#setting-"], a[href^="#email-"]').forEach(link => {
            document.getElementById(link.hash.slice(1))?.setAttribute('aria-invalid', 'true');
        });
        error.focus();
    } else window.addEventListener('pageshow', event => { if (!event.persisted) showEditor(); });

    const policies = [...document.querySelectorAll('[name=retention_mode]')];
    function setRetention() {
        const selected = policies.find(radio => radio.checked)?.value;
        if (!selected) return;
        for (const [id, value] of [['retention-last-n', 'keep_last_n'], ['retention-days', 'keep_x_days']]) {
            const container = document.getElementById(id);
            container.hidden = selected !== value && !container.querySelector('[aria-invalid="true"]');
            container.querySelector('input').required = !container.hidden;
        }
    }
    policies.forEach(radio => radio.addEventListener('change', setRetention));
    setRetention();

    function review(title, message, rows, label, action) {
        if (dialog.open) return;
        pending = action;
        dialog.querySelector('h2').textContent = title;
        dialog.querySelector('[data-settings-message]').textContent = message;
        const list = dialog.querySelector('dl');
        list.replaceChildren();
        for (const [key, value] of rows) {
            const term = document.createElement('dt');
            const entry = document.createElement('dd');
            term.textContent = key;
            entry.textContent = value;
            list.append(term, entry);
        }
        list.hidden = !rows.length;
        proceed.textContent = label;
        dialog.showModal();
    }
    dialog.querySelector('[data-settings-cancel]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => { if (!dialog.open) pending = null; });
    proceed.addEventListener('click', () => {
        if (!dialog.open) return;
        const action = pending;
        pending = null;
        dialog.close();
        action?.();
    });

    // Use native defaults for comparison. Never put credentials in a snapshot or a confirmation.
    const modified = field => {
        if (!field.name || ['hidden', 'submit', 'button'].includes(field.type)) return false;
        if (['checkbox', 'radio'].includes(field.type)) return field.checked !== field.defaultChecked;
        if (field.options) {
            const selected = [...field.options].findLastIndex(option => option.defaultSelected);
            return field.selectedIndex !== Math.max(0, selected);
        }
        if (field.validity?.badInput) return true;
        // A rejected number or time can render empty even with a nonempty value attribute.
        if (['number', 'time', 'email', 'url'].includes(field.type) && field.value !== field.defaultValue) {
            const initial = document.createElement('input');
            initial.type = field.type;
            initial.value = field.defaultValue;
            return field.value !== initial.value;
        }
        return field.value !== field.defaultValue;
    };
    const edited = form => [...form.elements].some(modified);
    const dirty = except => forms.some(form => form !== except
        && (form.hasAttribute('data-recovered') || edited(form)));

    // Only the server's rotated language link carries the rejected section. It
    // cannot carry newer edits, a second section or a replacement credential.
    const recovered = forms.find(form => form.hasAttribute('data-recovered'));
    const language = document.querySelector('a.language-switch[data-retry-language]');
    const retryHref = language && new URL(language.href).searchParams.get('result') ? language.href : null;
    const canContinue = () => recovered && language && language.href === retryHref
        && !edited(recovered) && !dirty(recovered);
    let continuation = null;
    document.querySelectorAll('.settings-navigation a, .platform-settings-content a, .page-title-row a, a.language-switch').forEach(link => {
        if (link.closest('[data-settings-error]') && link.getAttribute('href')?.startsWith('#')) return;
        link.addEventListener('click', event => {
            if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
                || event.button !== 0 || (link.target && link.target !== '_self') || !dirty()) return;
            if (link === language && canContinue()) {
                continuation = event;
                return;
            }
            event.preventDefault();
            link.focus();
            review(ui.discard, '', [], ui.leave, () => {
                leaving = true;
                location.assign(link.href);
            });
        });
    });
    window.addEventListener('beforeunload', event => {
        const click = continuation;
        continuation = null;
        if (click && !click.defaultPrevented && canContinue()) return;
        if (!leaving && dirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    window.addEventListener('pageshow', () => { leaving = false; continuation = null; });
    for (const form of forms) {
        if (form.hasAttribute('data-recovered')) {
            form.addEventListener('keydown', event => {
                if (event.key === 'Enter' && !event.isComposing && event.target.matches('input')) event.preventDefault();
            });
        }
        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (leaving) {
                event.preventDefault();
                return;
            }
            const button = event.submitter;
            const other = dirty(form);
            const recovered = form.hasAttribute('data-recovered');
            const choices = form.dataset.defaults ? [...form.querySelectorAll('select')] : [];
            const defaults = choices.filter(field => recovered || modified(field));
            const sensitive = form.hasAttribute('data-sensitive-settings') || defaults.length > 0;
            if (accepted !== form && (sensitive || other)) {
                event.preventDefault();
                const rows = [];
                for (const field of defaults) {
                    const label = field.labels[0].textContent.trim();
                    const saved = [...field.options].find(option => option.defaultSelected);
                    if (!recovered && saved) rows.push([label + ' · ' + form.dataset.current, saved.textContent.trim()]);
                    rows.push([label + ' · ' + form.dataset.proposed, field.selectedOptions[0].textContent.trim()]);
                }
                if (form.dataset.credential) {
                    rows.push([form.dataset.credential, ui.secret]);
                }
                for (const input of form.querySelectorAll('[data-review-on]')) {
                    const label = input.closest('label').querySelector('strong').textContent.trim();
                    rows.push([label, input.checked ? input.dataset.reviewOn : input.dataset.reviewOff]);
                }
                const title = form.dataset.credential ? ui.replace : (sensitive ? ui.review : ui.discard);
                const message = [defaults.length && form.dataset.defaults,
                    defaults.length && recovered && form.dataset.draftNote, other && ui.other].filter(Boolean).join(' ');
                const reviewed = choices.map(field => field.selectedIndex);
                review(title, message, rows, other ? ui.otherSave : ui.confirm, () => {
                    if (choices.some((field, index) => field.selectedIndex !== reviewed[index])) {
                        form.requestSubmit(button || undefined);
                        return;
                    }
                    accepted = form;
                    try { form.requestSubmit(button || undefined); }
                    finally { accepted = null; }
                });
                return;
            }
            queueMicrotask(() => {
                if (event.defaultPrevented) return;
                leaving = true;
            });
        });
    }

    function notice(message) {
        feedback.hidden = false;
        feedback.textContent = message;
        feedback.focus();
    }
    async function prune(button, url) {
        button.disabled = true;
        feedback.hidden = true;
        try {
            const header = document.querySelector('meta[name=csrf-header]').content;
            const token = document.querySelector('meta[name=csrf-token]').content;
            const response = await fetch(url, {
                method:'POST', credentials:'same-origin', redirect:'error',
                headers:{'Content-Type':'application/json', 'X-Requested-With':'XMLHttpRequest', [header]:token},
                body:JSON.stringify({})
            });
            const data = await response.json();
            notice(response.ok && data.success ? data.message : ui.failed);
        } catch {
            notice(ui.failed);
        } finally {
            button.disabled = false;
        }
    }
    for (const button of document.querySelectorAll('[data-settings-prune]')) {
        button.addEventListener('click', () => {
            if (dirty()) return notice(ui.saveFirst);
            const exports = button.dataset.settingsPrune === 'exports';
            review(button.textContent, exports ? ui.pruneExports : ui.pruneAudits, [], ui.confirm,
                () => prune(button, exports ? ui.exportsUrl : ui.auditsUrl));
        });
    }
})();
