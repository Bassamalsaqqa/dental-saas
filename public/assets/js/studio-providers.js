// Directory presentation only. Studio Money owns reads, retries and dialog actions.
(() => {
    'use strict';
    const root = document.querySelector('.provider-directory');
    if (!root) return;
    const rows = root.querySelector('#money-rows');
    const table = rows.closest('table');
    const search = root.querySelector('#money-search');
    const feedback = root.querySelector('.money-ledger-panel > .money-feedback');
    const empty = root.querySelector('.provider-empty');
    const clear = empty.querySelector('button');
    const drawer = root.querySelector('#money-record-drawer');
    const stockOnly = root.dataset.directoryScope === 'supplier';

    // Keep the explanation and recovery control outside the horizontally scrolling grid.
    root.querySelector('.money-pagination').before(empty);
    function showResults() {
        const noRows = !!rows.querySelector('tr:only-child > td[colspan]')
            && !!root.querySelector('[data-money-range]').textContent;
        const blank = feedback.hidden && noRows;
        if (!blank && document.activeElement === clear) search.focus();
        empty.hidden = !blank;
        table.hidden = noRows || (!feedback.hidden && !rows.firstElementChild);
        if (!blank) return;
        const type = root.querySelector('[data-money-type][aria-pressed="true"]')?.dataset.moneyType
            ?? root.dataset.directoryScope;
        const message = type === 'supplier' ? empty.dataset.supplier
            : type === 'clinical_provider' ? empty.dataset.shares : empty.dataset.all;
        clear.hidden = !search.value.trim();
        empty.querySelector('p').textContent = clear.hidden ? message : empty.dataset.noMatch;
    }
    const observer = new MutationObserver(showResults);
    observer.observe(rows, {childList: true});
    observer.observe(feedback, {attributes: true, attributeFilter: ['hidden']});
    showResults();
    clear.addEventListener('click', () => {
        search.value = '';
        search.focus();
        search.dispatchEvent(new Event('input', {bubbles: true}));
    });

    if (stockOnly) {
        const heading = table.tHead.rows[0].cells[4];
        (heading.querySelector('.grid-heading span') || heading).textContent = root.dataset.statusLabel;
    }
    // A tap anywhere on a row should return to its name, even if search still had focus.
    rows.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey ||
            event.shiftKey || event.altKey || event.target.closest('.grid-cell-reader') || String(getSelection()).trim()) return;
        event.target.closest('tr[data-review-key]')?.querySelector('.money-review')?.focus({preventScroll: true});
    }, true);

    const facts = drawer.querySelector('.money-record-facts');
    const back = document.createElement('button');
    back.type = 'button';
    back.className = 'button secondary provider-back';
    back.textContent = root.dataset.backLabel;
    back.addEventListener('click', () => drawer.querySelector('[data-close]').click());
    drawer.querySelector('.money-record-body').append(back);
    new MutationObserver(() => {
        if (!drawer.open) return;
        drawer.scrollTop = 0;
        // The shared drawer lists contact, activity, amount due and date in this order.
        const [contact, , due, date] = facts.children;
        contact.querySelector('dd').dir = 'auto';
        due.hidden = stockOnly;
        due.querySelector('dd').dir = 'auto';
        date.querySelector('dt').textContent = root.dataset.activityLabel;
        date.querySelector('dd').dir = 'ltr';
    }).observe(drawer, {attributes: true, attributeFilter: ['open']});

    const error = root.querySelector('[data-supplier-error]');
    if (error) {
        new MutationObserver(() => {
            if (!error.hidden && error.closest('dialog').open) error.focus();
        }).observe(error, {attributes: true, attributeFilter: ['hidden']});
    }
})();
