// Leave the GET form usable if scripts are unavailable or focus is already in the fields.
(() => {
    const visit = location.hash.match(/^#visit-([1-9]\d*)$/);
    if (visit) window.addEventListener('pageshow', async () => {
        await document.fonts.ready;
        // StudioGrid stacks table rows in its first animation frame.
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        if (location.hash !== visit[0] || document.activeElement !== document.body || document.querySelector('[autofocus]')) return;
        // Day cards occur in both the agenda and the board. Only one has a layout box.
        const links = document.querySelectorAll('main a:is(.visit-card,[data-record-link])');
        const target = Array.from(links).find(link => link.pathname.endsWith('/appointment/' + visit[1])
            && link.getClientRects().length) || document.querySelector('.visit-heading h1');
        target?.focus({preventScroll:true});
        target?.scrollIntoView({block:'center', inline:'nearest'});
    }, {once:true});

    const button = document.querySelector('.visit-desk .visit-options');
    const fields = document.getElementById('visit-filter-row');
    if (!button || !fields) return;

    function show(open) {
        fields.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
    }

    button.hidden = false;
    show(fields.contains(document.activeElement));
    button.addEventListener('click', () => show(fields.hidden));
    fields.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
        event.preventDefault();
        show(false);
        button.focus();
    });
})();
