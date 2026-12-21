/* Platform search is scoped to this document. Do not share terms across operators. */
(() => {
    'use strict';
    const input = document.getElementById('platform-search');
    const results = document.getElementById('platform-search-results');
    const dialog = document.getElementById('platform-search-dialog');
    if (!input || !results || !dialog) return;
    const status = dialog.querySelector('[data-search-status]');
    let terms = [], version = 0, timer, pending, stop;

    function cancel() {
        clearTimeout(timer);
        pending?.abort();
        stop?.();
        stop = pending = null;
        version++;
        status.textContent = '';
        results.removeAttribute('aria-busy');
    }
    function forget() {
        terms = [];
        input.value = '';
        results.replaceChildren();
    }
    function element(name, text, style = '') {
        const node = document.createElement(name);
        node.textContent = text;
        node.className = style;
        return node;
    }
    function showRecent() {
        results.replaceChildren(element('p', input.dataset.start));
        if (!terms.length) return;
        results.append(element('h3', input.dataset.recentLabel, 'platform-search-recent-title'));
        for (const term of terms) {
            const button = element('button', term, 'command-result platform-search-recent');
            button.type = 'button';
            button.addEventListener('click', () => {
                input.value = term;
                search();
                input.focus();
            });
            results.append(button);
        }
    }
    function group(title, rows, render) {
        const links = document.createDocumentFragment();
        for (const row of Array.isArray(rows) ? rows : []) {
            const item = render(row);
            if (!item?.label || !item.path) continue;
            const url = new URL(item.path, input.dataset.base);
            if (url.origin !== location.origin || !url.pathname.startsWith('/controlplane/')) continue;
            const link = element('a', '', 'command-result');
            link.href = url.href;
            const text = element('span', '');
            text.append(element('strong', item.label));
            if (item.detail) text.append(element('small', item.detail, 'platform-search-detail'));
            link.append(text);
            links.append(link);
        }
        if (!links.childElementCount) return;
        if (title) results.append(element('h3', title, 'platform-search-recent-title'));
        results.append(links);
    }
    function display(rows) {
        results.replaceChildren();
        group(input.dataset.clinics, rows.clinics, row => /^[1-9]\d*$/.test(String(row.id)) && ({
            label: row.name, detail: [row.domain, '#' + row.id].filter(Boolean).join(' · '),
            path: 'controlplane/clinics/' + row.id
        }));
        group(input.dataset.users, rows.users, row => /^[1-9]\d*$/.test(String(row.id)) && ({
            label: row.name || row.email, detail: row.name && row.email, path: 'controlplane/users/' + row.id
        }));
        group(input.dataset.pages, rows.links, row => typeof row.url === 'string' && ({
            label: row.title, path: row.url.replace(/^\//, '')
        }));
        if (!results.children.length) results.append(element('p', input.dataset.empty));
    }
    async function request(query, current) {
        const controller = pending = new AbortController();
        const expiry = setTimeout(() => controller.abort(), 12000);
        stop = window.StudioLoading.begin(results, {initial:true, columns:2, rows:3});
        try {
            const url = new URL(input.dataset.url, location.origin);
            url.searchParams.set('q', query);
            const response = await fetch(url, {
                signal: controller.signal, credentials:'same-origin', cache:'no-store',
                headers:{'X-Requested-With':'XMLHttpRequest'}
            });
            if ([401,403].includes(response.status) || response.redirected) throw new Error('denied');
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (current !== version) return;
            display(data.results || {});
            terms = [query, ...terms.filter(term => term !== query)].slice(0, 5);
            status.textContent = status.dataset.ready;
        } catch (error) {
            if (current !== version) return;
            if (error.message === 'denied') forget();
            else results.replaceChildren();
            status.textContent = error.message === 'denied' ? status.dataset.denied : input.dataset.error;
        } finally {
            clearTimeout(expiry);
            if (current === version) {
                stop();
                stop = pending = null;
                results.removeAttribute('aria-busy');
            }
        }
    }
    function search() {
        cancel();
        const query = input.value.trim();
        if (query.length < 2) return showRecent();
        results.replaceChildren();
        status.textContent = status.dataset.loading;
        results.setAttribute('aria-busy', 'true');
        timer = setTimeout(request, 240, query, version);
    }
    input.addEventListener('input', search);
    dialog.addEventListener('close', () => {
        cancel();
        results.replaceChildren();
        input.value = '';
    });
    dialog.addEventListener('toggle', () => {
        if (dialog.open && input.value.trim().length < 2) showRecent();
    });
    dialog.addEventListener('keydown', event => {
        if (event.defaultPrevented || event.isComposing) return;
        const items = [...results.querySelectorAll('a,button')];
        if (!items.length) return;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const index = items.indexOf(document.activeElement);
            const direction = event.key === 'ArrowDown' ? 1 : -1;
            const next = index < 0 ? (direction > 0 ? 0 : items.length - 1)
                : (index + direction + items.length) % items.length;
            items[next].focus();
        } else if (event.key === 'Enter' && document.activeElement === input) {
            event.preventDefault();
            if (items.length === 1) items[0].click();
            else items[0].focus();
        }
    });
    window.addEventListener('pagehide', () => {
        cancel();
        forget();
    });
})();
