@php
    $batchForms = static fn (string $key): array => array_map(static fn (int $number): string => trans_choice($key, $number, ['count' => ':count', 'limit' => ':limit']), [1, 2, 5]);
@endphp
<script nonce="{{ $cspNonce }}">
    function documentBatches(page) {
        const bt = @js([
            'ui' => __('dms.document_batches.ui'), 'reasons' => __('dms.document_batches.reasons'), 'undoReasons' => __('dms.document_batches.undo_reasons'),
            'running' => __('dms.document_batches.errors.batch_running'), 'textOnly' => __('dms.document_batches.errors.text_not_allowed'), 'noCondition' => __('dms.document_batches.errors.criteria_empty'),
            'samples' => (int) config('contexico.document_batches.samples'),
            'forms' => [
                'selectedAll' => $batchForms('dms.document_batches.ui.selected_all'), 'selectAll' => $batchForms('dms.document_batches.ui.select_all'),
                'limit' => $batchForms('dms.document_batches.ui.limit'), 'documents' => $batchForms('dms.document_batches.ui.documents'),
                'ask' => array_map($batchForms, ['department' => 'dms.document_batches.ui.ask.department', 'field' => 'dms.document_batches.ui.ask.field', 'counterparty_set' => 'dms.document_batches.ui.ask.counterparty_set', 'counterparty_restore' => 'dms.document_batches.ui.ask.counterparty_restore', 'undo' => 'dms.document_batches.ui.ask.undo']),
            ],
            'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'), 'tooMany' => __('dms.auth.too_many_attempts'),
        ]);
        const ACTIVE = ['queued', 'running'];
        const TEXT_KEYS = ['q', 'literal', 'only_type', 'context_document', 'sort'];
        const FIELD_KEY = /^fields\[([^\]]*)\]\[([^\]]*)\]$/;
        const POLL_MS = 2000;
        const pick = (forms, n) => n === 1 ? forms[0] : (n > 1 && n < 5 ? forms[1] : forms[2]);
        const fresh = () => ({step: '', action: '', undoOf: null, type: null, fields: [], departmentId: '', fieldKey: '', text: '', amount: {value: '', currency: ''}, clear: false,
            partnerMode: 'set', partner: null, query: '', hits: [], listOpen: false, cursor: -1, searched: false, token: 0,
            busy: false, error: '', errors: {}, notice: '', preview: null, request: null, detail: null, started: false, skipped: null, opener: null});

        return {
            bt,
            batch: {limit: null, syncMax: null, ids: [], all: null, key: null, refused: false, tooBig: false, recent: [], active: null, current: null, hidden: false, poll: 0, timer: null, busy: false, error: ''},
            bd: fresh(),
            bl: {open: false, loading: false, error: '', timer: null},

            batchText(text, values) { return page.fill(String(text || ''), values); },
            batchTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            batchSum(skipped) { return Object.values(skipped || {}).reduce((sum, count) => sum + Number(count || 0), 0); },
            batchReasons(skipped) { return Object.entries(skipped || {}).map(([reason, count]) => ({reason, count})); },
            batchReason(reason, undo) { return (undo && bt.undoReasons[reason]) || bt.reasons[reason] || reason; },
            batchActive(detail) { return !!detail && ACTIVE.includes(detail.status); },
            batchIcon(detail) {
                if (!detail) return 'playlist_add_check';
                if (ACTIVE.includes(detail.status)) return detail.waiting ? 'schedule' : 'sync';
                return {done: 'done_all', stopped: 'block', failed: 'error'}[detail.status] || 'playlist_add_check';
            },
            batchStateText(detail) {
                if (!detail) return '';
                if (detail.waiting) return bt.ui.waiting;
                if (ACTIVE.includes(detail.status)) return this.batchText(bt.ui.progress, {processed: detail.processed, total: detail.total});
                return bt.ui.statuses[detail.status] || detail.status;
            },
            batchEndText(detail) { return detail ? ((bt.ui.ended[detail.status] || bt.ui.ended.done) + ' ' + this.batchCountsText(detail)) : ''; },
            batchPhase(detail) {
                if (!detail) return '';
                if (detail.waiting) return bt.ui.waiting;
                return this.batchActive(detail) ? (bt.ui.statuses[detail.status] || detail.status) : this.batchEndText(detail);
            },
            batchCounts(detail) {
                const counts = (detail && detail.counts) || {};
                return [
                    {key: 'changed', text: this.batchText(detail && detail.undo_of ? bt.ui.undone_count : bt.ui.changed, {count: counts.changed || 0})},
                    {key: 'unchanged', text: this.batchText(bt.ui.unchanged_count, {count: counts.unchanged || 0})},
                    {key: 'skipped', text: this.batchText(bt.ui.skipped_count, {count: this.batchSum(counts.skipped)})},
                ];
            },
            batchCountsText(detail) { return this.batchCounts(detail).map(entry => entry.text).join(' · '); },

            async batchInit() {
                await this.batchOverview();
                const me = this.user || await new Promise(resolve => {
                    window.addEventListener('dms-me', event => resolve(event.detail && event.detail.data ? event.detail.data : null), {once: true});
                    setTimeout(() => resolve(this.user || null), 10000);
                });
                const own = me ? this.batch.recent.find(row => ACTIVE.includes(row.status) && row.user && row.user.id === me.id) : null;
                if (own && !this.batch.current) this.batchFollow(own.id);
            },
            async batchOverview() {
                try {
                    const r = await dms.request('GET', '/document-batches');
                    if (!r.ok || !r.data || !r.data.meta) return false;
                    this.batch.limit = r.data.meta.limit; this.batch.syncMax = r.data.meta.sync_max;
                    this.batch.recent = r.data.data || []; this.batch.active = r.data.active || null;
                    return true;
                } catch (e) { return false; }
            },

            batchCriteria(criteria) {
                const key = JSON.stringify(criteria.filter(([name]) => name !== 'sort').map(([name, value]) => name + '=' + value).sort());
                if (key !== this.batch.key) { this.batchClear(); this.batch.key = key; }
            },
            batchDrop() { this.batchClear(); this.focusOn('documents-select-page'); },
            batchMark(box) { box.indeterminate = this.batchPage() === 'some'; },
            batchDepartments() { return this.departments.filter((item) => item.active); },
            batchPeople() { return this.users.filter((item) => item.active !== false); },
            batchStoppable() { return this.batch.recent.some((row) => row.can_stop); },
            batchClear() { this.batch.ids = []; this.batch.all = null; this.batch.refused = false; this.batch.tooBig = false; },
            batchCount() { return this.batch.all ? this.batch.all.total : this.batch.ids.length; },
            batchRoom() { return this.batch.limit === null ? Infinity : this.batch.limit - this.batch.ids.length; },
            batchOver() { return this.batch.tooBig || (this.batch.limit !== null && this.batchCount() > this.batch.limit); },
            batchPicked(item) { return !!this.batch.all || this.batch.ids.includes(item.id); },
            batchPickable(item) { return !this.loading && !this.batch.all && (this.batch.ids.includes(item.id) || this.batchRoom() > 0); },
            batchPickLabel(item) { return this.batchText(bt.ui.select_document, {name: item.name}); },
            batchToggle(item, input) {
                if (this.batchPickable(item)) {
                    this.batch.ids = this.batch.ids.includes(item.id) ? this.batch.ids.filter(id => id !== item.id) : [...this.batch.ids, item.id];
                    this.batch.refused = false; this.batch.tooBig = false;
                }
                input.checked = this.batchPicked(item);
            },
            batchPage() {
                if (!this.items.length) return 'none';
                const picked = this.items.filter(item => this.batchPicked(item)).length;
                return picked === this.items.length ? 'all' : (picked > 0 ? 'some' : 'none');
            },
            batchTogglePage(input) {
                if (!this.batch.all && !this.loading && this.items.length) {
                    const ids = this.items.map(item => item.id);
                    if (this.batchPage() === 'all') {
                        this.batch.ids = this.batch.ids.filter(id => !ids.includes(id));
                        this.batch.refused = false;
                    } else {
                        const missing = ids.filter(id => !this.batch.ids.includes(id));
                        this.batch.refused = missing.length > this.batchRoom();
                        if (!this.batch.refused) this.batch.ids = [...this.batch.ids, ...missing];
                    }
                    this.batch.tooBig = false;
                }
                input.checked = this.batchPage() === 'all';
                input.indeterminate = this.batchPage() === 'some';
            },
            batchAllState() {
                if (this.batch.all || this.batchPage() !== 'all' || !this.meta || this.loading || this.error || !this.lastLoaded) return '';
                if (this.meta.total <= this.batch.ids.length) return '';
                const keys = this.lastLoaded.map(([name]) => name);
                if (keys.includes('q')) return 'text';
                if (!keys.some(name => !TEXT_KEYS.includes(name))) return 'empty';
                if (this.formPending()) return 'pending';
                if (this.batch.limit !== null && this.meta.total > this.batch.limit) return 'limit';
                return 'ok';
            },
            batchFilter() {
                const filter = {};
                (this.lastLoaded || []).forEach(([name, value]) => {
                    const field = name.match(FIELD_KEY);
                    if (field) ((filter.fields = filter.fields || {})[field[1]] = filter.fields[field[1]] || {})[field[2]] = value;
                    else if (name !== 'sort') filter[name] = value;
                });
                return filter;
            },
            batchSelectAll() {
                if (this.batchAllState() !== 'ok') return;
                this.batch.all = {filter: this.batchFilter(), total: this.meta.total};
                this.batch.refused = false; this.batch.tooBig = false;
            },
            batchCountText() {
                if (this.batch.all) return this.batchText(pick(bt.forms.selectedAll, this.batch.all.total), {count: this.batch.all.total});
                return this.batchText(bt.ui.selected, {count: this.batch.ids.length});
            },
            batchLive() {
                if (this.batchCount() === 0 && !this.batch.refused) return '';
                const note = this.batch.refused || this.batchOver() ? this.batchNote() : '';
                return this.batchCountText() + (note ? ' · ' + note : '');
            },
            batchScopeText() { const n = this.batchCount(); return this.batch.all ? this.batchCountText() : this.batchText(bt.ui.selected, {count: this.batchText(pick(bt.forms.documents, n), {count: n})}); },
            batchAllText() { const n = this.meta ? this.meta.total : 0; return this.batchText(pick(bt.forms.selectAll, n), {count: n}); },
            batchNote() {
                const limit = this.batch.limit;
                const text = limit === null ? '' : this.batchText(pick(bt.forms.limit, limit), {limit});
                if (this.batchOver()) return (bt.ui.too_big + ' ' + text).trim();
                if (limit !== null && (this.batch.refused || (!this.batch.all && this.batch.ids.length >= limit))) return text;
                const state = this.batchAllState();
                if (state === 'limit') return text;
                if (state === 'text') return bt.textOnly;
                if (state === 'empty') return bt.noCondition;
                return '';
            },
            batchType() {
                const params = Object.fromEntries(this.lastLoaded || []);
                if (params.document_type_id) return [...this.allTypes, ...this.types].find(type => String(type.id) === String(params.document_type_id)) || null;
                if (params.group_id && this.group && String(this.group.id) === String(params.group_id) && this.group.document_types.length === 1) return this.group.document_types[0];
                return null;
            },
            batchBusy() { return this.batchActive(this.batch.current); },
            batchLocked() { return this.batchBusy() || this.batchCount() === 0 || this.batchOver(); },

            batchShowDialog() { const dialog = this.$refs.batchDialog; if (!dialog.open) dialog.showModal(); },
            batchFocus(selector) { this.$nextTick(() => { const target = document.querySelector(selector); if (target) target.focus(); }); },
            async batchOpen(action, opener) {
                if (this.batchLocked()) return;
                const type = action === 'field' ? this.batchType() : null;
                if (action === 'field' && !type) return;
                this.bd = {...fresh(), step: 'value', action, type, opener: opener || null};
                this.batchShowDialog();
                if (type) {
                    try {
                        const r = await dms.request('GET', '/document-types/' + type.id);
                        if (this.bd.type !== type) return;
                        if (r.ok && r.data && r.data.data) this.bd.fields = r.data.data.fields || []; else this.bd.error = bt.loadFailed;
                    } catch (e) { this.bd.error = bt.network; }
                }
                this.batchFocus('#batch-dialog .batch-value select, #batch-dialog .batch-value input');
            },
            batchField() { return this.bd.fields.find(field => field.key === this.bd.fieldKey) || null; },
            batchFieldChanged() {
                const field = this.batchField();
                this.bd.text = ''; this.bd.clear = false; this.bd.errors = {}; this.bd.error = '';
                this.bd.amount = {value: '', currency: field && field.data_type === 'amount' && this.currencies.length ? this.currencies[0].code : ''};
            },
            batchError(key) { const name = Object.keys(this.bd.errors).find(error => error === key || error.startsWith(key + '.')); return name ? this.bd.errors[name] : ''; },
            batchReady() {
                if (this.bd.action === 'department') return this.bd.departmentId !== '';
                if (this.bd.action === 'counterparty') return this.bd.partnerMode === 'restore' || !!this.bd.partner;
                const field = this.batchField();
                if (!field) return false;
                if (this.bd.clear) return true;
                return String(field.data_type === 'amount' ? this.bd.amount.value : this.bd.text).trim() !== '';
            },
            batchValue() {
                if (this.bd.action === 'department') return {action: 'department', value: {department_id: Number(this.bd.departmentId)}};
                if (this.bd.action === 'counterparty') return this.bd.partnerMode === 'restore' ? {action: 'counterparty_restore', value: {}} : {action: 'counterparty_set', value: {counterparty_id: this.bd.partner ? Number(this.bd.partner.id) : 0}};
                const field = this.batchField();
                let value = null;
                if (field && !this.bd.clear) {
                    if (field.data_type === 'amount') value = {value: dmsNumber.number(this.bd.amount.value), currency: this.bd.amount.currency};
                    else if (field.data_type === 'number') value = dmsNumber.number(this.bd.text);
                    else if (field.data_type === 'department_ref' || field.data_type === 'user_ref') value = Number(this.bd.text);
                    else value = this.bd.text;
                }
                return {action: 'field', value: {document_type_id: this.bd.type ? this.bd.type.id : 0, key: this.bd.fieldKey, value}};
            },
            batchSelection() {
                if (this.batch.all) return {mode: 'filter', filter: this.batch.all.filter, ...(page.zone ? {tz: page.zone} : {})};
                return {mode: 'ids', ids: [...this.batch.ids]};
            },
            batchTitle() {
                if (this.bd.undoOf && (this.bd.step === 'preview' || (this.bd.step === 'result' && !this.bd.started))) return bt.ui.undo;
                if (this.bd.step === 'value' || this.bd.step === 'preview') return {department: bt.ui.action_department, field: bt.ui.action_field, counterparty: bt.ui.action_counterparty}[this.bd.action] || bt.ui.title;
                if (this.bd.step === 'skipped') return bt.ui.skipped_title;
                return bt.ui.title;
            },
            batchSubmit() { if (this.bd.step === 'value' && this.batchReady()) this.batchDryRun(); },
            async batchRefused(r) {
                const data = r.data || {};
                const code = data.error && data.error.code;
                if (r.status === 422 && data.errors) {
                    this.bd.errors = Object.fromEntries(Object.entries(data.errors).map(([key, messages]) => [key, messages[0]]));
                    if (this.bd.step !== 'value' || !Object.keys(this.bd.errors).some(key => key.startsWith('value'))) this.bd.error = Object.values(this.bd.errors)[0];
                } else if (r.status === 429) this.bd.error = bt.tooMany;
                else if (r.status === 404) this.bd.error = this.bd.undoOf ? bt.loadFailed : bt.ui.list_reloaded;
                else this.bd.error = (data.error && data.error.message) || bt.loadFailed;
                if (code === 'too_many') { await this.batchOverview(); this.batch.tooBig = true; }
                if (r.status === 404 && !this.bd.undoOf && this.batch.all) this.load(true);
            },
            async batchDryRun() {
                if (this.bd.busy) return false;
                const body = this.bd.undoOf ? {undo_of: this.bd.undoOf} : {selection: this.batchSelection(), ...this.batchValue()};
                this.bd.busy = true; this.bd.error = ''; this.bd.errors = {}; this.bd.notice = '';
                try {
                    const r = await dms.request('POST', '/document-batches/preview', body);
                    if (r.ok && r.data && r.data.data) {
                        this.bd.preview = r.data.data; this.bd.request = body; this.bd.step = 'preview';
                        this.batchFocus(this.bd.preview.change > 0 ? '#batch-dialog-confirm' : '#batch-dialog-close');
                        return true;
                    }
                    await this.batchRefused(r);
                } catch (e) { this.bd.error = bt.network; } finally { this.bd.busy = false; }
                return false;
            },
            batchBack() {
                if (this.bd.step === 'preview' && !this.bd.undoOf) { this.bd.step = 'value'; this.bd.preview = null; this.bd.error = ''; this.bd.notice = ''; this.batchFocus('#batch-dialog .batch-value select, #batch-dialog .batch-value input'); }
                else if (this.bd.step === 'skipped' && this.bd.detail) this.batchDetails(this.bd.detail.id);
            },
            async batchStart() {
                const preview = this.bd.preview;
                if (!preview || this.bd.busy || preview.change === 0) return;
                const ask = bt.forms.ask[this.bd.undoOf ? 'undo' : this.bd.request.action];
                if (!(await dms.confirm(this.batchText(pick(ask, preview.change), {count: preview.change}), 'warning'))) return;
                this.bd.busy = true; this.bd.error = ''; this.bd.notice = '';
                const proof = {expected_count: preview.expected_count, fingerprint: preview.fingerprint};
                let changed = '';
                try {
                    const r = this.bd.undoOf
                        ? await dms.request('POST', '/document-batches/' + this.bd.undoOf + '/undo', proof)
                        : await dms.request('POST', '/document-batches', {...this.bd.request, ...proof});
                    if ((r.status === 200 || r.status === 202) && r.data && r.data.data) {
                        this.bd.started = true;
                        this.batchTrack(r.data.data, r.status === 202);
                        return;
                    }
                    if (r.status === 409 && r.data && r.data.error && r.data.error.code === 'selection_changed') changed = r.data.error.message;
                    else await this.batchRefused(r);
                } catch (e) { this.bd.error = bt.network; } finally { this.bd.busy = false; }
                if (changed !== '' && await this.batchDryRun()) this.bd.notice = changed;
                else if (changed !== '') this.bd.error = this.bd.error || changed;
            },
            batchTrack(detail, queued) {
                this.batch.current = detail; this.batch.hidden = false; this.batch.error = '';
                this.bd.detail = detail;
                if (queued || this.batchActive(detail)) {
                    this.bd.step = 'progress';
                    this.batchPoll(detail.id);
                    this.batchFocus('#batch-dialog-close');
                } else {
                    this.bd.step = 'result';
                    this.batchDone(detail);
                    this.batchFocus('#batch-dialog-close');
                }
            },
            batchFollow(id) { this.batch.poll++; this.batchTick(id, this.batch.poll); },
            batchPoll(id) {
                const token = ++this.batch.poll;
                clearTimeout(this.batch.timer);
                this.batch.timer = setTimeout(() => this.batchTick(id, token), POLL_MS);
            },
            async batchTick(id, token) {
                if (token !== this.batch.poll) return;
                let r = null;
                try { r = await dms.request('GET', '/document-batches/' + id); } catch (e) { r = null; }
                if (token !== this.batch.poll) return;
                if (r && r.ok && r.data && r.data.data) {
                    const detail = r.data.data;
                    const shown = this.bd.detail && this.bd.detail.id === detail.id;
                    this.batch.current = detail;
                    if (shown) this.bd.detail = detail;
                    if (this.batchActive(detail)) {
                        if (shown && this.bd.step === 'result') this.bd.step = 'progress';
                        this.batchPoll(id);
                    } else this.batchDone(detail);
                    return;
                }
                if (r && (r.status === 404 || r.status === 403)) { if (this.batch.current && this.batch.current.id === id) this.batch.current = null; return; }
                this.batchPoll(id);
            },
            async batchDone(detail) {
                this.batch.poll++; clearTimeout(this.batch.timer);
                this.batch.current = detail;
                if (this.bd.detail && this.bd.detail.id === detail.id) { this.bd.detail = detail; if (this.bd.step === 'progress') this.bd.step = 'result'; }
                await this.batchReload();
                await this.batchOverview();
            },
            async batchReload() {
                this.batchClear();
                this.loadToken++;
                await this.load(true);
                if (this.meta && this.items.length === 0 && this.page > 1) { this.page = Math.max(1, this.meta.last_page); await this.load(true); }
            },
            async batchStop(detail) {
                if (!detail || !detail.can_stop || this.batch.busy) return;
                if (!(await dms.confirm(bt.ui.stop_ask, 'warning'))) return;
                this.batch.busy = true; this.batch.error = ''; this.bd.error = '';
                try {
                    const r = await dms.request('POST', '/document-batches/' + detail.id + '/stop');
                    if (r.ok && r.data && r.data.data) {
                        if (this.bd.detail && this.bd.detail.id === detail.id) this.bd.started = true;
                        await this.batchDone(r.data.data);
                        return;
                    }
                    const message = r.status === 429 ? bt.tooMany : ((r.data && r.data.error && r.data.error.message) || bt.loadFailed);
                    if (this.$refs.batchDialog.open) this.bd.error = message; else this.batch.error = message;
                    if (r.status === 409) this.batchFollow(detail.id);
                } catch (e) { this.batch.error = bt.network; } finally { this.batch.busy = false; }
            },
            async batchDetails(id, opener) {
                const keep = this.$refs.batchDialog.open ? this.bd.opener : null;
                if (this.$refs.batchesDialog.open) this.$refs.batchesDialog.close();
                this.bd = {...fresh(), step: 'result', opener: opener || keep};
                this.batchShowDialog();
                this.bd.busy = true;
                try {
                    const r = await dms.request('GET', '/document-batches/' + id);
                    if (r.ok && r.data && r.data.data) {
                        this.bd.detail = r.data.data;
                        if (this.batchActive(this.bd.detail)) {
                            this.bd.step = 'progress';
                            if (!this.batch.current || this.batch.current.id !== id || !this.batchActive(this.batch.current)) { this.batch.current = this.bd.detail; this.batch.hidden = false; this.batchPoll(id); }
                        }
                    } else this.bd.error = r.status === 429 ? bt.tooMany : bt.loadFailed;
                } catch (e) { this.bd.error = bt.network; } finally { this.bd.busy = false; }
                this.batchFocus('#batch-dialog-close');
            },
            async batchUndo(detail, opener) {
                if (!detail || !detail.can_undo) return;
                const keep = this.$refs.batchDialog.open ? this.bd.opener : null;
                if (this.$refs.batchesDialog.open) this.$refs.batchesDialog.close();
                this.bd = {...fresh(), step: 'result', undoOf: detail.id, detail, opener: opener || keep};
                this.batchShowDialog();
                await this.batchDryRun();
            },
            async batchSkipped(id, number, opener) {
                if (this.$refs.batchesDialog.open) {
                    this.$refs.batchesDialog.close();
                    this.bd = {...fresh(), opener: opener || null};
                }
                this.batchShowDialog();
                this.bd.step = 'skipped'; this.bd.busy = true; this.bd.error = '';
                try {
                    const r = await dms.request('GET', '/document-batches/' + id + '/items?outcome=skipped&page=' + number);
                    if (r.ok && r.data && r.data.meta) {
                        this.bd.skipped = {id, page: number, data: r.data.data || [], meta: r.data.meta};
                        if (!this.bd.detail || this.bd.detail.id !== id) this.bd.detail = this.batch.recent.find(row => row.id === id) || {id, undo_of: null, summary: ''};
                    } else this.bd.error = r.status === 429 ? bt.tooMany : bt.loadFailed;
                } catch (e) { this.bd.error = bt.network; } finally { this.bd.busy = false; }
                this.batchFocus('#batch-skipped-list a, #batch-dialog-close');
            },
            batchClosed() {
                const detail = this.bd.detail;
                if (this.bd.started && detail && !this.batchActive(detail)) this.batchReload();
                this.bd.step = ''; this.bd.listOpen = false; this.bd.token++;
                const opener = this.bd.opener;
                this.moveFocus(() => opener && document.body.contains(opener) && !opener.disabled && opener.getClientRects().length > 0 ? opener : document.getElementById('documents-title'));
            },
            async batchList(opener) {
                if (this.$refs.batchesDialog.open) return;
                clearTimeout(this.bl.timer);
                this.bl = {open: true, loading: true, error: '', timer: null};
                this.batch.error = '';
                this.$refs.batchesDialog.showModal();
                if (!(await this.batchOverview())) this.bl.error = bt.loadFailed;
                this.bl.loading = false;
                this.batchListPoll();
                this.batchFocus('#batches-list button, #batches-dialog-close');
            },
            batchListPoll() {
                clearTimeout(this.bl.timer);
                if (!this.bl.open || !(this.batch.active || this.batch.recent.some(row => ACTIVE.includes(row.status)))) return;
                this.bl.timer = setTimeout(async () => { if (!this.bl.open) return; await this.batchOverview(); this.batchListPoll(); }, POLL_MS);
            },
            batchListClosed() { this.bl.open = false; clearTimeout(this.bl.timer); },

            async batchPartnerLookup() {
                const token = ++this.bd.token;
                const q = this.bd.query.trim();
                this.bd.cursor = -1; this.bd.searched = false;
                if (q.length < page.partnerMin) { this.bd.hits = []; return; }
                try {
                    const r = await dms.request('GET', '/counterparties?per_page=10&q=' + encodeURIComponent(q));
                    if (token !== this.bd.token) return;
                    if (!r.ok) { this.bd.hits = []; return; }
                    this.bd.hits = r.data.data; this.bd.listOpen = true; this.bd.searched = true;
                } catch (e) { if (token === this.bd.token) this.bd.hits = []; }
            },
            batchPartnerMove(step) {
                const count = this.bd.hits.length;
                if (!count) return;
                this.bd.listOpen = true;
                this.bd.cursor = (this.bd.cursor + step + count + (this.bd.cursor < 0 && step < 0 ? 1 : 0)) % count;
            },
            batchPartnerPick() { const option = this.bd.hits[this.bd.cursor]; if (this.bd.listOpen && option) this.batchPartnerChoose(option); },
            batchPartnerEscape(event) {
                if (!this.bd.listOpen || this.bd.hits.length === 0) return;
                event.preventDefault(); event.stopPropagation();
                this.bd.listOpen = false; this.bd.cursor = -1;
            },
            batchPartnerChoose(option) {
                this.bd.partner = option || null; this.bd.errors = {};
                this.bd.token++; this.bd.query = ''; this.bd.hits = []; this.bd.listOpen = false; this.bd.cursor = -1; this.bd.searched = false;
                if (!option) this.batchFocus('#batch-counterparty');
            },
        };
    }
</script>
