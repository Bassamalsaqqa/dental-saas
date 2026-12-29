// Move the same scoped visits between groups. Never infer availability from a filtered day.
(() => {
    const board = document.querySelector('#calendar-daily [data-doctor-dayboard]');
    const controls = board?.querySelector('.dayboard-switch');
    if (!controls) return;

    const doctors = board.querySelector('.doctor-dayboard-track');
    const rooms = board.querySelector('[data-room-track]');
    const targets = new Map([...rooms.querySelectorAll('[data-board-room]')].map(column =>
        [column.dataset.boardRoom, column.querySelector('.doctor-visits')]));
    const visits = [...doctors.querySelectorAll('.doctor-visit')].map(row => ({
        row, doctor: row.parentElement, room: targets.get(row.dataset.roomId) || targets.get('historical')
    })).sort((a, b) => a.row.dataset.start.localeCompare(b.row.dataset.start));

    controls.addEventListener('click', event => {
        const choice = event.target.closest('[data-group]');
        if (!choice || choice.getAttribute('aria-pressed') === 'true') return;
        const byRoom = choice.dataset.group === 'room';
        for (const {row, doctor, room} of visits) {
            row.querySelector('[data-visit-doctor]').hidden = !byRoom;
            (byRoom ? room : doctor).append(row);
        }
        if (byRoom) for (const group of targets.values()) {
            const column = group.parentElement;
            const count = group.querySelectorAll('.doctor-visit').length;
            column.querySelector('[data-room-count]').textContent = String(count);
            column.hidden = !count && ['0','historical'].includes(column.dataset.boardRoom);
        }
        doctors.hidden = byRoom;
        rooms.hidden = !byRoom;
        board.querySelector('[data-board-heading]').textContent = choice.dataset.heading;
        for (const button of controls.querySelectorAll('button')) {
            button.setAttribute('aria-pressed', String(choice === button));
        }
    });
    // Only an explicit click in an active room can prefill it. The dialog resets
    // before create-open and skips that event when an earlier write is unresolved.
    const dialog = document.getElementById('booking-create-dialog');
    const room = dialog?.querySelector('[data-appointment-room]');
    if (room && dialog.dataset.createBound && !room.disabled) {
        for (const button of rooms.querySelectorAll('[data-booking-create-open]')) {
            const id = button.closest('[data-board-room]').dataset.boardRoom;
            if (![...room.options].some(option => option.value === id && !option.disabled)) continue;
            button.dataset.prefillRoom = id;
            button.hidden = false;
        }
    }
    controls.hidden = false;
})();
