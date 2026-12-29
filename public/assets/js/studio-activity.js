(() => {
    'use strict';

    const root = document.getElementById('activity-workspace');
    if (!root) return;
    const form = root.querySelector('#activity-filters');
    const table = root.querySelector('#activitiesTable');
    const loading = root.querySelector('#loadingState');
    const empty = root.querySelector('#emptyState');
    const error = root.querySelector('#activity-error');
    const prev = root.querySelector('#prevPage');
    const next = root.querySelector('#nextPage');
    const size = root.querySelector('#pageSize');
    const reset = form.querySelector('[type="reset"]');
    const download = document.querySelector('[data-activity-export]');
    const dialog = root.querySelector('dialog');
    const platform = root.dataset.plane === 'platform';
    const words = JSON.parse(root.dataset.words);
    const params = () => new URLSearchParams(new FormData(form));
    let applied = null;
    let request = null;
    let retryPage = 0;
    let trigger = null;

    function fromLocation() {
        const query = new URLSearchParams(location.search);
        for (const field of form.elements) {
            if (!field.name) continue;
            const value = query.get(field.name) ?? (field.name === 'user' ? query.get('user_id') : '') ?? '';
            if (field.tagName === 'SELECT' && value && !Array.from(field.options).some(o => o.value === value)) {
                // A saved filter must not broaden the read if the option list is unavailable.
                field.add(new Option(words.unknownFilter, value));
            }
            field.value = value;
        }
    }

    function updateActions() {
        const filters = params();
        const changed = applied && applied.filters !== filters.toString();
        const ready = applied && !changed && !request && error.hidden;
        reset.hidden = !Array.from(filters.values()).some(Boolean);
        root.querySelector('#activity-pending').hidden = !changed || !!request || !error.hidden;
        prev.disabled = !ready || applied.page === 0;
        next.disabled = !ready || applied.page + 1 >= applied.pages;
        if (!download) return;
        if (ready) {
            const url = new URL(download.dataset.url);
            url.search = applied.filters;
            url.searchParams.set('format', 'readable');
            download.href = url.href;
            download.removeAttribute('aria-disabled');
        } else {
            download.removeAttribute('href');
            download.setAttribute('aria-disabled', 'true');
        }
    }

    function element(name, text, dir = 'auto') {
        const node = document.createElement(name);
        node.dir = dir;
        node.textContent = text || words.notAvailable;
        return node;
    }

    function review(activity, button) {
        trigger = button;
        dialog.querySelector('h2').textContent = activity.title || words.unknownEvent;
        const [facts, technical] = dialog.querySelectorAll('dl');
        dialog.querySelector('details').open = false;
        facts.replaceChildren();
        technical.replaceChildren();
        function add(list, label, value, dir) {
            const pair = document.createElement('div');
            pair.append(element('dt', label), element('dd', value, dir));
            list.append(pair);
        }
        add(facts, words.user, activity.user_name);
        add(facts, words.time, activity.formatted_time || activity.created_at, 'ltr');
        add(facts, words.zone, activity.zone || words.zoneUnknown, activity.zone ? 'ltr' : 'auto');
        add(facts, words.result, activity.result);
        for (const [label, value] of Object.entries(activity.details || {})) {
            if (label === words.amount && activity.title?.endsWith(' · ' + value)) continue;
            const reference = activity.entity_type === 'finance' && words.references.includes(label);
            add(reference ? technical : facts, label, value);
        }
        add(facts, words.ipAddress, activity.ip_address, activity.ip_address ? 'ltr' : 'auto');
        add(technical, words.entity, activity.record);
        add(technical, words.channel, activity.channel);
        add(technical, words.activityId, activity.id, 'ltr');
        const code = [activity.entity_type, activity.action].filter(Boolean).join(' · ');
        if (code) add(technical, words.technical, code, 'ltr');
        dialog.showModal();
        dialog.scrollTop = 0;
    }
    dialog.addEventListener('close', () => {
        const target = trigger?.isConnected ? trigger : root.querySelector('.activity-counts');
        target.focus();
        trigger = null;
    });

    function rowFor(activity) {
        const row = document.createElement('tr');
        const time = row.insertCell();
        time.append(element('bdi', activity.formatted_time || activity.created_at, 'ltr'), element('small', activity.zone || words.zoneUnknown, activity.zone ? 'ltr' : 'auto'));
        row.insertCell().append(element('bdi', activity.user_name));
        const heading = row.insertCell();
        const title = activity.title || words.unknownEvent;
        const read = element('button', words.details);
        read.type = 'button';
        read.className = 'activity-read';
        read.setAttribute('aria-haspopup', 'dialog');
        read.setAttribute('aria-label', [words.openActivityDetails, title, activity.record].filter(Boolean).join(' · '));
        read.addEventListener('click', () => review(activity, read));
        heading.append(element('strong', title), read);
        const record = row.insertCell();
        if (!platform && activity.entity_url && new URL(activity.entity_url, location.href).origin === location.origin) {
            const link = element('a', activity.record);
            link.className = 'platform-primary';
            link.href = activity.entity_url;
            record.append(link);
        } else {
            record.append(element('bdi', activity.record));
        }
        row.insertCell().append(element('bdi', activity.result));
        const ip = row.insertCell();
        ip.className = 'activity-ip';
        ip.append(element('bdi', activity.ip_address, activity.ip_address ? 'ltr' : 'auto'));
        row.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.target.closest('a,button,input,select,textarea,label,summary,[popover]')
                || String(getSelection()).length) return;
            if (!event.ctrlKey && !event.metaKey && !event.shiftKey) read.click();
        });
        return row;
    }

    function count(value) {
        if (!Number.isSafeInteger(value) || value < 0) throw Error('Invalid audit count');
        return value;
    }

    // Keep the previous page visible until this exact request succeeds.
    async function load(page = 0, moveFocus = false) {
        request?.abort();
        const current = new AbortController();
        request = current;
        const filters = params();
        const pageSize = Number(size.value);
        const url = new URL(root.dataset.url);
        url.search = filters.toString();
        url.searchParams.set('limit', String(pageSize));
        url.searchParams.set('offset', String(page * pageSize));
        loading.hidden = false;
        error.hidden = true;
        table.setAttribute('aria-busy', 'true');
        updateActions();
        const timeout = setTimeout(() => current.abort(), 12000);
        try {
            const response = await fetch(url, {
                signal: current.signal, credentials: 'same-origin', cache: 'no-store',
                headers: {...window.StudioHeaders, 'X-Requested-With': 'XMLHttpRequest'}
            });
            if (!response.ok) throw Error('Activity request failed');
            const data = await response.json();
            if (current !== request) return;
            if (!data.success || !Array.isArray(data.activities)) throw Error('Invalid activity response');
            const total = count(platform ? data.total : data.total_filtered);
            const all = platform ? total : count(data.total_all);
            const pages = Math.max(1, Math.ceil(total / pageSize));
            if (page >= pages) return load(pages - 1, moveFocus);
            const rows = data.activities.map(rowFor);
            table.tBodies[0].replaceChildren(...rows);
            table.hidden = !rows.length;
            const results = table.closest('.activity-results');
            results.hidden = !rows.length;
            results.scrollTop = 0;
            empty.hidden = !!rows.length;
            root.querySelector('#total-activities').textContent = String(all);
            root.querySelector('#filtered-activities').textContent = String(total);
            root.querySelector('#pageInfo').textContent = words.page
                .replace('{current}', String(page + 1)).replace('{max}', String(pages));
            applied = {filters: filters.toString(), page, pages};
            const locationUrl = new URL(location.href);
            locationUrl.searchParams.delete('user_id');
            for (const [key, value] of filters) {
                if (value) locationUrl.searchParams.set(key, value);
                else locationUrl.searchParams.delete(key);
            }
            history.replaceState(history.state, '', locationUrl);
            if (moveFocus && params().toString() === applied.filters) root.querySelector('.activity-counts').focus();
        } catch {
            if (current !== request) return;
            retryPage = page;
            error.querySelector('p').textContent = applied ? words.previousResults : words.failedToLoadActivities;
            error.hidden = false;
            if (moveFocus) error.querySelector('button').focus();
        } finally {
            clearTimeout(timeout);
            if (current === request) {
                request = null;
                loading.hidden = true;
                table.removeAttribute('aria-busy');
                updateActions();
            }
        }
    }

    form.addEventListener('input', updateActions);
    form.addEventListener('change', updateActions);
    form.addEventListener('submit', event => {
        event.preventDefault();
        load(0, true);
    });
    form.addEventListener('reset', () => queueMicrotask(() => load(0, true)));
    window.addEventListener('popstate', () => { fromLocation(); load(); });
    prev.addEventListener('click', () => load(applied.page - 1, true));
    next.addEventListener('click', () => load(applied.page + 1, true));
    size.addEventListener('change', () => load(0));
    document.querySelectorAll('[data-activity-refresh]').forEach(button => button.addEventListener('click', () => {
        const same = applied?.filters === params().toString();
        load(same ? (error.hidden ? applied.page : retryPage) : 0, error.contains(button));
    }));
    fromLocation();
    load();
})();
