(function () {
    'use strict';

    // Shift timestamps use the site's wall clock, independent of the browser zone.
    const minutes = value => Date.parse(value.replace(' ', 'T') + 'Z') / 60000;
    const stamp = value => new Date(value * 60000).toISOString().slice(0, 16);

    class ShiftRefresh {
        constructor(refresh, tick) {
            this.refresh = refresh;
            this.tick = tick;
            this.resume = () => this.update();
            this.pending = false;
            this.running = false;
            this.stopped = false;
        }

        start(pull) {
            if (pull?.subscribe && pull.isConnected) {
                try {
                    this.unsubscribe = pull.subscribe({
                        moduleId: 'restaurant.booking',
                        command: 'shiftChanged',
                        callback: this.resume
                    });
                    this.pull = pull;
                    if (!pull.isConnected() && pull.start) {
                        Promise.resolve(pull.start()).catch(error => console.warn(error));
                    }
                } catch (error) {
                    console.warn(error);
                }
            }
            this.online = !!this.pull?.isConnected();
            this.last = performance.now();
            this.timer = window.setInterval(() => this.check(), 1000);
            document.addEventListener('visibilitychange', this.resume);
            window.addEventListener('online', this.resume);
            this.check();
        }

        check() {
            if (document.hidden || this.stopped) return;
            const connected = !!this.pull?.isConnected();
            const changed = connected !== this.online;
            this.online = connected;
            const boundary = this.tick();
            const interval = connected ? 60000 : 10000;
            if (boundary || changed || performance.now() - this.last >= interval) this.update();
        }

        async update() {
            if (this.stopped || document.hidden) return;
            if (this.running) {
                this.pending = true;
                return;
            }
            this.running = true;
            this.last = performance.now();
            try {
                await this.refresh();
            } finally {
                this.running = false;
                if (this.pending) {
                    this.pending = false;
                    this.update();
                }
            }
        }

        stop() {
            this.stopped = true;
            window.clearInterval(this.timer);
            document.removeEventListener('visibilitychange', this.resume);
            window.removeEventListener('online', this.resume);
            this.unsubscribe?.();
        }
    }

    window.BookingShift = {ShiftRefresh, minutes, stamp};
})();
