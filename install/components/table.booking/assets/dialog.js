window.RestaurantBookingDialog = {
    mapKey(table) {
        return (table.HALL_ID || this.hallId) + ':' + table.ID;
    },

    closeTableDialog() {
        this.focused = null;
        if (this.mapModal) {
            this.bookingDialogOpen = false;
            this.selected = [];
            if (this.notice.type === 'error') {
                this.notice.text = '';
            }
        }
    },

    openTableForm(action) {
        if (!this.mapModal || !this.focused || this.submitting) {
            return;
        }
        if (action === 'booking' && (!this.isSelected(this.focused) || this.loadingAvailability)) {
            return;
        }
        if (action === 'waitlist' && !this.isWaitlistEligible(this.focused)) {
            return;
        }

        this.bookingAction = action;
        this.bookingDialogOpen = true;
        this.notice.text = '';
    },

    closeTableForm() {
        this.bookingDialogOpen = false;
        if (this.notice.type === 'error') {
            this.notice.text = '';
        }
    },

    dismissSuccessNotice() {
        this.notice.text = '';
        this.success = false;
        this.$nextTick(this.loadAvailability);
    },

    resetCompletedForm() {
        this.selected = [];
        this.focused = null;
        this.bookingDialogOpen = false;
        this.bookingAction = 'booking';
        this.userName = '';
        this.userPhone = '';
        this.comment = '';
        this.guestsCount = 0;
        this.durationMinutes = 120;
        this.fieldErrors = {};
    },

    changeHall() {
        this.selected = [];
        this.focused = null;
        this.bookingDialogOpen = false;
        this.placeView = 'map';

        return this.loadAvailability();
    },

    selectPlaceView(view) {
        this.placeView = view;
    },

    choose(table) {
        if (!table) {
            return;
        }

        if (this.selected.length && Number(table.HALL_ID || this.hallId) !== this.bookingHallId) {
            this.selected = [];
            this.notice = {type: 'info', text: this.t.HALL_SELECTION_CHANGED};
        }

        if (this.mapModal) {
            if (!this.bookingDate || !this.bookingTime) {
                this.$set(this.fieldErrors, this.bookingDate ? 'time' : 'date',
                    this.bookingDate ? this.t.TIME_ERROR : this.t.DATE_ERROR);
                return;
            }
            this.success = false;
            this.notice.text = '';
            this.bookingDialogOpen = false;
            this.focused = table;
            this.selected = this.canChoose(table) ? [Number(table.ID)] : [];
            this.fitDuration();
            return;
        }

        const id = Number(table.ID);
        const index = this.selected.indexOf(id);

        if (index !== -1 && !this.submitting) {
            this.selected.splice(index, 1);
            this.closeTableDialog();
        } else {
            this.focused = table;

            if (!this.canChoose(table)) {
                return;
            }

            this.selected.push(id);
            this.fitDuration();
        }
        if (this.bookingTime && (!this.isIntervalAllowed(this.bookingDate, this.bookingTime)
            || !this.areSelectedTablesAvailable(this.bookingDate, this.bookingTime))) {
            this.bookingTime = '';
            this.$set(this.fieldErrors, 'time', this.t.TIME_ERROR);
            this.loadAvailability();
        }
    },
};
