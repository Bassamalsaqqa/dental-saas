/* One server-defined set of actions. Opening a row makes no request. */
(() => {
    'use strict';
    const source = document.getElementById('platform-requests-config');
    if (!source) return;
    const rows = JSON.parse(source.textContent);
    const review = document.getElementById('platform-request-review');
    const confirm = document.getElementById('platform-request-confirm');
    const queue = document.getElementById('platform-request-queue');
    const queueTrigger = document.querySelector('[data-queue-request]');
    const reason = document.getElementById('request-reason');
    const confirmation = confirm.querySelector('[data-confirm-request]');
    const forms = [...review.querySelectorAll('[data-request-action]')];
    const outcome = review.querySelector('[data-request-outcome]');
    const drafts = new Map();
    const selected = review.dataset.selected;
    if (reason.value) drafts.set(selected, reason.value);
    let current, opener, pending, approved, submitting;

    function describe(panel, row) {
        panel.querySelector('[data-request-clinic]').textContent = row.clinic;
        panel.querySelector('[data-request-number]').textContent = '#' + row.id;
        for (const node of panel.querySelectorAll('[data-fact]')) {
            const text = row[node.dataset.fact];
            node.textContent = text || '';
            const field = node.closest('dd');
            if (field) field.parentElement.hidden = !text;
        }
    }

    function show(id, link, initial = false) {
        const row = rows[id];
        if (!row || review.open || submitting) return;
        current = id;
        opener = link || document.getElementById('requests-heading');
        describe(review, row);
        const blocked = review.querySelector('[data-request-blocked]');
        blocked.hidden = !row.unavailable;
        blocked.textContent = row.unavailable;
        for (const form of forms) {
            const action = row.actions?.[form.dataset.requestAction];
            form.hidden = !action;
            form.querySelector('button').disabled = !action;
            if (action) form.action = action;
            else form.removeAttribute('action');
        }
        review.querySelector('[name=expected_requested_plan_id]').value = row.planId;
        review.querySelector('[name=expected_requested_duration]').value = row.duration || '';
        reason.value = drafts.get(id) || '';
        outcome.hidden = !initial;
        if (initial) {
            const saved = document.querySelector('main > .studio-flash');
            if (saved) outcome.append(saved);
        }
        review.showModal();
        review.scrollTop = 0;
        if (initial && outcome.childElementCount) {
            outcome.tabIndex = -1;
            outcome.focus();
        } else review.querySelector('h2').focus({preventScroll:true});
    }

    document.querySelector('.platform-request-table')?.addEventListener('click', event => {
        const row = event.target.closest('[data-request-row]');
        if (!row || event.defaultPrevented || event.button || event.shiftKey || event.ctrlKey || event.altKey || event.metaKey
            || event.target.closest('button,input,select,textarea,summary') || String(getSelection()).length) return;
        const link = row.querySelector('[data-review-request]');
        event.preventDefault();
        show(link.dataset.reviewRequest, link);
    });
    review.addEventListener('close', () => {
        drafts.set(current, reason.value);
        if (selected === current) history.replaceState(history.state, '', review.dataset.list);
        opener.focus();
    });
    function openQueue() {
        queue.showModal();
        const trouble = queue.querySelector('[role=alert]');
        if (trouble) trouble.focus();
        else queue.querySelector('input:not([type=hidden]),select:not([hidden])')?.focus();
    }
    queueTrigger?.addEventListener('click', openQueue);
    queue?.addEventListener('close', () => queueTrigger.focus());

    function lock(event, panel, button) {
        if (submitting) {
            event.preventDefault();
            return;
        }
        submitting = true;
        panel.setAttribute('aria-busy','true');
        button.textContent = confirmation.dataset.progress;
        panel.querySelectorAll('button').forEach(control => control.disabled = true);
    }
    for (const dialog of [queue,review,confirm].filter(Boolean)) {
        for (const type of ['cancel','studio:request-close']) {
            dialog.addEventListener(type, event => {
                if (submitting) event.preventDefault();
            });
        }
    }
    queue?.querySelector('form').addEventListener('submit', event => {
        if (!event.defaultPrevented) lock(event, queue, event.submitter || queue.querySelector('button[type=submit]'));
    });
    for (const form of forms) {
        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (!form.hidden && approved === form) {
                lock(event, confirm, confirmation);
                return;
            }
            event.preventDefault();
            if (submitting || form.hidden || confirm.open) return;
            pending = form;
            const button = form.querySelector('button');
            describe(confirm, rows[current]);
            confirm.querySelector('h2').textContent = button.textContent;
            confirm.querySelector('#request-confirm-help').textContent = form.dataset.help;
            const note = confirm.querySelector('[data-decision-reason]');
            note.hidden = form.dataset.requestAction !== 'reject';
            note.textContent = note.hidden ? '' : reason.value;
            confirmation.textContent = button.textContent;
            confirmation.className = button.className;
            confirm.showModal();
        });
    }
    confirm.addEventListener('close', () => {
        pending?.querySelector('button').focus();
        pending = null;
    });
    confirmation.addEventListener('click', () => {
        if (!pending || submitting) return;
        approved = pending;
        pending.requestSubmit();
        approved = null;
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted && submitting) location.reload();
    });
    if (queue?.hasAttribute('data-reopen')) openQueue();
    else if (rows[selected]) show(selected, document.querySelector('[data-review-request="' + selected + '"]'), true);
})();
