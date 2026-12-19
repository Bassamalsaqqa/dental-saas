<script>
    const patientShowI18n = {
        saving: '<?= esc(lang('UI.patientSaving'), 'js') ?>',
        toothUpdatedSuccess: '<?= esc(lang('UI.patientToothUpdatedSuccess'), 'js') ?>',
        toothUpdateError: '<?= esc(lang('UI.patientToothUpdateError'), 'js') ?>',
        toothUpdateGenericError: '<?= esc(lang('UI.patientToothUpdateGenericError'), 'js') ?>',
        unknown: '<?= esc(lang('UI.patientUnknown'), 'js') ?>'
    };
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

        const shouldOpenAttachments = <?= json_encode((bool) session('attachments_flash')) ?>;
        if (shouldOpenAttachments && validTabs.includes('attachments')) {
            initialTab = 'attachments';
        }

        const dropzone = document.getElementById('attachmentDropzone');
        const fileInput = document.getElementById('attachmentInput');
        const fileList = document.getElementById('attachmentFileList');

        if (dropzone && fileInput && fileList) {
            const renderFiles = (files) => {
                fileList.replaceChildren();
                if (!files || files.length === 0) {
                    return;
                }
                Array.from(files).forEach(file => {
                    const row = document.createElement('div');
                    row.className = 'flex items-center justify-between rounded-md bg-white px-3 py-2 border border-gray-200';
                    const name = document.createElement('div');
                    name.className = 'text-sm text-gray-700';
                    name.textContent = file.name;
                    const size = document.createElement('div');
                    size.className = 'text-xs text-gray-500';
                    size.textContent = `${(file.size / 1024 / 1024).toFixed(2)} MB`;
                    row.appendChild(name);
                    row.appendChild(size);
                    fileList.appendChild(row);
                });
            };

            const setHover = (active) => {
                dropzone.classList.toggle('ring-2', active);
                dropzone.classList.toggle('ring-blue-400', active);
                dropzone.classList.toggle('bg-blue-50', active);
            };

            ['dragenter', 'dragover'].forEach(evt => {
                dropzone.addEventListener(evt, (event) => {
                    event.preventDefault();
                    setHover(true);
                });
            });

            ['dragleave', 'drop'].forEach(evt => {
                dropzone.addEventListener(evt, (event) => {
                    event.preventDefault();
                    setHover(false);
                });
            });

            dropzone.addEventListener('drop', (event) => {
                const files = event.dataTransfer?.files;
                if (!files || files.length === 0) {
                    return;
                }
                const dataTransfer = new DataTransfer();
                Array.from(files).forEach(file => dataTransfer.items.add(file));
                fileInput.files = dataTransfer.files;
                renderFiles(fileInput.files);
            });

            dropzone.addEventListener('click', () => {
                fileInput.click();
            });

            dropzone.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    fileInput.click();
                }
            });

            fileInput.addEventListener('change', () => {
                renderFiles(fileInput.files);
            });
        }

        const shouldOpenContracts = <?= json_encode((bool) session('contracts_flash')) ?>;
        if (shouldOpenContracts && validTabs.includes('contracts')) {
            initialTab = 'contracts';
        }

        showTab(initialTab);
        if (patientProfileUrl.searchParams.has('history_ref') && initialTab === requestedPatientTab) {
            document.getElementById(initialTab + '-tab')?.focus();
        }
        // Restore focus only for an intentional server-backed tab switch.
        try {
            const pending = JSON.parse(sessionStorage.getItem('patientHistorySwitch'));
            sessionStorage.removeItem('patientHistorySwitch');
            if (pending?.path === location.pathname && pending.tab === initialTab && initialTab === requestedPatientTab) {
                document.getElementById(initialTab + '-tab')?.focus({preventScroll:true});
                window.scrollTo({top:pending.top, behavior:'instant'});
            }
        } catch {}
        try {
            const top = sessionStorage.getItem('patientLedgerTop');
            sessionStorage.removeItem('patientLedgerTop');
            if (initialTab === 'finances' && top !== null) {
                document.getElementById('finances-tab')?.focus({preventScroll:true});
                window.scrollTo({top:Number(top), behavior:'instant'});
            }
        } catch {}
    });

    function showTab(tabName, event = null) {
        if (event && typeof event.preventDefault === 'function') {
            event.preventDefault();
        }
        const panel = document.getElementById(tabName + '-content');
        if (event && panel?.hasAttribute('data-deferred-history')) {
            // Use the same validated filters and return path as the no-script link.
            const url = new URL(panel.querySelector('a').href);
            try {
                sessionStorage.setItem('patientHistorySwitch', JSON.stringify({path:url.pathname, tab:tabName, top:window.scrollY}));
            } catch {
                url.hash = tabName + '-tab';
            }
            window.location.assign(url);
            return false;
        }
        if (tabName === 'finances' && document.getElementById('finances-tab')?.hasAttribute('data-deferred-ledger')) {
            const url = new URL(window.location.href);
            url.searchParams.delete('history_before');
            url.searchParams.set('tab', 'finances');
            url.hash = '';
            try { sessionStorage.setItem('patientLedgerTop', String(window.scrollY)); } catch {}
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
        
        if (!isBoundedHistoryTab(tabName) && tabName !== 'details') {
            filterTable(tabName);
        }
        if (event) {
            window.scrollTo({left:currentX, top:currentY, behavior:'instant'});
        }

        return false;
    }

    function isBoundedHistoryTab(tab) {
        return ['timeline', 'examinations', 'appointments', 'treatments'].includes(tab)
            || (tab === 'finances' && !!document.getElementById('ledger-pages'));
    }

    function applyHistoryFilters() {
        if (!isBoundedHistoryTab(currentTab)) { filterHistory(); return; }
        const url = new URL(window.location.href);
        url.searchParams.set('tab', currentTab);
        url.searchParams.delete('history_before');
        url.searchParams.delete('history_ref');
        url.searchParams.delete('ledger_page');
        url.searchParams.delete('ledger_query');
        const filters = {history_q: document.getElementById('historySearch').value, history_start: document.getElementById('startDate').value, history_end: document.getElementById('endDate').value};
        for (const [key, raw] of Object.entries(filters)) {
            const value = key === 'history_q' ? raw.trim() : (window.parseClinicDateToIso ? window.parseClinicDateToIso(raw) : raw);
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
        const searchTerm = document.getElementById('historySearch').value.toLowerCase();
        const startDateRaw = document.getElementById('startDate').value;
        const endDateRaw = document.getElementById('endDate').value;
        const startDate = window.parseClinicDateToIso ? window.parseClinicDateToIso(startDateRaw) : startDateRaw;
        const endDate = window.parseClinicDateToIso ? window.parseClinicDateToIso(endDateRaw) : endDateRaw;
        
        const tableBody = document.querySelector(`#${tabName}-content table tbody`);
        const cardList = document.querySelector(`#${tabName}-content [data-patient-record-list]`);
        const rowContainer = tableBody || cardList;
        if (!rowContainer) return;
        
        const rows = rowContainer.querySelectorAll(tableBody ? 'tr' : '.patient-record-row');
        let visibleCount = 0;
        
        rows.forEach(row => {
            const cells = tableBody ? row.querySelectorAll('td') : row.querySelectorAll('[data-filter-cell]');
            if (cells.length === 0 && !row.textContent.trim()) return;
            
            let matchesSearch = true;
            let matchesDateRange = true;
            
            // Check search term
            if (searchTerm) {
                const searchableNodes = cells.length > 0 ? Array.from(cells) : [row];
                matchesSearch = searchableNodes.some(cell => 
                    cell.textContent.toLowerCase().includes(searchTerm)
                );
            }
            
            // Check date range (prefer ISO data-date when available)
            if (startDate || endDate) {
                const dateCell = cells[0];
                const rawDate = row.dataset.date || (dateCell ? dateCell.getAttribute('data-date') : '') || (dateCell ? dateCell.textContent.trim() : '');
                const cellDate = rawDate ? new Date(rawDate) : null;
                
                if (cellDate && !isNaN(cellDate.getTime())) {
                    if (startDate && cellDate < new Date(startDate + 'T00:00:00')) {
                        matchesDateRange = false;
                    }
                    if (endDate && cellDate > new Date(endDate + 'T23:59:59')) {
                        matchesDateRange = false;
                    }
                }
            }
            
            if (matchesSearch && matchesDateRange) {
                row.style.display = '';
                visibleCount++;
            } else {
                row.style.display = 'none';
            }
        });
        

        // Show/hide "no results" message
        const noResultsDiv = document.querySelector(`#${tabName}-content .patient-filter-empty`) || document.querySelector(`#${tabName}-content .text-center`);
        if (noResultsDiv && visibleCount === 0) {
            noResultsDiv.style.display = 'block';
        } else if (noResultsDiv) {
            noResultsDiv.style.display = 'none';
        }
    }

    function clearFilters() {
        document.getElementById('historySearch').value = '';
        document.getElementById('startDate').value = '';
        document.getElementById('endDate').value = '';
        if (isBoundedHistoryTab(currentTab)) { applyHistoryFilters(); return; }
        
        if (currentTab !== 'details') {
            filterTable(currentTab);
        }
    }

    document.addEventListener('click', function(event) {
        const chargeLineTrigger = event.target.closest('[data-patient-charge-line-open]');
        if (chargeLineTrigger) {
            const chargeLineId = chargeLineTrigger.getAttribute('data-charge-line-id');
            const drawer = document.getElementById('patientChargeDrawer');
            const form = document.getElementById('patientChargeDrawerForm');
            const choices = Array.from(form?.querySelectorAll('[data-clinical-charge-line]') ?? []);
            if (drawer && form && window.AppDrawer?.open && choices.some(box => !box.disabled && box.value === chargeLineId)) {
                event.preventDefault();
                event.stopPropagation();
                form.querySelectorAll('[data-clinical-charge-line]').forEach((checkbox) => {
                    checkbox.checked = checkbox.value === chargeLineId;
                    checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                });

                if (typeof window.initFinanceCalculators === 'function') {
                    window.initFinanceCalculators(form);
                }
                if (window.AppDrawer && typeof window.AppDrawer.open === 'function') {
                    window.AppDrawer.open('patientChargeDrawer', chargeLineTrigger);
                }
            }

            return;
        }

        const row = event.target.closest('.patient-record-row[data-href]');
        if (!row) {
            return;
        }

        if (event.target.closest('a, button, form, input, select, textarea, label')) {
            return;
        }

        window.location.href = row.dataset.href;
    });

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

        if (table.dataset.recordType === 'finances' && document.getElementById('ledger-pages')) {
            const url = new URL(location.href);
            url.searchParams.set('ledger_sort', columnIndex);
            url.searchParams.set('ledger_dir', direction);
            url.searchParams.delete('ledger_page');
            url.hash = 'finances-tab';
            location.assign(url);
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
        const headerIconMap = {
            attachments: ['fas fa-calendar-days', 'fas fa-file-lines', 'fas fa-folder-open', 'fas fa-note-sticky', 'fas fa-ellipsis'],
            contracts: ['fas fa-calendar-days', 'fas fa-file-signature', 'fas fa-stethoscope', 'fas fa-sack-dollar', 'fas fa-ellipsis'],
            examinations: ['fas fa-calendar-days', 'fas fa-stethoscope', 'fas fa-comment-medical', 'fas fa-circle-check', 'fas fa-ellipsis'],
            appointments: ['fas fa-calendar-days', 'fas fa-notes-medical', 'fas fa-hourglass-half', 'fas fa-circle-check', 'fas fa-ellipsis'],
            treatments: ['fas fa-briefcase-medical', 'fas fa-tooth', 'fas fa-sack-dollar', 'fas fa-circle-check', 'fas fa-ellipsis'],
            prescriptions: ['fas fa-pills', 'fas fa-prescription-bottle-medical', 'fas fa-repeat', 'fas fa-calendar-days', 'fas fa-circle-check', 'fas fa-ellipsis'],
            finances: ['fas fa-calendar-days', 'fas fa-receipt', 'fas fa-credit-card', 'fas fa-sack-dollar', 'fas fa-circle-check', 'fas fa-ellipsis']
        };

        document.querySelectorAll('.patient-record-table').forEach((table) => {
            const headers = Array.from(table.querySelectorAll('thead th'));
            if (headers.length === 0) {
                return;
            }

            const recordType = table.dataset.recordType || '';
            const headerIcons = headerIconMap[recordType] || [];

            headers.forEach((th, index) => {
                if (index === headers.length - 1 || th.dataset.sortReady === '1') {
                    return;
                }

                const label = th.textContent.trim();
                th.dataset.sortReady = '1';
                th.textContent = '';

                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'patient-table-sort';
                button.dataset.direction = 'none';
                const iconClass = headerIcons[index] || 'fas fa-table-columns';
                const labelWrap = document.createElement('span');
                labelWrap.className = 'patient-table-sort-label';
                const headerIcon = document.createElement('i');
                headerIcon.className = iconClass;
                const labelText = document.createElement('span');
                labelText.textContent = label;
                const sortIcon = document.createElement('i');
                sortIcon.className = 'fas fa-sort';
                if (recordType === 'finances' && document.getElementById('ledger-pages')) {
                    const params = new URL(location.href).searchParams;
                    if (index === Number(params.get('ledger_sort'))) {
                        button.dataset.direction = params.get('ledger_dir') === 'asc' ? 'asc' : 'desc';
                        th.setAttribute('aria-sort', button.dataset.direction === 'asc' ? 'ascending' : 'descending');
                        sortIcon.className = button.dataset.direction === 'asc' ? 'fas fa-sort-up' : 'fas fa-sort-down';
                    }
                }
                labelWrap.append(headerIcon, labelText);
                button.append(labelWrap, sortIcon);

                button.addEventListener('click', () => {
                    const currentDirection = button.dataset.direction === 'asc' ? 'asc' : (button.dataset.direction === 'desc' ? 'desc' : 'none');
                    const nextDirection = currentDirection === 'asc' ? 'desc' : 'asc';

                    headers.forEach((otherHeader) => {
                        const otherButton = otherHeader.querySelector('.patient-table-sort');
                        if (!otherButton) {
                            return;
                        }
                        otherButton.dataset.direction = 'none';
                        otherButton.classList.remove('is-active');
                        const icon = otherButton.lastElementChild;
                        if (icon) {
                            icon.className = 'fas fa-sort';
                        }
                    });

                    button.dataset.direction = nextDirection;
                    button.classList.add('is-active');
                    const icon = button.lastElementChild;
                    if (icon) {
                        icon.className = nextDirection === 'asc' ? 'fas fa-sort-up' : 'fas fa-sort-down';
                    }

                    sortPatientRecordTable(table, index, nextDirection);
                });

                th.appendChild(button);
            });
        });
    }

    document.addEventListener('DOMContentLoaded', initializePatientRecordTables);





</script>
