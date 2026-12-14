window.RestaurantBookingAvailability = {
    serverToday() {
        return new Date(Date.now() + this.serverUtcOffsetMinutes * 60000).toISOString().slice(0, 10);
    },

    dateKey(date) {
        return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    },

    dateFromKey(key) {
        const [year, month, day] = key.split('-').map(Number);
        return new Date(year, month - 1, day);
    },

    isIntervalAllowed(dateKey, time, durationMinutes = null) {
        if (!dateKey || !time) {
            return false;
        }
        const [hour, minute] = time.split(':').map(Number);
        const serverNow = new Date(Date.now() + this.serverUtcOffsetMinutes * 60000)
            .toISOString().slice(0, 16);
        if (`${dateKey}T${time}` <= serverNow || minute % this.timeStep !== 0) {
            return false;
        }
        const duration = durationMinutes === null
            ? (this.selected.length ? this.durationMinutes : 120)
            : durationMinutes;
        const startMinute = hour * 60 + minute;
        const exceptions = this.calendarExceptions;
        const closedWeekdays = this.bookingSettings.CLOSED_WEEKDAYS || [];
        const intervals = [];
        for (let offset = -1; offset <= Math.ceil((startMinute + duration) / 1440); offset++) {
            const day = this.dateFromKey(dateKey);
            day.setDate(day.getDate() + offset);
            const key = this.dateKey(day);
            const exception = exceptions[key];
            const weekday = (day.getDay() + 6) % 7 + 1;
            const mode = exception?.MODE || (closedWeekdays.includes(weekday) ? 'closed' : 'regular');
            if (mode === 'closed') {
                continue;
            }
            if (mode === 'all_day' || (mode === 'regular' && this.bookingSettings.ALL_DAY === 'Y')) {
                intervals.push([offset * 1440, (offset + 1) * 1440]);
                continue;
            }
            const open = (mode === 'hours' ? exception.OPEN_TIME : this.bookingSettings.OPEN_TIME)
                .split(':').map(Number);
            const close = (mode === 'hours' ? exception.CLOSE_TIME : this.bookingSettings.CLOSE_TIME)
                .split(':').map(Number);
            const from = offset * 1440 + open[0] * 60 + open[1];
            let to = offset * 1440 + close[0] * 60 + close[1];
            if (to <= from) {
                to += 1440;
            }
            const nextDay = new Date(day);
            nextDay.setDate(nextDay.getDate() + 1);
            const nextException = exceptions[this.dateKey(nextDay)];
            const nextWeekday = (nextDay.getDay() + 6) % 7 + 1;
            if (nextException?.MODE === 'closed' || (!nextException && closedWeekdays.includes(nextWeekday))) {
                to = Math.min(to, (offset + 1) * 1440);
            }
            intervals.push([from, to]);
        }
        intervals.sort((a, b) => a[0] - b[0]);
        let coveredUntil = startMinute;
        let started = false;
        for (const [from, to] of intervals) {
            if (from <= coveredUntil && to > coveredUntil) {
                coveredUntil = to;
                started = true;
                if (coveredUntil >= startMinute + duration) {
                    return true;
                }
            } else if (started && from > coveredUntil) {
                break;
            }
        }
        return false;
    },

    areSelectedTablesAvailable(dateKey, time, minutes = this.durationMinutes) {
        if (!this.selected.length) {
            return true;
        }
        if (!this.availabilityLoaded || this.loadingAvailability) {
            return false;
        }
        const start = `${dateKey}T${time}`;
        const end = new Date(Date.parse(`${start}Z`) + minutes * 60000)
            .toISOString().slice(0, 16);
        return this.selected.every(tableId => {
            const intervals = [
                ...(this.busyIntervals[tableId] || []),
                ...(this.closedIntervals[tableId] || []),
            ];
            return intervals.every(interval => interval.start_at >= end || interval.end_at <= start);
        });
    },

    hasAvailableTime(dateKey) {
        for (let minute = 0; minute < 1440; minute += this.timeStep) {
            const time = `${String(Math.floor(minute / 60)).padStart(2, '0')}:${String(minute % 60).padStart(2, '0')}`;
            if (this.isIntervalAllowed(dateKey, time, 30)) {
                return true;
            }
        }
        return false;
    },

    /**
     * Проверка занятости столика.
     */
    fitDuration() {
        if (!this.startAt || !this.selected.length || !this.availabilityLoaded) return;
        if (!this.durationOptions.length) {
            this.$set(this.fieldErrors, 'time', this.t.TIME_ERROR);
            return;
        }
        if (!this.durationOptions.includes(this.durationMinutes)) {
            this.durationMinutes = this.durationOptions[this.durationOptions.length - 1];
        }
        this.clearFieldError('time');
    },

    overlapsVisit(intervals, minutes) {
        if (!this.startAt) return false;
        const end = new Date(Date.parse(this.startAt + 'Z') + minutes * 60000).toISOString().slice(0, 16);
        return intervals.some(interval => interval.start_at < end && interval.end_at > this.startAt);
    },

    isBusy(table) {
        return this.overlapsVisit(this.tableBusyIntervals(table), 30);
    },

    isWaitlistEligible(table) {
        return Boolean(table && this.availabilityLoaded && !this.loadingAvailability
            && Number(this.guestsCount) <= Number(table.CAPACITY)
            && this.isIntervalAllowed(this.bookingDate, this.bookingTime, 120)
            && this.overlapsVisit(this.tableBusyIntervals(table), 120)
            && !this.overlapsVisit(this.tableClosedIntervals(table), 120));
    },

    isClosed(table) {
        return this.overlapsVisit(this.tableClosedIntervals(table), 30);
    },

    tableClosedIntervals(table) {
        return this.closedIntervals[Number(table.ID)] || [];
    },

    tableBusyIntervals(table) {
        return this.busyIntervals[Number(table.ID)] || [];
    },
};
