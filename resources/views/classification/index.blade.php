@extends('layouts.app')
@section('title', __('dms.classification.title'))
@section('active', 'classification')
@section('content')
<div x-data="classificationRules()">
    <div class="toolbar">
        <h2>{{ __('dms.classification.title') }}</h2>
        <button type="button" id="rule-new" @click="startNew()">{{ __('dms.classification.new_rule') }}</button>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>

    <details class="form-panel help" id="rules-help">
        <summary>{{ __('dms.classification.help.title') }}</summary>
        <p>{{ __('dms.classification.help.order') }}</p>
        <p>{{ __('dms.classification.help.contains') }}</p>
        <p>{{ __('dms.classification.help.regex') }}</p>
        <p>{{ __('dms.classification.help.negate') }}</p>
        <p id="rules-help-sender">{{ __('dms.classification.help.sender') }}</p>
        <p>{{ __('dms.classification.help.subject') }}</p>
        <p>{{ __('dms.classification.help.mail_account') }}</p>
        <p>{{ __('dms.classification.help.mail_missing') }}</p>
        <p><strong>{{ __('dms.classification.help.mail_only') }}</strong></p>
        <p><strong>{{ __('dms.classification.help.local') }}</strong></p>
    </details>

    <template x-if="editor">
    <form class="form-panel" @submit.prevent="save()" id="rule-editor">
        <h3 x-text="editor.id ? t.editRule : t.newRule"></h3>
        <label for="rule-name">{{ __('dms.classification.name') }} *</label>
        <input id="rule-name" type="text" maxlength="120" x-model="editor.name" required>
        <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]" x-cloak></div>
        <label class="inline"><input type="checkbox" id="rule-enabled" x-model="editor.enabled"> {{ __('dms.classification.enabled') }}</label>

        <h4>{{ __('dms.classification.conditions') }}</h4>
        <div class="field-error" x-show="errors.conditions" x-text="errors.conditions && errors.conditions[0]" x-cloak></div>
        <template x-for="(condition, i) in editor.conditions" :key="condition.uid">
            <div class="condition" :data-condition="i">
                <select :aria-label="t.source" x-model="condition.source">
                    <template x-for="(label, value) in t.sources" :key="value"><option :value="value" x-text="label" :selected="value === condition.source"></option></template>
                </select>
                <select :aria-label="t.operator" x-model="condition.operator">
                    <template x-for="(label, value) in t.operators" :key="value"><option :value="value" x-text="label" :selected="value === condition.operator"></option></template>
                </select>
                <label class="inline"><input type="checkbox" x-model="condition.negate"> {{ __('dms.classification.negate') }}</label>
                <textarea rows="2" maxlength="500" :aria-label="t.value" :aria-describedby="t.sourceHints[condition.source] ? 'condition-hint-' + condition.uid : null" :placeholder="t.value" x-model="condition.value"></textarea>
                <p class="hint" data-source-hint :id="'condition-hint-' + condition.uid" x-show="t.sourceHints[condition.source]" x-text="t.sourceHints[condition.source] || ''" x-cloak></p>
                <div class="field-error" x-show="conditionError(i)" x-text="conditionError(i)" x-cloak></div>
                <button type="button" class="small danger" @click="editor.conditions.splice(i, 1)">{{ __('dms.classification.remove_condition') }}</button>
            </div>
        </template>
        <button type="button" class="small secondary" @click="addCondition()" :disabled="editor.conditions.length >= maxConditions">{{ __('dms.classification.add_condition') }}</button>

        <h4>{{ __('dms.classification.result') }}</h4>
        <label for="rule-type">{{ __('dms.classification.document_type') }} *</label>
        <select id="rule-type" x-model="editor.document_type_id" required>
            <option value="">{{ __('dms.documents.choose') }}</option>
            <template x-for="type in types" :key="type.id"><option :value="type.id" x-text="type.name" :selected="$dms.same(type.id, editor.document_type_id)"></option></template>
        </select>
        <div class="field-error" x-show="errors.document_type_id" x-text="errors.document_type_id && errors.document_type_id[0]" x-cloak></div>
        <label for="rule-department">{{ __('dms.classification.department') }}</label>
        <select id="rule-department" x-model="editor.department_id">
            <option value="">{{ __('dms.classification.none') }}</option>
            <template x-for="department in departments" :key="department.id"><option :value="department.id" x-text="department.name" :selected="$dms.same(department.id, editor.department_id)"></option></template>
        </select>
        <label for="rule-user">{{ __('dms.classification.assign_to') }}</label>
        <select id="rule-user" x-model="editor.assign_to_user_id">
            <option value="">{{ __('dms.classification.none') }}</option>
            <template x-for="person in users" :key="person.id"><option :value="person.id" x-text="person.name" :selected="$dms.same(person.id, editor.assign_to_user_id)"></option></template>
        </select>
        <div class="row-actions">
            <button type="submit" :disabled="busy">{{ __('dms.classification.save') }}</button>
            <button type="button" class="secondary" @click="closeEditor()">{{ __('dms.classification.cancel') }}</button>
        </div>
    </form>
    </template>

    <h3>{{ __('dms.classification.rules') }}</h3>
    <p x-show="!loading && rules.length === 0" x-cloak>{{ __('dms.classification.no_rules') }}</p>
    <table x-show="rules.length > 0" x-cloak id="rules-table">
        <thead><tr><th>{{ __('dms.classification.priority') }}</th><th>{{ __('dms.classification.name') }}</th><th>{{ __('dms.classification.result') }}</th><th>{{ __('dms.classification.enabled') }}</th><th>{{ __('dms.classification.matched') }}</th><th>{{ __('dms.classification.last_matched') }}</th><th></th></tr></thead>
        <tbody>
            <template x-for="(rule, i) in rules" :key="rule.id">
                <tr :data-rule="rule.id">
                    <td x-text="i + 1"></td>
                    <td>
                        <span class="rule-name" x-text="rule.name"></span>
                        <div class="hint warning" x-show="rule.skip_reason" x-text="t.skipReasons[rule.skip_reason]" x-cloak></div>
                        <div class="hint warning" x-show="rule.last_error" x-text="t.lastError" x-cloak></div>
                    </td>
                    <td><span x-text="rule.document_type.name"></span><span x-show="rule.department" x-text="' / ' + (rule.department && rule.department.name)"></span><span x-show="rule.assign_to" x-text="' → ' + (rule.assign_to && rule.assign_to.name)"></span></td>
                    <td><input type="checkbox" :aria-label="t.enabled" :checked="rule.enabled" @change="toggle(rule, $event.target.checked)" :disabled="busy"></td>
                    <td x-text="rule.matched_count"></td>
                    <td x-text="formatDateTime(rule.last_matched_at)"></td>
                    <td class="row-actions">
                        <button type="button" class="small secondary" :disabled="busy || i === 0" @click="move(i, -1)">{{ __('dms.classification.move_up') }}</button>
                        <button type="button" class="small secondary" :disabled="busy || i === rules.length - 1" @click="move(i, 1)">{{ __('dms.classification.move_down') }}</button>
                        <button type="button" class="small" @click="edit(rule)">{{ __('dms.classification.edit') }}</button>
                        <button type="button" class="small danger" :disabled="busy" @click="remove(rule)">{{ __('dms.classification.delete') }}</button>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>

    <div class="form-panel" id="rule-test">
        <h3>{{ __('dms.classification.test.title') }}</h3>
        <label for="test-item">{{ __('dms.classification.test.item') }}</label>
        <select id="test-item" x-model="test.inbox_item_id">
            <option value="">{{ __('dms.classification.test.choose_item') }}</option>
            <template x-for="item in items" :key="item.id"><option :value="item.id" x-text="item.original_name"></option></template>
        </select>
        <p class="hint">{{ __('dms.classification.test.or_text') }}</p>
        <label for="test-filename">{{ __('dms.classification.test.filename') }}</label>
        <input id="test-filename" type="text" maxlength="255" x-model="test.filename" :disabled="!!test.inbox_item_id">
        <label for="test-text">{{ __('dms.classification.test.text') }}</label>
        <textarea id="test-text" rows="4" maxlength="50000" x-model="test.text" :disabled="!!test.inbox_item_id"></textarea>
        <label for="test-sender">{{ __('dms.classification.test.sender') }}</label>
        <input id="test-sender" type="text" maxlength="320" placeholder="{{ __('dms.classification.test.sender_placeholder') }}" x-model="test.sender" :disabled="!!test.inbox_item_id">
        <label for="test-subject">{{ __('dms.classification.test.subject') }}</label>
        <input id="test-subject" type="text" maxlength="500" x-model="test.subject" :disabled="!!test.inbox_item_id">
        <label for="test-mailbox">{{ __('dms.classification.test.mailbox') }}</label>
        <input id="test-mailbox" type="text" maxlength="255" x-model="test.mailbox" :disabled="!!test.inbox_item_id">
        <p class="hint">{{ __('dms.classification.test.mail_hint') }}</p>
        <label for="test-type">{{ __('dms.classification.test.type') }}</label>
        <select id="test-type" x-model="test.document_type_id">
            <option value="">{{ __('dms.classification.none') }}</option>
            <template x-for="type in types" :key="type.id"><option :value="type.id" x-text="type.name"></option></template>
        </select>
        <div class="row-actions">
            <button type="button" id="test-run" :disabled="busy || (!test.inbox_item_id && !test.text && !test.sender && !test.subject && !test.mailbox)" @click="run()">{{ __('dms.classification.test.run') }}</button>
            <button type="button" class="secondary" id="test-reclassify" x-show="test.inbox_item_id" :disabled="busy" @click="reclassify()">{{ __('dms.classification.test.reclassify') }}</button>
            <button type="button" class="secondary" id="recompute" :disabled="busy" @click="recompute()">{{ __('dms.classification.test.recompute') }}</button>
        </div>
        <div class="field-error" x-show="testError" x-text="testError" x-cloak></div>

        <template x-if="result">
            <div id="test-result">
                <h4>{{ __('dms.classification.test.results') }}</h4>
                <p id="test-winner"><strong>{{ __('dms.classification.test.winner') }}:</strong> <span x-text="result.winner ? result.winner.name : t.noWinner"></span></p>
                <table>
                    <tbody>
                        <template x-for="row in result.rules" :key="row.id">
                            <tr :data-result="row.result" :class="{winner: row.winner}">
                                <td x-text="row.name"></td>
                                <td><span x-text="t.outcomes[row.result]"></span> <span class="hint" x-show="row.reason" x-text="row.reason && t.skipReasons[row.reason]"></span></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                <h4>{{ __('dms.classification.test.fields') }}</h4>
                <p x-show="result.fields.length === 0">{{ __('dms.classification.test.no_fields') }}</p>
                <dl class="details" id="test-fields">
                    <template x-for="field in result.fields" :key="field.key">
                        <div class="details-row"><dt x-text="field.name"></dt><dd><span class="value" x-text="display(field.value)"></span> <span class="hint" x-text="'(' + t.evidence + ': ' + field.evidence + ')'"></span> <span class="hint field-match" x-text="matchInfo(field)"></span></dd></div>
                    </template>
                </dl>
                <template x-if="test.inbox_item_id">
                    <div>
                        <h4>{{ __('dms.classification.test.preview') }}</h4>
                        <p class="hint" x-show="result.text_preview === null" x-text="t.noText.replace(':status', result.text_status || '–')"></p>
                        <pre class="text-preview" id="test-preview" x-show="result.text_preview !== null" x-text="result.text_preview"></pre>
                    </div>
                </template>
            </div>
        </template>
    </div>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function classificationRules() {
        const t = @js([
            'newRule' => __('dms.classification.new_rule'), 'editRule' => __('dms.classification.edit_rule'), 'sources' => __('dms.classification.sources'), 'sourceHints' => __('dms.classification.source_hints'),
            'operators' => __('dms.classification.operators'), 'source' => __('dms.classification.source'), 'operator' => __('dms.classification.operator'),
            'value' => __('dms.classification.value'), 'enabled' => __('dms.classification.enabled'), 'skipReasons' => __('dms.classification.skip_reasons'),
            'lastError' => __('dms.classification.errors.last_error'), 'deleteConfirm' => __('dms.classification.delete_confirm'), 'saved' => __('dms.classification.saved'),
            'outcomes' => __('dms.classification.test.outcomes'), 'noWinner' => __('dms.classification.test.no_winner'), 'evidence' => __('dms.classification.test.evidence'), 'matchLabel' => __('dms.classification.test.match_label'),
            'matchOccurrence' => __('dms.classification.test.match_occurrence'), 'matchScope' => __('dms.classification.test.match_scope'),
            'noText' => __('dms.classification.test.no_text'), 'recomputeStarted' => __('dms.classification.test.recompute_started'), 'recomputeLast' => __('dms.classification.test.recompute_last'),
            'reclassifyStarted' => __('dms.classification.test.reclassify_started'), 'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'),
            'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        let uid = 0;
        const blankCondition = () => ({uid: ++uid, source: 'text', operator: 'contains_any', value: '', negate: false});
        return {
            matchInfo(field) {
                const parts = [];
                if (field.label !== null) parts.push(t.matchLabel.replace(':label', field.label));
                parts.push(t.matchOccurrence.replace(':n', field.occurrence));
                if (field.scope) parts.push(t.matchScope);
                return parts.join(', ');
            },
            t, rules: [], types: [], departments: [], users: [], items: [], loading: true, busy: false, error: '', message: '', errors: {},
            editor: null, maxConditions: @js((int) config('contexico.classification.max_conditions')),
            test: {inbox_item_id: '', text: '', filename: '', sender: '', subject: '', mailbox: '', document_type_id: ''}, result: null, testError: '',
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            display(value) { return value !== null && typeof value === 'object' ? value.value + (value.currency ? ' ' + value.currency : '') : String(value); },
            conditionError(i) {
                const e = this.errors['conditions.' + i + '.value'] || this.errors['conditions.' + i + '.source'] || this.errors['conditions.' + i + '.operator'];
                return e ? e[0] : '';
            },
            closeEditor() { this.editor = null; this.errors = {}; },
            async init() {
                try {
                    const [rules, types, departments, users, items] = await Promise.all([
                        dms.request('GET', '/classification-rules'), dms.request('GET', '/document-types?active=1'), dms.request('GET', '/departments'),
                        dms.request('GET', '/users'), dms.request('GET', '/inbox?status=new&per_page=100'),
                    ]);
                    if (!rules.ok) { this.error = rules.status === 403 ? t.forbidden : t.loadFailed; return; }
                    this.rules = rules.data.data; this.types = types.data.data; this.departments = departments.data.data.filter(d => d.active);
                    this.users = users.data.data; this.items = items.ok ? items.data.data : [];
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async reload() {
                const r = await dms.request('GET', '/classification-rules');
                if (r.ok) this.rules = r.data.data;
            },
            startNew() { this.errors = {}; this.message = ''; this.editor = {id: null, name: '', enabled: true, document_type_id: '', department_id: '', assign_to_user_id: '', conditions: [blankCondition()]}; },
            addCondition() { this.editor.conditions.push(blankCondition()); },
            edit(rule) {
                this.errors = {}; this.message = '';
                this.editor = {
                    id: rule.id, name: rule.name, enabled: rule.enabled, document_type_id: String(rule.document_type.id),
                    department_id: rule.department ? String(rule.department.id) : '', assign_to_user_id: rule.assign_to ? String(rule.assign_to.id) : '',
                    conditions: rule.conditions.map(c => ({uid: ++uid, ...c})),
                };
            },
            payload(editor) {
                return {
                    name: editor.name, enabled: !!editor.enabled, document_type_id: Number(editor.document_type_id),
                    department_id: editor.department_id ? Number(editor.department_id) : null, assign_to_user_id: editor.assign_to_user_id ? Number(editor.assign_to_user_id) : null,
                    conditions: editor.conditions.map(c => ({source: c.source, operator: c.operator, value: c.value, negate: !!c.negate})),
                };
            },
            async save() {
                this.busy = true; this.errors = {}; this.error = ''; this.message = '';
                try {
                    const r = this.editor.id ? await dms.request('PUT', '/classification-rules/' + this.editor.id, this.payload(this.editor)) : await dms.request('POST', '/classification-rules', this.payload(this.editor));
                    if (r.status === 422) { this.errors = r.data.errors || {}; this.error = t.saveFailed; return; }
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.editor = null; this.message = t.saved;
                    await this.reload();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async toggle(rule, enabled) {
                this.busy = true; this.error = '';
                try {
                    const editor = {...rule, document_type_id: rule.document_type.id, department_id: rule.department ? rule.department.id : '', assign_to_user_id: rule.assign_to ? rule.assign_to.id : '', enabled};
                    const r = await dms.request('PUT', '/classification-rules/' + rule.id, this.payload(editor));
                    if (!r.ok) this.error = t.saveFailed;
                    await this.reload();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async move(i, delta) {
                const ids = this.rules.map(r => r.id);
                ids.splice(i + delta, 0, ids.splice(i, 1)[0]);
                this.busy = true; this.error = '';
                try {
                    const r = await dms.request('POST', '/classification-rules/reorder', {ids});
                    if (r.ok) this.rules = r.data.data; else this.error = t.saveFailed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async remove(rule) {
                if (!(await dms.confirm(t.deleteConfirm, 'danger'))) return;
                this.busy = true; this.error = '';
                try {
                    const r = await dms.request('DELETE', '/classification-rules/' + rule.id);
                    if (!r.ok) this.error = t.saveFailed;
                    await this.reload();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async run() {
                this.busy = true; this.testError = ''; this.result = null;
                const body = this.test.inbox_item_id ? {inbox_item_id: Number(this.test.inbox_item_id)} : {text: this.test.text, filename: this.test.filename || null, sender: this.test.sender || null, subject: this.test.subject || null, mailbox: this.test.mailbox || null};
                if (this.test.document_type_id) body.document_type_id = Number(this.test.document_type_id);
                try {
                    const r = await dms.request('POST', '/classification/test', body);
                    if (!r.ok) { this.testError = r.status === 422 ? Object.values(r.data.errors || {}).flat()[0] : t.loadFailed; return; }
                    this.result = r.data.data;
                } catch (e) { this.testError = t.network; } finally { this.busy = false; }
            },
            async reclassify() {
                this.busy = true; this.message = ''; this.error = '';
                try {
                    const r = await dms.request('POST', '/inbox/' + this.test.inbox_item_id + '/reclassify');
                    if (r.ok) this.message = t.reclassifyStarted; else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async recompute() {
                this.busy = true; this.message = ''; this.error = '';
                try {
                    const r = await dms.request('POST', '/admin/classification/recompute');
                    if (!r.ok) { this.error = t.loadFailed; return; }
                    const last = r.data.data.last;
                    this.message = t.recomputeStarted + (last ? ' ' + t.recomputeLast.replace(':items', last.items).replace(':suggested', last.suggested).replace(':none', last.none).replace(':waiting', last.waiting_for_text) : '');
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({classificationRules});
</script>
@endpush
