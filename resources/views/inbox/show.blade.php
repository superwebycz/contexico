@extends('layouts.app')
@section('title', __('dms.inbox.detail'))
@section('active', 'inbox')
@section('content')
<div x-data="inboxItem(@js($itemId))">
    <div class="toolbar">
        <h2 x-text="item ? item.original_name : t.title"></h2>
        <a class="btn secondary" href="{{ route('inbox.index') }}"><x-icon name="arrow_back" />{{ __('dms.common.back') }}</a>
    </div>
    <div class="error" id="inbox-item-error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>

    <template x-if="item">
        <div class="doc-layout">
            <div class="doc-main">
                <div class="form-panel" id="inbox-details">
                    <dl class="details">
                        <dt x-show="classify && item.text_status" x-cloak>{{ __('dms.inbox.text') }}</dt><dd x-show="classify && item.text_status" id="inbox-text-status" x-text="t.textStatuses[item.text_status] || ''" x-cloak></dd>
                        <dt>{{ __('dms.inbox.status') }}</dt><dd><span class="badge" id="inbox-status-badge" :data-status="item.status" x-text="t.statuses[item.status]"></span></dd>
                        <dt>{{ __('dms.inbox.size') }}</dt><dd x-text="item.size === null ? '–' : formatSize(item.size)"></dd>
                        <dt>{{ __('dms.inbox.type') }}</dt><dd x-text="item.mime_type || '–'"></dd>
                        <dt>{{ __('dms.inbox.received') }}</dt><dd x-text="formatDateTime(item.imported_at || item.created_at)"></dd>
                        <dt x-show="mail()" x-cloak>{{ __('dms.inbox.source.sender') }}</dt><dd x-show="mail()" id="inbox-mail-sender" x-text="mailSender()" x-cloak></dd>
                        <dt x-show="mail() && mail().forwarded_by" x-cloak>{{ __('dms.inbox.source.forwarded_by') }}</dt><dd x-show="mail() && mail().forwarded_by" id="inbox-mail-forwarded" x-text="mail() ? mail().forwarded_by || '' : ''" x-cloak></dd>
                        <dt x-show="mail()" x-cloak>{{ __('dms.inbox.source.subject') }}</dt><dd x-show="mail()" id="inbox-mail-subject" x-text="mail() ? mail().subject || '–' : ''" x-cloak></dd>
                        <dt x-show="mail()" x-cloak>{{ __('dms.inbox.source.date') }}</dt><dd x-show="mail()" id="inbox-mail-date" x-text="mail() ? formatDateTime(mail().date) : ''" x-cloak></dd>
                        <dt x-show="mail()" x-cloak>{{ __('dms.inbox.source.mailbox') }}</dt><dd x-show="mail()" id="inbox-mail-mailbox" x-text="mail() && mail().mailbox ? mail().mailbox.name : '–'" x-cloak></dd>
                        <dt>{{ __('dms.inbox.assigned') }}</dt><dd id="inbox-assignee" x-text="item.assigned_to ? item.assigned_to.name : t.unassigned"></dd>
                    </dl>
                    <p class="hint" x-show="item.error_code" x-text="t.errors[item.error_code]" x-cloak></p>
                    <p class="badge duplicate" x-show="item.duplicate_of_item_id" x-text="t.duplicateHint.replace(':id', item.duplicate_of_item_id)" x-cloak></p>
                    <p x-show="item.document_id" x-cloak>{{ __('dms.inbox.converted_to') }}: <a :href="documentUrl(item.document_id)" x-text="'#' + item.document_id"></a></p>
                    <span class="row-actions">
                        <a class="btn small secondary" x-show="item.has_file" :href="fileUrl()" :download="item.original_name" @click.prevent="download()">{{ __('dms.inbox.download') }}</a>
                        <button type="button" class="small danger" x-show="item.permissions.discard" :disabled="busy" @click="discard()" x-cloak>{{ __('dms.inbox.discard') }}</button>
                        <button type="button" class="small" x-show="item.permissions.retry" :disabled="busy" @click="retry()" x-cloak>{{ __('dms.inbox.retry') }}</button>
                        <button type="button" class="small secondary" id="inbox-reclassify" x-show="classify && item.permissions.assign" :disabled="busy" @click="reclassify()" x-cloak>{{ __('dms.classification.test.reclassify') }}</button>
                    </span>
                </div>

                <div class="form-panel" x-show="item.permissions.assign" x-cloak id="inbox-assign">
                    <h3>{{ __('dms.inbox.assign_title') }}</h3>
                    <p class="hint">{{ __('dms.inbox.assign_hint') }}</p>
                    <label for="inbox-assign-user">{{ __('dms.inbox.choose_user') }}</label>
                    <select id="inbox-assign-user" x-model="assignee">
                        <option value="">{{ __('dms.inbox.choose_user') }}</option>
                        <template x-for="person in users" :key="person.id"><option :value="person.id" x-text="person.name"></option></template>
                    </select>
                    <button type="button" class="secondary" :disabled="busy || !assignee" @click="assign()">{{ __('dms.inbox.assign') }}</button>
                    <div class="field-error" id="inbox-assign-error" x-show="errors.user_id" x-text="errors.user_id && errors.user_id[0]" x-cloak></div>
                </div>

                <form x-show="item.permissions.convert" x-cloak @submit.prevent="convert(!!($event.submitter && $event.submitter.dataset.submit))" id="inbox-convert">
                    <p class="hint" id="suggestion-type-not-allowed" x-show="suggestedTypeNotAllowed()" x-text="suggestedTypeNotAllowed() ? t.typeNotForRole.replace(':name', item.suggestion.document_type.name) : ''" x-cloak></p>
                    <div class="soon suggestion-notice" id="suggestion-notice" x-show="suggestionActive" x-cloak>
                        <span class="suggestion-origin"><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon(item.suggestion && item.suggestion.module_name ? 'extension' : 'call_split')"></use></svg><span x-text="item.suggestion && item.suggestion.module_name ? t.byModule.replace(':name', item.suggestion.module_name) : t.byRule.replace(':name', item.suggestion && item.suggestion.rule_name ? item.suggestion.rule_name : '')"></span></span>
                        <template x-if="item.suggestion && item.suggestion.module_note">
                            <span id="suggestion-module-note">
                                <span class="badge" :data-confidence="item.suggestion.module_note.confidence" x-show="item.suggestion.module_note.confidence" x-text="t.confidence.replace(':level', t.confidenceLevels[item.suggestion.module_note.confidence] || '')"></span>
                                <span class="hint" x-show="item.suggestion.module_note.reason" x-text="item.suggestion.module_note.reason"></span>
                                <span class="hint" x-show="item.suggestion.module_note.truncated" x-text="t.truncated"></span>
                                <span class="hint" id="suggestion-dropped" x-show="(item.suggestion.module_note.dropped || []).length" x-text="droppedText()"></span>
                            </span>
                        </template>
                        <button type="button" class="small secondary" @click="cancelSuggestion()">{{ __('dms.classification.suggestion.cancel') }}</button>
                    </div>
                    <div class="form-panel">
                        <h3>{{ __('dms.inbox.convert_title') }}</h3>
                        <p class="hint">{{ __('dms.inbox.convert_hint') }}</p>
                        <label for="document-name">{{ __('dms.documents.name') }} *</label>
                        <input id="document-name" type="text" maxlength="255" x-model="form.name" required>
                        <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]" x-cloak></div>

                        <label for="document-type">{{ __('dms.documents.type') }} *</label>
                        <select id="document-type" x-model="form.document_type_id" @change="selectType()" required>
                            <option value="">{{ __('dms.documents.choose') }}</option>
                            <template x-for="type in types" :key="type.id"><option :value="type.id" x-text="type.name" :selected="$dms.same(type.id, form.document_type_id)"></option></template>
                        </select>
                        <div class="field-error" x-show="errors.document_type_id" x-text="errors.document_type_id && errors.document_type_id[0]" x-cloak></div>

                        <label for="document-department">{{ __('dms.documents.department') }} *</label>
                        <select id="document-department" x-model="form.department_id" required>
                            <option value="">{{ __('dms.documents.choose') }}</option>
                            <template x-for="department in departmentChoices(form.department_id)" :key="department.id"><option :value="department.id" x-text="label(department)" :selected="$dms.same(department.id, form.department_id)"></option></template>
                        </select>
                        <div class="field-error" x-show="errors.department_id" x-text="errors.department_id && errors.department_id[0]" x-cloak></div>

                        <label for="inbox-summary">{{ __('dms.documents.summary') }} <span class="badge suggested" data-suggestion-source="module" x-show="summarySuggestion && form.summary === summarySuggestion.text" :title="summarySuggestion && summarySuggestion.module_name ? t.byModule.replace(':name', summarySuggestion.module_name) : ''" x-cloak><x-icon name="extension" /><span>{{ __('dms.classification.suggestion.suggested_by.module') }}</span></span></label>
                        <textarea id="inbox-summary" rows="3" maxlength="{{ \App\Documents\Summary::MAX }}" x-model="form.summary"></textarea>
                        <p class="hint">{{ __('dms.documents.summary_hint') }}</p>
                        <div class="field-error" x-show="errors.summary" x-text="errors.summary && errors.summary[0]" x-cloak></div>
                    </div>
                    <div class="form-panel">
                        <h3>{{ __('dms.documents.metadata') }}</h3>
                        <button type="button" class="small secondary" id="suggest-fields" x-show="classify && form.document_type_id" :disabled="busy" @click="suggestFields()" x-cloak>{{ __('dms.classification.suggestion.suggest_fields') }}</button>
                        <p class="hint" x-show="noFieldSuggestions" x-cloak>{{ __('dms.classification.suggestion.no_fields') }}</p>
                        <template x-if="user && user.is_admin && ruleSuggested()">
                            <p class="hint" id="field-rules-hint">{{ __('dms.classification.suggestion.field_rules_hint', ['section' => __('dms.classification.field_rules.title')]) }} <a id="field-rules-link" :href="fieldRulesUrl()" target="_blank" rel="noopener">{{ __('dms.classification.suggestion.field_rules_link') }} <x-icon name="open_in_new" :label="__('dms.classification.suggestion.new_tab')" /></a></p>
                        </template>
                        @include('documents._metadata-fields')
                    </div>
                    <div class="form-panel inbox-related" id="inbox-related" x-show="form.document_type_id && (related.length > 0 || hints.length > 0)" x-cloak>
                        <h4 x-show="linkRows().length > 0"><x-icon name="link" />{{ __('dms.related.inbox_title') }}</h4>
                        <ul class="related-list" x-show="linkRows().length > 0">
                            <template x-for="row in linkRows()" :key="row.document_type.id + '|' + row.number">
                                <li class="related-item" :data-related="row.candidates[0] ? row.candidates[0].id : ''">
                                    <span class="type-avatar" :data-accent="row.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(row.document_type.icon || 'description')"></use></svg></span>
                                    <span class="related-body"><span class="related-line"><strong x-text="row.document_type.name + ' ' + (row.candidates[0] && row.candidates[0].own_number ? row.candidates[0].own_number : row.number)"></strong> <a :href="documentUrl(row.candidates[0].id)" x-show="row.candidates[0]" x-text="row.candidates[0] ? row.candidates[0].name : ''"></a>
                                        <span class="chip check-chip" data-check="same" x-show="relatedCheck(row) === 'same'"><x-icon name="check" /><span>{{ __('dms.related.checks.same') }}</span></span>
                                        <span class="chip check-chip" data-check="different" x-show="relatedCheck(row) === 'different'" :title="relatedSides(row)"><x-icon name="warning" /><span>{{ __('dms.related.checks.different') }}</span></span></span>
                                    <span class="hint" x-text="relatedWhy(row)"></span></span>
                                </li>
                            </template>
                        </ul>
                        <p class="hint" x-show="hintRows().length > 0">{{ __('dms.related.inbox_other') }}</p>
                        <ul class="related-list">
                            <template x-for="row in hintRows()" :key="row.document_type.id + '|' + row.number">
                                <li class="related-item reference" :data-reference="row.number" :data-state="row.state">
                                    <span class="type-avatar" :data-accent="row.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(row.document_type.icon || 'description')"></use></svg></span>
                                    <span class="related-body"><strong x-text="row.document_type.name + ' ' + row.number"></strong><span class="hint" x-text="t.relatedStates[row.state] || ''"></span></span>
                                </li>
                            </template>
                        </ul>
                        <ul class="related-list" id="inbox-hints" x-show="hints.length > 0">
                            <template x-for="(row, index) in hints" :key="index">
                                <li class="related-item inbox-hint" :data-hint-type="row.document_type.id" :data-hint-candidates="$dms.ids(row.candidates)">
                                    <span class="type-avatar" :data-accent="row.document_type.color" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon(row.document_type.icon || 'description')"></use></svg></span>
                                    <span class="related-body"><span class="related-line"><span class="chip hint-chip">{{ __('dms.related.hints.label') }}</span> <span x-text="hintLine(row)"></span></span>
                                        <span class="hint" x-text="row.state === 'candidates' && row.counterparty_unknown ? t.hints.inbox_unknown : (row.state === 'candidates' ? t.hints.inbox_note : '')"></span></span>
                                </li>
                            </template>
                        </ul>
                    </div>
                    <div class="field-error" id="inbox-convert-workflow" x-show="errors.workflow" x-text="errors.workflow && errors.workflow[0]" x-cloak></div>
                    <div class="row-actions">
                        <button type="submit" :disabled="busy">{{ __('dms.inbox.convert') }}</button>
                        <button type="submit" id="inbox-convert-submit" data-submit="1" :disabled="busy">{{ __('dms.inbox.convert_submit') }}</button>
                    </div>
                </form>
            </div>

            <aside class="preview-panel" id="preview-panel">
                <div class="preview-toolbar">
                    <div class="preview-title"><span>{{ __('dms.files.preview_title') }}</span></div>
                </div>
                <div class="preview-body">
                    <p class="preview-message" x-show="!item.has_file">{{ __('dms.inbox.no_file') }}</p>
                    <p class="preview-message" x-show="item.has_file && previewKind === 'none'" x-cloak>{{ __('dms.files.preview_unsupported') }}</p>
                    <p class="preview-message" x-show="previewLoading" x-cloak>{{ __('dms.common.loading') }}</p>
                    <p class="preview-message error" x-show="previewError" x-text="previewError" x-cloak></p>
                    <div class="preview-frame-box" x-show="previewKind === 'pdf' && previewUrl" x-effect="$dms.frame($el, previewKind === 'pdf' ? previewUrl : null)" x-cloak><iframe class="preview-frame" id="preview-pdf" title="{{ __('dms.files.preview_title') }}"></iframe></div>
                    <img class="preview-image" id="preview-image" x-show="previewKind === 'image' && previewUrl" :src="previewKind === 'image' ? previewUrl : null" :alt="item.original_name" x-cloak>
                </div>
            </aside>
        </div>
    </template>
