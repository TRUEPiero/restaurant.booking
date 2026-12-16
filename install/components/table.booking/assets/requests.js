window.RestaurantBookingRequests = {
    /**
     * Отправка запроса к API.
     */
    async post(fields) {
        const form = new URLSearchParams();

        form.append('sessid', this.sessid);
        form.append('restaurant_id', this.restaurantId);
        form.append('restaurant_context', this.restaurantContext);
        form.append('language', this.language);

        Object.entries(fields).forEach(([key, value]) => {
            if (Array.isArray(value)) {
                value.forEach(item => {
                    form.append(`${key}[]`, item);
                });
            } else {
                form.append(key, value);
            }
        });

        let response;
        try {
            response = await fetch(this.endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                body: form
            });
        } catch (error) {
            throw new Error(this.t.REQUEST_ERROR);
        }

        let body;
        try {
            body = await response.json();
        } catch (error) {
            throw new Error(this.t.REQUEST_ERROR);
        }

        if (!body.success || !response.ok) {
            throw new Error(
                body.error || this.t.REQUEST_ERROR
            );
        }

        return body.data;
    },

    /**
     * Загрузка списка занятых столиков.
     */
    async loadAvailability() {
        const requestId = ++this.availabilityRequest;

        this.busy = [];
        this.busyIntervals = {};
        this.closed = [];
        this.closedIntervals = {};
        this.availabilityLoaded = false;
        this.loadingAvailability = false;

        if (!this.bookingDate || !this.hallId) {
            return;
        }

        this.loadingAvailability = true;
        this.notice.text = '';

        try {
            const hallIds = this.hall.HALL_IDS || [this.hallId];
            const responses = await Promise.all(hallIds.map(hallId => this.post({
                action: 'availability', hall_id: hallId,
                date: this.bookingDate, start_at: this.startAt,
                duration_minutes: this.durationMinutes
            })));

            // Игнорируем устаревший ответ.
            if (requestId !== this.availabilityRequest) {
                return;
            }

            this.busy = responses.flatMap(data => data.busy_table_ids.map(Number));
            this.busyIntervals = Object.assign({}, ...responses.map(data => data.busy_table_intervals || {}));
            this.closed = responses.flatMap(data => data.closed_table_ids.map(Number));
            this.closedIntervals = Object.assign({}, ...responses.map(data => data.closed_table_intervals || {}));
            this.availabilityLoaded = true;
            this.loadingAvailability = false;
            if (this.mapModal && this.focused) {
                this.selected = this.canChoose(this.focused) ? [Number(this.focused.ID)] : [];
            }
            this.fitDuration();

        } catch (error) {
            if (requestId === this.availabilityRequest) {
                this.notice = {type: 'error', text: error.message};
            }

        } finally {
            if (requestId === this.availabilityRequest) {
                this.loadingAvailability = false;
            }
        }
    },
};
