(function () {
    'use strict';

    function waitForImage(image) {
        if (!image) return Promise.resolve();
        return new Promise((resolve, reject) => {
            image.addEventListener('load', resolve, {once: true});
            image.addEventListener('error', reject, {once: true});
        });
    }

    async function renderPlan(map, backgroundUrl, artUrls, limit) {
        const {width, height, background} = map.attrs;
        const stage = Konva.Node.create(map, document.createElement('div'));
        try {
            const layer = new Konva.Layer({listening: false});
            stage.add(layer);
            layer.moveToBottom();
            const image = window.BookingMapBackground.render(layer, background || {}, {x: 0, y: 0, width, height},
                backgroundUrl, {width, height});
            const ready = [document.fonts.ready, waitForImage(image)];
            stage.find(node => node.getAttr('artId')).forEach(node => {
                ready.push(waitForImage(window.BookingTableArt(node, artUrls)));
            });
            await Promise.all(ready);
            const bounds = {x: 0, y: 0, right: width, bottom: height};
            stage.find(node => node.getAttr('objectType')).forEach(node => {
                const box = node.getClientRect({relativeTo: stage});
                bounds.x = Math.min(bounds.x, box.x);
                bounds.y = Math.min(bounds.y, box.y);
                bounds.right = Math.max(bounds.right, box.x + box.width);
                bounds.bottom = Math.max(bounds.bottom, box.y + box.height);
            });
            const w = bounds.right - bounds.x;
            const h = bounds.bottom - bounds.y;
            return stage.toCanvas({x: bounds.x, y: bounds.y, width: w, height: h,
                pixelRatio: Math.min(2, limit / Math.max(w, h))});
        } finally {
            stage.destroy();
        }
    }

    // Одностраничный PDF с одним JPEG. Смещения xref считаются в байтах.
    function pdf(canvas) {
        const {width, height} = canvas;
        const jpeg = Uint8Array.from(atob(canvas.toDataURL('image/jpeg', 0.94).split(',')[1]), c => c.charCodeAt(0));
        const chunks = [];
        const offsets = [];
        let size = 0;
        function write(value) {
            chunks.push(value);
            size += value.length;
        }
        function object(header, stream) {
            offsets.push(size);
            write(offsets.length + ' 0 obj\n<< ' + header);
            if (stream) {
                write(' /Length ' + stream.length + ' >>\nstream\n');
                write(stream);
                write('\nendstream');
            } else {
                write(' >>');
            }
            write('\nendobj\n');
        }
        write('%PDF-1.4\n');
        object('/Type /Catalog /Pages 2 0 R');
        object('/Type /Pages /Kids [3 0 R] /Count 1');
        object(`/Type /Page /Parent 2 0 R /MediaBox [0 0 ${width} ${height}] /Resources << /XObject << /Plan 4 0 R >> >> /Contents 5 0 R`);
        object(`/Type /XObject /Subtype /Image /Width ${width} /Height ${height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode`, jpeg);
        object('', `q ${width} 0 0 ${height} 0 0 cm /Plan Do Q`);
        const xref = size;
        write('xref\n0 6\n0000000000 65535 f \n');
        for (const offset of offsets) write(String(offset).padStart(10, '0') + ' 00000 n \n');
        write(`trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF`);
        return new Blob(chunks, {type: 'application/pdf'});
    }

    window.RestaurantEditorLayouts = {
        async exportMap(format) {
            if (this.layoutBusy || !this.saveProjectToForm()) return;
            this.layoutBusy = true;
            try {
                const canvas = await renderPlan(JSON.parse(this.serializeMap()), this.backgroundUrl, this.artUrls, 4096);
                const blob = format === 'PDF' ? pdf(canvas) : await new Promise(resolve => canvas.toBlob(resolve));
                const link = document.createElement('a');
                link.download = 'hall-' + this.hallId + '.' + format.toLowerCase();
                link.href = URL.createObjectURL(blob);
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 30000);
            } catch (error) {
                this.error = this.t('PLAN_ERROR');
            } finally {
                this.layoutBusy = false;
            }
        },

        async layoutRequest(action) {
            if (this.layoutBusy) return;
            this.layoutBusy = true;
            this.layoutMessage = '';
            const body = new URLSearchParams({
                ID: this.hallId, restaurant_id: this.$el.dataset.restaurantId, sessid: BX.bitrix_sessid(), layoutAction: action,
                label: this.layoutName, source: this.layoutSource, create: this.createHall ? 'Y' : 'N',
                stamp: this.preview?.stamp || '', confirmed: this.planConfirmed ? 'Y' : 'N'
            });
            this.preview = null;
            this.planConfirmed = false;
            try {
                const response = await fetch(location.pathname + location.search, {method: 'POST', body});
                const result = await response.json();
                if (!response.ok) {
                    this.layoutMessage = result.error || this.t('PLAN_ERROR');
                } else if (action === 'preview') {
                    const canvas = await renderPlan(result.map, result.url, result.map.attrs.artUrls, 900);
                    this.preview = {...result, image: canvas.toDataURL()};
                } else if (action === 'version') {
                    this.versions.unshift({id: result.id, name: this.layoutName});
                    this.layoutMessage = this.t('DONE_VERSION');
                } else {
                    const url = new URL(location.href);
                    url.searchParams.set('ID', result.id);
                    url.searchParams.delete('action');
                    location.assign(url.href);
                }
            } catch (error) {
                this.layoutMessage = this.t('PLAN_ERROR');
            } finally {
                this.layoutBusy = false;
            }
        }
    };
})();
