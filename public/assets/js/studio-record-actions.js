/* One confirmed action, on the record and route the server rendered. */
(() => {
    'use strict';

    // Each record page renders all applicable commands for the same record.
    const commands = document.querySelectorAll('[data-record-command]');
    function requireReview(message, destination) {
        for (const command of commands) {
            const alert = command.querySelector('[data-command-error]');
            alert.textContent = message;
            alert.hidden = false;
            const submit = command.querySelector('[type="submit"]');
            const review = command.querySelector('[data-command-review]');
            submit.disabled = true;
            submit.hidden = true;
            if (destination) {
                review.dataset.destination = destination;
                review.textContent = command.dataset.backLabel;
            }
            review.hidden = false;
        }
    }
    for (const form of commands) {
        const dialog = form.closest('dialog');
        const submit = form.querySelector('[type="submit"]');
        const error = form.querySelector('[data-command-error]');
        const progress = form.querySelector('[data-command-pending]');
        const method = form.dataset.recordCommand;
        const revision = form.dataset.revision;
        const target = new URL(form.action, location.href);
        const back = form.dataset.return ? new URL(form.dataset.return, location.href) : null;
        if (!/^[0-9a-f]{64}$/.test(revision) || !['POST', 'DELETE'].includes(method) || target.origin !== location.origin ||
            (back && back.origin !== location.origin)) continue;

        const busy = window.StudioCommand.pending(dialog, progress);
        submit.disabled = false;
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (!dialog.open || submit.disabled) return;
            submit.disabled = true;
            error.hidden = true;
            busy(true);

            let message = form.dataset.unknown;
            let destination = '';
            try {
                // Treatment endpoints use header-only JSON. Other controllers read the native form.
                const headers = {'X-Record-Revision': revision};
                const body = form.hasAttribute('data-header-only') ? undefined : new FormData(form);
                if (!body) headers['Content-Type'] = 'application/json';
                const {response, result} = await window.StudioCommand.send(target, method, body, headers);
                if (response.ok && result?.success === true) {
                    if (method === 'DELETE' && back) location.replace(back.href);
                    else location.reload();
                    return;
                }
                const denial = window.StudioAccessMessage(dialog, response.status, result);
                if (denial) {
                    message = denial;
                } else if (result?.success === false && result.unconfirmed !== true && response.status < 500) {
                    message = typeof result.message === 'string' && result.message || form.dataset.failed;
                    const unavailable = result.unavailable === true || response.status === 404;
                    submit.disabled = unavailable || result.requires_review === true || response.status === 409;
                    if (unavailable && back) destination = back.href;
                } else if (result?.unconfirmed && typeof result.message === 'string' && result.message) {
                    message = result.message;
                }
            } catch {
                // Missing acknowledgement: keep this command locked until a fresh read.
            }
            busy(false);
            if (submit.disabled) requireReview(message, destination);
            else {
                error.textContent = message;
                error.hidden = false;
            }
            error.focus();
        });
    }
})();
