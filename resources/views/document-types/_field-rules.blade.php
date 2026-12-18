<div class="form-panel" id="field-rules" x-data="fieldRules(@js($documentTypeId))" x-show="loaded" x-cloak>
    <h3>{{ __('dms.classification.field_rules.title') }}</h3>
    <p class="hint">{{ __('dms.classification.field_rules.notice') }}</p>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>
    <template x-for="field in fields" :key="field.key">
        <div class="field-rules" :data-field="field.key">
            <h4 x-text="field.name"></h4>
            <p class="hint" x-show="rulesOf(field.key).length === 0">{{ __('dms.classification.field_rules.none') }}</p>
            <template x-for="rule in rulesOf(field.key)" :key="rule.uid">
                <div class="field-rule">
                    <select :aria-label="t.method" x-model="rule.method">
                        <template x-for="(label, value) in t.methods" :key="value"><option :value="value" x-text="label" :selected="value === rule.method"></option></template>
                    </select>
                    <template x-if="rule.method === 'anchor'">
                        <div>
                            <label>{{ __('dms.classification.field_rules.labels') }}</label>
                            <textarea rows="3" x-model="rule.labelsText" :aria-label="t.labels"></textarea>
                            <p class="hint">{{ __('dms.classification.field_rules.labels_order') }}</p>
                            <label>{{ __('dms.classification.field_rules.read') }}</label>
                            <select x-model="rule.read" :aria-label="t.read">
                                <template x-for="(label, value) in t.reads" :key="value"><option :value="value" x-text="label" :selected="value === rule.read"></option></template>
                            </select>
                        </div>
                    </template>
                    <template x-if="rule.method === 'regex'">
                        <div>
                            <label>{{ __('dms.classification.field_rules.pattern') }}</label>
                            <input type="text" maxlength="500" x-model="rule.pattern" :aria-label="t.pattern">
                        </div>
                    </template>
                    <div>
                        <label>{{ __('dms.classification.field_rules.occurrence') }}</label>
                        <select x-model="rule.occurrenceKind" :aria-label="t.occurrence">
                            <template x-for="(label, value) in t.occurrences" :key="value"><option :value="value" x-text="label" :selected="value === rule.occurrenceKind"></option></template>
                        </select>
                        <input type="number" min="2" max="10" x-show="rule.occurrenceKind === 'nth'" x-model.number="rule.occurrenceNumber" :aria-label="t.occurrenceNumber">
                        <label>{{ __('dms.classification.field_rules.scope_after') }}</label>
                        <textarea rows="2" x-model="rule.scopeAfterText" :aria-label="t.scopeAfter"></textarea>
                        <label>{{ __('dms.classification.field_rules.scope_before') }}</label>
                        <textarea rows="2" x-model="rule.scopeBeforeText" :aria-label="t.scopeBefore"></textarea>
                    </div>
                    <div class="field-error" x-show="ruleError(rule)" x-text="ruleError(rule)" x-cloak></div>
                    <button type="button" class="small danger" @click="removeRule(rule)">{{ __('dms.classification.field_rules.remove') }}</button>
                </div>
            </template>
            <button type="button" class="small secondary" @click="addRule(field.key)">{{ __('dms.classification.field_rules.add') }}</button>
        </div>
    </template>
    <template x-for="rule in missing" :key="rule.uid">
        <p class="hint warning" x-text="rule.field_key + ': ' + t.missing"></p>
    </template>
    <button type="button" id="field-rules-save" :disabled="busy" @click="save()">{{ __('dms.classification.field_rules.save') }}</button>
</div>
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function fieldRules(typeId) {
        const t = @js([
            'method' => __('dms.classification.field_rules.method'), 'methods' => __('dms.classification.field_rules.methods'), 'labels' => __('dms.classification.field_rules.labels'),
            'read' => __('dms.classification.field_rules.read'), 'reads' => __('dms.classification.field_rules.reads'), 'pattern' => __('dms.classification.field_rules.pattern'),
            'occurrence' => __('dms.classification.field_rules.occurrence'), 'occurrences' => __('dms.classification.field_rules.occurrences'), 'occurrenceNumber' => __('dms.classification.field_rules.occurrence_number'),
            'scopeAfter' => __('dms.classification.field_rules.scope_after'), 'scopeBefore' => __('dms.classification.field_rules.scope_before'),
            'missing' => __('dms.classification.field_rules.missing'), 'saved' => __('dms.classification.field_rules.saved'), 'saveFailed' => __('dms.common.save_failed'),
            'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'),
        ]);
        let uid = 0;
        const lines = (text) => text.split('\n').map(s => s.trim()).filter(s => s !== '');
        const fromApi = (r) => ({
            uid: ++uid, field_key: r.field_key, method: r.method, labelsText: (r.labels || []).join('\n'), read: r.read || 'token', pattern: r.pattern || '',
            occurrenceKind: r.occurrence === -1 ? 'last' : (r.occurrence > 1 ? 'nth' : 'first'), occurrenceNumber: r.occurrence > 1 ? r.occurrence : 2,
            scopeAfterText: (r.scope_after || []).join('\n'), scopeBeforeText: (r.scope_before || []).join('\n'),
        });
        const toApi = (r) => {
            const common = {
                field_key: r.field_key, method: r.method,
                occurrence: r.occurrenceKind === 'last' ? -1 : (r.occurrenceKind === 'nth' ? Number(r.occurrenceNumber) : 1),
                scope_after: lines(r.scopeAfterText), scope_before: lines(r.scopeBeforeText),
            };
            return r.method === 'anchor' ? {...common, labels: lines(r.labelsText), read: r.read} : {...common, pattern: r.pattern};
        };
        return {
            t, fields: [], rules: [], loaded: false, busy: false, error: '', message: '', errors: {},
            get missing() { return this.rules.filter(r => !this.fields.some(f => f.key === r.field_key)); },
            rulesOf(key) { return this.rules.filter(r => r.field_key === key); },
            addRule(key) { this.rules.push(fromApi({field_key: key, method: 'anchor', read: 'token', occurrence: 1})); },
            removeRule(rule) { this.rules.splice(this.rules.indexOf(rule), 1); },
            ruleError(rule) {
                const i = this.saved.indexOf(rule);
                if (i < 0) return '';
                const keys = Object.keys(this.errors).filter(k => k.startsWith('rules.' + i + '.'));
                return keys.length ? this.errors[keys[0]][0] : '';
            },
            saved: [],
            async init() {
                if (!typeId) return;
                try {
                    const [type, rules] = await Promise.all([dms.request('GET', '/document-types/' + typeId), dms.request('GET', '/document-types/' + typeId + '/extraction-rules')]);
                    if (!type.ok || !rules.ok) { this.error = t.loadFailed; return; }
                    this.fields = type.data.data.fields;
                    this.rules = rules.data.data.rules.map(fromApi);
                    this.loaded = true;
                    if (location.hash === '#field-rules') this.$nextTick(() => this.$el.scrollIntoView());
                } catch (e) { this.error = t.network; }
            },
            async save() {
                this.busy = true; this.error = ''; this.message = ''; this.errors = {};
                const ordered = this.fields.flatMap(f => this.rulesOf(f.key));
                this.saved = ordered;
                const body = {rules: ordered.map(toApi)};
                try {
                    const r = await dms.request('PUT', '/document-types/' + typeId + '/extraction-rules', body);
                    if (r.status === 422) { this.errors = r.data.errors || {}; this.error = t.saveFailed; return; }
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.message = t.saved;
                    this.rules = r.data.data.rules.map(fromApi);
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({fieldRules});
</script>
@endpush
