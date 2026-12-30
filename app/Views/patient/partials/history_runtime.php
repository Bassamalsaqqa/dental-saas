<script>
    const patientMiniOdontogramData = <?= json_encode(array_values($odontogram ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    function initPatientMiniOdontogramPreview() {
        const wrapper = document.querySelector('.patient-odontogram-mini-svg');
        if (!wrapper) {
            return;
        }

        const svg = wrapper.querySelector('svg');
        if (!svg) {
            return;
        }

        const conditionColors = <?= json_encode(\App\Services\ChartEvidence::COLORS) ?>;
        const nativeShapes = <?= json_encode(\App\Services\ChartEvidence::SHAPES) ?>;
        for (const row of patientMiniOdontogramData) {
            if (row.condition_type === 'healthy') continue;
            const key = Number(row.tooth_number);
            const group = svg.querySelector('#tooth-' + key);
            const base = group?.querySelectorAll('path, polygon, rect, circle, ellipse')[nativeShapes[(key - 1) % 8]];
            if (!base) continue;
            const overlay = base.cloneNode(true);
            overlay.removeAttribute('id');
            overlay.setAttribute('class', 'tooth-overlay');
            overlay.setAttribute('fill', conditionColors[row.condition_type]);
            overlay.setAttribute('opacity', '0.28');
            group.appendChild(overlay);
        }
    }

    // Global variables for filtering
    const patientProfileUrl = new URL(window.location.href);
    const requestedPatientTab = patientProfileUrl.searchParams.get('tab');
    let currentTab = 'details';

    document.addEventListener('DOMContentLoaded', function() {
        initPatientMiniOdontogramPreview();
        // Add event listeners
        document.getElementById('historySearch').addEventListener('input', filterHistory);
        document.getElementById('historySearch').addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); applyHistoryFilters(); } });
        document.getElementById('startDate').addEventListener('change', filterHistory);
        document.getElementById('endDate').addEventListener('change', filterHistory);
        const patientTabs = Array.from(document.querySelectorAll('.tab-button'));
        const patientPanels = Array.from(document.querySelectorAll('.tab-content'));

        patientPanels.forEach((panel) => {
            if (!panel.hasAttribute('role')) {
                panel.setAttribute('role', 'tabpanel');
            }
            const tabName = panel.id.replace('-content', '');
            panel.setAttribute('aria-labelledby', `${tabName}-tab`);
        });

        patientTabs.forEach((tab, index) => {
            tab.addEventListener('keydown', (event) => {
                if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
                    return;
                }

                event.preventDefault();
                const step = document.documentElement.dir === 'rtl' ? -1 : 1;
                let nextIndex = index;
                if (event.key === 'ArrowRight') {
                    nextIndex = (index + step + patientTabs.length) % patientTabs.length;
                } else if (event.key === 'ArrowLeft') {
                    nextIndex = (index - step + patientTabs.length) % patientTabs.length;
                } else if (event.key === 'Home') {
                    nextIndex = 0;
                } else if (event.key === 'End') {
                    nextIndex = patientTabs.length - 1;
                }

                patientTabs[nextIndex]?.focus();
            });
        });

        const validTabs = patientTabs
            .map(tab => tab.id.replace('-tab', ''))
            .filter(Boolean);

        let initialTab = 'details';
        if (requestedPatientTab && validTabs.includes(requestedPatientTab)) {
            initialTab = requestedPatientTab;
        }

        if (window.StudioDialogs?.submitConfirm) {
            document.querySelectorAll('[data-remove-file]').forEach(button => {
                button.addEventListener('click', window.StudioDialogs.submitConfirm);
                button.disabled = false;
            });
        }

        const shouldOpenContracts = <?= json_encode((bool) session('contracts_flash')) ?>;
        if (!requestedPatientTab && shouldOpenContracts && validTabs.includes('contracts')) {
            initialTab = 'contracts';
        }

        showTab(initialTab);
        // Restore focus only for an intentional server-backed tab switch.
        try {
            const pending = JSON.parse(sessionStorage.getItem('patientHistorySwitch'));
            sessionStorage.removeItem('patientHistorySwitch');
            if (pending?.context && pending.context === window.StudioHeaders?.['X-Studio-Context']
                && pending.path === location.pathname && pending.tab === initialTab && initialTab === requestedPatientTab) {
                const tab = patientSectionTarget(document.getElementById(initialTab + '-tab'));
                tab?.focus({preventScroll:true});
                if (Number.isFinite(pending.top)) {
                    window.scrollTo({top:pending.top, behavior:'instant'});
                }
                tab?.scrollIntoView({block:'nearest', behavior:'instant'});
                return;
            }
        } catch {}
        // A direct record link should land on its content without stealing focus from a
        // recovered form, drawer, fragment target or browser Back restoration.
        if (performance.getEntriesByType('navigation')[0]?.type === 'back_forward') return;
        // A server-rendered pager targets the full tab even when the compact chooser is active.
        if (location.hash && !['#patient-section', '#' + initialTab + '-tab'].includes(location.hash)) return;
        const fileTarget = initialTab === 'attachments'
            ? document.querySelector('[data-file-feedback]') || document.querySelector('[data-file-selection]')
            : null;
        if (fileTarget || (initialTab !== 'details' && initialTab === requestedPatientTab)) {
            const target = fileTarget || patientSectionTarget(document.getElementById(initialTab + '-tab'));
            requestAnimationFrame(() => {
                if (document.activeElement !== document.body || !target?.getClientRects().length) return;
                target.focus({preventScroll:true});
                target.scrollIntoView({block:'start', behavior:'instant'});
            });
        }
    });

    function patientSectionTarget(tab) {
        const chooser = document.getElementById('patient-section');
        return chooser?.getClientRects().length ? chooser : tab;
    }

    function showTab(tabName, event = null) {
        if (event) document.dispatchEvent(new Event('studio:history-navigation'));
        event?.preventDefault?.();
        const panel = document.getElementById(tabName + '-content');
        const trigger = event?.target?.closest('[data-patient-tab]');
        const shortcut = trigger && trigger.getAttribute('role') !== 'tab';
        const deferredLedger = tabName === 'finances' && document.getElementById('finances-tab')?.hasAttribute('data-deferred-ledger');
        if (deferredLedger || (event && panel?.hasAttribute('data-deferred-history'))) {
            // Keep native history filters and the validated record return path.
            const url = new URL(deferredLedger ? location.href : panel.querySelector('a').href);
            if (deferredLedger) {
                url.searchParams.delete('attachment_id');
                url.searchParams.delete('history_before');
                url.searchParams.set('tab', 'finances');
                url.hash = '';
            }
            try {
                sessionStorage.setItem('patientHistorySwitch', JSON.stringify({
                    context: window.StudioHeaders?.['X-Studio-Context'], path: url.pathname, tab: tabName, top: shortcut ? null : window.scrollY,
                }));
            } catch {
                url.hash = patientSectionTarget(document.getElementById(tabName + '-tab'))?.id || '';
            }
            window.location.assign(url);
            return false;
        }
        const currentX = window.scrollX;
        const currentY = window.scrollY;
        currentTab = tabName;
        
        // Hide all tab contents
        const contents = document.querySelectorAll('.tab-content');
        contents.forEach(content => {
            content.classList.add('hidden');
            content.hidden = true;
        });
        
        // Remove active class from all tabs
        const tabs = document.querySelectorAll('.tab-button');
        tabs.forEach(tab => {
            tab.classList.remove('active');
            tab.setAttribute('aria-selected', 'false');
            tab.setAttribute('tabindex', '-1');
        });
        
        // Show selected tab content
        const selectedContent = document.getElementById(tabName + '-content');
        if (selectedContent) {
            selectedContent.classList.remove('hidden');
            selectedContent.hidden = false;
        }
        
        // Add active class to selected tab
        const selectedTab = document.getElementById(tabName + '-tab');
        if (selectedTab) {
            selectedTab.classList.add('active');
            selectedTab.setAttribute('aria-selected', 'true');
            selectedTab.setAttribute('tabindex', '0');
        }

        const nextUrl = new URL(window.location.href);
        nextUrl.searchParams.delete('file_result');
        if (tabName === 'attachments' && patientProfileUrl.searchParams.has('attachment_id')) {
            nextUrl.searchParams.set('attachment_id', patientProfileUrl.searchParams.get('attachment_id'));
        } else {
            nextUrl.searchParams.delete('attachment_id');
        }
        if (nextUrl.searchParams.get('tab') !== tabName) { nextUrl.searchParams.delete('history_before'); }
        // Reopening a resident continuation must keep the URL aligned with its rows.
        if (tabName === requestedPatientTab && patientProfileUrl.searchParams.has('history_before')) {
            nextUrl.searchParams.set('history_before', patientProfileUrl.searchParams.get('history_before'));
        }
        if (tabName === 'details') {
            nextUrl.searchParams.delete('tab');
        } else {
            nextUrl.searchParams.set('tab', tabName);
        }
        window.history.replaceState({}, '', nextUrl.toString());

        const historyControls = document.getElementById('historyControls');
        if (historyControls) {
            historyControls.classList.toggle('hidden', tabName === 'details');
        }
        
        if (tabName === 'finances' || (!isBoundedHistoryTab(tabName) && tabName !== 'details')) {
            filterTable(tabName);
        }
        if (shortcut) {
            const destination = document.getElementById(trigger.dataset.patientFocus) || patientSectionTarget(selectedTab);
            destination?.focus({preventScroll:true});
            destination?.scrollIntoView({block:'start', behavior:'instant'});
        } else if (event) {
            window.scrollTo({left:currentX, top:currentY, behavior:'instant'});
        }

        return false;
    }

    function isBoundedHistoryTab(tab) {
        return ['timeline', 'examinations', 'appointments', 'treatments'].includes(tab)
            || (tab === 'finances' && !!document.getElementById('ledger-pages'));
    }

    function historyFilters(defaults = false) {
        const value = id => document.getElementById(id)[defaults ? 'defaultValue' : 'value'].trim();
        const date = id => window.parseClinicDateToIso ? window.parseClinicDateToIso(value(id)) : value(id);
        return {q: value('historySearch'), start: date('startDate'), end: date('endDate')};
    }

    function validHistoryDates() {
        return window.validateClinicDates?.([document.getElementById('startDate'), document.getElementById('endDate')]) !== false;
    }

    function applyHistoryFilters() {
        if (!validHistoryDates()) return;
        document.dispatchEvent(new Event('studio:history-navigation'));
        if (currentTab !== 'finances' && !isBoundedHistoryTab(currentTab)) { filterHistory(); return; }
        const url = new URL(window.location.href);
        if (currentTab === 'finances') {
            url.pathname = new URL(document.getElementById('finances-content').dataset.historyUrl, location.href).pathname;
        }
        url.searchParams.set('tab', currentTab);
        url.searchParams.delete('history_before');
        url.searchParams.delete('history_ref');
        url.searchParams.delete('ledger_draft');
        url.searchParams.delete('ledger_page');
        url.searchParams.delete('ledger_query');
        for (const [field, value] of Object.entries(historyFilters())) {
            const key = 'history_' + field;
            if (value) { url.searchParams.set(key, value); } else { url.searchParams.delete(key); }
        }
        window.location.assign(url.toString());
    }

    function filterHistory() {
        if (isBoundedHistoryTab(currentTab)) { return; }
        if (currentTab !== 'details') {
            filterTable(currentTab);
        }
    }

    function filterTable(tabName) {
        // A paged search may now fit on one page. Its pending controls still await Search.
        const finance = tabName === 'finances';
        const paged = finance && isBoundedHistoryTab(tabName);
        const pending = finance && !!document.getElementById('finances-content')?.dataset.ledgerDraft;
        const {q, start, end} = historyFilters(paged || pending);
        const term = q.toLowerCase();
        function filterRows(rows, selector) {
            let visible = 0;
            for (const row of rows) {
                const cells = selector ? Array.from(row.querySelectorAll(selector)) : [];
                if (!cells.length && !row.textContent.trim()) continue;
                const day = row.dataset.date || cells[0]?.dataset.date || '';
                const inRange = !/^\d{4}-\d{2}-\d{2}$/.test(day) || ((!start || day >= start) && (!end || day <= end));
                const match = !term || (cells.length ? cells : [row]).some(cell => cell.textContent.toLowerCase().includes(term));
                row.style.display = match && inRange ? '' : 'none';
                if (match && inRange) visible++;
            }
            return visible;
        }

        const removed = finance && document.querySelector('#finances-content .ledger-removed');
        if (removed) {
            const count = filterRows(removed.querySelectorAll('a[data-date]'));
            removed.querySelector('[data-removed-count]').textContent = String(count);
            removed.hidden = !count;
            removed.open = !!(count && (term || start || end));
            const empty = document.querySelector('#finances-content [data-ledger-empty]');
            if (empty) empty.hidden = count > 0;
        }
        if (paged) return;
        const tableBody = document.querySelector(finance ? '#finances-content table[data-record-type="finances"] tbody' : `#${tabName}-content table tbody`);
        const cardList = document.querySelector(`#${tabName}-content [data-patient-record-list]`);
        if (!tableBody && !cardList) return;
        const visibleCount = tableBody ? filterRows(tableBody.querySelectorAll('tr'), finance ? ':scope > td:not(:last-child)' : 'td')
            : filterRows(cardList.querySelectorAll('.patient-record-row'), '[data-filter-cell]');

        // Show/hide "no results" message
        const noResultsDiv = document.querySelector(`#${tabName}-content .patient-filter-empty`) || document.querySelector(`#${tabName}-content .text-center`);
        if (noResultsDiv) {
            const matches = visibleCount > 0 || (removed && !removed.hidden && removed.open);
            noResultsDiv.hidden = !!matches;
            noResultsDiv.classList.toggle('hidden', !!matches);
            noResultsDiv.style.display = matches ? 'none' : 'block';
        }
    }

    function clearFilters() {
        document.dispatchEvent(new Event('studio:history-navigation'));
        document.getElementById('historySearch').value = '';
        document.getElementById('startDate').value = '';
        document.getElementById('endDate').value = '';
        const ledger = currentTab === 'finances' && document.getElementById('finances-content')?.dataset;
        if (isBoundedHistoryTab(currentTab) || ledger?.historyRef || ledger?.ledgerDraft) { applyHistoryFilters(); return; }
        
        if (currentTab !== 'details') {
            filterTable(currentTab);
        }
    }

    function getSortableCellValue(row, columnIndex) {
        if (columnIndex === 0 && row.dataset.date) {
            const dateValue = Date.parse(row.dataset.date);
            if (!Number.isNaN(dateValue)) {
                return { type: 'number', value: dateValue };
            }
        }

        const cell = row.children[columnIndex];
        if (!cell) {
            return { type: 'text', value: '' };
        }

        const rawText = cell.textContent.replace(/\s+/g, ' ').trim();
        const currencyText = rawText.replace(/[^0-9.\-]/g, '');
        if (currencyText !== '' && /^-?\d+(\.\d+)?$/.test(currencyText)) {
            return { type: 'number', value: parseFloat(currencyText) };
        }

        const parsedDate = Date.parse(rawText);
        if (!Number.isNaN(parsedDate) && /\d/.test(rawText)) {
            return { type: 'number', value: parsedDate };
        }

        return { type: 'text', value: rawText.toLowerCase() };
    }

    function sortPatientRecordTable(table, columnIndex, direction) {
        const tbody = table.querySelector('tbody');
        if (!tbody) {
            return;
        }

        const pager = table.dataset.recordType === 'finances' && document.getElementById('ledger-pages');
        if (pager) {
            document.dispatchEvent(new Event('studio:history-navigation'));
            const url = new URL(document.getElementById('finances-content').dataset.historyUrl, location.href);
            url.search = pager.dataset.ledgerReturn.split('?')[1];
            // The server keeps the clinical source at index 3 even when the whole column is empty.
            const skipSource = table.hasAttribute('data-without-source') && columnIndex >= 3;
            url.searchParams.set('ledger_sort', skipSource ? columnIndex + 1 : columnIndex);
            url.searchParams.set('ledger_dir', direction);
            url.searchParams.delete('ledger_page');
            url.hash = patientSectionTarget(document.getElementById('finances-tab'))?.id || '';
            if (pager.dispatchEvent(new CustomEvent('studio:ledger-sort', {cancelable:true, detail:url}))) {
                location.assign(url);
            }
            return;
        }
        const dataRows = Array.from(tbody.querySelectorAll('tr')).filter(row => row.children.length > 1);
        if (dataRows.length <= 1) {
            return;
        }

        dataRows.sort((a, b) => {
            const aValue = getSortableCellValue(a, columnIndex);
            const bValue = getSortableCellValue(b, columnIndex);

            let result = 0;
            if (aValue.type === 'number' && bValue.type === 'number') {
                result = aValue.value - bValue.value;
            } else {
                result = String(aValue.value).localeCompare(String(bValue.value), document.documentElement.lang || 'en');
            }

            return direction === 'desc' ? -result : result;
        });

        dataRows.forEach(row => tbody.appendChild(row));
    }

    function initializePatientRecordTables() {
        const label = '<?= esc(lang('Studio.sortBy'), 'js') ?>';
        const directions = {
            asc: '<?= esc(lang('Studio.sortAscending'), 'js') ?>',
            desc: '<?= esc(lang('Studio.sortDescending'), 'js') ?>',
        };
        document.querySelectorAll('.patient-record-table').forEach(table => {
            const ledger = table.dataset.recordType === 'finances' && document.getElementById('ledger-pages');
            const headers = Array.from(table.tHead?.rows[0]?.cells || []);
            if (table.dataset.recordType !== 'prescriptions' || headers.at(-1)?.hasAttribute('data-action-column')) headers.pop();
            if (!headers.length || (!ledger && table.tBodies[0].rows.length < 2)) return;

            const chooser = document.createElement('select');
            chooser.setAttribute('aria-label', label);
            const initial = new Option(label, '', true, true);
            initial.disabled = true;
            chooser.add(initial);
            const caption = table.createCaption();
            caption.className = 'patient-record-sort';
            caption.append(chooser);

            const update = (index, direction) => {
                headers.forEach(header => header.removeAttribute('aria-sort'));
                headers[index].setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending');
                chooser.value = index + '-' + direction;
            };
            const sort = (index, direction) => {
                // Only the next server page can confirm a new sort for this ledger.
                if (ledger) chooser.value = appliedSort;
                else update(index, direction);
                sortPatientRecordTable(table, index, direction);
            };
            headers.forEach((header, index) => {
                const name = header.textContent.trim();
                for (const [key, direction] of Object.entries(directions)) {
                    chooser.add(new Option(name + ' · ' + direction, index + '-' + key));
                }
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'patient-table-sort';
                button.textContent = name;
                button.setAttribute('aria-label', label + ' ' + name);
                button.addEventListener('click', () => {
                    sort(index, header.getAttribute('aria-sort') === 'ascending' ? 'desc' : 'asc');
                });
                header.replaceChildren(button);
            });
            if (ledger) {
                const params = new URL(ledger.dataset.ledgerReturn, location.origin).searchParams;
                const stored = Number(params.get('ledger_sort'));
                const index = table.hasAttribute('data-without-source') && stored >= 3
                    ? (stored === 3 ? -1 : stored - 1) : stored;
                if (headers[index]) update(index, params.get('ledger_dir') === 'asc' ? 'asc' : 'desc');
            }
            const appliedSort = chooser.value;
            chooser.addEventListener('change', () => {
                const [index, direction] = chooser.value.split('-');
                sort(Number(index), direction);
            });
        });
    }

    document.addEventListener('DOMContentLoaded', initializePatientRecordTables);
</script>
