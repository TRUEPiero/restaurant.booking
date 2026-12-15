window.RestaurantBookingSubmission = {
    clearFieldError(field) {
        this.$delete(this.fieldErrors, field);
    },

    validateField(field) {
        let error = '';
        if (field === 'name' && (!this.userName.trim() || this.userName.length > 255)) {
            error = this.t.NAME_ERROR;
        }
        if (field === 'phone') {
            const phone = this.userPhone.trim();
            const digits = phone.replace(/\D/g, '');
            if (phone.length > 50 || !/^\+?[0-9()\s-]+$/.test(phone)
                || digits.length < 10 || digits.length > 15) {
                error = this.t.PHONE_ERROR;
            }
        }
        if (field === 'guests' && (!Number.isInteger(Number(this.guestsCount))
            || this.guestsCount < 1 || this.guestsCount > 1000)) {
            error = this.t.GUESTS_ERROR;
        }
        if (field === 'date' && (!this.bookingDate || !this.hasAvailableTime(this.bookingDate))) {
            error = this.t.DATE_ERROR;
        }
        if (field === 'time' && (!this.bookingTime || !this.isIntervalAllowed(this.bookingDate, this.bookingTime)
            || !this.areSelectedTablesAvailable(this.bookingDate, this.bookingTime))) {
            error = this.t.TIME_ERROR;
        }
        if (error) {
            this.$set(this.fieldErrors, field, error);
        } else {
            this.clearFieldError(field);
        }
        return !error;
    },

    validateForm() {
        return ['name', 'phone', 'guests', 'date', 'time'].map(field => this.validateField(field)).every(Boolean);
    },

    /**
     * Создание бронирования.
     */
    async submitWaitlist(table) {
        if (this.submitting) return;
        if (Number(this.guestsCount) > Number(table.CAPACITY)) {
            this.notice = {type: 'error', text: this.t.WAITLIST_CAPACITY};
            return;
        }
        if (!this.isWaitlistEligible(table)) return;
        if (!['name', 'phone', 'guests'].map(field => this.validateField(field)).every(Boolean)) {
            this.notice = {type: 'error', text: this.submitHint || this.t.REQUEST_ERROR};
            return;
        }

        this.pendingReceipt = null;
        this.submitting = true;
        this.notice.text = '';
        try {
            await this.post({
                action: 'waitlist_create',
                hall_id: Number(table.HALL_ID || this.hallId),
                table_id: table.ID,
                start_at: this.startAt,
                guest_count: this.guestsCount,
                name: this.userName.trim(),
                phone: this.userPhone.trim(),
                comment: this.comment
            });
            this.notice = {type: 'success', text: this.t.WAITLIST_SUCCESS};
            this.resetCompletedForm();
            this.success = true;
        } catch (error) {
            this.notice = {type: 'error', text: error.message || this.t.REQUEST_ERROR};
        } finally {
            this.submitting = false;
        }
    },
    async trackConfirmation(receipt, id) {
        this.pendingReceipt = receipt;
        for (const delay of [2000, 4000, 6000, 10000, 15000, 30000]) {
            await new Promise(resolve => setTimeout(resolve, delay));
            if (!this.success || this.pendingReceipt !== receipt || this._isDestroyed) return;
            let response;
            try {
                response = await this.post({action: 'confirmation', receipt});
            } catch (error) {
                // Потеря связи не означает отказ кассы.
                continue;
            }
            if (!this.success || this.pendingReceipt !== receipt || this._isDestroyed) return;
            if (response.confirmation === 'waiting') continue;
            if (response.confirmation === 'rejected') {
                this.success = false;
                this.notice = {type: 'error', text: this.t.CONFIRM_REJECTED};
                await this.loadAvailability();
            } else {
                const message = response.confirmation === 'confirmed' ? this.t.SUCCESS_TABLE : this.t.CONFIRM_MANAGER;
                this.notice = {type: 'success', text: message.replace('%s', id)};
            }
            return;
        }
    },

    async submit() {
        if (this.submitting) {
            return;
        }

        if (this.mapModal && !this.selected.length) {
            this.notice = {type: 'error', text: this.t.TABLE_REQUIRED};
            return;
        }

        if (!this.validateForm()) {
            this.notice = {type: 'error', text: this.submitHint || this.t.REQUEST_ERROR};
            return;
        }
        if (this.selected.length && (!this.availabilityLoaded || this.loadingAvailability)) {
            this.notice = {type: 'error', text: this.t.AVAILABILITY_ERROR};
            return;
        }

        this.success = false;
        this.pendingReceipt = null;
        this.submitting = true;
        this.notice.text = '';

        try {
            const hasTables = this.selected.length > 0;
            const data = await this.post({
                action: 'create',
                hall_id: this.bookingHallId,
                start_at: this.startAt,
                table_ids: [...this.selected],
                duration_minutes: hasTables ? this.durationMinutes : 120,
                name: this.userName.trim(),
                phone: this.userPhone.trim(),
                guest_count: this.guestsCount,
                comment: this.comment
            });

            let message = hasTables ? this.t.SUCCESS_TABLE : this.t.SUCCESS_REQUEST;
            if (data.confirmation === 'pos') message = this.t.CONFIRM_PENDING;
            if (data.confirmation === 'manager') message = this.t.CONFIRM_MANAGER;
            const successMessage = message.replace('%s', data.reservation_id);
            this.notice = {type: 'success', text: successMessage};

            this.resetCompletedForm();
            this.success = true;
            if (data.receipt) this.trackConfirmation(data.receipt, data.reservation_id);

        } catch (error) {
            await this.loadAvailability();
            this.notice = {type: 'error', text: error.message || this.t.REQUEST_ERROR};
        } finally {
            this.submitting = false;
        }
    }
};