</div>
@endsection
@push('scripts')
@include('documents._metadata-script')
<script nonce="{{ $cspNonce }}">
    function inboxItem(id) {
        const t = @js([
            'title' => __('dms.inbox.detail'), 'statuses' => __('dms.inbox.statuses'), 'errors' => __('dms.inbox.errors'), 'unassigned' => __('dms.inbox.unassigned'),
            'duplicateHint' => __('dms.inbox.duplicate_hint'), 'discardConfirm' => __('dms.inbox.discard_confirm'), 'assignedOk' => __('dms.inbox.assigned_ok'),
            'retryStarted' => __('dms.inbox.retry_started'), 'notFound' => __('dms.inbox.not_found'), 'notNew' => __('dms.inbox.not_new'), 'forbidden' => __('dms.inbox.forbidden'),
            'inactive' => __('dms.documents.inactive'), 'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'),
            'network' => __('dms.common.network_error'), 'typeChanged' => __('dms.documents.type_changed'), 'previewFailed' => __('dms.files.preview_failed'),
            'amountValue' => __('dms.documents.amount_value'), 'currency' => __('dms.documents.currency'),
            'byRule' => __('dms.classification.suggestion.by_rule'), 'byModule' => __('dms.classification.suggestion.by_module'),
            'suggestedBy' => __('dms.classification.suggestion.suggested_by'), 'byFieldRule' => __('dms.classification.suggestion.by_field_rule'),
            'confidence' => __('dms.classification.suggestion.confidence'), 'confidenceLevels' => __('dms.classification.suggestion.confidence_levels'), 'truncated' => __('dms.classification.suggestion.truncated'), 'dropped' => __('dms.classification.suggestion.dropped'), 'droppedUnknown' => __('dms.classification.suggestion.dropped_unknown'), 'droppedReasons' => __('dms.classification.suggestion.dropped_reasons'), 'suggested' => __('dms.classification.suggestion.suggested'), 'evidence' => __('dms.classification.suggestion.evidence'),
            'textStatuses' => __('dms.classification.text_statuses'), 'reclassifyStarted' => __('dms.classification.test.reclassify_started'), 'typeNotForRole' => __('dms.inbox.type_not_for_role'),
            'relatedStates' => __('dms.related.inbox_states'), 'relatedSources' => __('dms.related.sources'), 'relatedFound' => __('dms.related.found_in'),
            'relatedSides' => __('dms.related.checks_sides'), 'identifierKinds' => __('dms.related.identifier_kinds'), 'hints' => __('dms.related.hints'),
        ]);
        const classify = @js((bool) config('contexico.classification.enabled'));
        const documentTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const typeTemplate = @js(route('document-types.edit', ['documentType' => '__ID__']));
        const inboxUrl = @js(route('inbox.index'));
        return {
            ...metadataEditor(t),
            t, classify, item: null, loading: true, busy: false, error: '', message: '', assignee: '', types: [], suggestionActive: false, noFieldSuggestions: false,
            form: {name: '', document_type_id: '', department_id: '', summary: ''}, summarySuggestion: null, related: [], hints: [],
            previewUrl: '', previewKind: '', previewLoading: false, previewError: '',
            droppedText() { return t.dropped.replace(':items', (this.item.suggestion.module_note.dropped || []).map(d => (d.name || t.droppedUnknown) + ' – ' + (t.droppedReasons[d.code] || d.code)).join('; ')); },
            linkRows() { return this.related.filter(r => r.state === 'link'); },
            hintRows() { return this.related.filter(r => r.state !== 'link'); },
            documentUrl(documentId) { return documentTemplate.replace('__ID__', documentId); },
            ruleSuggested() { return Object.keys(this.suggested).some(key => this.suggestionSource(key) === 'rule'); },
            fieldRulesUrl() { return typeTemplate.replace('__ID__', encodeURIComponent(this.form.document_type_id)) + '#field-rules'; },
            suggestedTypeNotAllowed() {
                const s = this.item && this.item.suggestion;
                return !!(s && s.status === 'suggested' && s.document_type && this.types.length && !this.types.some(type => String(type.id) === String(s.document_type.id)));
            },
            fileUrl() { return dms.api + '/inbox/' + id + '/file'; },
            async download() {
                this.error = ''; this.message = '';
                try { this.error = await dms.download(this.fileUrl(), this.item.original_name); } catch (e) { this.error = t.network; }
                if (this.error) dms.reveal('inbox-item-error');
            },
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            mail() { return this.item && this.item.source && this.item.source.kind === 'mail' ? this.item.source : null; },
            mailSender() {
                const s = this.mail();
                if (!s) return '';
                if (s.from.name && s.from.address) return s.from.name + ' <' + s.from.address + '>';
                return s.from.address || s.from.name || '–';
            },
            formatSize(bytes) { return bytes < 1024 ? bytes + ' B' : (bytes < 1048576 ? (bytes / 1024).toFixed(1) + ' kB' : (bytes / 1048576).toFixed(1) + ' MB'); },
            async init() {
                try {
                    const r = await dms.request('GET', '/inbox/' + id);
                    if (!r.ok) { this.error = r.status === 404 ? t.notFound : t.loadFailed; return; }
                    this.item = r.data.data;
                    this.form.name = this.item.original_name.replace(/\.[^.]+$/, '');
                    const [types, departments, currencies, users] = await Promise.all([
                        dms.request('GET', '/document-types?active=1'), dms.request('GET', '/departments'), dms.request('GET', '/currencies'), dms.request('GET', '/users'),
                    ]);
                    if (!types.ok || !departments.ok || !currencies.ok || !users.ok) { this.error = t.loadFailed; return; }
                    this.types = types.data.data; this.departments = departments.data.data; this.currencies = currencies.data.data; this.users = users.data.data;
                    this.loadPreview();
                    await this.prefill();
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async prefill() {
                const s = this.item.suggestion;
                if (classify && s && s.summary && this.item.permissions.convert) {
                    this.summarySuggestion = s.summary;
                    if (this.form.summary === '') this.form.summary = s.summary.text;
                }
                if (!classify || !s || s.status !== 'suggested' || !s.document_type || !this.item.permissions.convert) return;
                if (!this.types.some(type => String(type.id) === String(s.document_type.id))) return;
                this.suggestionActive = true;
                this.form.document_type_id = String(s.document_type.id);
                if (s.department && this.departments.some(d => d.active && String(d.id) === String(s.department.id))) this.form.department_id = String(s.department.id);
                await this.loadFields(this.form.document_type_id, null);
                await this.suggestFields();
                await this.loadRelated();
            },
            async loadRelated() {
                this.related = []; this.hints = [];
                if (!this.form.document_type_id) return;
                try {
                    const r = await dms.request('GET', '/inbox/' + id + '/related?document_type_id=' + encodeURIComponent(this.form.document_type_id));
                    if (r.ok && String(r.data.data.document_type_id) === String(this.form.document_type_id)) { this.related = r.data.data.related; this.hints = r.data.data.hints || []; }
                } catch (e) {}
            },
            hintLine(row) {
                const values = {type: row.document_type.name, quote: row.quote, candidates: row.candidates.map(candidate => candidate.name + (candidate.own_number ? ' (' + candidate.own_number + ')' : '')).join(', ') + (row.more ? t.hints.inbox_more : '')};
                return (row.state === 'not_found' ? t.hints.inbox_none : t.hints.inbox).replace(/:(type|quote|candidates)\b/g, (placeholder, key) => values[key]);
            },
            relatedWhy(row) {
                const where = (t.relatedSources[row.source] || t.relatedSources.text).replace(':number', row.number || '').replace(':label', row.source_label || '');
                return t.relatedFound.replace(':where', where);
            },
            relatedCheck(row) { return row.candidates[0] && row.candidates[0].checks ? row.candidates[0].checks.counterparty : null; },
            relatedSides(row) {
                const identifiers = row.candidates[0] && row.candidates[0].checks ? row.candidates[0].checks.identifiers : null;
                if (!identifiers) return '';
                const text = list => ['company', 'vat'].map(kind => [kind, list.filter(identifier => identifier.kind === kind).map(identifier => identifier.value)])
                    .filter(([, values]) => values.length).map(([kind, values]) => t.identifierKinds[kind] + ' ' + values.join(', ')).join(', ');
                return t.relatedSides.replace(':document', text(identifiers.document)).replace(':other', text(identifiers.other));
            },
            cancelSuggestion() {
                this.suggestionActive = false;
                this.form.document_type_id = ''; this.form.department_id = '';
                this.fields = []; this.values = {}; this.suggested = {}; this.touched = {}; this.noFieldSuggestions = false; this.related = []; this.hints = [];
                if (this.summarySuggestion && this.form.summary === this.summarySuggestion.text) this.form.summary = '';
            },
            async suggestFields() {
                if (!this.form.document_type_id) return;
                this.noFieldSuggestions = false;
                const r = await dms.request('GET', '/inbox/' + id + '/field-suggestions?document_type_id=' + encodeURIComponent(this.form.document_type_id));
                if (!r.ok) return;
                this.applySuggestions(r.data.data.fields);
                this.noFieldSuggestions = Object.keys(r.data.data.fields).length === 0;
            },
            async reclassify() {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/inbox/' + id + '/reclassify');
                    if (!r.ok) { this.error = this.failure(r); return; }
                    this.message = t.reclassifyStarted;
                    await new Promise(resolve => setTimeout(resolve, 1000));
                    await this.reload();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async reload() {
                const r = await dms.request('GET', '/inbox/' + id);
                if (r.ok) this.item = r.data.data;
            },
            async selectType() {
                this.fields = []; this.original = {}; this.suggested = {}; this.touched = {}; this.noFieldSuggestions = false;
                if (this.form.document_type_id) await this.loadFields(this.form.document_type_id, null);
                await this.loadRelated();
            },
            async loadPreview() {
                const mime = this.item.mime_type || '';
                this.previewKind = !this.item.has_file ? '' : (mime === 'application/pdf' ? 'pdf' : (mime === 'image/png' || mime === 'image/jpeg' ? 'image' : 'none'));
                if (this.previewKind !== 'pdf' && this.previewKind !== 'image') return;
                this.previewLoading = true;
                try {
                    const r = await fetch(this.fileUrl(), {headers: {Accept: '*/*'}});
                    if (!r.ok) { this.previewError = await dms.previewFailure(r); this.previewKind = ''; return; }
                    this.previewUrl = URL.createObjectURL(await r.blob());
                } catch (e) { this.previewError = t.previewFailed; this.previewKind = ''; } finally { this.previewLoading = false; }
            },
            failure(r) {
                if (r.status === 422) { this.errors = (r.data && r.data.errors) || {}; return t.saveFailed; }
                if (r.status === 409) return this.form.document_type_id && r.data && /type/i.test(r.data.message || '') ? t.typeChanged : t.notNew;
                if (r.status === 403) return t.forbidden;
                if (r.status === 404) return t.notFound;
                return t.saveFailed;
            },
            async convert(submit) {
                this.busy = true; this.errors = {}; this.error = ''; this.message = '';
                const body = {name: this.form.name, document_type_id: Number(this.form.document_type_id), department_id: Number(this.form.department_id), metadata: this.metadata(), summary: this.form.summary.trim() === '' ? null : this.form.summary, ...(submit ? {submit: true} : {})};
                try {
                    const r = await dms.request('POST', '/inbox/' + id + '/convert', body);
                    if (!r.ok) { this.error = this.failure(r); return; }
                    window.location = submit ? inboxUrl + '?submitted=' + encodeURIComponent(r.data.data.document_id) : this.documentUrl(r.data.data.document_id);
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async assign() {
                this.busy = true; this.error = ''; this.message = ''; this.errors = {};
                try {
                    const r = await dms.request('POST', '/inbox/' + id + '/assign', {user_id: Number(this.assignee)});
                    if (!r.ok) { this.error = this.failure(r); return; }
                    this.item = r.data.data; this.message = t.assignedOk;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async discard() {
                if (!(await dms.confirm(t.discardConfirm, 'danger'))) return;
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/inbox/' + id + '/discard');
                    if (!r.ok) { this.error = this.failure(r); return; }
                    this.item = r.data.data;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async retry() {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/inbox/' + id + '/retry');
                    if (!r.ok) { this.error = this.failure(r); return; }
                    this.message = t.retryStarted; this.item = r.data.data;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({inboxItem});
</script>
@endpush
