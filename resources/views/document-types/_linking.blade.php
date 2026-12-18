<div class="form-panel" id="type-linking" x-data="typeLinking(@js($documentTypeId))" x-show="loaded" x-cloak>
    <h3 class="section-title"><x-icon name="link" />{{ __('dms.document_types.linking.title') }}</h3>
    <p class="hint">{{ __('dms.document_types.linking.intro') }}</p>
    <p class="hint" id="linking-our-company" x-show="ourCompanyMissing" x-cloak><a href="{{ route('settings.index') }}#setting-our-company">{{ __('dms.document_types.linking.our_company_missing') }}</a> — {{ __('dms.document_types.linking.our_company_note') }}</p>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>
    <div class="notice" id="linking-recommendation" x-show="recommendation && !settings" x-cloak>
        <p x-text="recognised()"></p>
        <button type="button" class="secondary" @click="prefill()"><x-icon name="playlist_add_check" />{{ __('dms.document_types.linking.prefill') }}</button>
    </div>
    <p class="hint" x-show="!settings && !recommendation" x-cloak>{{ __('dms.document_types.linking.none') }}</p>

    <div class="linking-words-ask" id="linking-words-ask" x-show="wordModules.length > 0" x-cloak>
        <label for="linking-words-module">{{ __('dms.document_types.linking.words_module') }}</label>
        <div class="linking-words-row">
            <select id="linking-words-module" x-model="wordModule">
                <template x-for="module in wordModules" :key="module.slug"><option :value="module.slug" x-text="module.name" :selected="module.slug === wordModule"></option></template>
            </select>
            <button type="button" class="secondary" id="linking-suggest" :disabled="busy || asking || wordModule === ''" @click="ask()"><x-icon name="note_add" />{{ __('dms.document_types.linking.words_ask') }}</button>
        </div>
        <p class="hint">{{ __('dms.document_types.linking.words_note') }}</p>
    </div>
    <div class="linking-proposals" id="linking-proposals" x-show="proposals" x-cloak>
        <h4>{{ __('dms.document_types.linking.words_title') }} <span class="chip hint-chip">{{ __('dms.document_types.linking.words_label') }}</span></h4>
        <template x-if="proposals">
            <div>
                <p class="hint" x-text="proposalsEmpty() ? t.wordsNone : t.wordsPrefilled"></p>
                <template x-for="group in proposalGroups()" :key="group.key">
                    <fieldset class="linking-proposal-group" :data-proposals="group.key">
                        <legend x-text="group.title"></legend>
                        <template x-for="item in group.items" :key="item.value">
                            <label class="check"><input type="checkbox" :checked="item.on" @change="toggle(group, item, $event.target.checked)"> <span x-text="item.value"></span></label>
                        </template>
                    </fieldset>
                </template>
                <p class="hint" x-show="proposals.dropped > 0" x-text="t.wordsDropped.replace(':count', proposals.dropped)"></p>
                <div class="row-actions"><button type="button" class="secondary small" id="linking-proposals-discard" @click="discardProposals()">{{ __('dms.document_types.linking.words_discard') }}</button></div>
            </div>
        </template>
    </div>

    <fieldset class="linking-own">
        <legend>{{ __('dms.document_types.linking.own_title') }}</legend>
        <p class="hint" x-show="usableFields().length === 0">{{ __('dms.document_types.linking.no_fields') }}</p>
        <template x-for="field in usableFields()" :key="field.key">
            <label class="check"><input type="checkbox" :value="field.key" x-model="form.own_fields"> <span x-text="field.name"></span>
                <span class="hint" x-show="field.data_type === 'number' && form.own_fields.includes(field.key)">{{ __('dms.document_types.linking.number_warning') }}</span></label>
        </template>
        <label for="linking-own-labels">{{ __('dms.document_types.linking.own_labels') }}</label>
        <textarea id="linking-own-labels" rows="4" x-model="form.own_labels"></textarea>
        <div class="field-error" x-show="firstError('linking.own_labels')" x-text="firstError('linking.own_labels')" x-cloak></div>
        <label class="check"><input type="checkbox" id="linking-own-name" x-model="form.own_from_name"> {{ __('dms.document_types.linking.own_from_name') }}</label>
    </fieldset>

    <fieldset class="linking-targets">
        <legend>{{ __('dms.document_types.linking.targets_title') }}</legend>
        <template x-for="(target, i) in form.targets" :key="target.uid">
            <div class="field-row linking-target" :data-target="target.target_type_id">
                <label :for="'linking-target-' + target.uid">{{ __('dms.document_types.linking.target') }}</label>
                <select :id="'linking-target-' + target.uid" x-model="target.target_type_id">
                    <option value="">{{ __('dms.document_types.linking.choose_target') }}</option>
                    <template x-for="type in types" :key="type.id"><option :value="type.id" x-text="type.name" :selected="$dms.same(type.id, target.target_type_id)"></option></template>
                </select>
                <p class="hint" x-show="target.target_type_id === '' && target.kind" x-text="chooseHint(target)"></p>
                <div class="field-error" x-show="firstError('linking.targets.' + i + '.target_type_id')" x-text="firstError('linking.targets.' + i + '.target_type_id')" x-cloak></div>
                <template x-for="field in usableFields()" :key="field.key">
                    <label class="check"><input type="checkbox" :value="field.key" x-model="target.fields"> <span x-text="field.name"></span>
                        <span class="hint" x-show="field.data_type === 'number' && target.fields.includes(field.key)">{{ __('dms.document_types.linking.number_warning') }}</span></label>
                </template>
                <label :for="'linking-labels-' + target.uid">{{ __('dms.document_types.linking.cited_labels') }}</label>
                <textarea :id="'linking-labels-' + target.uid" rows="4" x-model="target.labels"></textarea>
                <div class="field-error" x-show="firstError('linking.targets.' + i + '.labels')" x-text="firstError('linking.targets.' + i + '.labels')" x-cloak></div>
                <div class="row-actions"><button type="button" class="small danger" @click="form.targets.splice(i, 1)">{{ __('dms.document_types.linking.remove_target') }}</button></div>
            </div>
        </template>
        <button type="button" class="secondary" @click="addTarget()"><x-icon name="add" />{{ __('dms.document_types.linking.add_target') }}</button>
    </fieldset>

    <label for="linking-words">{{ __('dms.document_types.linking.search_words') }}</label>
    <textarea id="linking-words" rows="3" x-model="form.search_words"></textarea>
    <div class="field-error" x-show="firstError('linking.search_words')" x-text="firstError('linking.search_words')" x-cloak></div>

    <div class="row-actions">
        <button type="button" id="linking-save" :disabled="busy" @click="save()">{{ __('dms.document_types.linking.save') }}</button>
        <button type="button" class="secondary" id="linking-recompute" :disabled="busy || documents === 0" @click="recompute()"><x-icon name="refresh" /><span x-text="recomputeLabel()"></span></button>
        <button type="button" class="danger" id="linking-disable" x-show="settings" :disabled="busy" @click="disable()">{{ __('dms.document_types.linking.disable') }}</button>
    </div>
