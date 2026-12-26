// Restore only the originating link and scroll position. Never store the till count.
(() => {
    'use strict';
    const context = document.querySelector('meta[name="studio-context"]')?.content;
    const rows = document.querySelector('#finance-day-rows ul');
    if (!context || !rows) return;
    const key = 'finance-day:' + context;
    rows.addEventListener('click', event => {
        const link = event.target.closest('.finance-day-ref a');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        try {
            sessionStorage.setItem(key, JSON.stringify({href: link.href, top: rows.scrollTop}));
        } catch {}
    });
    window.addEventListener('pageshow', () => {
        try {
            const saved = JSON.parse(sessionStorage.getItem(key));
            if (!saved) return;
            sessionStorage.removeItem(key);
            if (location.hash || new URLSearchParams(location.search).has('ledger_ref')) return;
            const link = [...rows.querySelectorAll('.finance-day-ref a')].find(node => node.href === saved.href);
            if (link && document.activeElement === document.body) {
                rows.scrollTop = saved.top;
                link.focus({preventScroll: true});
                link.scrollIntoView({block: 'nearest'});
            }
        } catch {}
    });
})();

// Local arithmetic only. Opening and counted cash never leave this page.
(() => {
    'use strict';
    const panel = document.querySelector('.finance-day [data-day-count]');
    if (!panel) return;
    const opening = panel.querySelector('#day-opening');
    const counted = panel.querySelector('#day-counted');
    const confirmed = panel.querySelector('#day-confirm');
    const expected = panel.querySelector('#day-expected');
    const difference = panel.querySelector('#day-difference');
    const movement = BigInt(panel.dataset.dayCount);

    function read(input) {
        const value = input.value.trim()
            .replace(/[٠-٩۰-۹]/g, digit => String(digit.charCodeAt(0) & 15))
            .replace('٫', '.');
        const match = /^(\d{1,13})(?:\.(\d{1,2}))?$/.exec(value);
        const invalid = value !== '' && !match;
        input.setAttribute('aria-invalid', String(invalid));
        panel.querySelector('#' + input.id + '-error').hidden = !invalid;
        return match ? BigInt(match[1]) * 100n + BigInt((match[2] || '').padEnd(2, '0')) : null;
    }

    function money(cents) {
        const absolute = cents < 0n ? -cents : cents;
        return (cents < 0n ? '-' : '') + (absolute / 100n).toLocaleString('en-US')
            + '.' + String(absolute % 100n).padStart(2, '0') + ' ' + panel.dataset.unit;
    }

    function update() {
        const start = read(opening);
        const end = read(counted);
        confirmed.disabled = start === null;
        const balance = start !== null && confirmed.checked ? start + movement : null;
        expected.textContent = balance === null ? panel.dataset.verify : money(balance);
        difference.textContent = balance === null || end === null ? panel.dataset.pending : money(end - balance);
    }

    opening.addEventListener('input', () => {
        confirmed.checked = false;
        update();
    });
    counted.addEventListener('input', update);
    confirmed.addEventListener('change', update);
    update();
    panel.hidden = false;
})();
