<script>
document.addEventListener('DOMContentLoaded', function() {
    const calendarEl = document.getElementById('calendar');
    const loadingIndicator = document.getElementById('loading-indicator');
    const searchFilter = document.getElementById('calendarSearchFilter');
    const statusFilter = document.getElementById('calendarStatusFilter');
    const typeFilter = document.getElementById('calendarTypeFilter');
    const clearFilters = document.getElementById('calendarClearFilters');
    const detailsModal = document.getElementById('appointmentCalendarDetailsModal');
    const isRtl = <?= $isRtl ? 'true' : 'false' ?>;
    const locale = <?= json_encode(service('request')->getLocale() === 'ar' ? 'ar' : 'en') ?>;
    if (!window.FullCalendar) return;
    document.getElementById('calendar-grid').hidden = false;
    document.getElementById('calendar-fallback').hidden = true;
    document.getElementById('calendar-daily').hidden = true;
    document.querySelector('.calendar-workspace').classList.add('calendar-enhanced');
    // Seven days, the time gutter and two simultaneous bookings must fit.
    // Measure the actual column, including a wide sidebar or enlarged type.
    const useCalendarList = () => calendarEl.getBoundingClientRect().width
        < 58 * parseFloat(getComputedStyle(document.documentElement).fontSize);
    const isCompactViewport = useCalendarList();
    let calendarLayoutCompact = isCompactViewport;
    const getCalendarHeight = function() {
        const viewportHeight = window.innerHeight || document.documentElement.clientHeight || 720;
        const compact = window.matchMedia('(max-width: 768px)').matches;
        const offset = compact ? 210 : 260;
        const minHeight = compact ? 560 : 520;
        const maxHeight = compact ? 680 : 700;
        return Math.max(minHeight, Math.min(maxHeight, viewportHeight - offset));
    };
    const appointmentI18n = {
        loadFailed: '<?= esc(lang('UI.appointmentCalendarLoadFailed'), 'js') ?>',
        statusLabel: '<?= esc(lang('UI.appointmentStatusLabel'), 'js') ?>',
        roomLabel: '<?= esc(lang('ClinicRooms.required'), 'js') ?>',
        doctorLabel: '<?= esc(lang($dynamicMode?'UI.appointmentDoctorLabel':'UI.appointmentChairLabel'), 'js') ?>',
        durationSuffix: '<?= esc(lang('UI.patientMinutes'), 'js') ?>',
        unknown: '<?= esc(lang('UI.appointmentUnknownCreator'), 'js') ?>',
        statuses: Object.fromEntries(Array.from(statusFilter.options, option => [option.value, option.text])),
        types: Object.fromEntries(Array.from(typeFilter.options, option => [option.value, option.text]))
    };
    let calendarDetailsTrigger = null;
    let loadedRange = '';
    let loadedEvents = null;
    let eventRequest = 0, eventAbort = null;
    
    const dayField = document.getElementById('calendar-date');
    const modes = compact => compact ? 'listDay,listWeek,dayGridMonth,timeGridDay' : 'dayGridMonth,timeGridWeek,timeGridDay,listDay';
    // Strip the two known suffixes. Splitting on the first dash truncated
    // a patient's actual name and printed the English type again in Arabic.
    function patientName(event) {
        let title = String(event.title || '');
        for (const suffix of [event.doctor_name, event.appointment_type]) {
            if (suffix && title.endsWith(' - ' + suffix)) title = title.slice(0, -3 - suffix.length);
        }
        return title || appointmentI18n.unknown;
    }
    function recordHref(event) {
        const url = new URL(<?= json_encode(rtrim(base_url('appointment'),'/').'/') ?> + event.id);
        url.searchParams.set('return_to', dayTarget(String(event.start).slice(0,10)));
        return url.href;
    }
    // Use the displayed civil day. UTC conversion can move a clinic date back one day.
    function localDay(date, delta = 0) {
        const day = new Date(date);
        day.setDate(day.getDate() + delta);
        return [day.getFullYear(), ('0' + (day.getMonth()+1)).slice(-2), ('0' + day.getDate()).slice(-2)].join('-');
    }

    let savedTerm = searchFilter.value.trim();
    let searchRef = <?= json_encode($calendarFilters['search_ref']) ?>;
    let searchRequest = null;
    let renderedDay = null;
    function dayTarget(date) {
        const params = new URLSearchParams({date, mode:'grid'});
        if (searchRef && savedTerm === searchFilter.value.trim()) params.set('search_ref', searchRef);
        if (typeFilter.value) params.set('type', typeFilter.value);
        if (statusFilter.value) params.set('status', statusFilter.value);
        return 'appointment/calendar?' + params;
    }

    function syncDay() {
        const date = calendar.getDate();
        const chosen = localDay(date);
        const target = dayTarget(chosen);
        const root = <?= json_encode(rtrim(base_url(),'/').'/') ?>;
        history.replaceState(history.state, '', root + target);
        // A filter change must not erase a different, unsubmitted date.
        if (chosen !== renderedDay) dayField.value = chosen;
        renderedDay = chosen;
        for (const [selector, delta] of [['[data-calendar-prev]',-1],['[data-calendar-next]',1],
                ['[data-calendar-mode]',0],['[data-calendar-list]',0],['#calendarClearFilters',0]]) {
            const link = document.querySelector(selector);
            if (!link) continue;
            const url = new URL(link.href);
            url.searchParams.set('date', localDay(date, delta));
            if (link !== clearFilters) {
                url.searchParams.delete('search');
                if (searchRef && savedTerm === searchFilter.value.trim()) url.searchParams.set('search_ref', searchRef);
                else url.searchParams.delete('search_ref');
                for (const field of [statusFilter, typeFilter]) {
                    if (field === typeFilter && link.hasAttribute('data-calendar-list')) continue;
                    if (field.value.trim()) url.searchParams.set(field.name, field.value.trim());
                    else url.searchParams.delete(field.name);
                }
            }
            link.href = url;
        }
        const dialog = document.getElementById('booking-create-dialog');
        if (dialog?.open) return;
        if (dialog) {
            dialog.dataset.returnContext = target;
            const dateInput = dialog.querySelector('#appointmentDate');
            if (dateInput) dateInput.defaultValue = chosen;
            dialog.querySelector('[name=return_to]').defaultValue = target;
        }
        for (const link of [document.querySelector('[data-calendar-book]'), dialog?.querySelector('footer>a')]) {
            if (!link) continue;
            const url = new URL(link.href);
            url.searchParams.set('date', chosen);
            url.searchParams.set('return_to', target);
            link.href = url;
        }
    }
    const clinicTime = new Date(<?= json_encode($calendar_now ?? $chosenDate.'T00:00:00') ?>).getTime();
    const mounted = performance.now();
    const calendar = new FullCalendar.Calendar(calendarEl, {
        initialDate: <?= json_encode($chosenDate) ?>,
        now: () => new Date(clinicTime + performance.now() - mounted),
        datesSet: syncDay,
        initialView: isCompactViewport ? 'listDay' : 'timeGridWeek',
        locale: locale,
        direction: isRtl ? 'rtl' : 'ltr',
        navLinks: true,
        navLinkDayClick: 'listDay',
        buttonIcons: false,
        buttonText: { prev: '<?= esc(lang('Studio.previous'),'js') ?>', next: '<?= esc(lang('Studio.next'),'js') ?>', listDay: '<?= esc(lang('Studio.calendarAgenda'),'js') ?>' },
        headerToolbar: {
            left: 'prev,next today',
            center: 'title',
            right: modes(isCompactViewport)
        },
        events: function(info, successCallback, failureCallback) {
            document.getElementById('calendar-error').hidden = true;
            calendarEl.setAttribute('aria-busy','true');
            // Show loading indicator
            if (loadingIndicator) {
                loadingIndicator.classList.remove('hidden');
            }
            
            eventAbort?.abort();
            const request = ++eventRequest;
            eventAbort = new AbortController();
            const controller = eventAbort, requestTimeout = setTimeout(() => controller.abort(), 12000);
            const startDate = info.startStr;
            const endDate = info.endStr;
            
            const range = startDate + '/' + endDate;
            const eventUrl = new URL(<?= json_encode(base_url('appointment/calendar-events')) ?>);
            eventUrl.search = new URLSearchParams({start:startDate,end:endDate});
            const fetchEvents = loadedRange === range && loadedEvents !== null ? Promise.resolve(loadedEvents) : fetch(eventUrl, {
                method: 'GET',
                signal: controller.signal,
                credentials: 'same-origin',
                headers: {
                    ...window.StudioHeaders,
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
            })
            .then(response => {
                if (response.redirected || response.status === 401 || response.status === 403) {
                    loadedEvents = null;
                    loadedRange = '';
                    calendar.removeAllEvents();
                    if (detailsModal?.open) detailsModal.close();
                }
                if (!response.ok || response.redirected) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }
                return response.json();
            })
            ;
            fetchEvents.then(data => {
                if (request !== eventRequest) { successCallback([]); return; }
                if (data && data.error) throw new Error(String(data.error));
                loadedRange = range;
                loadedEvents = data;
                // Refresh CSRF token if present
                if (data.csrf_token && window.refreshCsrfToken) {
                    window.refreshCsrfToken(data.csrf_token);
                }

                // Handle both array and object responses
                let eventsData = [];
                if (Array.isArray(data)) {
                    eventsData = data;
                } else if (typeof data === 'object' && data !== null) {
                    // Filter out csrf_token and keep only event objects
                    eventsData = Object.values(data).filter(item => 
                        typeof item === 'object' && item !== null && item.hasOwnProperty('id')
                    );
                }
                
                const events = eventsData.filter(eventMatchesCalendarFilters).map(event => ({
                    id: event.id,
                    title: patientName(event),
                    start: event.start,
                    end: event.end,
                    backgroundColor: getStatusColor(event.status),
                    borderColor: getStatusColor(event.status),
                    textColor: getComputedStyle(document.documentElement).getPropertyValue('--color-on-frame').trim(),
                    url: recordHref(event),
                    extendedProps: {
                        status: event.status,
                        patient_id: event.patient_id,
                        appointment_type: event.appointment_type || '',
                        duration: event.duration || '',
                        doctor_name: Number(event.provider_user_id) > 0 ? (event.doctor_name ? event.doctor_name + ' - ' : '') + '#' + Number(event.provider_user_id) : (event.doctor_name || ''),
                        room_id: event.room_id ?? null,
                        room_name_snapshot: event.room_name_snapshot ?? null,
                        room_label: event.room_label || '',
                        booked_by: event.booked_by || ''
                    }
                }));
                
                successCallback(events);
            })
            .catch(error => {
                if (request !== eventRequest) { failureCallback(error); return; }
                console.error('Error loading calendar events:', error);
                
                // Show error message
                showError(appointmentI18n.loadFailed);
                
                failureCallback(error);
            })
            .finally(() => {
                clearTimeout(requestTimeout);
                if (request !== eventRequest) return;
                calendarEl.setAttribute('aria-busy','false');
                // Hide loading indicator
                if (loadingIndicator) {
                    loadingIndicator.classList.add('hidden');
                }
            });
        },
        eventClick: function(info) {
            if (info.jsEvent.ctrlKey || info.jsEvent.metaKey || info.jsEvent.shiftKey || info.jsEvent.altKey) return;
            info.jsEvent.preventDefault();
            openAppointmentDetailsModal(info.event, info.jsEvent.target.closest('a') || info.el);
        },
        dateClick: function(info) {
            <?php if (!$v4Can('appointments','create')): ?>return;<?php endif; ?>
            const rawDate = String(info.dateStr || '');
            const parts = rawDate.split('T');
            const appointmentDate = (parts[0] || rawDate).slice(0, 10);
            const appointmentTime = parts[1] ? parts[1].slice(0, 5) : '';
            const url = new URL(`<?= base_url('appointment/create') ?>`, window.location.origin);
            if (appointmentDate) {
                url.searchParams.set('date', appointmentDate);
                url.searchParams.set('appointment_date', appointmentDate);
            }
            if (appointmentTime) {
                url.searchParams.set('appointment_time', appointmentTime);
            }
            const returnTo = /^\d{4}-\d{2}-\d{2}$/.test(appointmentDate)
                ? dayTarget(appointmentDate)
                : <?= json_encode($returnToContext) ?>;
            url.searchParams.set('return_to', returnTo);

            window.location.assign(url.toString());
        },
        eventContent: function(info) {
            return { domNodes: [buildAppointmentEventNode(info)] };
        },
        eventDidMount: function(info) {
            // Add tooltip with appointment details
            const event = info.event;
            const doctorLine = event.extendedProps.doctor_name ? `\n${appointmentI18n.doctorLabel}: ${event.extendedProps.doctor_name}` : '';
            const roomLine = event.extendedProps.room_label ? `\n${appointmentI18n.roomLabel}: ${event.extendedProps.room_label}` : '';
            const tooltip = `${event.title}\n${appointmentI18n.statusLabel}: ${formatStatus(event.extendedProps.status)}${doctorLine}${roomLine}\n<?= esc(lang('UI.patientView'), 'js') ?>`;
            info.el.setAttribute('title', tooltip);
        },
        height: isCompactViewport ? 'auto' : getCalendarHeight(),
        contentHeight: isCompactViewport ? 'auto' : getCalendarHeight() - 118,
        expandRows: false,
        aspectRatio: 1.45,
        dayMaxEvents: 5,
        eventMinHeight: 22,
        slotEventOverlap: false,
        moreLinkClick: 'listDay',
        eventDisplay: 'block',
        nowIndicator: true,
        stickyHeaderDates: true,
        stickyFooterScrollbar: true,
        scrollTimeReset: false,
        businessHours: {
            daysOfWeek: <?= json_encode($calendarBusinessDays) ?>,
            startTime: <?= json_encode($calendarWorkingStart) ?>,
            endTime: <?= json_encode($calendarWorkingEnd) ?>
        },
        views: {
            listWeek: { buttonText: '<?= esc(lang('Studio.calendarWeek'),'js') ?>' },
            dayGridMonth: {
                dayHeaderFormat: { weekday:isCompactViewport ? 'narrow' : 'short' },
                dayMaxEvents: isCompactViewport ? 0 : 5,
                moreLinkClick: 'listDay',
                moreLinkContent: info => isCompactViewport ? String(info.num) : info.text
            },
            timeGridWeek: {
                dayMaxEventRows: false
            },
            timeGridDay: {
                dayMaxEventRows: false
            }
        },
        slotDuration: '00:15:00',
        slotLabelInterval: '00:30:00',
        eventTimeFormat: {
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
                numberingSystem: 'latn'
        },
        slotLabelFormat: {
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
                numberingSystem: 'latn'
        },
        scrollTime: <?= json_encode($calendarWorkingStart) ?>,
        slotMinTime: <?= json_encode($calendarSlotMin) ?>,
        slotMaxTime: <?= json_encode($calendarSlotMax) ?>
    });
    
    calendar.render();

    let calendarResizeTimer;
    window.addEventListener('resize', function() {
        clearTimeout(calendarResizeTimer);
        calendarResizeTimer = setTimeout(function() {
            const nextHeight = getCalendarHeight();
            const compact = useCalendarList();
            if (compact !== calendarLayoutCompact) {
                calendar.setOption('headerToolbar',{left:'prev,next today',center:'title',right:modes(compact)});
                calendarLayoutCompact=compact;
            }
            calendar.setOption('height', compact ? 'auto' : nextHeight);
            calendar.setOption('contentHeight', compact ? 'auto' : nextHeight - 118);
            if (compact && calendar.view.type === 'timeGridWeek') calendar.changeView('listWeek');
        }, 120);
    });

    // Filter the loaded range locally. Only the explicit form or a changed search
    // term needs the server, so patient names stay out of routes and return links.
    function applyLocalFilters() {
        syncDay();
        calendar.refetchEvents();
    }
    for (const control of [statusFilter, typeFilter]) control.addEventListener('change', applyLocalFilters);
    const memoryNotice = document.getElementById('calendar-search-warning');
    searchFilter.addEventListener('input', () => {
        searchRequest?.abort();
        memoryNotice.hidden = true;
    });
    searchFilter.addEventListener('input', debounce(async () => {
        const term = searchFilter.value.trim();
        if (!term) { savedTerm = ''; searchRef = null; }
        applyLocalFilters();
        if (term === savedTerm) return;
        const controller = new AbortController();
        searchRequest = controller;
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const form = searchFilter.form;
            const response = await fetch(form.action, {
                method: 'POST', credentials: 'same-origin', body: new FormData(form),
                signal: controller.signal,
                headers: {...window.StudioHeaders, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'}
            });
            if (response.status === 403) {
                loadedEvents = null;
                loadedRange = '';
                calendar.removeAllEvents();
            }
            if (!response.ok || response.redirected) throw new Error();
            const result = await response.json();
            if (controller !== searchRequest || controller.signal.aborted || term !== searchFilter.value.trim()) return;
            if (!/^[a-f0-9]{32}$/.test(result.search_ref)) throw new Error();
            savedTerm = term;
            searchRef = result.search_ref;
            syncDay();
            for (const event of calendar.getEvents()) {
                event.setProp('url', recordHref({id:event.id, start:localDay(event.start)}));
            }
        } catch {
            if (controller === searchRequest && term === searchFilter.value.trim()) memoryNotice.hidden = false;
        } finally {
            clearTimeout(timeout);
        }
    }, 240));

    function refreshCalendar() { loadedRange = ''; loadedEvents = null; calendar.refetchEvents(); }
    document.addEventListener('studio:appointment-created',refreshCalendar);
    document.getElementById('calendar-retry')?.addEventListener('click', refreshCalendar);
    document.getElementById('calendar-refresh')?.addEventListener('click', refreshCalendar);
    // Moving between controls must not refetch the calendar.
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshCalendar();
    });
    document.querySelectorAll('[data-calendar-details-close]').forEach(button => button.addEventListener('click', () => detailsModal.close()));
    detailsModal?.addEventListener('close', function() {
        if (detailsModal.open) return;
        window.StudioReturnFocus(detailsModal, calendarDetailsTrigger, document.getElementById('calendar-refresh'));
        calendarDetailsTrigger = null;
    });
    function getStatusColor(status) {
        const roles = {scheduled:'--color-action',confirmed:'--color-frame',completed:'--color-ink-muted',cancelled:'--color-danger',no_show:'--color-warning',arrived:'--color-info',ready:'--color-action',in_chair:'--color-frame-raised',checkout:'--color-frame-deep'};
        return getComputedStyle(document.documentElement).getPropertyValue(roles[status] || '--color-ink-muted').trim();
    }
    function getStatusClasses(status) {
        return 'calendar-status calendar-status--' + (['scheduled','confirmed','completed','cancelled','no_show','arrived','ready','in_chair','checkout'].includes(status) ? status : 'unknown');
    }
    function formatStatus(status) {
        const key = String(status || '').toLowerCase();
        if (['scheduled','confirmed'].includes(key) && appointmentI18n.statuses.booked) return appointmentI18n.statuses.booked;
        if (appointmentI18n.statuses[key]) {
            return appointmentI18n.statuses[key];
        }
        return key.replace(/_/g, ' ').replace(/\b\w/g, function(letter) {
            return letter.toUpperCase();
        });
    }

    function formatAppointmentType(type) {
        const normalized = String(type || '').toLowerCase().replace(/\s+/g, '_');
        return appointmentI18n.types[normalized] || type || appointmentI18n.unknown;
    }

    function formatModalDate(dateValue) {
        if (!dateValue) return '';
        try {
            return new Intl.DateTimeFormat(locale === 'ar' ? 'ar' : 'en', {
                numberingSystem: 'latn',
                weekday: 'short',
                year: 'numeric',
                month: 'short',
                day: 'numeric'
            }).format(dateValue);
        } catch (error) {
            return String(dateValue);
        }
    }

    function formatModalTime(dateValue) {
        if (!dateValue) return '';
        try {
            return new Intl.DateTimeFormat('en', {
                hour: '2-digit',
                minute: '2-digit',
                hour12: false,
                numberingSystem: 'latn'
            }).format(dateValue);
        } catch (error) {
            return String(dateValue);
        }
    }

    function setDetailsText(id, value) {
        const target = document.getElementById(id);
        if (target) {
            target.textContent = value || appointmentI18n.unknown;
        }
    }

    function openAppointmentDetailsModal(event, trigger) {
        if (!detailsModal || !event) return;
        calendarDetailsTrigger = trigger || document.activeElement;

        const props = event.extendedProps || {};
        const linkTo = path => {
            const url = new URL(path, <?= json_encode(rtrim(base_url(),'/').'/') ?>);
            url.searchParams.set('return_to', dayTarget(localDay(event.start)));
            return url.href;
        };
        const appointmentUrl = linkTo('appointment/' + event.id);
        const patientUrl = props.patient_id ? linkTo('patient/' + props.patient_id) : '#';
        const editUrl = linkTo('appointment/' + event.id + '/edit');
        const start = event.start;
        const end = event.end;
        const timeRange = [formatModalTime(start), formatModalTime(end)].filter(Boolean).join(' - ');
        const name = event.title || appointmentI18n.unknown;

        setDetailsText('appointmentCalendarDetailsSubtitle', `#${event.id}`);
        setDetailsText('appointmentCalendarDetailsTime', timeRange);
        setDetailsText('appointmentCalendarDetailsDate', formatModalDate(start));
        setDetailsText('appointmentCalendarDetailsPatient', name);
        setDetailsText('appointmentCalendarDetailsType', formatAppointmentType(props.appointment_type || ''));
        setDetailsText('appointmentCalendarDetailsDoctor', props.doctor_name || '');
        setDetailsText('appointmentCalendarDetailsRoom', props.room_label || '');
        setDetailsText('appointmentCalendarDetailsDuration', props.duration ? `${props.duration} ${appointmentI18n.durationSuffix}` : '');
        setDetailsText('appointmentCalendarDetailsBookedBy', props.booked_by || '');

        const statusEl = document.getElementById('appointmentCalendarDetailsStatus');
        if (statusEl) {
            statusEl.className = getStatusClasses(props.status);
            statusEl.textContent = formatStatus(props.status);
        }

        const openLink = document.getElementById('appointmentCalendarDetailsOpenLink');
        const editLink = document.getElementById('appointmentCalendarDetailsEditLink');
        const patientLink = document.getElementById('appointmentCalendarDetailsPatientLink');
        if (openLink) openLink.href = appointmentUrl;
        if (editLink) editLink.href = editUrl;
        if (patientLink) {
            patientLink.href = patientUrl;
            patientLink.classList.toggle('hidden', !props.patient_id);
        }

        detailsModal.showModal();
    }

    function eventMatchesCalendarFilters(event) {
        const selectedStatus = statusFilter ? statusFilter.value : '';
        const selectedType = typeFilter ? typeFilter.value : '';
        const searchTerm = searchFilter ? searchFilter.value.trim().toLowerCase() : '';
        const eventStatus = String(event.status || '');
        const eventType = String(event.appointment_type || '').toLowerCase().replace(/\s+/g, '_');

        if (selectedStatus && (selectedStatus === 'booked' ? !['confirmed','scheduled'].includes(eventStatus) : eventStatus !== selectedStatus)) {
            return false;
        }

        if (selectedType && eventType !== selectedType) {
            return false;
        }

        if (searchTerm) {
            const haystack = [
                event.title,
                event.appointment_type,
                formatAppointmentType(event.appointment_type),
                formatStatus(event.status),
                event.status,
                event.doctor_name,
                event.room_label,
                event.booked_by
            ].filter(Boolean).join(' ').toLowerCase();

            if (!haystack.includes(searchTerm)) {
                return false;
            }
        }

        return true;
    }

    function debounce(callback, wait) {
        let timeoutId;
        return function() {
            window.clearTimeout(timeoutId);
            timeoutId = window.setTimeout(callback, wait);
        };
    }

    function buildAppointmentEventNode(info) {
        const event = info.event;
        const wrapper = document.createElement(info.view?.type.startsWith('list') ? 'a' : 'div');
        // FullCalendar v5 list events with a URL require an actual anchor for native click/keyboard handling.
        if (wrapper.tagName === 'A' && /^[1-9]\d*$/.test(String(event.id))) wrapper.href = event.url;
        wrapper.className = 'appointment-calendar-event';
        wrapper.dir = isRtl ? 'rtl' : 'ltr';

        const time = document.createElement('div');
        time.className = 'appointment-calendar-event__time';
        time.dir = 'ltr';
        time.textContent = info.view?.type === 'timeGridWeek'
            ? formatEventTime(event.start) : info.timeText || formatEventTime(event.start);
        wrapper.appendChild(time);

        const title = document.createElement('div');
        title.className = 'appointment-calendar-event__title';
        title.dir = 'auto';
        title.textContent = event.title || '';
        wrapper.appendChild(title);
        if (info.view?.type === 'timeGridWeek' && event.extendedProps.room_label) {
            const room = document.createElement('bdi');
            room.className = 'appointment-calendar-event__room';
            room.dir = 'auto';
            room.textContent = event.extendedProps.room_label;
            wrapper.appendChild(room);
        }

        const meta = document.createElement('div');
        meta.className = 'appointment-calendar-event__meta';

        const duration = event.extendedProps.duration ? `${event.extendedProps.duration} ${appointmentI18n.durationSuffix}` : '';
        const status = event.extendedProps.status || '';
        const doctor = event.extendedProps.doctor_name || '';

        [formatAppointmentType(event.extendedProps.appointment_type), duration, formatStatus(status), doctor].filter(Boolean).forEach(function(value) {
            const pill = document.createElement('span');
            pill.className = 'appointment-calendar-event__pill';
            pill.dir = 'auto';
            pill.textContent = value;
            meta.appendChild(pill);
        });

        if (event.extendedProps.room_label) {
            const pill = document.createElement('span');
            pill.className = 'appointment-calendar-event__pill';
            const room = document.createElement('bdi');
            room.textContent = event.extendedProps.room_label;
            pill.append(appointmentI18n.roomLabel + ': ', room);
            meta.appendChild(pill);
        }
        if (meta.childNodes.length > 0) {
            wrapper.appendChild(meta);
        }

        return wrapper;
    }

    function formatEventTime(date) {
        if (!(date instanceof Date)) {
            return '';
        }

        return date.toLocaleTimeString(locale, {
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
                numberingSystem: 'latn'
        });
    }
    
    function showError(message) {
        const notice = document.getElementById('calendar-error');
        notice.hidden = false;
        notice.querySelector('span').textContent = message;
    }
});
</script>
