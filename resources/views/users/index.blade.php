@extends('layouts.app')
@section('title', __('dms.users.title'))
@section('active', 'users')
@section('content')
<div x-data="usersPage()">
    <div class="toolbar">
        <h2>{{ __('dms.users.title') }}</h2>
        <button type="button" id="user-new" @click="startCreate()">{{ __('dms.users.new') }}</button>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>

    <div class="form-panel" id="temporary-password" x-show="temporary" x-cloak>
        <h3>{{ __('dms.users.temporary_password') }}</h3>
        <p><code id="temporary-password-value" x-text="temporary ? temporary.password : ''"></code> <span class="hint" x-text="temporary ? temporary.email : ''"></span></p>
        <button type="button" class="small secondary" @click="copy()">{{ __('dms.users.copy') }}</button> <span class="hint" x-show="copied" x-cloak>{{ __('dms.users.copied') }}</span>
        <p class="hint">{{ __('dms.users.temporary_password_note') }}</p>
        <button type="button" class="small" @click="temporary = null">OK</button>
    </div>

    <template x-if="editor">
        <form class="form-panel" id="user-editor" @submit.prevent="save()">
            <h3 x-text="editor.id ? t.edit : t.new"></h3>
            <label for="user-name">{{ __('dms.users.name') }}</label>
            <input type="text" id="user-name" maxlength="255" x-model="editor.name" required>
            <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]"></div>
            <label for="user-email">{{ __('dms.users.email') }}</label>
            <input type="email" id="user-email" maxlength="255" x-model="editor.email" required>
            <div class="field-error" x-show="errors.email" x-text="errors.email && errors.email[0]"></div>
            <label for="user-role">{{ __('dms.users.role') }}</label>
            <select id="user-role" x-model="editor.role_id" :disabled="editor.id === meId">
                <template x-for="role in roles" :key="role.id"><option :value="role.id" x-text="role.name" :selected="$dms.same(role.id, editor.role_id)"></option></template>
            </select>
            <p class="hint" x-show="editor.id === meId">{{ __('dms.users.own_role_hint') }}</p>
            <div class="field-error" x-show="errors.role_id" x-text="errors.role_id && errors.role_id[0]"></div>
            <template x-if="!editor.id">
                <div>
                    <label for="user-password">{{ __('dms.users.password_optional') }}</label>
                    <input type="password" id="user-password" autocomplete="new-password" x-model="editor.password">
                    <p class="hint">{{ __('dms.users.password_rules', ['min' => config('contexico.users.password_min_length')]) }}</p>
                    <div class="field-error" x-show="errors.password" x-text="errors.password && errors.password.join(' ')"></div>
                </div>
            </template>
            <button type="submit" :disabled="busy">{{ __('dms.users.save') }}</button>
            <button type="button" class="secondary" @click="editor = null">{{ __('dms.users.cancel') }}</button>
        </form>
    </template>

    <template x-if="impact">
        <div class="form-panel" id="deactivate-dialog">
            <h3 class="dialog-title" data-severity="danger"><x-icon name="warning" /><span x-text="t.impactTitle + ': ' + impact.user.name"></span></h3>
            <dl class="details">
                <template x-for="(label, key) in t.impact" :key="key">
                    <div class="details-row" :data-impact="key"><dt x-text="label"></dt><dd x-text="impact.counts[key]"></dd></div>
                </template>
            </dl>
            <label class="inline"><input type="checkbox" id="deactivate-confirm" x-model="impact.confirmed"> {{ __('dms.users.confirm_deactivation') }}</label>
            <button type="button" class="danger" id="deactivate-submit" :disabled="busy || !impact.confirmed" @click="deactivate()">{{ __('dms.users.deactivate') }}</button>
            <button type="button" class="secondary" @click="impact = null">{{ __('dms.users.cancel') }}</button>
        </div>
    </template>

    <div class="filters">
        <input type="search" id="users-q" :placeholder="t.search" x-model="filters.q" @input.debounce.400ms="load(1)">
        <select id="users-role" x-model="filters.role_id" @change="load(1)">
            <option value="">{{ __('dms.users.all_roles') }}</option>
            <template x-for="role in roles" :key="role.id"><option :value="role.id" x-text="role.name"></option></template>
        </select>
        <select id="users-active" x-model="filters.active" @change="load(1)">
            <option value="">{{ __('dms.users.all_states') }}</option>
            <option value="1">{{ __('dms.users.active') }}</option>
            <option value="0">{{ __('dms.users.inactive') }}</option>
        </select>
    </div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    <table id="users-table" x-show="!loading" x-cloak>
        <thead><tr><th>{{ __('dms.users.name') }}</th><th>{{ __('dms.users.email') }}</th><th>{{ __('dms.users.role') }}</th><th>{{ __('dms.users.status') }}</th><th>{{ __('dms.users.last_login') }}</th><th></th></tr></thead>
        <tbody>
            <template x-for="user in users" :key="user.id">
                <tr :data-user="user.id">
                    <td x-text="user.name"></td>
                    <td class="cell-wrap" x-text="user.email"></td>
                    <td x-text="user.role.name"></td>
                    <td><span class="badge" :class="user.active ? 'ok' : 'muted'" x-text="user.active ? t.active : t.inactive"></span></td>
                    <td x-text="user.last_login_at ? formatDateTime(user.last_login_at) : t.never"></td>
                    <td class="actions">
                        <button type="button" class="small" @click="startEdit(user)">{{ __('dms.users.edit') }}</button>
                        <button type="button" class="small danger" x-show="user.active && user.id !== meId" @click="askDeactivate(user)">{{ __('dms.users.deactivate') }}</button>
                        <button type="button" class="small" x-show="!user.active" @click="reactivate(user)">{{ __('dms.users.reactivate') }}</button>
                        <button type="button" class="small secondary" x-show="user.id !== meId" @click="resetPassword(user)">{{ __('dms.users.reset_password') }}</button>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>
    <div class="pager" x-show="meta && meta.last_page > 1" x-cloak>
        <button type="button" class="small" :disabled="!meta || meta.current_page <= 1" @click="load(meta.current_page - 1)">{{ __('dms.documents.previous') }}</button>
        <span x-text="meta ? meta.current_page + ' / ' + meta.last_page : ''"></span>
        <button type="button" class="small" :disabled="!meta || meta.current_page >= meta.last_page" @click="load(meta.current_page + 1)">{{ __('dms.documents.next') }}</button>
    </div>

    <h3>{{ __('dms.users.stuck_title') }}</h3>
    <p class="hint">{{ __('dms.users.stuck_hint') }}</p>
    <p id="stuck-none" x-show="stuck.length === 0">{{ __('dms.users.stuck_none') }}</p>
    <table id="stuck-approvals" x-show="stuck.length > 0" x-cloak>
        <thead><tr><th>{{ __('dms.users.stuck_document') }}</th><th>{{ __('dms.users.stuck_step') }}</th><th>{{ __('dms.users.stuck_department') }}</th><th>{{ __('dms.users.stuck_waiting') }}</th></tr></thead>
        <tbody>
            <template x-for="row in stuck" :key="row.step.id">
                <tr>
                    <td><a :href="documentUrl(row.document.id)" x-text="row.document.name"></a></td>
                    <td x-text="row.step.level_order + '. ' + row.step.name"></td>
                    <td x-text="row.department.name"></td>
                    <td x-text="formatDateTime(row.waiting_since)"></td>
                </tr>
            </template>
        </tbody>
    </table>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function usersPage() {
        const t = @js([
            'new' => __('dms.users.new'), 'edit' => __('dms.users.edit'), 'roles' => __('dms.users.roles'), 'active' => __('dms.users.active'), 'inactive' => __('dms.users.inactive'),
            'never' => __('dms.users.never'), 'search' => __('dms.users.search'), 'created' => __('dms.users.created'), 'saved' => __('dms.users.saved'),
            'impactTitle' => __('dms.users.impact_title'), 'impact' => __('dms.users.impact'), 'deactivated' => __('dms.users.deactivated'), 'reactivated' => __('dms.users.reactivated'),
            'resetConfirm' => __('dms.users.reset_confirm'), 'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'),
            'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        const documentTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        return {
            t, users: [], roles: [], meta: null, stuck: [], filters: {q: '', role_id: '', active: ''}, editor: null, impact: null, temporary: null, copied: false,
            errors: {}, loading: true, busy: false, error: '', message: '', meId: @js(auth()->id()),
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            documentUrl(id) { return documentTemplate.replace('__ID__', id); },
            async init() {
                const filter = new URLSearchParams(window.location.search).get('role_id');
                if (/^\d+$/.test(filter || '')) this.filters.role_id = filter;
                await Promise.all([this.loadRoles(), this.load(1), this.loadStuck()]);
            },
            async loadRoles() {
                try {
                    const r = await dms.request('GET', '/admin/roles');
                    if (r.ok) this.roles = r.data.data;
                } catch (e) { this.error = t.network; }
            },
            async load(page) {
                this.loading = true;
                const query = new URLSearchParams({page});
                for (const [key, value] of Object.entries(this.filters)) if (value !== '') query.set(key, value);
                try {
                    const r = await dms.request('GET', '/admin/users?' + query);
                    if (r.ok) { this.users = r.data.data; this.meta = r.data.meta; } else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async loadStuck() {
                try {
                    const r = await dms.request('GET', '/admin/approvals/stuck');
                    if (r.ok) this.stuck = r.data.data;
                } catch (e) { this.error = t.network; }
            },
            async startCreate() {
                if (this.roles.length === 0) await this.loadRoles();
                const standard = this.roles.find(role => role.is_default);
                this.errors = {}; this.editor = {id: null, name: '', email: '', role_id: standard ? String(standard.id) : '', password: ''};
            },
            startEdit(user) { this.errors = {}; this.editor = {id: user.id, name: user.name, email: user.email, role_id: String(user.role.id)}; },
            async save() {
                this.busy = true; this.error = ''; this.message = ''; this.errors = {};
                const body = {name: this.editor.name, email: this.editor.email, role_id: Number(this.editor.role_id)};
                if (!this.editor.id && this.editor.password) body.password = this.editor.password;
                try {
                    const r = this.editor.id ? await dms.request('PUT', '/admin/users/' + this.editor.id, body) : await dms.request('POST', '/admin/users', body);
                    if (r.status === 422) { this.errors = r.data.errors || {}; this.error = t.saveFailed; return; }
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    if (!this.editor.id && r.data.meta && r.data.meta.temporary_password) this.temporary = {password: r.data.meta.temporary_password, email: r.data.data.email};
                    this.message = this.editor.id ? t.saved : t.created;
                    this.editor = null;
                    await this.load(this.meta ? this.meta.current_page : 1);
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async askDeactivate(user) {
                this.error = ''; this.message = '';
                try {
                    const r = await dms.request('GET', '/admin/users/' + user.id + '/impact');
                    if (!r.ok) { this.error = t.loadFailed; return; }
                    this.impact = {user, counts: r.data.data, confirmed: false};
                } catch (e) { this.error = t.network; }
            },
            async deactivate() {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/users/' + this.impact.user.id + '/deactivate');
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    this.impact = null; this.message = t.deactivated;
                    await Promise.all([this.load(this.meta ? this.meta.current_page : 1), this.loadStuck()]);
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async reactivate(user) {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/users/' + user.id + '/reactivate');
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    this.message = t.reactivated;
                    await Promise.all([this.load(this.meta ? this.meta.current_page : 1), this.loadStuck()]);
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async resetPassword(user) {
                if (!(await dms.confirm(t.resetConfirm, 'warning'))) return;
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/users/' + user.id + '/reset-password');
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    this.temporary = {password: r.data.meta.temporary_password, email: user.email};
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async copy() {
                try { await navigator.clipboard.writeText(this.temporary.password); this.copied = true; setTimeout(() => { this.copied = false; }, 2000); } catch (e) { this.copied = false; }
            },
        };
    }

    dms.register({usersPage});
</script>
@endpush
