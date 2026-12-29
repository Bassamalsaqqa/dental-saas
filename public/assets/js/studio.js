/* Shared Studio keyboard, dialog and search behavior. */
(() => {
'use strict';
const $=(s,root=document)=>root.querySelector(s);
const $$=(s,root=document)=>Array.from(root.querySelectorAll(s));
const focusable=root=>Array.from(root.querySelectorAll('a[href],button,input,select,textarea,summary,[tabindex]')).filter(e=>e.tabIndex>=0&&!e.matches(':disabled')&&!e.closest('[inert]')&&e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden');
// The toolbar holds a rotated language link. Reload and Back must not reuse the consumed link.
if (document.querySelector('a[data-retry-language]') && location.search) {
    const current = new URL(location.href);
    for (const key of ['retry', 'result']) {
        if (/^[a-f0-9]{32}$/.test(current.searchParams.get(key))) current.searchParams.delete(key);
    }
    if (current.href !== location.href) history.replaceState(history.state, '', current.href);
}
// Context is compared with the authenticated session. It never selects a clinic.
const context = document.querySelector('meta[name="studio-context"]')?.content;
window.StudioHeaders = context ? {'X-Studio-Context': context} : {};
// First-party authentication and clinic filters reject before the command runs.
window.StudioAccessMessage = (dialog, status, result) => {
    const code = result?.error?.code;
    if (status === 401 && code === 'unauthenticated') return dialog.dataset.session;
    if (status === 401 && code === 'account_disabled') return dialog.dataset.disabled;
    if ((status === 403 && code === 'tenant_context_changed')
        || (status === 422 && code === 'tenant_context_missing')) return dialog.dataset.context;
    if (status === 403 && ['forbidden', 'tenant_context_forbidden'].includes(code)) return dialog.dataset.forbidden;
    return '';
};
// Keep the same session, CSRF and acknowledgement rules for record dialogs.
window.StudioCommand = {
    review() {
        const page = new URL(location.href);
        // A validation recovery URL can be opened only once.
        if (page.searchParams.has('retry')) {
            page.searchParams.delete('retry');
            location.replace(page.href);
        } else {
            location.reload();
        }
    },
    pending(dialog, progress) {
        for (const type of ['cancel', 'studio:request-close']) {
            dialog.addEventListener(type, event => { if (!progress.hidden) event.preventDefault(); });
        }
        return busy => {
            progress.hidden = !busy;
            dialog.setAttribute('aria-busy', String(busy));
            for (const control of $$('[data-close]', dialog)) control.disabled = busy;
            if (busy) progress.focus();
        };
    },
    async send(url, method, body, extra = {}) {
        const target = new URL(url, location.href);
        if (target.origin !== location.origin) throw new Error('Cross-origin command');
        const meta = $('meta[name="csrf-token"]');
        const header = $('meta[name="csrf-header"]')?.content || 'X-CSRF-TOKEN';
        const name = $('meta[name="csrf-name"]')?.content;
        const token = window.getCsrfToken?.() || meta?.content;
        const headers = {...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', Accept:'application/json', [header]:token || '', ...extra};
        if (body && name && token) body.set(name, token);
        const response = await fetch(target, {
            method, body, headers, credentials:'same-origin', redirect:'error', signal:AbortSignal.timeout(20000)
        });
        const result = await response.json();
        if (typeof result?.csrf_token === 'string' && result.csrf_token) {
            window.refreshCsrfToken?.(result.csrf_token);
            if (meta) meta.content = result.csrf_token;
            if (name) for (const input of $$('input[type=hidden]')) {
                if (input.name === name) input.value = result.csrf_token;
            }
        }
        return {response, result};
    }
};
for (const review of $$('dialog [data-command-review]')) {
    review.addEventListener('click', () => {
        const destination = review.dataset.destination;
        if (destination && new URL(destination, location.href).origin === location.origin) location.replace(destination);
        else window.StudioCommand.review();
    });
}
window.addEventListener('pageshow', event => {
    if (!event.persisted || !document.querySelector('#directory-panel, .calendar-workspace, #clinical-registry')) return;
    if (document.querySelector('dialog[open]:not(#clinical-context)')) return;
    const main = document.getElementById('main');
    if (main) main.inert = true;
    location.reload();
});
// Accommodate wrapped labels, OS text scaling and the phone safe area.
for (const [selector, property] of [
    ['.with-dock .navigation', '--dock-height'],
    ['[data-studio-impersonation]', '--security-height']
]) {
    const element = $(selector);
    if (element && window.ResizeObserver) {
        const rootStyle = document.documentElement.style;
        const measure = () => {
            const height = element.offsetHeight + 'px';
            if (rootStyle.getPropertyValue(property) !== height) rootStyle.setProperty(property, height);
        };
        // Writing the page inset inside ResizeObserver can resize its own target.
        new ResizeObserver(() => requestAnimationFrame(measure)).observe(element);
        measure();
    }
}
const dialogOpeners=new WeakMap();
function requestDialogClose(dialog){if(dialog.dispatchEvent(new Event('studio:request-close',{cancelable:true})))dialog.close();}
function openDialog(id, trigger) {
    const dialog = document.getElementById(id);
    if (!dialog || dialog.open) return;
    const panel = trigger?.closest('[popover]');
    const opener = panel ? $('[popovertarget="' + panel.id + '"]') : trigger;
    panel?.hidePopover?.();
    dialogOpeners.set(dialog, opener || document.activeElement);
    dialog.showModal();
    if (id === 'search-dialog') {
        const field = $('#patient-search');
        // Results from a previous search may have been for opening a file
        // rather than selecting a patient in the current booking.
        $('#search-results')?.replaceChildren();
        const selecting = !!trigger?.closest('[data-select-for-booking]');
        const directory = dialog.querySelector('[data-directory-link]');
        if (directory) directory.hidden = selecting;
        if (selecting && field) field.value = '';
        field?.focus();
        field?.dispatchEvent(new Event('input'));
    } else if (id === 'platform-search-dialog') {
        $('#platform-search')?.focus();
    }
}
document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-dialog]');
    if (trigger && !event.defaultPrevented) openDialog(trigger.dataset.dialog, trigger);
});

// A native close event can arrive after the user has already focused the next record.
window.StudioReturnFocus = (dialog, opener, fallback) => {
    const active = document.activeElement;
    if (dialog.open || (active !== document.body && !dialog.contains(active) && !active?.closest('dialog:not([open])'))) return;
    for (const target of [opener, fallback]) {
        if (!target?.isConnected || target.closest('dialog:not([open]),[inert],[hidden]') || target.matches(':disabled')) continue;
        target.focus();
        if (document.activeElement === target) break;
    }
};
const boundDialogs = new WeakSet();
function bindDialog(d) {
    if (boundDialogs.has(d)) return;
    boundDialogs.add(d);
    $$('[data-close]',d).forEach(button => button.addEventListener('click', () => requestDialogClose(d)));
    d.addEventListener('click', event => {
        if (event.target !== d) return;
        const rect = d.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right ||
            event.clientY < rect.top || event.clientY > rect.bottom) requestDialogClose(d);
    });
    d.addEventListener('close', () => {
        if (d.open) return;
        const opener = dialogOpeners.get(d);
        dialogOpeners.delete(d);
        window.StudioReturnFocus(d, opener);
    });
    d.addEventListener('keydown', event => {
        if (event.key !== 'Tab') return;
        const all = focusable(d);
        if (!all.length) return;
        const first = all[0], last = all.at(-1);
        if (event.shiftKey && (document.activeElement === first || document.activeElement === d)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
}
$$('dialog').forEach(bindDialog);
document.addEventListener('studio:dialog-mounted', event => bindDialog(event.target));
document.addEventListener('keydown', event => {
    if (event.defaultPrevented || event.isComposing) return;
    const slash = event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey
        && !event.target.closest('input,select,textarea,[contenteditable],[role=textbox]');
    const search = slash || ((event.ctrlKey || event.metaKey) && (event.key.toLowerCase() === 'k' || event.code === 'KeyK'));
    if (!search && event.key !== 'Escape') return;
    const current = document.activeElement?.closest('dialog[open]') || $$('dialog[open]').at(-1);
    if (current) {
        if (event.key === 'Escape') {
            event.preventDefault();
            requestDialogClose(current);
        }
        return;
    }
    if (search) {
        const trigger = $('.search-trigger[data-dialog]');
        if (trigger) {
            event.preventDefault();
            // Restore a keyboard user's working position. Give an otherwise
            // unfocused page a stable return target in the toolbar.
            const from = document.activeElement;
            openDialog(trigger.dataset.dialog, from && from !== document.body ? from : trigger);
        }
    }
});
// Native focus scrolling can leave a control behind a wrapping sticky action bar.
document.addEventListener('focusin', ({target}) => {
    if (!target.matches('input,select,textarea,button,a,summary,[contenteditable],[role=textbox]')
        || target.closest('dialog,[role=dialog],[role=alertdialog],.task-actions')) return;
    const form = target.closest('.clinic-shell .canvas form');
    const footer = form?.querySelector(':scope > .task-actions');
    if (!footer) return;

    requestAnimationFrame(() => {
        if (document.activeElement !== target || getComputedStyle(footer).position !== 'sticky') return;
        const field = target.getBoundingClientRect();
        const bar = footer.getBoundingClientRect();
        if (!bar.height || !field.height || field.bottom <= bar.top || field.top >= bar.bottom
            || field.right <= bar.left || field.left >= bar.right) return;

        const canvas = form.closest('.canvas');
        const scrolls = ['auto', 'scroll'].includes(getComputedStyle(canvas).overflowY);
        const top = scrolls ? Math.max(0, canvas.getBoundingClientRect().top) : 0;
        // Leave room for the focus ring and keep the start of a tall field in view.
        const distance = Math.min(field.bottom - bar.top + 8, field.top - top - 8);
        if (distance > 0) (scrolls ? canvas : window).scrollBy({top: Math.ceil(distance), behavior:'instant'});
    });
});
const tabs = $$('[data-tab]');
function selectTab(tab, focus = false) {
    for (const choice of tabs) {
        const selected = choice === tab;
        choice.setAttribute('aria-selected', String(selected));
        choice.tabIndex = selected ? 0 : -1;
        const panel = document.getElementById(choice.getAttribute('aria-controls'));
        if (panel) panel.hidden = !selected;
    }
    if (focus) tab.focus();
    window.StudioFilterVisits?.();
}
tabs.forEach((tab, index) => {
    tab.tabIndex = tab.getAttribute('aria-selected') === 'true' ? 0 : -1;
    tab.addEventListener('click', () => selectTab(tab));
    tab.addEventListener('keydown', event => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const forward = (document.documentElement.dir === 'rtl') === (event.key === 'ArrowLeft');
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1
            : (index + (forward ? 1 : -1) + tabs.length) % tabs.length;
        selectTab(tabs[next], true);
    });
});

// Phone numbers are strings. Never lose a leading zero or international prefix.
window.StudioDigits = value => value.replace(/[٠-٩۰-۹]/gu, digit => String(digit.charCodeAt(0) & 15));

// Session search returns a single "name (phone)" label. Isolate the final phone only.
function appendPatientLabel(container, label, noPhone) {
  const parts = label.match(/^(.*) \((No Phone|[+0-9٠-٩۰-۹() .-]*)\)$/u);
  container.dir = 'auto';
  if (!parts) { container.textContent = label; return; }
  const phone = document.createElement('bdi');
  const missing = !parts[2].trim() || parts[2] === 'No Phone';
  phone.dir = missing ? 'auto' : 'ltr';
  phone.textContent = missing && noPhone ? noPhone : parts[2];
  container.append(parts[1] + ' (', phone, ')');
}
let patientAccessSeen = false;
async function patientRead(url, signal) {
    const response = await fetch(url, {
        cache:'no-store', credentials: 'same-origin', headers: {...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest'}, signal
    });
    if (response.redirected || [401,403].includes(response.status)) {
        // A first, optional picker denial is local. Never retain earlier results on revocation.
        if (response.status === 403 && !response.redirected && !input
            && (await response.json().catch(() => null))?.error?.code === 'forbidden' && !patientAccessSeen) throw new Error('denied');
        visits?.postMessage({revoked:context});
        retireVisit();
        throw new Error('denied');
    }
    if (!response.ok) throw new Error('Search failed');
    patientAccessSeen = true;
    return response;
}
async function confirmPatientAccess(endpoint, signal) {
    const url = new URL(endpoint, location.origin);
    url.searchParams.set('studio', 'verify');
    const check = await patientRead(url, signal);
    if ((await check.json()).current !== true) throw new Error('denied');
}
async function findPatients(endpoint, query, signal, page = 1, limit = 5, browse = false) {
    const url = new URL(endpoint, location.origin);
    if (context) url.searchParams.set('studio', browse ? 'browse' : 'picker');
    url.searchParams.set('q', context && browse ? query : window.StudioDigits(query.trim()));
    url.searchParams.set('limit', String(limit));
    url.searchParams.set('page', String(page));
    const response = await patientRead(url, signal);
    const data = await response.json();
    if (!Array.isArray(data.results)) throw new Error('Search failed');
    // Recheck access after an in-flight clinic or role change.
    if (data.results.length && response.headers?.get('X-Studio-Search') === 'current') {
        await confirmPatientAccess(endpoint, signal);
    }
    return {
        reference: response.headers?.get('X-Studio-Search-Ref'),
        more: !!data.pagination?.more,
        rows: data.results.filter(row => row && /^[1-9]\d*$/.test(String(row.id)) &&
            Number.isSafeInteger(Number(row.id)) && typeof row.text === 'string' && row.text.trim())
    };
}
function patientIdentity(row, noPhone) {
    const text = document.createElement('span');
    appendPatientLabel(text, row.text, noPhone);
    if (row.patient_code) {
        const code = document.createElement('bdi');
        code.dir = 'ltr';
        code.textContent = row.patient_code;
        text.append(' · ', code);
    }
    return text;
}
window.StudioPatients = { find:findPatients, identity:patientIdentity };

let searchTimer, searchAbort, searchVersion = 0, searchStop = () => {};
const searchStatus = $('[data-search-status]');
const input = $('#patient-search'), results = $('#search-results');
function message(container, text) {
    const p = document.createElement('p');
    p.textContent = text;
    container.replaceChildren(p);
}
function stopSearch() {
    clearTimeout(searchTimer);
    searchAbort?.abort();
    searchStop();
    searchVersion++;
}
const searchDialog = input?.closest('dialog');
const previousPage = searchDialog?.querySelector('[data-page-prev]');
const nextPage = searchDialog?.querySelector('[data-page-next]');
const pageNumber = searchDialog?.querySelector('[data-page-label]');
let currentPage = 1;
function showPages(page, more) {
    currentPage = page;
    if (!pageNumber) return;
    const active = document.activeElement;
    if ((active === previousPage && page <= 1) || (active === nextPage && !more)) input.focus({preventScroll:true});
    previousPage.hidden = page <= 1;
    nextPage.hidden = !more;
    pageNumber.hidden = page <= 1 && !more;
    pageNumber.textContent = pageNumber.dataset.pageLabel.replace('{page}', page);
}
function searchPatients(page = 1, paging = false, resume = null) {
    stopSearch();
    if (!paging) showPages(1, false);
    if (paging) input.focus({preventScroll:true});
    const version = searchVersion;
    // Only read-only links can remain during a new search.
    if (!results.querySelector('a')) results.replaceChildren();
    const previous = () => results.querySelector('a') ? ' ' + searchStatus.dataset.previous : '';
    searchStatus.textContent = searchStatus.dataset.loading + previous();
    results.setAttribute('aria-busy', 'true');
    searchTimer = setTimeout(async () => {
        searchAbort = new AbortController();
        const controller = searchAbort, expiry = setTimeout(() => controller.abort(), 12000);
        searchStop = window.StudioLoading.begin(results, {initial:!results.querySelector('a'), columns:2, rows:3});
        try {
            const search = input.closest('dialog');
            const booking = dialogOpeners.get(search)?.closest('[data-select-for-booking]');
            const {rows, more, reference} = await findPatients(input.dataset.url, input.value, controller.signal, page, 8, !booking);
            if (version !== searchVersion) return;
            searchStop();
            const followPage = paging && document.activeElement === input;
            // A pending Enter must never transfer to another patient.
            if (results.contains(document.activeElement)) input.focus({preventScroll:true});
            showPages(page, more);
            searchStatus.textContent = searchStatus.dataset.ready;
            results.replaceChildren();
            if (!rows.length) message(results, input.dataset.empty);
            let selected;
            for (const row of rows) {
                const a = document.createElement(booking ? 'button' : 'a');
                a.className = 'command-result';
                const identity = patientIdentity(row, input.dataset.noPhone);
                if (booking) {
                    a.type = 'button';
                    a.addEventListener('click', () => {
                        if (version !== searchVersion || !booking.closest('dialog')?.open || results.getAttribute('aria-busy') === 'true') return;
                        search.close();
                        booking.dispatchEvent(new CustomEvent('studio:existing-patient', {
                            detail:{id:Number(row.id), label:identity.textContent}
                        }));
                    });
                } else {
                    a.href = input.dataset.recordBase.replace(/\/$/, '') + '/' + row.id;
                    if (resume?.id === String(row.id)) selected = a;
                    a.addEventListener('click', event => {
                        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
                            || !/^[a-f0-9]{32}$/.test(reference || '')) return;
                        // No search text, phone or result snapshot in history.
                        const patientSearch = {context, reference, page, id:String(row.id), top:results.scrollTop};
                        history.replaceState({...history.state, patientSearch}, '');
                    });
                }
                const symbol = document.createElement('span');
                symbol.className = 'patient-avatar avatar-tone-1';
                symbol.textContent = row.text.slice(0,1);
                a.append(symbol, identity);
                if (booking) {
                    const action = document.createElement('strong');
                    action.textContent = booking.querySelector('[data-phone-search]').dataset.select;
                    a.append(action);
                }
                results.append(a);
            }
            results.scrollTop = selected ? resume.top : 0;
            if (selected) {
                selected.focus({preventScroll:true});
                const box = selected.getBoundingClientRect(), list = results.getBoundingClientRect();
                if (box.top < list.top || box.bottom > list.bottom) selected.scrollIntoView({block:'nearest'});
            } else if (followPage && !resume && document.activeElement === input) {
                results.querySelector('.command-result')?.focus();
            }
        } catch (error) {
            if (version !== searchVersion) return;
            if (error.message === 'denied') {
                if (results.contains(document.activeElement)) input.focus({preventScroll:true});
                showPages(1, false);
                message(results, searchStatus.dataset.denied);
            }
            searchStatus.textContent = error.message === 'denied' ? searchStatus.dataset.denied : input.dataset.error + previous();
        } finally {
            clearTimeout(expiry);
            if (version === searchVersion) {
                searchStop();
                results.setAttribute('aria-busy', 'false');
            }
        }
    }, paging ? 0 : 200);
}
input?.addEventListener('input', () => searchPatients());
previousPage?.addEventListener('click', () => {
    if (currentPage > 1 && results.getAttribute('aria-busy') !== 'true') searchPatients(currentPage - 1, true);
});
nextPage?.addEventListener('click', () => {
    if (!nextPage.hidden && results.getAttribute('aria-busy') !== 'true') searchPatients(currentPage + 1, true);
});
input?.addEventListener('keydown', event => {
    if (event.key === 'ArrowDown' && results.getAttribute('aria-busy') !== 'true') {
        const first = $('.command-result', results);
        if (first) { event.preventDefault(); first.focus(); }
    }
});
$('#search-dialog')?.addEventListener('close', event => {
    if (event.target.open) return;
    stopSearch();
    searchStatus.textContent = '';
    results.removeAttribute('aria-busy');
    results.replaceChildren();
});
// Leave unsaved forms and their unload guards intact. Dismissing a stale
// search must not reveal records or actions from the previous visit.
function retireVisit() {
    const curtain = $('#visit-changed');
    if (curtain?.open) return;
    retirePatientChoices();
    if (!curtain) return;
    for (const type of ['cancel', 'studio:request-close']) {
        curtain.addEventListener(type, event => event.preventDefault());
    }
    const directory = searchDialog?.querySelector('[data-directory-link]');
    if (directory) directory.hidden = true;
    curtain.showModal();
}
function retirePatientChoices() {
    stopSearch();
    document.dispatchEvent(new Event('studio:retire-patient-choices'));
    if (!input) return;
    input.value = '';
    if (results.contains(document.activeElement)) input.focus({preventScroll:true});
    results.replaceChildren();
    results.removeAttribute('aria-busy');
    showPages(1, false);
    if (searchDialog.open) searchStatus.textContent = searchStatus.dataset.denied;
}
let visits;
if (context) {
    // A new page after a switch also retires open pickers in other tabs.
    // This channel only invalidates. It cannot select a clinic or grant access.
    if ('BroadcastChannel' in window) {
        visits = new BroadcastChannel('studio-visit');
        visits.addEventListener('message', event => {
            const change = event.data;
            if (typeof change === 'string' ? change !== context : change?.revoked === context) retireVisit();
        });
        visits.postMessage(context);
    }
    window.addEventListener('pagehide', retirePatientChoices);
    window.addEventListener('focus', async () => {
        if (!input || $('#visit-changed')?.open) return;
        const choices = $('.phone-candidates:not(:empty)');
        if (!choices && (!results.childElementCount || !searchDialog.open)) return;
        const version = searchVersion;
        try {
            await confirmPatientAccess(input.dataset.url, AbortSignal.timeout(8000));
        } catch {
            if (version === searchVersion) retirePatientChoices();
        }
    });
}
if (input && context) window.addEventListener('pageshow', async event => {
    const saved = history.state?.patientSearch;
    if (!saved) return;
    if (event.persisted && document.querySelector('#directory-panel, .calendar-workspace, #clinical-registry')) return;
    const state = {...history.state};
    delete state.patientSearch;
    history.replaceState(state, '');
    if (saved.context !== context || !/^[a-f0-9]{32}$/.test(saved.reference)
        || !Number.isSafeInteger(saved.page) || saved.page < 1) return;
    const version = searchVersion;
    const url = new URL(input.dataset.url, location.origin);
    url.searchParams.set('studio', 'resume');
    url.searchParams.set('ref', saved.reference);
    try {
        const response = await patientRead(url, AbortSignal.timeout(8000));
        const {term} = await response.json();
        if (version !== searchVersion || typeof term !== 'string' || document.querySelector('dialog[open]')) return;
        const trigger = $('[data-dialog="search-dialog"]');
        if (!trigger) return;
        dialogOpeners.set(searchDialog, trigger);
        searchDialog.showModal();
        input.value = term;
        searchPatients(saved.page, true, saved);
    } catch {
        if (version === searchVersion) retirePatientChoices();
    }
});
const notifications = $('#notification-menu');
if (notifications) {
    const content = $('.notification-content', notifications);
    const retry = $('.notification-retry', notifications);
    let pending, stopLoading;

    function resetNotifications() {
        pending?.abort();
        stopLoading?.();
        stopLoading = pending = null;
        content.replaceChildren();
        content.removeAttribute('aria-busy');
        retry.hidden = true;
    }
    function renderNotification(row) {
        const item = document.createElement('article');
        item.className = 'notification-item';
        const title = document.createElement('strong');
        const body = document.createElement('p');
        title.textContent = row.title || '';
        body.textContent = row.message || '';
        let target = item;
        if (row.entity_url && /^https?:\/\//.test(row.entity_url)) {
            const url = new URL(row.entity_url);
            if (url.origin === location.origin) {
                target = document.createElement('a');
                target.href = url.href;
                item.append(target);
            }
        }
        target.append(title, body);
        if (row.created_at) {
            const recorded = document.createElement('small');
            recorded.dir = 'ltr';
            recorded.textContent = row.created_at;
            target.append(recorded);
        }
        return item;
    }
    async function loadNotifications() {
        resetNotifications();
        const request = pending = new AbortController();
        const expiry = setTimeout(() => request.abort(), 12000);
        stopLoading = window.StudioLoading.begin(content, {initial:true, columns:2, rows:3});
        try {
            const response = await fetch(notifications.dataset.url, {
                credentials: 'same-origin', cache: 'no-store', signal: request.signal,
                headers: {...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest'}
            });
            if (response.redirected || !response.ok) throw new Error('Unavailable');
            const data = await response.json();
            if (pending !== request) return;
            if (!data.success || !Array.isArray(data.notifications)) throw new Error('Unavailable');
            const rows = data.notifications.length ? data.notifications
                : [{title:content.dataset.empty, message:content.dataset.help}];
            content.replaceChildren(...rows.map(renderNotification));
        } catch {
            if (pending !== request) return;
            message(content, content.dataset.error);
            retry.hidden = false;
        } finally {
            clearTimeout(expiry);
            if (pending === request) {
                stopLoading();
                content.removeAttribute('aria-busy');
                stopLoading = pending = null;
            }
        }
    }
    notifications.addEventListener('beforetoggle', event => {
        if (event.newState === 'open') loadNotifications();
        else resetNotifications();
    });
    retry.addEventListener('click', loadNotifications);
    window.addEventListener('pagehide', () => {
        if (notifications.hidePopover && notifications.matches(':popover-open')) notifications.hidePopover();
        resetNotifications();
    });
}
})();
