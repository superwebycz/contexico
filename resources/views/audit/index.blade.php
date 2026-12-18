@extends('layouts.app')
@section('title', __('dms.audit.title'))
@section('active', 'audit')
@section('content')
<div x-data="auditPage()">
    <div class="toolbar"><h2>{{ __('dms.audit.title') }}</h2></div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <form class="filters" id="audit-filters" @submit.prevent="reload()">
        <div>
            <label for="audit-from">{{ __('dms.audit.from') }}</label>
            <input type="date" id="audit-from" x-model="filters.from">
        </div>
        <div>
            <label for="audit-to">{{ __('dms.audit.to') }}</label>
            <input type="date" id="audit-to" x-model="filters.to">
        </div>
        <div>
            <label for="audit-actor">{{ __('dms.audit.actor_id') }}</label>
            <select id="audit-actor" x-model="filters.actor_id">
                <option value="">{{ __('dms.audit.any_actor') }}</option>
                <template x-for="person in users" :key="person.id"><option :value="person.id" x-text="person.name + (person.active === false ? ' ' + t.inactive : '')"></option></template>
            </select>
        </div>
        <div>
            <label for="audit-event">{{ __('dms.audit.event') }}</label>
            <input type="text" id="audit-event" maxlength="100" x-model="filters.event" :title="t.eventHint" :placeholder="t.eventHint">
        </div>
        <div>
            <label for="audit-document">{{ __('dms.audit.document_id') }}</label>
            <input type="number" min="1" id="audit-document" x-model="filters.document_id">
        </div>
        <div class="filter-actions">
            <button type="submit" :disabled="busy">{{ __('dms.audit.filter') }}</button>
        </div>
    </form>
    <template x-for="(messages, field) in errors" :key="field"><div class="field-error" x-text="messages[0]"></div></template>
    <p x-show="loaded && rows.length === 0" x-cloak>{{ __('dms.audit.empty') }}</p>
    <table id="audit-table" x-show="rows.length > 0" x-cloak>
        <thead><tr><th>{{ __('dms.audit.time') }}</th><th>{{ __('dms.audit.actor') }}</th><th>{{ __('dms.audit.sentence') }}</th><th>{{ __('dms.audit.document') }}</th><th></th></tr></thead>
        <tbody>
            <template x-for="row in rows" :key="row.id">
                <tr :data-event="row.event" :data-audit="row.id">
                    <td x-text="formatDateTime(row.created_at)"></td>
                    <td x-text="row.actor ? row.actor.name : t.system"></td>
                    <td>
                        <span x-text="row.sentence"></span> <template x-if="row.batch"><span class="chip batch-chip" :data-batch="row.batch.id" x-text="row.batch.undo ? @js(__('dms.document_batches.ui.label_undo')) : @js(__('dms.document_batches.ui.label'))"></span></template> <code class="hint" x-text="row.event"></code>
                        <template x-if="details[row.id]">
                            <dl class="details audit-details">
                                <div class="details-row"><dt>{{ __('dms.audit.ip') }}</dt><dd x-text="details[row.id].ip_address || '–'"></dd></div>
                                <template x-for="pair in details[row.id].context" :key="pair.key"><div class="details-row"><dt x-text="pair.key"></dt><dd x-text="pair.value"></dd></div></template>
                            </dl>
                        </template>
                    </td>
                    <td><template x-if="row.document"><a :href="documentUrl(row.document.id)" x-text="row.document.name"></a></template></td>
                    <td><button type="button" class="small secondary" @click="toggle(row)">{{ __('dms.audit.details') }}</button></td>
                </tr>
            </template>
        </tbody>
    </table>
    <button type="button" class="secondary" id="audit-older" x-show="next" x-cloak :disabled="busy" @click="load()">{{ __('dms.audit.load_older') }}</button>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function auditPage() {
        const t = @js([
            'system' => __('dms.audit.system'), 'eventHint' => __('dms.audit.event_hint'), 'inactive' => __('dms.users.inactive_suffix'),
            'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        const documentTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        return {
            t, rows: [], users: [], details: {}, next: null, filters: {from: '', to: '', actor_id: '', event: '', document_id: ''}, errors: {}, loaded: false, busy: false, error: '',
            documentUrl(id) { return documentTemplate.replace('__ID__', id); },
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            async init() {
                try { const r = await dms.request('GET', '/users?include_inactive=1'); if (r.ok) this.users = r.data.data; } catch (e) { this.error = t.network; }
                await this.load();
            },
            async reload() { this.rows = []; this.details = {}; this.next = null; await this.load(); },
            async load() {
                this.busy = true; this.error = ''; this.errors = {};
                const query = new URLSearchParams();
                for (const [key, value] of Object.entries(this.filters)) if (value !== '' && value !== null) query.set(key, value);
                if (this.next) query.set('cursor', this.next);
                try {
                    const r = await dms.request('GET', '/audit?' + query);
                    if (r.status === 422) { this.errors = r.data.errors || {}; return; }
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.loadFailed; return; }
                    this.rows = this.rows.concat(r.data.data.filter(row => !this.rows.some(existing => existing.id === row.id)));
                    this.next = r.data.next_cursor;
                } catch (e) { this.error = t.network; } finally { this.loaded = true; this.busy = false; }
            },
            async toggle(row) {
                if (this.details[row.id]) { delete this.details[row.id]; this.details = {...this.details}; return; }
                try {
                    const r = await dms.request('GET', '/audit/' + row.id);
                    if (r.ok) this.details = {...this.details, [row.id]: r.data.data}; else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; }
            },
        };
    }

    dms.register({auditPage});
</script>
@endpush
