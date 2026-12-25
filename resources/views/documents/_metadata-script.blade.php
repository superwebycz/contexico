@include('documents._number-script')
<script nonce="{{ $cspNonce }}">
    function metadataEditor(t) {
        const numeric = ['department_ref', 'user_ref'];
        return {
            fields: [], values: {}, original: {}, departments: [], currencies: [], users: [], errors: {},
            suggested: {}, touched: {}, suggestedLabel: t.suggested || '',
            isSuggested(key) { return !!this.suggested[key] && !this.touched[key]; },
            suggestionSource(key) {
                const s = this.suggested[key];
                return !s ? '' : (s.module_name ? 'module' : (s.rule_id ? 'rule' : ''));
            },
            hasRequired() { return this.fields.some((field) => field.required); },
            peopleFor(field) { return this.users.filter((user) => user.active !== false || String(user.id) === String(this.original[field.key])); },
            suggestionIcon(key) { return this.suggestionSource(key) === 'module' ? 'extension' : 'call_split'; },
            suggestedText(key) {
                const source = this.suggestionSource(key);
                return (source && t.suggestedBy && t.suggestedBy[source]) || this.suggestedLabel;
            },
            suggestionTitle(key) {
                const s = this.suggested[key];
                if (!s) return '';
                const source = this.suggestionSource(key);
                const origin = source === 'module' && t.byModule ? t.byModule.replace(':name', () => s.module_name) : (source === 'rule' && t.byFieldRule ? t.byFieldRule : '');
                const confidence = s.confidence && t.confidence && t.confidenceLevels ? '(' + t.confidence.replace(':level', t.confidenceLevels[s.confidence] || s.confidence) + ')' : '';
                return [origin, confidence, s.evidence ? (t.evidence || '').replace(':evidence', () => s.evidence) : ''].filter(Boolean).join(' – ');
            },
            touch(key) { this.touched[key] = true; },
            applySuggestions(fields) {
                for (const field of this.fields) {
                    const s = fields[field.key];
                    if (!s || this.touched[field.key]) continue;
                    if (field.data_type === 'amount') this.values[field.key] = {value: String(s.value.value), currency: s.value.currency || this.values[field.key].currency};
                    else this.values[field.key] = String(s.value);
                    this.suggested[field.key] = s;
                }
            },
            label(department) { return department.active ? department.name : department.name + ' ' + t.inactive; },
            departmentChoices(current) { return this.departments.filter(d => d.active || String(d.id) === String(current)); },
            fieldError(key) {
                const e = this.errors['metadata.' + key] || this.errors['metadata.' + key + '.value'] || this.errors['metadata.' + key + '.currency'];
                return e ? e[0] : '';
            },
            async loadFields(typeId, version) {
                const r = await dms.request('GET', '/document-types/' + typeId + (version ? '?version=' + version : ''));
                if (String(typeId) !== String(this.form.document_type_id)) return;
                if (!r.ok) { this.error = t.loadFailed; return; }
                const values = {};
                r.data.data.fields.forEach(f => {
                    const stored = this.original[f.key];
                    if (f.data_type === 'amount') values[f.key] = stored ? {value: String(stored.value), currency: stored.currency} : {value: '', currency: this.currencies.length ? this.currencies[0].code : ''};
                    else values[f.key] = stored === undefined || stored === null ? '' : String(stored);
                });
                this.values = values;
                this.fields = r.data.data.fields;
            },
            number(raw) { return dmsNumber.number(raw); },
            metadata() {
                const metadata = {};
                this.fields.forEach(f => {
                    const v = this.values[f.key];
                    if (f.data_type === 'amount') metadata[f.key] = String(v.value ?? '').trim() === '' ? null : {value: this.number(v.value), currency: v.currency};
                    else if (v === '' || v === null) metadata[f.key] = null;
                    else if (f.data_type === 'number') metadata[f.key] = this.number(v);
                    else if (numeric.includes(f.data_type)) metadata[f.key] = Number(v);
                    else metadata[f.key] = v;
                });
                return metadata;
            },
        };
    }
</script>
