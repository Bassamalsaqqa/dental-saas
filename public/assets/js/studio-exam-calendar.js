/* Examination dates are clinic calendar days. No instant conversion or booking actions. */
(() => {
    'use strict';
    const byId = id => document.getElementById(id);
    const config = JSON.parse(byId('exam-calendar-config').textContent);
    const {labels} = config;
    const dialog = byId('examinationModal');
    const root = byId('calendar');
    const loading = byId('loading-indicator');
    const error = byId('exam-calendar-error');
    const message = error.querySelector('p');
    const failedLabel = message.textContent;
    const count = byId('exam-calendar-count');
    const retry = byId('exam-calendar-retry');
    const create = byId('exam-calendar-create');
    const query = new URLSearchParams(location.search);
    const views = {month:'dayGridMonth', week:'dayGridWeek', list:'listWeek'};
    const requested = query.get('date');
    const initialDate = /^\d{4}-\d{2}-\d{2}$/.test(requested || '') && !isNaN(Date.parse(requested))
        && new Date(requested).toISOString().slice(0,10) === requested ? requested : config.today;
    const initialView = Object.hasOwn(views, query.get('view')) ? views[query.get('view')]
        : (innerWidth < 650 ? views.list : views.month);
    const compactGrid = () => root.getBoundingClientRect().width < 40 * parseFloat(getComputedStyle(document.documentElement).fontSize);
    let compact = compactGrid();
    let returnRecord = query.get('record');
    let selectedDay;
    let calendar, opener, activeFetch, retrying = false;

    function locationFor(view, date, id) {
        const mode = Object.keys(views).find(key => views[key] === view.type);
        const params = new URLSearchParams({date,view:mode});
        if (id) params.set('record',id);
        return 'examination/calendar?' + params;
    }
    function recordUrl(row, view, edit = false) {
        const target = new URL(config.recordBase.replace(/\/$/, '') + '/' + row.id + (edit ? '/edit' : ''), location.href);
        target.searchParams.set('return_to', locationFor(view, row.start, row.id));
        return target.href;
    }
    function showDetails(info) {
        if (info.jsEvent.ctrlKey || info.jsEvent.metaKey || info.jsEvent.shiftKey || info.jsEvent.altKey) return;
        info.jsEvent.preventDefault();
        const row = info.event.extendedProps.row;
        opener = info.el.matches('a') ? info.el : info.el.querySelector('a[href]') || info.el;
        const fields = [
            [labels.patient,row.title,'auto'],
            [labels.patientCode,row.patient_number,'ltr'],
            [labels.reference,row.examination_id,'ltr'],
            [labels.date,row.date_label,'ltr'],
            [labels.type,labels.types[row.examination_type] || row.examination_type],
            [labels.status,labels.statuses[row.status] || row.status],
            [labels.lock,row.signed === true ? labels.signed : row.signed === false ? labels.unsigned : labels.unknown]
        ];
        byId('examinationDetails').replaceChildren(...fields.map(([label,value,dir]) => {
            const group = document.createElement('div');
            const dt = document.createElement('dt');
            const dd = document.createElement('dd');
            const text = document.createElement('bdi');
            dt.textContent = label;
            if (dir) text.dir = dir;
            text.textContent = value || labels.unknown;
            dd.append(text);
            group.append(dt,dd);
            return group;
        }));
        byId('openExaminationBtn').href = recordUrl(row,info.view);
        const edit = byId('editExaminationBtn');
        if (edit) {
            edit.hidden = row.signed !== false;
            if (edit.hidden) edit.removeAttribute('href');
            else edit.href = recordUrl(row,info.view,true);
        }
        dialog.showModal();
    }
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        window.StudioReturnFocus(dialog, opener, error.hidden ? count : retry);
        opener = null;
    });

    function failed(access = '') {
        // Hidden rows and a previously opened drawer can outlive a rejected feed.
        calendar?.removeAllEvents();
        if (dialog.open) dialog.close();
        byId('examinationDetails').replaceChildren();
        for (const link of dialog.querySelectorAll('a')) link.removeAttribute('href');
        opener = null;
        message.textContent = access || failedLabel;
        error.hidden = false;
        count.textContent = '';
        loading.hidden = true;
        if (retrying) retry.focus();
        retrying = false;
    }
    const color = role => getComputedStyle(document.documentElement).getPropertyValue('--color-' + role).trim();
    function eventFor(row) {
        if (!/^[1-9]\d*$/.test(row?.id) || !row.start || !row.title) throw new Error('Invalid examination');
        const tone = row.status === 'completed' ? 'success' : row.status === 'cancelled' ? 'danger'
            : row.status === 'pending' ? 'warning' : 'info';
        return {
            id:row.id, title:row.title, start:row.start, allDay:true, url:recordUrl(row,calendar.view),
            backgroundColor:color(tone+'-soft'), borderColor:color(tone+'-soft'), textColor:color(tone),
            extendedProps:{row}
        };
    }
    async function load(range, success, failure) {
        activeFetch?.abort();
        const request = activeFetch = new AbortController();
        const timeout = setTimeout(() => request.abort(), 12000);
        let access = '';
        const url = new URL(config.url, location.href);
        url.searchParams.set('start',range.startStr);
        url.searchParams.set('end',range.endStr);
        loading.hidden = false;
        error.hidden = true;
        count.textContent = '';
        try {
            const response = await fetch(url, {
                credentials:'same-origin', redirect:'error', signal:request.signal,
                headers:{...window.StudioHeaders,'X-Requested-With':'XMLHttpRequest',Accept:'application/json'}
            });
            const data = await response.json().catch(() => null);
            access = window.StudioAccessMessage?.(error, response.status, data)
                || (response.status === 401 ? error.dataset.session : response.status === 403 ? error.dataset.forbidden : '');
            if (!response.ok || !data || typeof data !== 'object' || data.error) throw new Error();
            // CI adds the current CSRF token to some JSON lists, including an empty list.
            const events = Object.entries(data).filter(([key]) => key !== 'csrf_token').map(([,row]) => eventFor(row));
            if (request !== activeFetch) return;
            success(events);
            if (returnRecord || selectedDay) {
                // A view change can render the cached row before the new feed replaces it.
                const targetDay = selectedDay;
                const id = returnRecord;
                selectedDay = returnRecord = null;
                requestAnimationFrame(() => {
                    if (request !== activeFetch) return;
                    const row = [...root.querySelectorAll('[data-exam-record]')].find(link => id
                        ? link.dataset.examRecord === id : link.dataset.examDay === targetDay);
                    const target = row && getComputedStyle(row).visibility === 'hidden'
                        ? row.closest('[data-date]')?.querySelector('.fc-more-link') : row;
                    (target || count).focus();
                });
            }
            count.textContent = events.length ? labels.count.replace('{count}',String(events.length)) : labels.empty;
            if (retrying) count.focus();
            retrying = false;
        } catch (problem) {
            if (request !== activeFetch) return;
            failure(problem);
            failed(access);
        } finally {
            clearTimeout(timeout);
            if (request === activeFetch) loading.hidden = true;
        }
    }
    function eventContent(info) {
        const {row} = info.event.extendedProps;
        // Month cells already provide a native anchor. Custom list content replaces that anchor.
        const list = info.view.type === views.list;
        const content = document.createElement(list ? 'a' : 'span');
        if (list) content.href = recordUrl(row,info.view);
        content.className = 'exam-event';
        const identity = document.createElement('bdi');
        identity.textContent = row.title;
        const detail = document.createElement('span');
        const summary = [row.patient_number, labels.statuses[row.status]];
        if (list) {
            summary.push(row.examination_id, labels.types[row.examination_type]);
            if (typeof row.signed === 'boolean') summary.push(row.signed ? labels.signed : labels.unsigned);
        }
        for (const value of summary.filter(Boolean)) {
            const text = document.createElement('bdi');
            text.textContent = value;
            detail.append(text);
        }
        content.append(identity,detail);
        return {domNodes:[content]};
    }
    function place(info) {
        const row = info.event.extendedProps.row;
        const anchor = info.el.matches('a') ? info.el : info.el.querySelector('a[href]');
        if (!anchor) return;
        anchor.href = recordUrl(row,info.view);
        const label = [row.title,row.patient_number,row.examination_id,labels.statuses[row.status]];
        if (typeof row.signed === 'boolean') label.push(row.signed ? labels.signed : labels.unsigned);
        anchor.setAttribute('aria-label', label.filter(Boolean).join(' · '));
        anchor.dataset.examRecord = row.id;
        anchor.dataset.examDay = row.start;
    }

    retry.addEventListener('click', () => {
        if (!calendar) return location.reload();
        retrying = true;
        calendar.refetchEvents();
    });
    if (!window.FullCalendar) return failed();
    calendar = new FullCalendar.Calendar(root, {
        initialView, initialDate, now:config.today, locale:config.locale, direction:config.locale === 'ar' ? 'rtl' : 'ltr',
        buttonIcons:false, headerToolbar:{start:'prev,next today',center:'title',end:'dayGridMonth,dayGridWeek,listWeek'},
        buttonText:{prev:labels.prev,next:labels.next,today:labels.today,month:labels.month,week:labels.week,list:labels.agenda},
        buttonHints:{prev:labels.prev,next:labels.next,today:labels.today}, viewHint:'$0',
        moreLinkHint:labels.more, moreLinkText:n => compact ? String(n) : '+' + n, closeHint:labels.close,
        moreLinkClick(info) {
            selectedDay = info.jsEvent.target.closest('[data-date]')?.dataset.date;
            return views.list;
        },
        moreLinkDidMount({el, num}) {
            const day = el.closest('[data-date]')?.dataset.date;
            el.setAttribute('aria-label',[labels.more,num,day].filter(Boolean).join(' · '));
        },
        timeHint:labels.date, eventHint:labels.reference, displayEventTime:false,
        height:'auto', handleWindowResize:false, noEventsContent:labels.empty, allDayText:labels.allDay, dayMaxEvents:compact ? 0 : 5,
        dayHeaderFormat:{weekday:compact ? 'narrow' : 'short'}, lazyFetching:false,
        editable:false, eventDisplay:'block', events:load, eventClick:showDetails, eventDidMount:place, eventContent,
        datesSet({view}) {
            const date = calendar.formatIso(calendar.getDate(), {omitTime:true});
            const target = locationFor(view,date);
            const here = new URL(location.href);
            here.search = target.split('?')[1];
            history.replaceState(history.state, '', here);
            if (create) {
                const url = new URL(create.href);
                url.searchParams.set('return_to', target);
                create.href = url.href;
            }
        }
    });
    calendar.render();
    // Resize with the containing workspace. FullCalendar's delayed window
    // listener otherwise leaves the last days outside a shrinking phone view.
    let previousWidth;
    new ResizeObserver(([entry]) => {
        const width = entry.contentRect.width;
        const nextCompact = compactGrid();
        if (compact === nextCompact && width === previousWidth) return;
        previousWidth = width;
        if (compact === nextCompact) {
            calendar.updateSize();
            return;
        }
        compact = nextCompact;
        calendar.batchRendering(() => {
            calendar.setOption('dayMaxEvents',compact ? 0 : 5);
            calendar.setOption('dayHeaderFormat',{weekday:compact ? 'narrow' : 'short'});
        });
    }).observe(root);
})();
