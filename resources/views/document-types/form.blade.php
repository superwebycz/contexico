@extends('layouts.app')
@section('title', $documentTypeId ? __('dms.document_types.edit') : __('dms.document_types.new'))
@section('active', 'document-types')
@section('content')
<div x-data="documentTypeForm(@js($documentTypeId))">
    <div class="toolbar">
        <h2>{{ $documentTypeId ? __('dms.document_types.edit') : __('dms.document_types.new') }}</h2>
        <a class="btn secondary" href="{{ route('document-types.index') }}"><x-icon name="arrow_back" />{{ __('dms.common.back') }}</a>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>

    <form x-show="!loading" x-cloak @submit.prevent="save()">
        <div class="form-panel">
            <label for="type-name">{{ __('dms.common.name') }}</label>
            <input id="type-name" type="text" maxlength="255" x-model="form.name" required>
            <div class="field-error" x-show="errors.name" x-text="errors.name && errors.name[0]" x-cloak></div>
            <label for="type-code">{{ __('dms.common.code') }}</label>
            <input id="type-code" type="text" maxlength="64" x-model="form.code" required pattern="[a-z][a-z0-9_]*" :readonly="!!id">
            <p class="hint" x-show="id">{{ __('dms.document_types.code_locked') }}</p>
            <div class="field-error" x-show="errors.code" x-text="errors.code && errors.code[0]" x-cloak></div>
            <label for="type-group">{{ __('dms.document_groups.field') }}</label>
            <select id="type-group" x-model="form.group_id" @change="pickGroup()">
                <option value="">{{ __('dms.document_groups.no_group') }}</option>
                <template x-for="group in groups" :key="group.id"><option :value="group.id" x-text="group.name" :selected="$dms.same(group.id, form.group_id)"></option></template>
                <option value="__new__">{{ __('dms.document_groups.new_group') }}</option>
            </select>
            <div class="field-error" x-show="errors.group_id" x-text="errors.group_id && errors.group_id[0]" x-cloak></div>
            <label class="check"><input type="checkbox" x-model="form.active"> {{ __('dms.common.active') }}</label>
            <p class="hint" x-show="version">{{ __('dms.common.version') }}: <strong x-text="version"></strong></p>
        </div>

        <div class="form-panel" id="type-appearance">
            <h3>{{ __('dms.document_types.appearance') }}</h3>
            <p class="hint">{{ __('dms.document_types.appearance_hint') }}</p>
            <fieldset class="picker">
                <legend>{{ __('dms.document_types.color') }}</legend>
                <div class="swatches">
                    @foreach ($colors as $color)
                        <label class="swatch" data-accent="{{ $color }}" title="{{ __('dms.document_types.colors.'.$color) }}">
                            <input type="radio" name="type-color" value="{{ $color }}" x-model.number="form.color" aria-label="{{ __('dms.document_types.colors.'.$color) }}">
                            <x-icon name="check" />
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <fieldset class="picker">
                <legend>{{ __('dms.document_types.icon') }}</legend>
                <div class="icon-choices">
                    @foreach ($icons as $icon)
                        <label class="icon-choice" title="{{ __('dms.document_types.icons.'.$icon) }}">
                            <input type="radio" name="type-icon" value="{{ $icon }}" x-model="form.icon" aria-label="{{ __('dms.document_types.icons.'.$icon) }}">
                            <x-icon name="{{ $icon }}" />
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <p class="type-preview">{{ __('dms.document_types.preview') }}: <x-type-chip type="previewType" id="type-preview-chip" /> <span class="hint" x-show="form.color === null || form.icon === null" x-cloak>{{ __('dms.document_types.automatic') }}</span></p>
            <label class="check" for="type-counterparties"><input id="type-counterparties" type="checkbox" :checked="counterpartiesChecked" @change="setCounterparties($event.target.checked)"> {{ __('dms.document_types.counterparties') }}</label>
            <p class="hint">{{ __('dms.document_types.counterparties_help') }}</p>
        </div>

        <div class="form-panel">
            <h3>{{ __('dms.document_types.fields') }}</h3>
            <p class="hint">{{ __('dms.document_types.version_notice') }}</p>
            <p x-show="form.fields.length === 0">{{ __('dms.document_types.no_fields') }}</p>
            <div class="field-error" x-show="errors.fields" x-text="errors.fields && errors.fields[0]" x-cloak></div>
            <template x-for="(field, i) in form.fields" :key="field.uid">
                <div class="field-row">
                    <div class="field-grid">
                        <div>
                            <label :for="'f-name-' + field.uid">{{ __('dms.document_types.field_name') }}</label>
                            <input :id="'f-name-' + field.uid" type="text" maxlength="255" x-model="field.name" required>
                            <div class="field-error" x-show="errors['fields.' + i + '.name']" x-text="fieldError(i, 'name')" x-cloak></div>
                        </div>
                        <div>
                            <label :for="'f-key-' + field.uid">{{ __('dms.document_types.field_key') }}</label>
                            <input :id="'f-key-' + field.uid" type="text" maxlength="64" x-model="field.key" required pattern="[a-z][a-z0-9_]*">
                            <div class="field-error" x-show="errors['fields.' + i + '.key']" x-text="fieldError(i, 'key')" x-cloak></div>
                        </div>
                        <div>
                            <label :for="'f-type-' + field.uid">{{ __('dms.document_types.field_type') }}</label>
                            <select :id="'f-type-' + field.uid" x-model="field.data_type">
                                @foreach (['text', 'number', 'date', 'amount', 'select', 'department_ref', 'user_ref'] as $type)
                                    <option value="{{ $type }}">{{ __('dms.document_types.types.'.$type) }}</option>
                                @endforeach
                            </select>
                            <div class="field-error" x-show="errors['fields.' + i + '.data_type']" x-text="fieldError(i, 'data_type')" x-cloak></div>
                        </div>
                    </div>
                    <label class="check"><input type="checkbox" x-model="field.required"> {{ __('dms.document_types.field_required') }}</label>
                    <div x-show="field.data_type === 'select'" x-cloak>
                        <label :for="'f-opt-' + field.uid">{{ __('dms.document_types.field_options') }}</label>
                        <textarea :id="'f-opt-' + field.uid" rows="3" x-model="field.optionsText"></textarea>
                        <div class="field-error" x-show="optionsError(i)" x-text="optionsError(i)" x-cloak></div>
                    </div>
                    <div class="row-actions">
                        <button type="button" class="small secondary" :disabled="i === 0" @click="move(i, -1)">{{ __('dms.document_types.move_up') }}</button>
                        <button type="button" class="small secondary" :disabled="i === form.fields.length - 1" @click="move(i, 1)">{{ __('dms.document_types.move_down') }}</button>
                        <button type="button" class="small danger" @click="form.fields.splice(i, 1)">{{ __('dms.document_types.remove_field') }}</button>
                    </div>
                </div>
            </template>
            <button type="button" class="secondary" @click="addField()">{{ __('dms.document_types.add_field') }}</button>
        </div>

        <button type="submit" :disabled="busy">{{ __('dms.common.save') }}</button>
    </form>
