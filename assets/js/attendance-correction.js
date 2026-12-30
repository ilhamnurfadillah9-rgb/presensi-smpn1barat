(() => {
    const timeInput = document.getElementById('correction-time');
    const statusSelect = document.getElementById('correction-arrival-status');
    const minutesInput = document.getElementById('correction-minutes');

    if (!timeInput || !statusSelect || !minutesInput) {
        return;
    }

    const syncArrivalFields = () => {
        const value = timeInput.value.trim();
        const match = /^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/.exec(value);
        if (!match) {
            return;
        }

        const hour = Number.parseInt(match[1], 10);
        const minute = Number.parseInt(match[2], 10);
        const second = match[3] ? Number.parseInt(match[3], 10) : 0;
        const totalSeconds = (hour * 3600) + (minute * 60) + second;
        const cutoffSeconds = 7 * 3600;
        const lateMinutes = totalSeconds <= cutoffSeconds
            ? 0
            : Math.ceil((totalSeconds - cutoffSeconds) / 60);

        minutesInput.value = String(lateMinutes);
        statusSelect.value = lateMinutes === 0 ? 'Hadir' : 'Terlambat';
    };

    timeInput.addEventListener('input', syncArrivalFields);
    timeInput.addEventListener('change', syncArrivalFields);
    syncArrivalFields();
})();
