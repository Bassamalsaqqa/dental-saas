/* Server-owned permissions and status, with one client for both platform directories. */
(() => {
    'use strict';
    const byId = name => document.getElementById('platform-directory' + (name ? '-' + name : ''));
    if (!byId('config')) return;
    const config = JSON.parse(byId('config').textContent);
    const L = config.labels;
    const clinics = config.mode === 'clinics';
    const unavailable = document.currentScript?.dataset.entryUnavailable;
    const root = byId();
    const part = name => root.querySelector('[data-directory-' + name + ']');
    const form = byId('filters');
    const table = byId('table');
    const tbody = table.tBodies[0];
    const order = byId('order');
    const size = byId('length');
    const feedback = part('feedback');
    const drawer = byId('review');
    const confirm = byId('confirm');
    const proceed = confirm.querySelector('[data-directory-proceed]');
    const typed = document.getElementById('platform-terminate-name');
    const error = confirm.querySelector('[data-directory-confirm-error]');
    const language = document.querySelector('.language-switch');
    let rows = [], total = 0, page = 0, version = 0, filters, currentRequest;
    let opener, confirmOpener, pending, working = false, uncertain = false;

    const meta = key => document.querySelector('meta[name=csrf-' + key + ']')?.content || '';
    const recordURL = row => config.url + '/' + Number(row.id);
    const name = row => row.name || row.email || '#' + row.id;
    const plan = row => row.has_plan === false ? L.noPlan : row.plan_name;
    const role = row => L[row.role] || row.role;
    const statusLabel = row => !clinics && row.has_login === false ? L.noLogin : config.statuses[row.status] || row.status;
    const memberships = row => Array.isArray(row.clinic_names) ? row.clinic_names : [];
    const canEnter = row => clinics && row.status === 'active' && row.can_impersonate === true;
    const adminState = row => row.admin_state_label === 'User Missing' ? L.missing : L[row.admin_state] || row.admin_state_label;
    const monthly = new Intl.NumberFormat('en-US', {style:'currency', currency:'USD'});

    function element(tag, text, style) {
        const node = document.createElement(tag);
        if (text != null) node.textContent = String(text);
        if (style) node.className = style;
        return node;
    }

    function line(tag, text, dir = 'auto') {
        const node = element(tag, text);
        node.dir = dir;
        return node;
    }

    function cell(...children) {
        const td = element('td');
        td.append(...children);
        return td;
    }

    function action(title, callback, kind = 'secondary') {
        const button = element('button', title, 'button ' + kind);
        button.type = 'button';
        button.addEventListener('click', event => callback(event.currentTarget));
        return button;
    }

    function renderRow(row) {
        const tr = element('tr');
        const identity = line('a', name(row));
        identity.href = recordURL(row);
        identity.className = 'platform-directory-identity';
        const detail = clinics ? row.slug : row.email;
        tr.append(cell(identity, line('small', '#' + row.id + (detail ? ' · ' + detail : ''), 'ltr')));
        const status = cell(element('span', statusLabel(row),
            'platform-directory-status platform-directory-status--' + row.status));
        if (clinics) {
            const administrator = cell();
            if (row.admin_state !== 'unassigned') {
                administrator.append(line('strong', row.admin_name), line('small', row.admin_email, 'ltr'));
            }
            if (row.admin_is_fallback) administrator.append(element('small', L.fallback));
            administrator.append(element('small', adminState(row)));
            tr.append(status, cell(line('span', plan(row))), administrator,
                cell(line('span', monthly.format(row.mrr), 'ltr')));
        } else {
            tr.append(cell(element('span', role(row))),
                cell(element('strong', row.clinic_count), line('small', memberships(row).join(' · '))),
                status, cell(line('span', row.created_on, 'ltr')));
        }

        const reviewButton = action(L.review, button => review(row, button));
        reviewButton.setAttribute('aria-label', L.review + ' · ' + name(row) + ' #' + row.id);
        const buttons = cell(reviewButton);
        if (canEnter(row)) {
            const support = action(L.enter, button => ask(row, 'impersonate', button));
            support.setAttribute('aria-label', L.enter + ' · ' + name(row) + ' #' + row.id);
            buttons.append(support);
        }
        tr.append(buttons);
        return tr;
    }

    function render() {
        tbody.replaceChildren(...rows.map(renderRow));
        const start = page * Number(size.value);
        feedback.textContent = total ? L.showing + ' ' + (start + 1) + '–' + (start + rows.length) + ' ' + L.of + ' ' + total : L.empty;
        part('page').textContent = total ? String(page + 1) : '';
        part('prev').disabled = !page;
        part('next').disabled = start + rows.length >= total;
        part('csv').disabled = part('print').disabled = !rows.length;
    }

    // Ignore late reads, including their CSRF metadata. Never retry a write automatically.
    async function request(url, body, controller = new AbortController()) {
        const token = meta('token');
        body.set(meta('name'), token);
        const timer = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(url, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal, body,
                headers: {'X-Requested-With':'XMLHttpRequest', [meta('header')]:token}
            });
            const data = await response.json();
            if (controller.signal.aborted || (!response.ok && response.status !== 409) || data.error) throw Error();
            if (typeof data.csrf_token === 'string') {
                document.querySelector('meta[name=csrf-token]').content = data.csrf_token;
                document.querySelectorAll('input[type=hidden]').forEach(input => {
                    if (input.name === meta('name')) input.value = data.csrf_token;
                });
            }
            return data;
        } finally {
            clearTimeout(timer);
        }
    }

    function updateLocation(push) {
        const query = new URLSearchParams(filters);
        const lang = new URLSearchParams(location.search).get('lang');
        if (lang) query.set('lang', lang);
        if (order.value !== '0:asc') query.set('sort', order.value);
        if (size.value !== '100') query.set('size', size.value);
        if (page) query.set('page', page + 1);
        const url = location.pathname + (query.size ? '?' + query : '');
        if (push && url !== location.pathname + location.search) history.pushState(null, '', url);
        else history.replaceState(null, '', url);
        if (language) {
            query.set('lang', language.lang);
            language.href = location.pathname + '?' + query;
        }
    }

    async function load({push = false, focus = false} = {}) {
        currentRequest?.abort();
        currentRequest = new AbortController();
        const current = ++version;
        const [column, direction] = order.value.split(':');
        const body = new URLSearchParams(filters);
        body.set('draw', current);
        body.set('start', page * Number(size.value));
        body.set('length', size.value);
        body.set('order[0][column]', column);
        body.set('order[0][dir]', direction);
        config.columns.forEach((value, index) => body.set('columns[' + index + '][data]', value));
        updateLocation(push);
        rows = [];
        tbody.replaceChildren();
        part('page').textContent = '';
        part('prev').disabled = part('next').disabled = part('csv').disabled = part('print').disabled = true;
        part('retry').hidden = true;
        feedback.textContent = L.loading;
        table.setAttribute('aria-busy', 'true');
        try {
            const data = await request(config.url, body, currentRequest);
            if (current !== version) return;
            if (!Array.isArray(data.data) || Number(data.draw) !== current) throw Error();
            rows = data.data;
            total = Number(data.recordsFiltered) || 0;
            if (page && page * Number(size.value) >= total) {
                page = Math.max(0, Math.ceil(total / Number(size.value)) - 1);
                return load({focus});
            }
            render();
            if (focus) feedback.focus();
        } catch {
            if (current !== version) return;
            feedback.textContent = L.failed;
            part('retry').hidden = false;
            if (focus) part('retry').focus();
        } finally {
            if (current === version) table.removeAttribute('aria-busy');
        }
    }

    function applyFilters(push, focus) {
        filters = new URLSearchParams(new FormData(form));
        for (const [key, value] of [...filters]) if (value === '') filters.delete(key);
        load({push, focus});
    }

    function restore() {
        const query = new URLSearchParams(location.search);
        for (const input of form.elements) if (input.name) input.value = query.get(input.name) || '';
        order.value = query.get('sort') || '0:asc';
        if (!order.value) order.value = '0:asc';
        size.value = query.get('size') || '100';
        if (!size.value) size.value = '100';
        const number = Number(query.get('page'));
        page = Number.isSafeInteger(number) && number > 0 && number <= 10000000 ? number - 1 : 0;
        applyFilters(false, false);
    }

    function review(row, trigger) {
        opener = trigger;
        drawer.querySelector('h2').textContent = name(row);
        drawer.querySelector('[data-directory-reference]').textContent = '#' + row.id;
        const list = drawer.querySelector('dl');
        list.replaceChildren();
        function fact(label, value) {
            if (!value) return;
            const group = element('div');
            group.append(element('dt', label), line('dd', value));
            list.append(group);
        }
        fact(L.status, statusLabel(row));
        if (clinics) {
            fact(L.plan, plan(row));
            fact(L.mrr, monthly.format(row.mrr));
            if (row.admin_state !== 'unassigned') {
                fact(L.admin, row.admin_name);
                fact(L.email, row.admin_email);
            }
            fact(L.adminState, adminState(row));
            fact(L.adminSource, row.admin_is_designated ? L.designated : row.admin_is_fallback ? L.fallback : '');
        } else {
            fact(L.email, row.email);
            fact(L.role, role(row));
            fact(L.clinics, memberships(row).join('\n'));
            fact(L.created, row.created_on);
        }
        const actions = drawer.querySelector('nav');
        const link = element('a', L.open, 'button primary');
        link.href = recordURL(row);
        actions.replaceChildren(link);
        if (clinics) {
            const kind = row.status === 'active' ? 'suspend' : 'reactivate';
            const reviewed = key => /^[a-f0-9]{64}$/.test(row.status_reviews?.[key]);
            if (reviewed(kind)) actions.append(action(L[kind], button => ask(row, kind, button)));
            if (canEnter(row)) actions.append(action(L.impersonate, button => ask(row, 'impersonate', button)));
            else fact(L.impersonate, unavailable);
            if (reviewed('terminate')) actions.append(action(L.terminate, button => ask(row, 'terminate', button), 'destructive'));
        } else if (row.has_login === true && Number(row.id) !== config.actorId && /^[a-f0-9]{48}$/.test(row.account_review)) {
            const kind = row.status === 'active' ? 'disable' : 'enable';
            actions.append(action(L[kind], button => ask(row, kind, button)));
        }
        drawer.showModal();
    }

    function ask(row, kind, trigger) {
        if (working || uncertain) return;
        pending = {row, kind};
        confirmOpener = trigger;
        confirm.querySelector('h2').textContent = proceed.textContent = L[kind];
        let effect = L[kind + 'Help'];
        if (clinics && kind !== 'impersonate') {
            effect = [statusLabel(row), plan(row), row.subscription_summary].filter(Boolean).join(' · ') + '. ' + effect;
        }
        if (kind === 'enable' && row.restores_platform_access === true) effect += ' ' + L.restoreAccess;
        if (kind === 'disable' && row.platform_access === true) effect += ' ' + L.disableAccess;
        confirm.querySelector('[data-directory-confirm-help]').textContent = effect;
        const secondary = clinics ? row.slug : row.email;
        confirm.querySelector('[data-directory-confirm-name]').textContent =
            [name(row), secondary, '#' + row.id].filter(Boolean).join(' · ');
        error.hidden = true;
        confirm.querySelector('[data-terminate-field]').hidden = kind !== 'terminate';
        typed.value = '';
        proceed.disabled = kind === 'terminate';
        confirm.showModal();
        if (kind === 'terminate') typed.focus();
    }

    function enterClinic(row) {
        const visit = element('form');
        visit.method = 'post';
        visit.action = config.base + '/impersonate';
        for (const [key,value] of [[meta('name'), meta('token')], ['clinic_id', row.id]]) {
            const field = element('input');
            field.type = 'hidden';
            field.name = key;
            field.value = value;
            visit.append(field);
        }
        document.body.append(visit);
        visit.requestSubmit();
    }

    function nameMatches() {
        const normalize = value => String(value || '').trim().toLocaleLowerCase();
        return pending?.kind !== 'terminate' || (typed.value.trim() && normalize(typed.value) === normalize(pending.row.name));
    }
    typed.addEventListener('input', () => { proceed.disabled = working || uncertain || !nameMatches(); });
    proceed.addEventListener('click', async () => {
        if (!pending || working || uncertain || !nameMatches()) return;
        working = proceed.disabled = true;
        const {row,kind} = pending;
        let message = L.unconfirmed;
        try {
            if (kind === 'impersonate') return enterClinic(row);
            const url = recordURL(row) + (clinics ? '/' + kind : '/toggle-status');
            const body = new URLSearchParams();
            if (clinics) {
                body.set('expected_clinic_review', row.status_reviews[kind]);
            } else {
                body.set('expected_active', row.status === 'active' ? '1' : '0');
                body.set('account_review', row.account_review);
            }
            const result = await request(url, body);
            if (result.success === true && /^[a-f0-9]{32}$/.test(result.result)) {
                return location.assign(recordURL(row) + (clinics ? '?retry=' : '?result=') + result.result);
            }
            if (result.message) message = result.message;
        } catch {
            // A lost response may follow a committed action. Refresh before offering it again.
        }
        working = false;
        uncertain = true;
        pending = null;
        error.textContent = message;
        error.hidden = false;
        error.focus();
    });

    function blockWhileSending(event) {
        if (working) event.preventDefault();
    }
    confirm.addEventListener('cancel', blockWhileSending);
    confirm.addEventListener('studio:request-close', blockWhileSending);
    drawer.addEventListener('close', () => { if (opener?.isConnected) opener.focus(); });
    confirm.addEventListener('close', () => {
        pending = null;
        if (uncertain) {
            if (drawer.open) drawer.close();
            uncertain = false;
            load({focus:true});
        } else if (confirmOpener?.isConnected) confirmOpener.focus();
    });

    form.addEventListener('submit', event => {
        event.preventDefault();
        page = 0;
        applyFilters(true, true);
    });
    part('reset').addEventListener('click', () => {
        for (const input of form.elements) if (input.name) input.value = '';
        page = 0;
        applyFilters(true, false);
        byId('search').focus();
    });
    part('prev').addEventListener('click', () => { if (page) { page--; load({push:true, focus:true}); } });
    part('next').addEventListener('click', () => {
        if ((page + 1) * Number(size.value) < total) { page++; load({push:true, focus:true}); }
    });
    for (const select of [size,order]) select.addEventListener('change', () => {
        page = 0;
        applyFilters(true, false);
    });
    part('retry').addEventListener('click', () => load({focus:true}));
    part('refresh').addEventListener('click', () => applyFilters(false, true));
    part('print').addEventListener('click', () => { if (rows.length) print(); });
    part('csv').addEventListener('click', () => {
        if (!rows.length) return;
        const quote = value => '"' + String(value ?? '').replace(/^(\s*[=+@-])/u, "'$1").replaceAll('"','""') + '"';
        const headers = clinics
            ? [L.name, L.slug, L.status, L.plan, L.admin, L.email, L.adminState, L.mrr]
            : [L.name, L.email, L.role, L.clinics, L.status, L.created];
        const data = rows.map(row => clinics
            ? [row.name,row.slug,row.status,row.plan_name,row.admin_name,row.admin_email,row.admin_state_label,row.mrr]
            : [row.name,row.email,row.role,memberships(row).join(' · '),row.status,row.created_on]);
        const content = [headers,...data].map(row => row.map(quote).join(',')).join('\r\n');
        const link = element('a');
        link.href = URL.createObjectURL(new Blob(['\uFEFF' + content], {type:'text/csv;charset=utf-8'}));
        link.download = 'platform-' + config.mode + '-current-page.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    });
    window.addEventListener('popstate', () => {
        if (working) return;
        if (confirm.open) confirm.close();
        if (drawer.open) drawer.close();
        restore();
    });
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
    restore();
})();
