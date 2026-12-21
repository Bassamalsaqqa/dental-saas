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
    const links = JSON.parse(root.dataset.links);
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
                field.add(new Option(value, value));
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
        if (ready) {
            const url = new URL(download.dataset.url);
            url.search = applied.filters;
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
        dialog.querySelector('h2').textContent = activity.title || activity.action || words.notAvailable;
        const facts = dialog.querySelector('dl');
        facts.replaceChildren();
        for (const [key, value, dir] of [
            ['user', [activity.user_name, activity.user_email].filter(Boolean).join('\n')],
            ['time', activity.created_at || activity.formatted_time, 'ltr'],
            [platform ? 'route' : 'description', activity.description],
            [platform ? 'event' : 'entity', activity.entity_type, 'ltr'],
            ['action', activity.action, 'ltr'],
            ['reference', activity.entity_id, 'ltr'],
            ['ipAddress', activity.ip_address, 'ltr'],
        ]) {
            if (key === 'reference' && !value) continue;
            const pair = document.createElement('div');
            pair.append(element('dt', words[key]), element('dd', value, dir));
            facts.append(pair);
        }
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
        const heading = row.insertCell();
        const id = String(activity.entity_id || '');
        const title = activity.title || activity.action || words.notAvailable;
        const path = Object.hasOwn(links, activity.entity_type) && links[activity.entity_type];
        const canOpen = path && /^[1-9]\d*$/.test(id) && activity.action !== 'delete';
        const read = element('button', canOpen ? words.details : title);
        read.type = 'button';
        read.className = 'activity-read';
        read.setAttribute('aria-haspopup', 'dialog');
        read.setAttribute('aria-label', words.openActivityDetails + ' · ' + title);
        read.addEventListener('click', () => review(activity, read));
        let link;
        if (canOpen) {
            link = element('a', title);
            link.className = 'platform-primary';
            link.href = path.replace(/\/$/, '') + '/' + id;
            heading.append(link);
        }
        heading.append(read);
        const actor = row.insertCell();
        actor.append(element('bdi', activity.user_name));
        if (activity.user_email) actor.append(element('small', activity.user_email, 'ltr'));
        const description = row.insertCell();
        if (platform && activity.action) description.append(element('small', activity.action, 'ltr'));
        description.append(element('bdi', activity.description));
        // Audit timestamps may come from different historical time zones. Show the recorded value.
        row.insertCell().append(element('bdi', activity.created_at || activity.formatted_time, 'ltr'));

        row.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.target.closest('a,button,input,select,textarea,label,summary,[popover]')
                || String(getSelection()).length) return;
            if (!link) read.click();
            else if (event.ctrlKey || event.metaKey) window.open(link.href, '_blank', 'noopener');
            else location.assign(link.href);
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
