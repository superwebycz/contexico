@extends('layouts.app')
@section('title', __('dms.roles.title'))
@section('active', 'roles')
@section('content')
<div x-data="rolesPage()">
    <div class="toolbar">
        <h2>{{ __('dms.roles.title') }}</h2>
        <button type="button" id="role-new" @click="startCreate()">{{ __('dms.roles.new') }}</button>
    </div>
    <p class="hint">{{ __('dms.roles.intro') }}</p>
    <div class="error" x-show="error" x-cloak><span x-text="error"></span> <a id="role-users-link" x-show="usersUrl" :href="usersUrl">{{ __('dms.roles.show_users') }}</a></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>

    <template x-if="editor">
        <form class="form-panel" id="role-editor" @submit.prevent="save()">
            <h3 x-text="editor.id ? t.edit : t.new"></h3>
            <label for="role-name">{{ __('dms.roles.name') }}</label>
            <input type="text" id="role-name" maxlength="60" x-model="editor.name" required>
            <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]"></div>
            <label for="role-description">{{ __('dms.roles.description') }}</label>
            <input type="text" id="role-description" maxlength="255" x-model="editor.description">
            <div class="field-error" x-show="errors.description" x-text="errors.description && errors.description[0]"></div>

            <h4>{{ __('dms.roles.types') }}</h4>
            <label class="inline"><input type="radio" id="role-all-types" value="all" x-model="editor.scope"> {{ __('dms.roles.all_types') }}</label>
            <label class="inline"><input type="radio" id="role-selected-types" value="selected" x-model="editor.scope"> {{ __('dms.roles.selected_types') }}</label>
            <p class="hint" x-text="editor.scope === 'all' ? t.allTypesHint : t.selectedTypesHint"></p>
            <div id="role-types" x-show="editor.scope === 'selected'">
                <template x-for="section in sections()" :key="section.key">
                    <div class="role-type-group" :data-group="section.id || ''">
                        <h5>
                            <span x-text="section.name"></span>
                            <button type="button" class="small secondary" x-show="section.id" @click="selectGroup(section)">{{ __('dms.roles.select_group') }}</button>
                        </h5>
                        <template x-for="type in section.types" :key="type.id">
                            <label class="inline" :data-type="type.id"><input type="checkbox" :checked="editor.types.includes(type.id)" @change="toggleType(type.id, $event.target.checked)"> <span x-text="typeLabel(type)"></span></label>
                        </template>
                    </div>
                </template>
            </div>
            <div class="field-error" x-show="typeErrors().length" x-text="typeErrors().join(' ')"></div>

            <label class="inline"><input type="checkbox" id="role-sees-all" x-model="editor.sees_all_documents"> {{ __('dms.roles.sees_all') }}</label>
            <p class="hint">{{ __('dms.roles.sees_all_hint') }}</p>

            <label class="inline"><input type="checkbox" id="role-inbox" x-model="editor.can_process_inbox"> {{ __('dms.roles.inbox') }}</label>
            <p class="hint">{{ __('dms.roles.inbox_warning') }}</p>

            <div class="form-panel" id="role-menu-preview">
                <p class="hint">{{ __('dms.roles.menu_preview') }}</p>
                <ul>
                    <li>{{ __('dms.nav.documents') }}
                        <ul>
                            <template x-for="name in preview()" :key="name"><li x-text="name"></li></template>
                        </ul>
                    </li>
                </ul>
                <p class="hint" x-show="preview().length === 0">{{ __('dms.roles.menu_empty') }}</p>
            </div>

            <button type="submit" :disabled="busy">{{ __('dms.roles.save') }}</button>
            <button type="button" class="secondary" @click="editor = null">{{ __('dms.roles.cancel') }}</button>
        </form>
    </template>

    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    <table id="roles-table" x-show="!loading" x-cloak>
        <thead><tr><th>{{ __('dms.roles.name') }}</th><th>{{ __('dms.roles.description') }}</th><th>{{ __('dms.roles.users_count') }}</th><th>{{ __('dms.roles.types') }}</th><th>{{ __('dms.roles.menu') }}</th><th></th></tr></thead>
        <tbody>
            <template x-for="role in roles" :key="role.id">
                <tr :data-role="role.id">
                    <td><span x-text="role.name"></span> <span class="badge" x-show="role.is_system" x-text="t.system"></span> <span class="badge" x-show="role.is_default" :title="t.defaultHint" x-text="t.default"></span></td>
                    <td x-text="role.description || '–'"></td>
                    <td><a :href="usersUrlFor(role)" x-text="role.users_count"></a></td>
                    <td x-text="roleSummary(role)"></td>
                    <td x-text="role.menu.join(', ') || '–'"></td>
                    <td class="actions">
                        <span class="hint" x-show="role.is_admin">{{ __('dms.roles.locked_hint') }}</span>
                        <span class="row-actions" x-show="!role.is_admin">
                            <button type="button" class="small" @click="startEdit(role)">{{ __('dms.roles.edit') }}</button>
                            <button type="button" class="small secondary" x-show="!role.is_default" :disabled="busy" @click="makeDefault(role)">{{ __('dms.roles.make_default') }}</button>
                            <button type="button" class="small danger" :disabled="busy" @click="remove(role)">{{ __('dms.roles.delete') }}</button>
                        </span>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function rolesPage() {
        const t = @js([
            'new' => __('dms.roles.new'), 'edit' => __('dms.roles.edit'), 'system' => __('dms.roles.system'), 'allTypesSummary' => __('dms.roles.all_types_summary'),
            'noTypes' => __('dms.roles.no_types'), 'allTypesHint' => __('dms.roles.all_types_hint'), 'selectedTypesHint' => __('dms.roles.selected_types_hint'),
            'default' => __('dms.roles.default'), 'defaultHint' => __('dms.roles.default_hint'), 'defaultSaved' => __('dms.roles.default_saved'),
            'created' => __('dms.roles.created'), 'saved' => __('dms.roles.saved'), 'deleted' => __('dms.roles.deleted'), 'deleteConfirm' => __('dms.roles.delete_confirm'),
            'inactive' => __('dms.documents.inactive'), 'ungrouped' => __('dms.roles.ungrouped'), 'ownOnly' => __('dms.roles.own_only_summary'), 'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'),
        ]);
        const usersUrl = @js(route('users.index'));
        return {
            t, roles: [], types: [], groups: [], editor: null, errors: {}, loading: true, busy: false, error: '', message: '', usersUrl: '',
            usersUrlFor(role) { return usersUrl + '?role_id=' + encodeURIComponent(role.id); },
            typeLabel(type) { return type.active ? type.name : type.name + ' ' + t.inactive; },
            roleSummary(role) { return (role.all_types ? t.allTypesSummary : (role.document_types.map(type => type.name).join(', ') || t.noTypes)) + (role.is_admin || role.sees_all_documents ? '' : ' (' + t.ownOnly + ')'); },
            typeErrors() { return Object.entries(this.errors).filter(([key]) => key.startsWith('document_type_ids')).flatMap(([, messages]) => messages); },
            async init() { await Promise.all([this.load(), this.loadTypes()]); },
            async load() {
                this.loading = true;
                try {
                    const r = await dms.request('GET', '/admin/roles');
                    if (r.ok) this.roles = r.data.data; else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async loadTypes() {
                try {
                    const [types, groups] = await Promise.all([dms.request('GET', '/document-types'), dms.request('GET', '/admin/document-groups')]);
                    if (types.ok) this.types = types.data.data;
                    if (groups.ok) this.groups = groups.data.data;
                } catch (e) { this.error = t.network; }
            },
            sections() {
                const grouped = this.groups.map(group => ({key: 'g' + group.id, id: group.id, name: group.name, types: this.types.filter(type => type.group && type.group.id === group.id)})).filter(section => section.types.length > 0);
                const rest = this.types.filter(type => !type.group);
                return rest.length ? [...grouped, {key: 'none', id: null, name: t.ungrouped, types: rest}] : grouped;
            },
            selectGroup(section) { this.editor.types = [...new Set([...this.editor.types, ...section.types.map(type => type.id)])]; },
            preview() {
                if (!this.editor) return [];
                return this.groups.filter(group => this.types.some(type => type.group && type.group.id === group.id && (this.editor.scope === 'all' || this.editor.types.includes(type.id)))).map(group => group.name);
            },
            startCreate() { this.errors = {}; this.usersUrl = ''; this.editor = {id: null, name: '', description: '', scope: 'selected', types: [], sees_all_documents: true, can_process_inbox: false}; },
            startEdit(role) {
                this.errors = {}; this.usersUrl = '';
                this.editor = {id: role.id, name: role.name, description: role.description || '', scope: role.all_types ? 'all' : 'selected', types: role.document_types.map(type => type.id), sees_all_documents: role.sees_all_documents, can_process_inbox: role.can_process_inbox};
            },
            toggleType(id, on) { this.editor.types = on ? [...new Set([...this.editor.types, id])] : this.editor.types.filter(typeId => typeId !== id); },
            async save() {
                this.busy = true; this.error = ''; this.message = ''; this.errors = {}; this.usersUrl = '';
                const body = {name: this.editor.name, description: this.editor.description, all_types: this.editor.scope === 'all', sees_all_documents: !!this.editor.sees_all_documents, can_process_inbox: !!this.editor.can_process_inbox, document_type_ids: this.editor.scope === 'all' ? [] : this.editor.types};
                try {
                    const r = this.editor.id ? await dms.request('PUT', '/admin/roles/' + this.editor.id, body) : await dms.request('POST', '/admin/roles', body);
                    if (r.status === 422) { this.errors = r.data.errors || {}; this.error = t.saveFailed; return; }
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    this.message = this.editor.id ? t.saved : t.created;
                    this.editor = null;
                    await this.load();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async makeDefault(role) {
                this.busy = true; this.error = ''; this.message = ''; this.usersUrl = '';
                try {
                    const r = await dms.request('POST', '/admin/roles/' + role.id + '/default');
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    this.message = t.defaultSaved;
                    await this.load();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async remove(role) {
                if (!(await dms.confirm(t.deleteConfirm.replace(':name', role.name), 'danger'))) return;
                this.busy = true; this.error = ''; this.message = ''; this.usersUrl = '';
                try {
                    const r = await dms.request('DELETE', '/admin/roles/' + role.id);
                    if (r.status === 409) { this.error = r.data.message; this.usersUrl = r.data.users_url; return; }
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    this.message = t.deleted;
                    await this.load();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({rolesPage});
</script>
@endpush
