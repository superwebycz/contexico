@extends('layouts.app')
@section('title', __('dms.counterparties.counterparty'))
@section('active', 'counterparties')
@section('content')
<div x-data="counterpartyPage(@js($counterpartyId))" id="counterparty-page">
    <nav class="breadcrumb" aria-label="{{ __('dms.nav.breadcrumb') }}">
        <a href="{{ route('counterparties.index') }}">{{ __('dms.nav.counterparties') }}</a><x-icon name="chevron_right" /><span aria-current="page" x-text="cp ? label(cp) : ''"></span>
    </nav>
    <div class="toolbar doc-header">
        <div class="doc-heading">
            <span class="type-avatar large" aria-hidden="true"><x-icon name="corporate_fare" /></span>
            <div class="doc-heading-text">
                <h2 id="counterparty-title" x-text="cp ? (cp.name !== null ? cp.name : t.unnamedTitle) : t.title">{{ __('dms.counterparties.counterparty') }}</h2>
                <p class="doc-chips" id="counterparty-chips" x-show="cp" x-cloak>
                    <span class="chip review-chip name-proposed" id="counterparty-proposed" x-show="cp && cp.name_proposed" :title="t.proposedHint"><x-icon name="help" /><span>{{ __('dms.counterparties.proposed') }}</span></span>
                    <template x-for="identifier in (cp ? cp.identifiers : [])" :key="identifier.id"><span class="chip identifier-chip" x-text="identifierLabel(identifier)"></span></template>
                </p>
            </div>
        </div>
        <span class="row-actions">
            <button type="button" id="counterparty-confirm-name" x-show="cp && cp.name_proposed && cp.can_name" x-cloak :disabled="busy" @click="confirmName()"><x-icon name="check" />{{ __('dms.common.confirm') }}</button>
            <button type="button" class="secondary" id="counterparty-edit-name" x-show="cp && cp.name_proposed && cp.can_name" x-cloak :disabled="busy" @click="openNaming()"><x-icon name="edit" />{{ __('dms.common.edit') }}</button>
            <button type="button" class="secondary" id="counterparty-rename" x-show="cp && cp.can_rename" x-cloak :disabled="busy" @click="openNaming()"><x-icon name="edit" />{{ __('dms.counterparties.rename') }}</button>
            <button type="button" class="secondary" id="counterparty-merge" x-show="cp && cp.can_manage" x-cloak :disabled="busy" @click="openMerge()">{{ __('dms.counterparties.merge') }}</button>
            <a class="btn secondary" href="{{ route('counterparties.index') }}"><x-icon name="arrow_back" />{{ __('dms.common.back') }}</a>
        </span>
    </div>
    <div class="error" role="alert" x-show="error" x-text="error" x-cloak></div>
    <div class="success" role="status" id="counterparty-message" x-show="message" x-cloak><span x-text="message"></span> <span x-show="queued" x-text="t.queued"></span></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>

    <div class="empty-state" id="counterparty-missing" x-show="missing" x-cloak>
        <x-icon name="corporate_fare" class="empty-icon" />
        <p class="empty-title">{{ __('dms.counterparties.not_found') }}</p>
        <a class="btn" href="{{ route('counterparties.index') }}">{{ __('dms.common.back') }}</a>
    </div>

    <form class="form-panel" id="counterparty-naming" x-show="namingOpen()" x-cloak @submit.prevent="saveName()">
        <h3 class="section-title"><x-icon name="edit" /><span x-text="cp && cp.name === null ? t.nameAction : (cp && cp.name_proposed ? t.edit : t.rename)"></span></h3>
        <p class="hint" x-show="cp && cp.name_proposed">{{ __('dms.counterparties.proposed_hint') }}</p>
        <label for="counterparty-name">{{ __('dms.counterparties.name') }}</label>
        <input type="text" id="counterparty-name" maxlength="150" autocomplete="off" spellcheck="false" aria-describedby="counterparty-name-error counterparty-name-hint" :aria-invalid="nameError !== '' ? 'true' : 'false'" x-model="nameValue">
        <div class="field-error" role="alert" id="counterparty-name-error" x-show="nameError" x-text="nameError" x-cloak></div>
        <p class="hint" id="counterparty-name-hint" x-show="cp && !cp.can_manage">{{ __('dms.counterparties.name_hint') }}</p>
        <div class="row-actions">
            <button type="submit" id="counterparty-name-save" :disabled="busy || nameValue.trim() === ''"><x-icon name="check" /><span x-text="cp && cp.name === null ? t.nameAction : t.save"></span></button>
            <button type="button" class="secondary" id="counterparty-name-cancel" x-show="cp && cp.name !== null" :disabled="busy" @click="closeNaming()">{{ __('dms.common.cancel') }}</button>
        </div>
    </form>

    <template x-if="cp">
        <div class="counterparty-panels">
            <div class="form-panel" id="counterparty-identifiers">
                <h3 class="section-title"><x-icon name="local_offer" />{{ __('dms.counterparties.identifiers') }}</h3>
                <ul class="related-list">
                    <template x-for="identifier in cp.identifiers" :key="identifier.id">
                        <li class="related-item" :data-identifier="identifier.id" :data-kind="identifier.kind">
                            <span class="related-body"><span class="related-line"><strong x-text="kinds[identifier.kind] || identifier.kind"></strong><span class="identifier-value" x-text="identifier.value"></span></span></span>
                            <span class="row-actions related-actions" x-show="cp.can_manage">
                                <button type="button" class="small secondary identifier-remove" :disabled="busy" :aria-label="$dms.fill(t.removeLabel, 'identifier', identifierLabel(identifier))" @click="removeIdentifier(identifier)"><x-icon name="delete" />{{ __('dms.counterparties.identifier_remove') }}</button>
                            </span>
                        </li>
                    </template>
                </ul>
                <form id="counterparty-identifier-add" x-show="cp.can_manage" @submit.prevent="addIdentifier()">
                    <div class="field-grid">
                        <div>
                            <label for="counterparty-identifier-kind">{{ __('dms.counterparties.identifier_kind') }}</label>
                            <select id="counterparty-identifier-kind" x-model="kind">
                                @foreach (__('dms.related.identifier_kinds') as $kind => $kindLabel)
                                    <option value="{{ $kind }}">{{ $kindLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="counterparty-identifier-value">{{ __('dms.counterparties.identifier_value') }}</label>
                            <input type="text" id="counterparty-identifier-value" maxlength="40" autocomplete="off" spellcheck="false" aria-describedby="counterparty-identifier-error" :aria-invalid="identifierError !== '' ? 'true' : 'false'" x-model="value">
                        </div>
                    </div>
                    <div class="field-error" role="alert" id="counterparty-identifier-error" x-show="identifierError" x-text="identifierError" x-cloak></div>
                    <div class="row-actions">
                        <button type="submit" class="small" id="counterparty-identifier-submit" :disabled="busy || value.trim() === ''"><x-icon name="add" />{{ __('dms.counterparties.identifier_add') }}</button>
                        <button type="button" class="small secondary" id="counterparty-merge-taken" x-show="taken" x-cloak :disabled="busy" @click="mergeTaken()" x-text="taken ? $dms.fill(t.mergeWith, 'name', taken.label) : ''"></button>
                    </div>
                </form>
            </div>

            <div class="form-panel" id="counterparty-documents">
                <h3 class="section-title"><x-icon name="description" />{{ __('dms.counterparties.by_type') }}</h3>
                <p class="hint" id="counterparty-no-documents" x-show="cp.by_type.length === 0">{{ __('dms.counterparties.no_documents') }}</p>
                <table id="counterparty-by-type" x-show="cp.by_type.length > 0">
                    <thead><tr><th>{{ __('dms.documents.type') }}</th><th class="num">{{ __('dms.counterparties.documents_count') }}</th></tr></thead>
                    <tbody>
                        <template x-for="group in cp.by_type" :key="group.document_type.id">
                            <tr :data-document-type="group.document_type.id">
                                <td><x-type-chip type="group.document_type" /></td>
                                <td class="num"><a :href="typeUrl(group.document_type.id)" x-text="group.count" :aria-label="typeLabel(group)" :title="typeLabel(group)"></a></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <a class="btn" id="counterparty-all-documents" x-show="cp.documents_count > 0" :href="documentsUrl()"><x-icon name="folder_open" />{{ __('dms.counterparties.all_documents') }}</a>
            </div>

            <div class="form-panel" id="counterparty-other-names" x-show="cp.other_names.length > 0 || cp.can_manage">
                <h3 class="section-title"><x-icon name="label" />{{ __('dms.counterparties.other_names') }}</h3>
                <p class="hint" x-show="cp.other_names.length === 0">{{ __('dms.counterparties.other_names_none') }}</p>
                <ul class="related-list">
                    <template x-for="other in cp.other_names" :key="other.id">
                        <li class="related-item" :data-other-name="other.id"><span class="related-name" x-text="other.name"></span></li>
                    </template>
                </ul>
                <a id="counterparty-remembered-names" x-show="cp.can_manage" href="{{ route('settings.index') }}#setting-remembered-names">{{ __('dms.counterparties.other_names_manage') }}</a>
            </div>
        </div>
    </template>

    <dialog class="confirm-dialog related-dialog" id="counterparty-merge-dialog" x-ref="mergeDialog" aria-labelledby="counterparty-merge-title" @close="resetMerge()">
        <form method="dialog" @submit.prevent="lookup()">
            <h3 id="counterparty-merge-title"><x-icon name="corporate_fare" />{{ __('dms.counterparties.merge_into') }}</h3>
            <p class="hint">{{ __('dms.counterparties.merge_hint') }}</p>
            <label for="counterparty-merge-query">{{ __('dms.counterparties.search') }}</label>
            <input type="search" id="counterparty-merge-query" maxlength="100" autocomplete="off" spellcheck="false" aria-describedby="counterparty-merge-status" x-model="mergeQuery" @input.debounce.300ms="lookup()">
            <p class="hint" id="counterparty-merge-status" aria-live="polite" :class="{warning: mergeTooShort !== ''}" x-text="mergeStatus()"></p>
            <div class="error" role="alert" x-show="mergeError" x-text="mergeError" x-cloak></div>
            <ul class="related-list" id="counterparty-merge-hits">
                <template x-for="hit in mergeHits" :key="hit.id">
                    <li class="related-item" :data-hit="hit.id">
                        <span class="type-avatar" aria-hidden="true"><x-icon name="corporate_fare" /></span>
                        <span class="related-body">
                            <span class="related-line"><span class="related-name" x-text="label(hit)"></span><span class="chip unnamed-chip" x-show="hit.name === null"><span>{{ __('dms.counterparties.unnamed') }}</span></span></span>
                            <span class="hint" x-text="identifiersText(hit)"></span>
                        </span>
                        <button type="button" class="small" :disabled="busy" :aria-label="$dms.fill(t.mergeWith, 'name', label(hit))" @click="chooseTarget(hit)">{{ __('dms.counterparties.merge') }}</button>
                    </li>
                </template>
            </ul>
            <div class="row-actions dialog-actions">
                <button type="button" class="secondary" @click="$refs.mergeDialog.close()">{{ __('dms.common.cancel') }}</button>
            </div>
        </form>
    </dialog>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function counterpartyPage(requestedId) {
        const t = @js([
            'title' => __('dms.counterparties.counterparty'), 'unnamedTitle' => __('dms.counterparties.unnamed_title'), 'proposedHint' => __('dms.counterparties.proposed_hint'),
            'nameAction' => __('dms.counterparties.name_action'), 'rename' => __('dms.counterparties.rename'), 'edit' => __('dms.common.edit'), 'save' => __('dms.common.save'),
            'named' => __('dms.counterparties.named'), 'added' => __('dms.counterparties.identifier_added'), 'removed' => __('dms.counterparties.identifier_removed'),
            'removeLabel' => __('dms.counterparties.identifier_remove_label'), 'confirmRemove' => __('dms.counterparties.confirm_identifier_remove'),
            'mergeWith' => __('dms.counterparties.merge_with'), 'confirmMerge' => __('dms.counterparties.confirm_merge'), 'merged' => __('dms.counterparties.merged_done'),
            'queued' => __('dms.counterparties.queued'), 'noneFound' => __('dms.counterparties.none_found'), 'documentsOfType' => __('dms.counterparties.documents_of_type'),
            'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        const kinds = @js(__('dms.related.identifier_kinds'));
        const listUrl = @js(route('counterparties.index'));
        const showTemplate = @js(route('counterparties.show', ['counterpartyId' => '__ID__']));
        const documentsList = @js(route('documents.index'));
        return {
            t, kinds, id: requestedId, cp: null, loading: true, missing: false, busy: false, error: '', message: '', queued: false,
            naming: false, nameValue: '', nameError: '', kind: 'company', value: '', identifierError: '', taken: null,
            mergeQuery: '', mergeHits: [], mergeSearched: false, mergeTooShort: '', mergeError: '', mergeToken: 0,
            identifierLabel(identifier) { return (kinds[identifier.kind] || identifier.kind) + ' ' + identifier.value; },
            label(item) { return item.name !== null ? item.name : (item.identifiers.length > 0 ? this.identifierLabel(item.identifiers[0]) : t.unnamedTitle); },
            identifiersText(item) { return item.identifiers.map((identifier) => this.identifierLabel(identifier)).join(', '); },
            resetMerge() { this.mergeQuery = ''; this.mergeHits = []; this.mergeSearched = false; this.mergeTooShort = ''; this.mergeError = ''; },
            documentsUrl() { return documentsList + '?counterparty_id=' + encodeURIComponent(this.cp.id); },
            typeUrl(typeId) { return this.documentsUrl() + '&document_type_id=' + encodeURIComponent(typeId); },
            typeLabel(group) { return t.documentsOfType.replace(':type', () => group.document_type.name).replace(':count', group.count); },
            namingOpen() { return !!this.cp && ((this.cp.name === null && this.cp.can_name) || this.naming); },
            init() { this.load(); },
            async load() {
                this.loading = true; this.error = '';
                try {
                    const r = await dms.request('GET', '/counterparties/' + encodeURIComponent(this.id));
                    if (r.status === 404) { this.gone(); return; }
                    if (!r.ok) { this.error = t.loadFailed; return; }
                    this.apply(r.data);
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            apply(body) {
                if (!body || !body.data) { window.location = listUrl; return false; }
                const data = body.data;
                if (body.meta && body.meta.requested_id !== data.id) window.history.replaceState(null, '', showTemplate.replace('__ID__', data.id));
                this.id = data.id; this.cp = data; this.missing = false; this.naming = false; this.nameError = '';
                this.nameValue = data.name !== null ? data.name : (data.other_names.length > 0 ? data.other_names[0].name : '');
                this.queued = !!(body.meta && body.meta.queued);
                return true;
            },
            gone() { this.cp = null; this.missing = true; this.naming = false; },
            failure(r) {
                if (r.status === 422 && r.data && r.data.errors) return Object.values(r.data.errors).flat()[0];
                if (r.data && r.data.error && r.data.error.message) return r.data.error.message;
                return r.status === 403 ? t.forbidden : t.saveFailed;
            },
            openNaming() {
                this.naming = true; this.nameError = ''; this.nameValue = this.cp.name || '';
                this.$nextTick(() => document.getElementById('counterparty-name').focus());
            },
            closeNaming() { this.naming = false; this.nameError = ''; this.nameValue = this.cp.name || ''; },
            async confirmName() { await this.sendName(this.cp.name); },
            async saveName() { await this.sendName(this.nameValue); },
            async sendName(name) {
                this.busy = true; this.error = ''; this.message = ''; this.nameError = '';
                try {
                    const r = await dms.request('PUT', '/counterparties/' + this.id, {name});
                    if (r.status === 404) { this.gone(); return; }
                    if (!r.ok) {
                        const refusal = this.failure(r);
                        if (r.status === 403) await this.load();
                        if (this.namingOpen()) this.nameError = refusal; else this.error = refusal;
                        return;
                    }
                    if (this.apply(r.data)) this.message = t.named;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async addIdentifier() {
                this.busy = true; this.error = ''; this.message = ''; this.identifierError = ''; this.taken = null;
                try {
                    const r = await dms.request('POST', '/admin/counterparties/' + this.id + '/identifiers', {kind: this.kind, value: this.value});
                    if (r.status === 404) { this.gone(); return; }
                    if (!r.ok) {
                        this.identifierError = this.failure(r);
                        const refusal = r.data && r.data.error;
                        if (refusal && refusal.code === 'taken' && refusal.counterparty_id) await this.offerTaken(refusal.counterparty_id);
                        return;
                    }
                    if (this.apply(r.data)) { this.value = ''; this.message = t.added; }
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async offerTaken(otherId) {
                const r = await dms.request('GET', '/counterparties/' + encodeURIComponent(otherId));
                if (r.ok && r.data && r.data.data && r.data.data.id !== this.id) this.taken = {id: r.data.data.id, label: this.label(r.data.data)};
            },
            async removeIdentifier(identifier) {
                if (!(await dms.confirm(t.confirmRemove.replace(':identifier', () => this.identifierLabel(identifier)), 'warning'))) return;
                this.busy = true; this.error = ''; this.message = ''; this.taken = null;
                try {
                    const r = await dms.request('DELETE', '/admin/counterparties/' + this.id + '/identifiers/' + identifier.id);
                    if (r.status === 404) { this.gone(); return; }
                    if (!r.ok) { this.error = this.failure(r); return; }
                    if (this.apply(r.data)) this.message = t.removed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            openMerge() {
                this.mergeError = ''; this.mergeQuery = ''; this.mergeHits = []; this.mergeSearched = false; this.mergeTooShort = '';
                this.$refs.mergeDialog.showModal();
                this.$nextTick(() => document.getElementById('counterparty-merge-query').focus());
                this.lookup();
            },
            mergeStatus() {
                if (this.mergeTooShort !== '') return this.mergeTooShort;
                return this.mergeSearched && this.mergeHits.length === 0 ? t.noneFound : '';
            },
            async lookup() {
                const token = ++this.mergeToken;
                const q = this.mergeQuery.trim();
                this.mergeError = '';
                try {
                    const r = await dms.request('GET', '/counterparties' + (q === '' ? '' : '?q=' + encodeURIComponent(q)));
                    if (token !== this.mergeToken) return;
                    if (r.status === 422 && r.data && r.data.error && r.data.error.code === 'query_too_short') { this.mergeTooShort = r.data.error.message; return; }
                    this.mergeTooShort = '';
                    if (!r.ok) { this.mergeError = (r.data && r.data.error && r.data.error.message) || t.loadFailed; return; }
                    this.mergeHits = r.data.data.filter((hit) => hit.id !== this.id); this.mergeSearched = true;
                } catch (e) { if (token === this.mergeToken) this.mergeError = t.network; }
            },
            async chooseTarget(hit) {
                this.$refs.mergeDialog.close();
                await this.merge({id: hit.id, label: this.label(hit)});
            },
            async mergeTaken() { if (this.taken) await this.merge(this.taken); },
            async merge(target) {
                const source = this.label(this.cp);
                if (!(await dms.confirm(t.confirmMerge.replace(':source', () => source).replace(/:target/g, () => target.label), 'danger'))) return;
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/counterparties/' + this.id + '/merge', {into_id: target.id});
                    if (r.status === 404) { this.gone(); return; }
                    if (!r.ok) {
                        if (r.data && r.data.error && r.data.error.code === 'merged') { window.location.reload(); return; }
                        this.error = this.failure(r);
                        return;
                    }
                    if (this.apply(r.data)) { this.taken = null; this.identifierError = ''; this.value = ''; this.message = t.merged; }
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({counterpartyPage});
</script>
@endpush
