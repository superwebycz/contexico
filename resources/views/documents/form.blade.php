@extends('layouts.app')
@section('title', $documentId ? __('dms.documents.edit') : __('dms.documents.new'))
@section('active', 'documents')
@section('content')
<div x-data="documentForm(@js($documentId))">
    <div class="toolbar">
        <h2>{{ $documentId ? __('dms.documents.edit') : __('dms.documents.new') }}</h2>
        <a class="btn secondary" :href="id ? showUrl(id) : indexUrl"><x-icon name="arrow_back" />{{ __('dms.common.back') }}</a>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <template x-if="uploadErrors.length > 0">
        <div class="error">
            <template x-for="message in uploadErrors"><div x-text="message"></div></template>
            <a :href="showUrl(savedId)">{{ __('dms.documents.detail') }}</a>
        </div>
    </template>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>

    <form x-show="!loading" x-cloak @submit.prevent="save()">
        <div class="form-panel">
            <label for="document-name">{{ __('dms.documents.name') }} *</label>
            <input id="document-name" type="text" maxlength="255" x-model="form.name" required>
            <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]" x-cloak></div>

            <label for="document-type">{{ __('dms.documents.type') }} *</label>
            <select id="document-type" x-model="form.document_type_id" @change="selectType()" :disabled="!!id" required>
                <option value="">{{ __('dms.documents.choose') }}</option>
                <template x-for="type in types" :key="type.id"><option :value="type.id" x-text="type.name" :selected="$dms.same(type.id, form.document_type_id)"></option></template>
            </select>
            <div class="field-error" x-show="errors.document_type_id" x-text="errors.document_type_id && errors.document_type_id[0]" x-cloak></div>
            <p class="hint" x-show="id && typeVersion" x-text="t.versionNotice.replace(':version', typeVersion)"></p>

            <label for="document-department">{{ __('dms.documents.department') }} *</label>
            <select id="document-department" x-model="form.department_id" required>
                <option value="">{{ __('dms.documents.choose') }}</option>
                <template x-for="department in departmentChoices(form.department_id)" :key="department.id"><option :value="department.id" x-text="label(department)" :selected="$dms.same(department.id, form.department_id)"></option></template>
            </select>
            <div class="field-error" x-show="errors.department_id" x-text="errors.department_id && errors.department_id[0]" x-cloak></div>

            <label for="document-summary">{{ __('dms.documents.summary') }}</label>
            <textarea id="document-summary" rows="3" maxlength="{{ \App\Documents\Summary::MAX }}" x-model="form.summary"></textarea>
            <p class="hint">{{ __('dms.documents.summary_hint') }}</p>
            <div class="field-error" x-show="errors.summary" x-text="errors.summary && errors.summary[0]" x-cloak></div>
        </div>

        <div class="form-panel">
            <h3>{{ __('dms.documents.metadata') }}</h3>
            @include('documents._metadata-fields')
        </div>

        <div class="form-panel" x-show="!id">
            <h3>{{ __('dms.files.title') }}</h3>
            @include('documents._upload', ['wrapper' => 'div'])
        </div>

        <button type="submit" x-show="!savedId" :disabled="busy" x-text="busy && uploading ? t.uploading : t.save"></button>
    </form>