</div>
@if ($documentTypeId)
    @include('document-types._linking', ['documentTypeId' => $documentTypeId])
    @include('document-types._field-rules', ['documentTypeId' => $documentTypeId])
@endif
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function documentTypeForm(id) {
        const t = @js(['loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'), 'newGroupPrompt' => __('dms.document_groups.new_group_prompt'), 'counterpartiesOff' => __('dms.document_types.counterparties_off_confirm')]);
        const rule = @js(\App\Documents\CompanyIdentifiers::fieldRule());
        const words = (name, cased) => { const s = String(name).normalize('NFD').replace(/[\u0300-\u036f]/g, ''); return ' ' + (cased ? s : s.toLowerCase()).replace(/[^A-Za-z0-9]+/g, ' ').trim() + ' '; };
        const identifierField = (f) => f.data_type === 'text' && (String(f.key).toLowerCase().split('_').some(s => rule.segments.includes(s))
            || rule.words.some(w => words(f.name, false).includes(' ' + w + ' ')) || rule.cased.some(w => words(f.name, true).includes(' ' + w + ' ')));
        const indexUrl = @js(route('document-types.index'));
        let uid = 0;
        const blank = () => ({uid: ++uid, name: '', key: '', data_type: 'text', required: false, optionsText: ''});
        return {
            id, version: null, loading: !!id, busy: false, error: '', errors: {}, groups: [], previousGroup: '',
            counterpartiesBefore: null, counterpartiesTouched: false, hadIdentifierField: false,
            form: {name: '', code: '', active: true, group_id: '', color: null, icon: null, counterparties: null, fields: []},
            async init() {
                await this.loadGroups();
                if (!id) return;
                try {
                    const r = await dms.request('GET', '/document-types/' + id);
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.loadFailed; return; }
                    const d = r.data.data;
                    this.version = d.version;
                    this.previousGroup = d.group ? String(d.group.id) : '';
                    this.form = {name: d.name, code: d.code, active: d.active, group_id: d.group ? String(d.group.id) : '', color: d.color, icon: d.icon, counterparties: !!d.counterparties, fields: d.fields.map(f => ({uid: ++uid, name: f.name, key: f.key, data_type: f.data_type, required: f.required, optionsText: (f.options || []).join('\n')}))};
                    this.counterpartiesBefore = !!d.counterparties;
                    this.hadIdentifierField = this.form.fields.some(identifierField);
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async loadGroups() {
                try {
                    const r = await dms.request('GET', '/admin/document-groups');
                    if (r.ok) this.groups = r.data.data;
                } catch (e) { this.error = t.network; }
            },
            async pickGroup() {
                if (this.form.group_id !== '__new__') { this.previousGroup = this.form.group_id; return; }
                const name = prompt(t.newGroupPrompt);
                this.form.group_id = this.previousGroup;
                if (!name) return;
                this.errors = {}; this.error = '';
                try {
                    const r = await dms.request('POST', '/admin/document-groups', {name});
                    if (r.status === 422) { this.errors = {group_id: (r.data.errors && r.data.errors.name) || [t.saveFailed]}; return; }
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.groups.push(r.data.data);
                    this.form.group_id = this.previousGroup = String(r.data.data.id);
                } catch (e) { this.error = t.network; }
            },
            addField() { this.form.fields.push(blank()); },
            move(i, delta) { const f = this.form.fields; f.splice(i + delta, 0, f.splice(i, 1)[0]); },
            fieldError(i, name) { const e = this.errors['fields.' + i + '.' + name]; return e ? e[0] : ''; },
            optionsError(i) {
                const keys = Object.keys(this.errors).filter(k => k === 'fields.' + i + '.options' || k.startsWith('fields.' + i + '.options.'));
                return keys.length ? this.errors[keys[0]][0] : '';
            },
            get previewType() { return {name: this.form.name || '…', color: this.form.color, icon: this.form.icon || 'description'}; },
            get counterpartiesChecked() {
                if (this.counterpartiesTouched) return !!this.form.counterparties;
                const suggested = !this.hadIdentifierField && this.form.fields.some(identifierField);
                return id ? (!!this.form.counterparties || suggested) : suggested;
            },
            setCounterparties(on) { this.form.counterparties = on; this.counterpartiesTouched = true; },
            payload() {
                return {
                    name: this.form.name, code: this.form.code, active: this.form.active, group_id: this.form.group_id === '' ? null : Number(this.form.group_id),
                    ...(this.form.color === null ? {} : {color: this.form.color}), ...(this.form.icon === null ? {} : {icon: this.form.icon}),
                    ...(id || this.counterpartiesTouched ? {counterparties: this.counterpartiesChecked} : {}),
                    fields: this.form.fields.map(f => ({
                        name: f.name, key: f.key, data_type: f.data_type, required: f.required,
                        options: f.data_type === 'select' ? f.optionsText.split('\n').map(o => o.trim()).filter(o => o !== '') : null,
                    })),
                };
            },
            async save() {
                if (id && this.counterpartiesBefore && !this.counterpartiesChecked && !(await dms.confirm(t.counterpartiesOff, 'warning'))) return;
                this.busy = true; this.errors = {}; this.error = '';
                try {
                    const r = id ? await dms.request('PUT', '/document-types/' + id, this.payload()) : await dms.request('POST', '/document-types', this.payload());
                    if (r.ok) window.location = indexUrl;
                    else if (r.status === 422) { this.errors = r.data.errors || {}; this.error = t.saveFailed; }
                    else this.error = r.status === 403 ? t.forbidden : t.saveFailed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({documentTypeForm});
</script>
@endpush
