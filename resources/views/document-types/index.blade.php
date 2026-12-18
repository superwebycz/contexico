@extends('layouts.app')
@section('title', __('dms.document_types.title'))
@section('active', 'document-types')
@section('content')
<div x-data="documentTypesPage()">
    <div class="toolbar">
        <h2>{{ __('dms.document_types.title') }}</h2>
        <div class="row-actions" x-show="tab === 'types'">
            <button type="button" class="secondary" id="linking-recommended-open" @click="openRecommended()"><x-icon name="link" />{{ __('dms.document_types.linking.recommended_button') }}</button>
            <a class="btn" href="{{ route('document-types.create') }}">{{ __('dms.document_types.new') }}</a>
        </div>
    </div>
    <div class="row-actions" role="tablist">
        <button type="button" id="tab-types" role="tab" :class="tab === 'types' ? '' : 'secondary'" :aria-selected="tab === 'types'" @click="tab = 'types'">{{ __('dms.document_types.title') }}</button>
        <button type="button" id="tab-groups" role="tab" :class="tab === 'groups' ? '' : 'secondary'" :aria-selected="tab === 'groups'" @click="tab = 'groups'">{{ __('dms.document_groups.title') }}</button>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>

    <div class="form-panel" id="linking-recommended" x-show="tab === 'types' && recommended !== null" x-cloak>
        <h3 class="section-title"><x-icon name="link" />{{ __('dms.document_types.linking.recommended_title') }}</h3>
        <p class="hint">{{ __('dms.document_types.linking.recommended_intro') }}</p>
        <p x-show="recommended && recommended.length === 0">{{ __('dms.document_types.linking.recommended_none') }}</p>
        <template x-for="row in recommended || []" :key="row.document_type.id">
            <label class="check linking-recommended-row" :data-type="row.document_type.id">
                <input type="checkbox" :value="row.document_type.id" x-model.number="chosen">
                <span><x-type-chip type="row.document_type" /> <span class="hint" x-show="row.configured">{{ __('dms.document_types.linking.configured') }}</span><br>
                <span class="hint" x-text="citesText(row)"></span></span>
            </label>
        </template>
        <div class="row-actions">
            <button type="button" id="linking-recommended-apply" :disabled="busy || chosen.length === 0" @click="applyRecommended()">{{ __('dms.document_types.linking.apply') }}</button>
            <button type="button" class="secondary" @click="recommended = null">{{ __('dms.document_types.linking.cancel') }}</button>
        </div>
    </div>

    <div x-show="tab === 'types'" id="types-panel">
        <p x-show="!loading && items.length === 0" x-cloak>{{ __('dms.common.empty') }}</p>
        <table x-show="items.length > 0" x-cloak>
            <thead><tr><th>{{ __('dms.common.name') }}</th><th>{{ __('dms.common.code') }}</th><th>{{ __('dms.common.version') }}</th><th>{{ __('dms.document_groups.column_group') }}</th><th>{{ __('dms.document_groups.column_roles') }}</th><th>{{ __('dms.common.status') }}</th><th></th></tr></thead>
            <tbody>
                <template x-for="item in items" :key="item.id">
                    <tr :data-type="item.id">
                        <td><x-type-chip type="item" /></td>
                        <td class="type-code" x-text="item.code"></td>
                        <td x-text="item.version"></td>
                        <td x-text="item.group ? item.group.name : '–'"></td>
                        <td :class="{muted: rolesOf(item).length === 0}" x-text="rolesOf(item).join(', ') || t.nobody"></td>
                        <td><span class="badge" :class="{off: !item.active}" x-text="item.active ? t.active : t.inactive"></span></td>
                        <td class="actions">
                            <a class="btn small secondary" :href="editUrl(item.id)">{{ __('dms.common.edit') }}</a>
                            <button type="button" class="small danger" x-show="item.active" @click="deactivate(item)">{{ __('dms.common.deactivate') }}</button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>

    <div x-show="tab === 'groups'" id="groups-panel" x-cloak>
        <p class="hint">{{ __('dms.document_groups.intro') }}</p>
        <p class="hint" id="groups-ungrouped" x-show="ungrouped() > 0" x-text="ungroupedTip()"></p>
        <form class="row-actions" @submit.prevent="addGroup()">
            <label for="group-name" class="inline-label">{{ __('dms.document_groups.name') }}</label>
            <input type="text" id="group-name" maxlength="40" x-model="newGroup" required>
            <button type="submit" :disabled="busy">{{ __('dms.document_groups.new') }}</button>
        </form>
        <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]" x-cloak></div>
        <p x-show="!loading && groups.length === 0">{{ __('dms.document_groups.none') }}</p>
        <table x-show="groups.length > 0" id="groups-table">
            <thead><tr><th>{{ __('dms.document_groups.name') }}</th><th>{{ __('dms.document_groups.types') }}</th><th></th></tr></thead>
            <tbody>
                <template x-for="(group, index) in groups" :key="group.id">
                    <tr :data-group="group.id">
                        <td x-text="group.name"></td>
                        <td x-text="$dms.names(group.document_types) || '–'"></td>
                        <td class="actions">
                            <button type="button" class="small secondary" :aria-label="t.up" :title="t.up" :disabled="busy || index === 0" @click="move(index, -1)">↑</button>
                            <button type="button" class="small secondary" :aria-label="t.down" :title="t.down" :disabled="busy || index === groups.length - 1" @click="move(index, 1)">↓</button>
                            <button type="button" class="small" :disabled="busy" @click="renameGroup(group)">{{ __('dms.document_groups.rename') }}</button>
                            <button type="button" class="small danger" :disabled="busy" @click="deleteGroup(group)">{{ __('dms.document_groups.delete') }}</button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function documentTypesPage() {
        const t = @js([
            'active' => __('dms.common.active'), 'inactive' => __('dms.common.inactive'), 'confirm' => __('dms.document_types.confirm_deactivate'), 'loadFailed' => __('dms.common.load_failed'),
            'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'), 'nobody' => __('dms.document_groups.nobody'),
            'up' => __('dms.document_groups.up'), 'down' => __('dms.document_groups.down'), 'deleteConfirm' => __('dms.document_groups.delete_confirm'), 'renamePrompt' => __('dms.document_groups.name'),
            'saved' => __('dms.document_groups.saved'), 'cites' => __('dms.document_types.linking.cites'), 'citesNone' => __('dms.document_types.linking.cites_none'),
            'needsChoice' => __('dms.document_types.linking.needs_choice'), 'kindNames' => __('dms.document_types.linking.kind_names'), 'applied' => __('dms.document_types.linking.applied'),
            'ungrouped' => [trans_choice('dms.document_groups.ungrouped_tip', 1), trans_choice('dms.document_groups.ungrouped_tip', 2, ['count' => ':count']), trans_choice('dms.document_groups.ungrouped_tip', 5, ['count' => ':count'])],
        ]);
        const editTemplate = @js(route('document-types.edit', ['documentType' => '__ID__']));
        return {
            t, items: [], groups: [], roles: [], loading: true, busy: false, error: '', message: '', errors: {}, newGroup: '', recommended: null, chosen: [],
            tab: new URLSearchParams(window.location.search).get('tab') === 'groups' ? 'groups' : 'types',
            editUrl(id) { return editTemplate.replace('__ID__', id); },
            rolesOf(item) { return this.roles.filter(role => role.all_types || role.document_types.some(type => type.id === item.id)).map(role => role.name); },
            ungrouped() { return this.items.filter(item => !item.group).length; },
            ungroupedTip() { const n = this.ungrouped(); return (n === 1 ? t.ungrouped[0] : (n < 5 ? t.ungrouped[1] : t.ungrouped[2])).replace(':count', n); },
            async init() { await this.load(); },
            async load() {
                try {
                    const [types, groups, roles] = await Promise.all([dms.request('GET', '/document-types'), dms.request('GET', '/admin/document-groups'), dms.request('GET', '/admin/roles')]);
                    if (types.ok && groups.ok && roles.ok) { this.items = types.data.data; this.groups = groups.data.data; this.roles = roles.data.data; }
                    else this.error = [types, groups, roles].some(r => r.status === 403) ? t.forbidden : t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async openRecommended() {
                this.error = ''; this.message = '';
                try {
                    const r = await dms.request('GET', '/admin/linking/recommended');
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.loadFailed; return; }
                    this.recommended = r.data.data;
                    this.chosen = this.recommended.filter(row => !row.configured).map(row => row.document_type.id);
                } catch (e) { this.error = t.network; }
            },
            citesText(row) {
                const names = row.recommendation.targets.map(target => {
                    const type = target.choices.find(choice => choice.id === target.target_type_id);
                    return type ? type.name : t.needsChoice.replace(':kind', t.kindNames[target.kind] || target.kind);
                });
                return t.cites + ': ' + (names.join(', ') || t.citesNone);
            },
            async applyRecommended() {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/linking/recommended', {type_ids: this.chosen});
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.saveFailed; return; }
                    this.recommended = null;
                    this.message = t.applied;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async deactivate(item) {
                if (!(await dms.confirm(t.confirm, 'warning'))) return;
                this.error = '';
                try {
                    const r = await dms.request('POST', '/document-types/' + item.id + '/deactivate');
                    if (r.ok) await this.load(); else this.error = r.status === 403 ? t.forbidden : t.saveFailed;
                } catch (e) { this.error = t.network; }
            },
            async groupRequest(method, path, body) {
                this.busy = true; this.error = ''; this.message = ''; this.errors = {};
                try {
                    const r = await dms.request(method, path, body);
                    if (r.status === 422) { this.errors = r.data.errors || {}; this.error = (this.errors.name && this.errors.name[0]) || (this.errors.ids && this.errors.ids[0]) || t.saveFailed; return false; }
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.saveFailed; return false; }
                    this.message = t.saved;
                    await this.load();
                    return true;
                } catch (e) { this.error = t.network; return false; } finally { this.busy = false; }
            },
            async addGroup() { if (await this.groupRequest('POST', '/admin/document-groups', {name: this.newGroup})) this.newGroup = ''; },
            async renameGroup(group) {
                const name = prompt(t.renamePrompt, group.name);
                if (name && name !== group.name) await this.groupRequest('PUT', '/admin/document-groups/' + group.id, {name});
            },
            async deleteGroup(group) {
                if (await dms.confirm(t.deleteConfirm.replace(':name', group.name), 'danger')) await this.groupRequest('DELETE', '/admin/document-groups/' + group.id);
            },
            async move(index, delta) {
                const ids = this.groups.map(group => group.id);
                ids.splice(index + delta, 0, ids.splice(index, 1)[0]);
                await this.groupRequest('POST', '/admin/document-groups/reorder', {ids});
            },
        };
    }

    dms.register({documentTypesPage});
</script>
@endpush
