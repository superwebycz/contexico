@extends('layouts.app')
@section('title', __('dms.departments.title'))
@section('active', 'departments')
@section('content')
<div x-data="departmentsPage()">
    <div class="toolbar">
        <h2>{{ __('dms.departments.title') }}</h2>
        <button type="button" @click="startCreate()">{{ __('dms.departments.new') }}</button>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>

    <form class="form-panel" x-show="open" x-cloak @submit.prevent="save()">
        <h3 x-text="form.id ? t.edit : t.new"></h3>
        <label for="department-name">{{ __('dms.common.name') }}</label>
        <input id="department-name" type="text" maxlength="255" x-model="form.name" required>
        <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]" x-cloak></div>
        <label class="check"><input type="checkbox" x-model="form.active"> {{ __('dms.common.active') }}</label>
        <button type="submit" :disabled="busy">{{ __('dms.common.save') }}</button>
        <button type="button" class="secondary" @click="open = false">{{ __('dms.common.cancel') }}</button>
    </form>

    <div class="workflow-panel" id="workflow-panel" x-show="wf.open" x-cloak>
        <h3 x-text="t.wfFor.replace(':name', wf.department ? wf.department.name : '')"></h3>
        <p class="hint">{{ __('dms.workflow.notice') }}</p>
        <p class="hint">{{ __('dms.workflow.limits', ['levels' => config('contexico.workflow.max_levels'), 'approvers' => config('contexico.workflow.max_approvers_per_level')]) }}</p>
        <div class="field-error" x-show="wf.errors.length > 0" x-cloak><template x-for="message in wf.errors"><div x-text="message"></div></template></div>
        <div class="success" x-show="wf.saved" x-cloak>{{ __('dms.workflow.saved') }}</div>
        <p x-show="wf.levels.length === 0">{{ __('dms.workflow.empty') }}</p>
        <template x-for="(level, i) in wf.levels" :key="level.uid">
            <div class="workflow-level">
                <strong x-text="t.wfLevel.replace(':level', i + 1)"></strong>
                <label :for="'wf-name-' + level.uid">{{ __('dms.workflow.level_name') }}</label>
                <input :id="'wf-name-' + level.uid" type="text" maxlength="255" x-model="level.name">
                <fieldset>
                    <legend>{{ __('dms.workflow.approvers') }}</legend>
                    <div class="workflow-approvers">
                        <template x-for="person in users" :key="person.id">
                            <label class="check" :class="{ inactive: person.active === false }"><input type="checkbox" :value="person.id" x-model="level.approvers"> <span x-text="person.name + (person.active === false ? ' ' + t.inactiveSuffix : '')"></span></label>
                        </template>
                    </div>
                </fieldset>
                <button type="button" class="small secondary" :disabled="i === 0" @click="move(i, -1)">{{ __('dms.workflow.move_up') }}</button>
                <button type="button" class="small secondary" :disabled="i === wf.levels.length - 1" @click="move(i, 1)">{{ __('dms.workflow.move_down') }}</button>
                <button type="button" class="small danger" @click="wf.levels.splice(i, 1)">{{ __('dms.workflow.remove_level') }}</button>
            </div>
        </template>
        <button type="button" class="secondary" @click="addLevel()">{{ __('dms.workflow.add_level') }}</button>
        <button type="button" :disabled="wf.busy" @click="saveWorkflow()">{{ __('dms.common.save') }}</button>
        <button type="button" class="secondary" @click="wf.open = false">{{ __('dms.common.cancel') }}</button>
    </div>

    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    <p x-show="!loading && items.length === 0" x-cloak>{{ __('dms.common.empty') }}</p>
    <table x-show="items.length > 0" x-cloak>
        <thead><tr><th>{{ __('dms.common.name') }}</th><th>{{ __('dms.common.status') }}</th><th></th></tr></thead>
        <tbody>
            <template x-for="item in items" :key="item.id">
                <tr>
                    <td x-text="item.name"></td>
                    <td><span class="badge" :class="{off: !item.active}" x-text="item.active ? t.active : t.inactive"></span></td>
                    <td class="actions">
                        <button type="button" class="small secondary" @click="openWorkflow(item)">{{ __('dms.workflow.button') }}</button>
                        <button type="button" class="small secondary" @click="startEdit(item)">{{ __('dms.common.edit') }}</button>
                        <button type="button" class="small danger" x-show="item.active" @click="deactivate(item)">{{ __('dms.common.deactivate') }}</button>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function departmentsPage() {
        const t = @js(['edit' => __('dms.departments.edit'), 'new' => __('dms.departments.new'), 'active' => __('dms.common.active'), 'inactive' => __('dms.common.inactive'), 'confirm' => __('dms.departments.confirm_deactivate'), 'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'), 'wfFor' => __('dms.workflow.for_department'), 'wfLevel' => __('dms.workflow.level'), 'inactiveSuffix' => __('dms.users.inactive_suffix')]);
        let levelUid = 0;
        return {
            t, items: [], users: [], wf: {open: false, department: null, levels: [], errors: [], saved: false, busy: false}, loading: true, error: '', form: {id: null, name: '', active: true}, open: false, errors: {}, busy: false,
            async init() {
                await this.load();
                try { const r = await dms.request('GET', '/users'); if (r.ok) this.users = r.data.data; } catch (e) { this.error = t.network; }
            },
            addLevel() { this.wf.levels.push({uid: ++levelUid, name: '', approvers: []}); },
            move(i, delta) { const levels = this.wf.levels; [levels[i], levels[i + delta]] = [levels[i + delta], levels[i]]; },
            async openWorkflow(item) {
                this.error = ''; this.wf = {open: false, department: item, levels: [], errors: [], saved: false, busy: false};
                try {
                    const r = await dms.request('GET', '/departments/' + item.id + '/workflow');
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.loadFailed; return; }
                    for (const approver of r.data.data.levels.flatMap(l => l.approvers)) {
                        if (approver.active === false && !this.users.some(u => u.id === approver.id)) this.users.push({id: approver.id, name: approver.name, active: false});
                    }
                    this.wf.levels = r.data.data.levels.map(l => ({uid: ++levelUid, name: l.name, approvers: l.approvers.map(a => String(a.id))}));
                    this.wf.open = true;
                } catch (e) { this.error = t.network; }
            },
            async saveWorkflow() {
                this.wf.busy = true; this.wf.errors = []; this.wf.saved = false;
                try {
                    const levels = this.wf.levels.map((l, i) => ({level_order: i + 1, name: l.name, approvers: l.approvers.map(Number)}));
                    const r = await dms.request('PUT', '/departments/' + this.wf.department.id + '/workflow', {levels});
                    if (r.ok) this.wf.saved = true;
                    else if (r.status === 422) this.wf.errors = Object.values(r.data.errors || {}).flat();
                    else this.wf.errors = [r.status === 403 ? t.forbidden : t.saveFailed];
                } catch (e) { this.wf.errors = [t.network]; } finally { this.wf.busy = false; }
            },
            async load() {
                try {
                    const r = await dms.request('GET', '/departments');
                    if (r.ok) this.items = r.data.data; else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            startCreate() { this.form = {id: null, name: '', active: true}; this.errors = {}; this.open = true; },
            startEdit(item) { this.form = {id: item.id, name: item.name, active: item.active}; this.errors = {}; this.open = true; },
            async save() {
                this.busy = true; this.errors = {}; this.error = '';
                try {
                    const body = {name: this.form.name, active: this.form.active};
                    const r = this.form.id ? await dms.request('PUT', '/departments/' + this.form.id, body) : await dms.request('POST', '/departments', body);
                    if (r.ok) { this.open = false; await this.load(); }
                    else if (r.status === 422) this.errors = r.data.errors || {};
                    else this.error = r.status === 403 ? t.forbidden : t.saveFailed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async deactivate(item) {
                if (!(await dms.confirm(t.confirm, 'warning'))) return;
                this.error = '';
                try {
                    const r = await dms.request('POST', '/departments/' + item.id + '/deactivate');
                    if (r.ok) await this.load(); else this.error = r.status === 403 ? t.forbidden : t.saveFailed;
                } catch (e) { this.error = t.network; }
            },
        };
    }

    dms.register({departmentsPage});
</script>
@endpush
