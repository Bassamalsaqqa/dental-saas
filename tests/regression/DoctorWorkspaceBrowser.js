// Evaluate on the Visits tab of an editable synthetic doctor. No writes.
(async () => {
    if (location.hostname !== '127.0.0.1' || !/^\/users\/\d+$/.test(location.pathname)) throw Error('Synthetic profile required');
    const nav = document.querySelector('.doctor-tabs');
    const link = key => nav.querySelector('[data-section="' + key + '"]');
    const wait = async key => {
        for (let i = 0; i < 100; i++) {
            if (link(key).hasAttribute('aria-current') && document.activeElement === link(key)) return;
            await new Promise(resolve => setTimeout(resolve, 30));
        }
        throw Error('Missing section or focus ' + key);
    };
    const visits = link('appointments');
    if (!visits?.hasAttribute('aria-current')) throw Error('Start at Visits');
    const requests = () => performance.getEntriesByType('resource').filter(entry =>
        entry.initiatorType === 'fetch' && new URL(entry.name).pathname === location.pathname).length;
    const start = requests();
    link('profile').click();
    link('profile').click();
    await wait('profile');
    const name = document.getElementById('doctor-first_name');
    const original = name.value;
    try {
        name.value = 'Synthetic draft';
        visits.click();
        await wait('appointments');
        history.back();
        await wait('profile');
        if (name.value !== 'Synthetic draft' || !name.isConnected || name.closest('[hidden]')) throw Error('Lost draft');
        history.forward();
        await wait('appointments');
        if (requests() - start > 1 || !nav.isConnected) throw Error('Duplicate navigation');
        return {width: innerWidth, locale: document.documentElement.lang, requests: requests() - start};
    } finally {
        name.value = original;
    }
})();
