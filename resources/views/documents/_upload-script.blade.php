<script nonce="{{ $cspNonce }}">
    function documentUpload(page) {
        const ut = {...@js([
            'chooseFirst' => __('dms.files.choose_first'), 'pasted' => __('dms.files.pasted'), 'locked' => __('dms.files.locked'), 'limitReached' => __('dms.files.limit_reached'), 'states' => __('dms.files.states'),
            'empty' => __('dms.validation.file_empty'), 'tooBig' => __('dms.validation.file_too_large'), 'typeNotAllowed' => __('dms.validation.file_type_not_allowed'), 'tooMany' => __('dms.validation.too_many_files'),
        ]), ...page.texts};
        const limits = @js($uploadLimits);
        const LIMIT_TRIES = 3;
        const LIMIT_WAIT = 60;
        const UNSENT = ['ready', 'waiting', 'uploading', 'limit', 'error'];
        const REMOVABLE = ['ready', 'waiting', 'error', 'rejected'];
        const GENERIC = /^image\.(png|jpe?g|gif|webp)$/i;
        const PASTED = {'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif', 'image/webp': 'webp'};
        const files = new Map();
        let sequence = 0;
        let inner = null;
        const two = (value) => String(value).padStart(2, '0');
        const stamp = (date) => date.getFullYear() + '-' + two(date.getMonth() + 1) + '-' + two(date.getDate()) + '-' + two(date.getHours()) + two(date.getMinutes()) + two(date.getSeconds());
        const extensionOf = (name) => {
            const base = String(name).replace(/[\u0000-\u001F\u007F]/g, '').replace(/\\/g, '/').split('/').pop().replace(/^[ .\t]+|[ .\t]+$/g, '');
            const dot = base.lastIndexOf('.');
            const extension = dot < 0 ? '' : base.slice(dot + 1).toLowerCase();
            return extension === 'jpeg' ? 'jpg' : extension;
        };
        const hasFiles = (event) => !!event.dataTransfer && Array.from(event.dataTransfer.types || []).includes('Files');
        const innerDrag = () => {
            if (inner !== null && !inner.isConnected) inner = null;
            return inner !== null;
        };
        const queue = (item) => { item.state = 'waiting'; item.reason = ''; item.limited = 0; };

        return {
            ut,
            up: {items: [], busy: false, drag: false, over: false, depth: 0, notice: '', announce: ''},
            upEditable() { return page.editable(this); },
            upDrag() { return this.up.drag ? (this.up.over ? 'box' : 'page') : null; },
            upSize(bytes) { return bytes < 1024 ? bytes + ' B' : (bytes < 1048576 ? (bytes / 1024).toFixed(1) + ' kB' : (bytes / 1048576).toFixed(1) + ' MB'); },
            upState(item) {
                if (item.state === 'uploading') return ut.states.uploading.replace(':percent', item.percent);
                if (item.state === 'limit') return ut.states.limit.replace(':seconds', item.wait);
                return ut.states[item.state === 'rejected' ? 'error' : item.state] || '';
            },
            upIcon(item) { return item.state === 'done' ? 'check_circle' : (item.state === 'limit' ? 'schedule' : dms.fileIcon(item.type)); },
            upFailure(item) { return (ut.uploadFailed.replace(':name', () => item.name) + ' ' + item.reason).trim(); },
            upFailures() { return this.up.items.filter((item) => item.state === 'error' || item.state === 'rejected').map((item) => this.upFailure(item)); },
            upInline() { return typeof page.inline === 'function' ? page.inline(this) : true; },
            upRemovable(item) { return REMOVABLE.includes(item.state); },
            upCheck(file) {
                if (file.size === 0) return ut.empty;
                if (file.size > limits.max_bytes) return ut.tooBig;
                if (!limits.extensions.includes(extensionOf(file.name))) return ut.typeNotAllowed;
                const present = page.existing(this);
                const pending = this.up.items.filter((item) => UNSENT.includes(item.state) || (item.state === 'done' && !present.includes(item.file))).length;
                if (present.length + pending >= limits.count) return ut.tooMany;
                return '';
            },
            upAdd(list) {
                this.up.notice = '';
                for (const file of Array.from(list || [])) {
                    const key = ++sequence;
                    const reason = this.upCheck(file);
                    if (reason === '') files.set(key, file);
                    this.up.items.push({key, name: file.name, size: file.size, type: file.type, state: reason === '' ? 'ready' : 'rejected', percent: 0, reason, wait: 0, limited: 0, file: null});
                }
            },
            upBrowse() { if (this.$refs.upInput) this.$refs.upInput.click(); },
            upPick(event) {
                this.upAdd(event.target.files);
                event.target.value = '';
            },
            upRemove(item) {
                if (!REMOVABLE.includes(item.state)) return;
                files.delete(item.key);
                this.up.items = this.up.items.filter((other) => other.key !== item.key);
            },
            upStart() {
                if (!this.up.items.some((item) => UNSENT.includes(item.state))) { this.up.notice = ut.chooseFirst; return; }
                this.up.notice = '';
                this.upSubmit();
            },
            upSubmit() {
                this.up.items.filter((item) => item.state === 'ready' || item.state === 'error').forEach(queue);
                return this.upRun();
            },
            upRetry(item) {
                if (item.state !== 'error') return;
                queue(item);
                this.upRun();
            },
            upNext() { return this.up.items.find((item) => item.state === 'waiting') || null; },
            async upRun() {
                if (this.up.busy) return;
                this.up.busy = true;
                let locked = false;
                try {
                    let item = this.upNext();
                    while (item && !locked) {
                        locked = (await this.upSend(item)) === 'locked';
                        item = this.upNext();
                    }
                    if (locked) this.up.items.filter((other) => UNSENT.includes(other.state)).forEach((other) => this.upFail(other, ut.locked, false));
                    await page.done(this, locked);
                } finally {
                    this.up.items.filter((item) => item.state === 'done').forEach((item) => files.delete(item.key));
                    this.up.items = this.up.items.filter((item) => item.state !== 'done');
                    this.up.busy = false;
                }
                if (this.upNext()) this.upRun();
            },
            async upSend(item) {
                const file = files.get(item.key);
                if (!file) { this.upFail(item, '', false); return 'failed'; }
                item.state = 'uploading'; item.percent = 0; item.reason = '';
                let r;
                try {
                    r = await dms.upload('/documents/' + page.id(this) + '/files', file, {onProgress: (loaded, total) => { item.percent = total > 0 ? Math.min(100, Math.floor(loaded * 100 / total)) : 0; }});
                } catch (e) {
                    r = {ok: false, status: 0, data: null, retryAfter: null};
                }
                if (r.ok) { item.state = 'done'; item.percent = 100; item.limited = 0; item.file = r.data && r.data.data ? r.data.data.id : null; return 'done'; }
                if (r.status === 429) {
                    item.limited += 1;
                    if (item.limited >= LIMIT_TRIES) { this.upFail(item, ut.limitReached, true); return 'failed'; }
                    await this.upWait(item, r.retryAfter === null ? LIMIT_WAIT : Math.max(1, r.retryAfter));
                    item.state = 'waiting';
                    return 'again';
                }
                item.limited = 0;
                if (r.status === 409) { this.upFail(item, ut.locked, false); return 'locked'; }
                if (r.status === 0) this.upFail(item, ut.network, true);
                else if (r.status === 503) this.upFail(item, ut.storage, true);
                else if (r.status === 413) this.upFail(item, ut.tooLarge, false);
                else this.upFail(item, r.status === 422 && r.data && r.data.errors && r.data.errors.file ? r.data.errors.file[0] : '', false);
                return 'failed';
            },
            upFail(item, reason, retry) {
                item.state = retry ? 'error' : 'rejected'; item.reason = reason || ''; item.percent = 0;
                if (!retry) files.delete(item.key);
            },
            upWait(item, seconds) {
                item.state = 'limit'; item.wait = seconds;
                return new Promise((resolve) => {
                    const tick = () => {
                        if (item.wait <= 1) { resolve(); return; }
                        item.wait -= 1;
                        setTimeout(tick, 1000);
                    };
                    setTimeout(tick, 1000);
                });
            },
            upInBox(event) { return event.target instanceof Element && !!this.$refs.upBox && this.$refs.upBox.contains(event.target); },
            upDragStart(event) { inner = event.target instanceof Node ? event.target : null; },
            upDragEnd() { inner = null; },
            upDragEnter(event) {
                if (innerDrag() || !page.editable(this) || !hasFiles(event)) return;
                event.preventDefault();
                this.up.depth += 1; this.up.drag = true; this.up.over = this.upInBox(event);
            },
            upDragOver(event) {
                if (innerDrag() || !page.editable(this) || !hasFiles(event)) return;
                event.preventDefault();
                this.up.drag = true; this.up.over = this.upInBox(event);
                event.dataTransfer.dropEffect = this.up.over ? 'copy' : 'none';
            },
            upDragLeave() {
                if (!this.up.drag) return;
                this.up.depth = Math.max(0, this.up.depth - 1);
                if (this.up.depth === 0) { this.up.drag = false; this.up.over = false; }
            },
            upDrop(event) {
                const internal = innerDrag();
                inner = null;
                if (internal || !page.editable(this) || !hasFiles(event)) return;
                event.preventDefault();
                const inside = this.upInBox(event);
                this.up.depth = 0; this.up.drag = false; this.up.over = false;
                if (inside) this.upAdd(event.dataTransfer.files);
            },
            upPasted(file, now) {
                if (!String(file.type).startsWith('image/')) return file;
                const generic = file.name === '' ? (PASTED[file.type] || '') : (GENERIC.exec(file.name) || [])[1];
                if (generic === undefined) return file;
                return new File([file], 'pasted-' + stamp(now) + (generic === '' ? '' : '.' + generic.toLowerCase()), {type: file.type, lastModified: file.lastModified});
            },
            upPaste(event) {
                if (!page.editable(this)) return;
                if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable]')) return;
                const list = event.clipboardData ? Array.from(event.clipboardData.files || []) : [];
                if (list.length === 0) return;
                event.preventDefault();
                const now = new Date();
                const pasted = list.map((file) => this.upPasted(file, now));
                this.upAdd(pasted);
                const text = ut.pasted.replace(':names', () => pasted.map((file) => file.name).join(', '));
                this.up.announce = '';
                this.$nextTick(() => { this.up.announce = text; });
            },
            upLeave(event) {
                if (!this.up.items.some((item) => UNSENT.includes(item.state))) return;
                event.preventDefault();
                event.returnValue = true;
            },
        };
    }
</script>