</div>
@endsection
@push('scripts')
@include('documents._metadata-script')
@include('documents._upload-script')
<script nonce="{{ $cspNonce }}">
    function documentForm(id) {
        const t = @js([
            'save' => __('dms.common.save'), 'uploading' => __('dms.files.uploading'), 'amountValue' => __('dms.documents.amount_value'), 'currency' => __('dms.documents.currency'),
            'inactive' => __('dms.documents.inactive'), 'versionNotice' => __('dms.documents.version_notice'), 'loadFailed' => __('dms.common.load_failed'),
            'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'notFound' => __('dms.documents.not_found'),
            'typeChanged' => __('dms.documents.type_changed'), 'notDraft' => __('dms.documents.not_draft'), 'uploadFailed' => __('dms.files.upload_failed'),
            'savedButUploadFailed' => __('dms.files.saved_but_upload_failed'), 'tooLarge' => __('dms.files.too_large'), 'storage' => __('dms.files.storage_unavailable'),
        ]);
        const indexUrl = @js(route('documents.index'));
        const showTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        return {
            ...metadataEditor(t),
            ...documentUpload({
                id: (vm) => vm.savedId,
                existing: () => [],
                editable: (vm) => !vm.id && !vm.savedId,
                inline: (vm) => !vm.savedId,
                done: (vm) => vm.filesUploaded(),
                texts: {uploading: t.uploading, uploadFailed: t.uploadFailed, tooLarge: t.tooLarge, storage: t.storage, network: t.network},
            }),
            id, t, indexUrl, loading: true, busy: false, uploading: false, error: '', uploadErrors: [], savedId: null,
            form: {name: '', document_type_id: '', department_id: '', summary: ''}, typeVersion: null, types: [],
            showUrl(documentId) { return showTemplate.replace('__ID__', documentId); },
            async init() {
                try {
                    const [types, departments, currencies, users] = await Promise.all([
                        dms.request('GET', '/document-types' + (id ? '' : '?active=1')), dms.request('GET', '/departments'), dms.request('GET', '/currencies'), dms.request('GET', '/users' + (id ? '?include_inactive=1' : '')),
                    ]);
                    if (!types.ok || !departments.ok || !currencies.ok || !users.ok) { this.error = t.loadFailed; return; }
                    this.types = types.data.data; this.departments = departments.data.data; this.currencies = currencies.data.data; this.users = users.data.data;
                    if (id) await this.loadDocument(); else await this.limitToGroup();
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async limitToGroup() {
                const groupId = (new URLSearchParams(window.location.search).get('group') || '').replace(/\D/g, '');
                if (!groupId) return;
                const g = await dms.request('GET', '/document-groups/' + groupId);
                if (!g.ok) return;
                const allowed = g.data.data.document_types.map(type => type.id);
                this.types = this.types.filter(type => allowed.includes(type.id));
                if (this.types.length === 1) { this.form.document_type_id = String(this.types[0].id); await this.selectType(); }
            },
            async loadDocument() {
                const r = await dms.request('GET', '/documents/' + id);
                if (!r.ok) { this.error = r.status === 404 ? t.notFound : t.loadFailed; return; }
                const d = r.data.data;
                this.form = {name: d.name, document_type_id: String(d.document_type.id), department_id: String(d.department.id), summary: d.summary || ''};
                this.typeVersion = d.type_version;
                this.original = d.metadata;
                await this.loadFields(d.document_type.id, d.type_version);
            },
            async selectType() {
                this.fields = []; this.original = {};
                if (this.form.document_type_id) await this.loadFields(this.form.document_type_id, null);
            },
            failure(r) {
                if (r.status === 422) { this.errors = r.data.errors || {}; return t.saveFailed; }
                if (r.status === 409) return id ? t.notDraft : t.typeChanged;
                if (r.status === 404) return t.notFound;
                return t.saveFailed;
            },
            async save() {
                if (this.savedId) return;
                this.busy = true; this.errors = {}; this.error = ''; this.uploadErrors = [];
                const body = {name: this.form.name, department_id: Number(this.form.department_id), metadata: this.metadata(), summary: this.form.summary.trim() === '' ? null : this.form.summary};
                try {
                    const r = id ? await dms.request('PUT', '/documents/' + id, body) : await dms.request('POST', '/documents', {...body, document_type_id: Number(this.form.document_type_id)});
                    if (!r.ok) { this.error = this.failure(r); return; }
                    this.savedId = r.data.data.id;
                    if (id) { window.location = this.showUrl(this.savedId); return; }
                    this.uploading = true;
                    await this.upSubmit();
                } catch (e) { this.error = t.network; } finally { this.busy = false; this.uploading = false; }
            },
            filesUploaded() {
                this.uploadErrors = this.upFailures();
                if (this.uploadErrors.length === 0) window.location = this.showUrl(this.savedId);
                else this.error = t.savedButUploadFailed;
            },
        };
    }

    dms.register({documentForm});
</script>
@endpush