</div>
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function typeLinking(id) {
        const t = @js([
            'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'),
            'saved' => __('dms.document_types.linking.saved'), 'disabled' => __('dms.document_types.linking.disabled'),
            'disableConfirm' => __('dms.document_types.linking.disable_confirm'), 'recomputeConfirm' => __('dms.document_types.linking.recompute_confirm'),
            'recomputeQueued' => __('dms.document_types.linking.recompute_queued'), 'recognised' => __('dms.document_types.linking.recognised'),
            'kinds' => __('dms.document_types.linking.kinds'), 'chooseHint' => __('dms.document_types.linking.choose_hint'), 'recompute' => __('dms.document_types.linking.recompute'),
            'wordsNone' => __('dms.document_types.linking.words_none'), 'wordsPrefilled' => __('dms.document_types.linking.words_prefilled'), 'wordsDropped' => __('dms.document_types.linking.words_dropped'),
            'wordsSearch' => __('dms.document_types.linking.words_search'), 'wordsOwn' => __('dms.document_types.linking.words_own'), 'wordsTarget' => __('dms.document_types.linking.words_target'),
            'wordsFailed' => __('dms.document_types.linking.words_failed'),
        ]);
        let uid = 0;
        const lines = (text) => String(text || '').split('\n').map(line => line.trim()).filter(line => line !== '');
        const target = (row) => ({uid: ++uid, target_type_id: row.target_type_id ? String(row.target_type_id) : '', kind: row.kind || null, fields: [...(row.fields || [])], labels: (row.labels || []).join('\n')});
        const setLine = (text, value, on) => { const rows = lines(text).filter(line => line !== value); if (on) rows.push(value); return rows.join('\n'); };
        return {
            t, loaded: false, busy: false, error: '', message: '', errors: {}, settings: null, recommendation: null, fields: [], types: [], name: '', documents: 0, ourCompanyMissing: false,
            wordModules: [], wordModule: '', asking: false, proposals: null,
            form: {own_fields: [], own_labels: '', own_from_name: false, search_words: '', targets: []},
            async init() { await this.load(); },
            async load() {
                try {
                    const [type, types] = await Promise.all([dms.request('GET', '/document-types/' + id), dms.request('GET', '/document-types?active=1')]);
                    if (!type.ok || !types.ok) { this.error = t.loadFailed; return; }
                    const d = type.data.data;
                    this.name = d.name;
                    this.fields = d.fields;
                    this.types = types.data.data;
                    this.settings = d.linking || null;
                    this.recommendation = d.linking_recommendation || null;
                    this.documents = d.linking_documents || 0;
                    this.fill(this.settings || {own_fields: [], own_labels: [], own_from_name: false, search_words: [], targets: []});
                    this.loaded = true;
                    if (location.hash === '#type-linking') this.$nextTick(() => this.$el.scrollIntoView());
                } catch (e) { this.error = t.network; }
                try { const settings = await dms.request('GET', '/admin/settings'); this.ourCompanyMissing = settings.ok && settings.data.data.our_company.length === 0; } catch (e) {}
                try {
                    const modules = await dms.request('GET', '/admin/linking/word-modules');
                    this.wordModules = modules.ok ? modules.data.data : [];
                    this.wordModule = this.wordModules.length > 0 ? this.wordModules[0].slug : '';
                } catch (e) {}
            },
            fill(source) {
                this.form = {own_fields: [...source.own_fields], own_labels: source.own_labels.join('\n'), own_from_name: !!source.own_from_name, search_words: source.search_words.join('\n'), targets: source.targets.map(target)};
            },
            usableFields() { return this.fields.filter(field => field.data_type === 'text' || field.data_type === 'number'); },
            recomputeLabel() { return t.recompute.replace(':count', this.documents); },
            recognised() { return this.recommendation ? t.recognised.replace(':kind', t.kinds[this.recommendation.kind] || '') : ''; },
            chooseHint(row) { return t.chooseHint.replace(':kind', t.kinds[row.kind] || ''); },
            prefill() { this.fill(this.recommendation); this.message = ''; },
            addTarget() { this.form.targets.push(target({})); },
            async ask() {
                this.asking = true; this.error = ''; this.message = '';
                const previous = this.proposals;
                const checked = this.proposalGroups().flatMap(group => group.items.filter(item => item.on).map(item => [group, item]));
                this.discardProposals();
                const keep = () => { this.proposals = previous; checked.forEach(([group, item]) => this.toggle(group, item, true)); };
                try {
                    const r = await dms.request('POST', '/document-types/' + id + '/linking/words', {module: this.wordModule, linking: this.payload()});
                    if (!r.ok) { this.error = (r.data && r.data.error && r.data.error.message) || (r.data && r.data.message) || t.wordsFailed; keep(); return; }
                    const d = r.data.data;
                    const items = (values) => values.map(value => ({value, on: true}));
                    this.proposals = {
                        dropped: d.dropped, search_words: items(d.search_words), own_labels: items(d.own_labels),
                        targets: d.targets.map(row => ({target_type_id: String(row.target_type_id), labels: items(row.labels)})),
                    };
                    for (const group of this.proposalGroups()) group.items.forEach(item => this.toggle(group, item, true));
                } catch (e) { this.error = t.network; keep(); } finally { this.asking = false; }
            },
            proposalGroups() {
                if (!this.proposals) return [];
                const typeName = (typeId) => (this.types.find(type => String(type.id) === typeId) || {name: ''}).name;
                return [
                    {key: 'search_words', title: t.wordsSearch, items: this.proposals.search_words},
                    {key: 'own_labels', title: t.wordsOwn, items: this.proposals.own_labels},
                    ...this.proposals.targets.map(row => ({key: 'target-' + row.target_type_id, target: row.target_type_id, title: t.wordsTarget.replace(':type', typeName(row.target_type_id)), items: row.labels})),
                ].filter(group => group.items.length > 0);
            },
            proposalsEmpty() { return this.proposalGroups().length === 0; },
            toggle(group, item, on) {
                item.on = on;
                if (group.key === 'search_words') { this.form.search_words = setLine(this.form.search_words, item.value, on); return; }
                if (group.key === 'own_labels') { this.form.own_labels = setLine(this.form.own_labels, item.value, on); return; }
                const rows = this.form.targets.filter(row => on ? row.target_type_id === group.target : (item.rows || []).includes(row.uid));
                rows.forEach(row => { row.labels = setLine(row.labels, item.value, on); });
                item.rows = on ? rows.map(row => row.uid) : [];
            },
            discardProposals() {
                for (const group of this.proposalGroups()) group.items.filter(item => item.on).forEach(item => this.toggle(group, item, false));
                this.proposals = null;
            },
            firstError(prefix) { const key = Object.keys(this.errors).find(k => k === prefix || k.startsWith(prefix + '.')); return key ? this.errors[key][0] : ''; },
            payload() {
                return {
                    own_fields: this.form.own_fields, own_labels: lines(this.form.own_labels), own_from_name: this.form.own_from_name, search_words: lines(this.form.search_words),
                    targets: this.form.targets.map(row => ({target_type_id: row.target_type_id === '' ? null : Number(row.target_type_id), fields: row.fields, labels: lines(row.labels)})),
                };
            },
            async send(linking, success) {
                this.busy = true; this.error = ''; this.message = ''; this.errors = {};
                try {
                    const r = await dms.request('PUT', '/document-types/' + id, {name: this.name, linking});
                    if (r.status === 422) { this.errors = r.data.errors || {}; this.error = t.saveFailed; return; }
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.settings = r.data.data.linking || null;
                    this.recommendation = r.data.data.linking_recommendation || null;
                    this.fill(this.settings || {own_fields: [], own_labels: [], own_from_name: false, search_words: [], targets: []});
                    this.proposals = null;
                    this.message = success;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async save() { await this.send(this.payload(), t.saved); },
            async disable() { if (await dms.confirm(t.disableConfirm, 'warning')) await this.send(null, t.disabled); },
            async recompute() {
                if (!(await dms.confirm(t.recomputeConfirm.replace(':count', this.documents), 'warning'))) return;
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/document-types/' + id + '/linking/recompute');
                    if (r.ok) this.message = t.recomputeQueued.replace(':count', r.data.data.documents); else this.error = t.saveFailed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({typeLinking});
</script>
@endpush
