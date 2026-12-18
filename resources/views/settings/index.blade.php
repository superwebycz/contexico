@extends('layouts.app')
@section('title', __('dms.settings.title'))
@section('active', 'settings')
@section('content')
<div x-data="settingsPage()">
    <div class="toolbar"><h2>{{ __('dms.settings.title') }}</h2></div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>

    <div class="form-panel" x-show="!loading" x-cloak id="setting-appearance">
        <h3>{{ __('dms.settings.appearance.title') }}</h3>
        <p class="hint">{{ __('dms.settings.appearance.intro') }}</p>
        <div class="theme-cards" role="radiogroup" aria-label="{{ __('dms.settings.appearance.title') }}">
            @foreach ($themes as $name)
                <button type="button" class="theme-card" role="radio" id="theme-{{ $name }}" data-theme-option="{{ $name }}" aria-describedby="theme-{{ $name }}-description" :aria-checked="selected === @js($name) ? 'true' : 'false'" :tabindex="selected === @js($name) ? 0 : -1" :class="{selected: selected === @js($name)}" :disabled="busy" @click="chooseTheme(@js($name))" @keydown.arrow-right.prevent="moveTheme(1)" @keydown.arrow-down.prevent="moveTheme(1)" @keydown.arrow-left.prevent="moveTheme(-1)" @keydown.arrow-up.prevent="moveTheme(-1)">
                    <span class="theme-mockup" data-theme="{{ $name }}" aria-hidden="true">
                        <span class="mock-appbar"></span>
                        <span class="mock-body"><span class="mock-nav"><span></span><span class="active"></span><span></span></span><span class="mock-content"><span class="mock-card"></span><span class="mock-panel"><span></span><span></span></span></span></span>
                    </span>
                    <span class="theme-name">{{ __('dms.settings.appearance.themes.'.$name.'.name') }}</span>
                    <span class="theme-description" id="theme-{{ $name }}-description">{{ __('dms.settings.appearance.themes.'.$name.'.description') }}</span>
                </button>
            @endforeach
        </div>
        <p class="hint" id="appearance-preview-note" x-show="selected !== theme" x-cloak>{{ __('dms.settings.appearance.preview_note') }}</p>
        <div class="row-actions">
            <button type="button" id="appearance-save" :disabled="busy || selected === theme" @click="saveTheme()">{{ __('dms.settings.appearance.save') }}</button>
            <button type="button" class="secondary" id="appearance-cancel" :disabled="busy || selected === theme" @click="cancelTheme()">{{ __('dms.settings.appearance.cancel') }}</button>
        </div>
    </div>

    <div class="form-panel" x-show="!loading" x-cloak id="setting-locale">
        <h3>{{ __('dms.settings.locale.title') }}</h3>
        <p class="hint">{{ __('dms.settings.locale.intro') }}</p>
        <fieldset class="locale-options">
            <legend class="visually-hidden">{{ __('dms.settings.locale.title') }}</legend>
            <label class="locale-option" for="default-locale-install"><input type="radio" name="default-locale" id="default-locale-install" value="" x-model="localeSelected" :disabled="busy"> <span x-text="installLabel()"></span></label>
            @foreach ($locales as $locale)
                <label class="locale-option" for="default-locale-{{ $locale['code'] }}"><input type="radio" name="default-locale" id="default-locale-{{ $locale['code'] }}" value="{{ $locale['code'] }}" x-model="localeSelected" :disabled="busy"> <span lang="{{ $locale['code'] }}">{{ $locale['name'] }}</span></label>
            @endforeach
        </fieldset>
        <p class="hint" id="default-locale-cli-note">{{ __('dms.settings.locale.cli_note') }}</p>
        <div class="row-actions">
            <button type="button" id="default-locale-save" :disabled="busy" @click="saveLocale()">{{ __('dms.settings.locale.save') }}</button>
        </div>
    </div>

    <div class="form-panel" x-show="!loading" x-cloak id="setting-four-eyes">
        <h3>{{ __('dms.settings.four_eyes') }}</h3>
        <label class="inline"><input type="checkbox" id="four-eyes" :checked="fourEyes" :disabled="busy" @change="save($event.target.checked)"> {{ __('dms.settings.four_eyes') }}: <strong x-text="fourEyes ? t.enabled : t.disabled"></strong></label>
        <p class="hint" x-text="fourEyes ? t.on : t.off"></p>
        <p class="hint">{{ __('dms.settings.four_eyes_note') }}</p>
    </div>

    <div class="form-panel" x-show="!loading" x-cloak id="setting-our-company">
        <h3>{{ __('dms.settings.our_company.title') }}</h3>
        <p class="hint">{{ __('dms.settings.our_company.intro') }}</p>
        <p class="hint" id="our-company-empty" x-show="ourCompany.length === 0">{{ __('dms.settings.our_company.empty') }}</p>
        <template x-for="(row, i) in companyRows" :key="row.uid">
            <fieldset class="field-grid our-company-row" :data-row="i">
                <legend class="visually-hidden" x-text="t.row.replace(':number', i + 1)"></legend>
                <div>
                    <label :for="'our-company-ico-' + row.uid">{{ __('dms.settings.our_company.ico') }}</label>
                    <input type="text" :id="'our-company-ico-' + row.uid" class="our-company-ico" x-model="row.ico" maxlength="40" autocomplete="off" spellcheck="false">
                    <div class="field-error" x-show="companyError(i, 'ico')" x-text="companyError(i, 'ico')" x-cloak></div>
                </div>
                <div>
                    <label :for="'our-company-dic-' + row.uid">{{ __('dms.settings.our_company.dic') }}</label>
                    <input type="text" :id="'our-company-dic-' + row.uid" class="our-company-dic" x-model="row.dic" maxlength="40" autocomplete="off" spellcheck="false">
                    <div class="field-error" x-show="companyError(i, 'dic')" x-text="companyError(i, 'dic')" x-cloak></div>
                </div>
                <div class="our-company-remove"><button type="button" class="small secondary" :disabled="busy" @click="companyRows.splice(i, 1)">{{ __('dms.settings.our_company.remove') }}</button></div>
            </fieldset>
        </template>
        <div class="row-actions">
            <button type="button" class="secondary" id="our-company-add" x-show="companyRows.length < maxCompanyRows" :disabled="busy" @click="addCompany()"><x-icon name="add" />{{ __('dms.settings.our_company.add') }}</button>
            <button type="button" id="our-company-save" :disabled="busy" @click="saveOurCompany()">{{ __('dms.settings.our_company.save') }}</button>
        </div>
    </div>

    <div class="form-panel" x-show="!loading" x-cloak id="setting-remembered-names">
        <h3>{{ __('dms.settings.remembered_names.title') }}</h3>
        <p class="hint">{{ __('dms.settings.remembered_names.intro') }}</p>
        <p class="hint" id="remembered-names-empty" x-show="names.length === 0">{{ __('dms.settings.remembered_names.empty') }}</p>
        <ul class="related-list" id="remembered-names">
            <template x-for="name in names" :key="name.id">
                <li class="remembered-name" :data-remembered-name="name.id" :data-state="name.approved ? 'approved' : 'proposed'">
                    <span class="related-line"><strong x-text="name.name"></strong> <span class="chip" x-text="name.approved ? t.rememberedNames.state_approved : t.rememberedNames.state_proposed"></span></span>
                    <p class="hint" x-text="identifiersText(name.identifiers)"></p>
                    <p class="hint" x-text="whoText(name)"></p>
                    <p class="hint" x-show="name.document"><span>{{ __('dms.settings.remembered_names.at_document') }}</span> <a :href="name.document ? documentUrl(name.document.id) : '#'" x-text="name.document ? name.document.name : ''"></a></p>
                    <p class="hint" x-show="name.source_document"><span>{{ __('dms.settings.remembered_names.from_document') }}</span> <a :href="name.source_document ? documentUrl(name.source_document.id) : '#'" x-text="name.source_document ? name.source_document.name : ''"></a></p>
                    <p class="hint remembered-name-documents" x-text="(name.approved ? t.rememberedNames.documents_approved : t.rememberedNames.documents_proposed).replace(':count', name.documents)"></p>
                    <div class="row-actions">
                        <button type="button" class="small" x-show="!name.approved" :disabled="busy" @click="approveName(name)"><x-icon name="check" />{{ __('dms.settings.remembered_names.approve') }}</button>
                        <button type="button" class="small secondary" :disabled="busy" @click="deleteName(name)"><x-icon name="delete" />{{ __('dms.settings.remembered_names.delete') }}</button>
                    </div>
                </li>
            </template>
        </ul>
        <h4>{{ __('dms.settings.remembered_names.add_title') }}</h4>
        <div class="field-grid">
            <div>
                <label for="remembered-name-name">{{ __('dms.settings.remembered_names.name') }}</label>
                <input type="text" id="remembered-name-name" x-model="nameForm.name" maxlength="150" autocomplete="off" spellcheck="false">
                <div class="field-error" x-show="nameError('name')" x-text="nameError('name')" x-cloak></div>
            </div>
            <div>
                <label for="remembered-name-ico">{{ __('dms.settings.remembered_names.ico') }}</label>
                <input type="text" id="remembered-name-ico" x-model="nameForm.ico" maxlength="40" autocomplete="off" spellcheck="false">
                <div class="field-error" x-show="nameError('ico')" x-text="nameError('ico')" x-cloak></div>
            </div>
            <div>
                <label for="remembered-name-dic">{{ __('dms.settings.remembered_names.dic') }}</label>
                <input type="text" id="remembered-name-dic" x-model="nameForm.dic" maxlength="40" autocomplete="off" spellcheck="false">
                <div class="field-error" x-show="nameError('dic')" x-text="nameError('dic')" x-cloak></div>
            </div>
        </div>
        <div class="row-actions">
            <button type="button" id="remembered-name-add" :disabled="busy || nameForm.name.trim() === ''" @click="addName()"><x-icon name="add" />{{ __('dms.settings.remembered_names.add') }}</button>
        </div>
    </div>

    <div class="form-panel" x-show="!loading && services" x-cloak id="setting-services">
        <h3>{{ __('dms.settings.services.title') }}</h3>
        <p class="hint">{{ __('dms.settings.services.intro') }}</p>
        <p class="hint" id="services-supervisor" x-text="services && (services.supervisor.running ? t.supervisorRunning.replace(':time', formatTime(services.supervisor.heartbeat_at)) : t.supervisorStopped)"></p>
        <p class="hint warning" id="services-outdated" x-show="services && services.supervisor.outdated" x-cloak>{{ __('dms.settings.services.workers.outdated') }}</p>
        <template x-for="service in (services ? services.services : [])" :key="service.key">
            <div class="service-row" :data-service="service.key">
                <label class="inline"><input type="checkbox" :id="'service-' + service.key" :checked="service.enabled" :disabled="busy" @change="saveService(service.key, $event.target.checked)"> <span x-text="service.name || t.names[service.key] || service.key"></span></label>
                <span class="hint" x-text="serviceState(service)"></span>
                <template x-if="service.extraction">
                    <div class="service-workers">
                        <label for="service-queue-workers">{{ __('dms.settings.services.workers.label') }}</label>
                        <select id="service-queue-workers" aria-describedby="service-queue-workers-help" :disabled="busy" @change="saveWorkers($event.target)">
                            <option value="auto" :selected="service.extraction.setting === 'auto'" x-text="automaticLabel(service.extraction)"></option>
                            <template x-for="n in service.extraction.max" :key="n"><option :value="n" :selected="service.extraction.setting === n" x-text="n"></option></template>
                        </select>
                        <p class="hint" id="service-queue-workers-help">{{ __('dms.settings.services.workers.help') }}</p>
                        <p class="hint" id="service-queue-workers-reminder" x-show="workersReminder(service)">{{ __('dms.settings.services.workers.reminder') }}</p>
                        <p class="hint warning" id="service-queue-workers-error" x-show="service.extraction.error" x-text="workersError(service.extraction.error)"></p>
                    </div>
                </template>
            </div>
        </template>
        <template x-for="problem in (services ? services.problems : [])" :key="problem"><p class="error" x-text="problem"></p></template>
    </div>

    <div class="form-panel" x-show="!loading && archiveCheck" x-cloak id="setting-archive-check">
        <h3>{{ __('dms.settings.archive_check.title') }}</h3>
        <p class="hint">{{ __('dms.settings.archive_check.intro') }}</p>
        <template x-if="archiveCheck">
            <div>
                <label class="inline"><input type="checkbox" id="archive-check-enabled" :checked="archiveCheck.enabled" :disabled="busy" @change="saveArchiveCheck({enabled: $event.target.checked}, $event.target)"> {{ __('dms.settings.archive_check.enabled') }}</label>
                <div class="field-grid archive-check-fields">
                    <div>
                        <label for="archive-check-time">{{ __('dms.settings.archive_check.time') }}</label>
                        <input type="time" id="archive-check-time" step="60" required aria-describedby="archive-check-zone" :value="archiveCheck.time" :disabled="busy" @change="saveArchiveTime($event.target)">
                        <p class="hint" id="archive-check-zone" x-text="t.archiveCheck.zone.replace(':zone', archiveCheck.timezone)"></p>
                    </div>
                    <div>
                        <label for="archive-check-limit">{{ __('dms.settings.archive_check.limit') }}</label>
                        <select id="archive-check-limit" aria-describedby="archive-check-limit-help" :disabled="busy" @change="saveArchiveMode($event.target)">
                            <option value="auto" :selected="archiveCheck.limit.setting === 'auto'" x-text="t.archiveCheck.limit_auto.replace(':count', archiveCheck.limit.automatic_gb)"></option>
                            <option value="fixed" :selected="archiveCheck.limit.setting !== 'auto'">{{ __('dms.settings.archive_check.limit_fixed') }}</option>
                        </select>
                    </div>
                    <div x-show="archiveCheck.limit.setting !== 'auto'">
                        <label for="archive-check-limit-gb">{{ __('dms.settings.archive_check.limit_gb') }}</label>
                        <input type="number" id="archive-check-limit-gb" min="1" max="{{ \App\System\ArchiveCheckSettings::MAX_GB }}" step="1" inputmode="numeric" :value="archiveCheck.limit.setting === 'auto' ? '' : archiveCheck.limit.setting" :disabled="busy" @change="saveArchiveLimit($event.target)">
                    </div>
                </div>
                <p class="hint" id="archive-check-limit-help">{{ __('dms.settings.archive_check.limit_help') }}</p>
                <p class="hint" id="archive-check-next" x-text="archiveNextText()"></p>
                <p class="hint"><a href="{{ route('system.index') }}#system-archive">{{ __('dms.settings.archive_check.status_link') }}</a></p>
            </div>
        </template>
    </div>

    <div class="form-panel" x-show="!loading && documentBatches" x-cloak id="setting-document-batches">
        <h3>{{ __('dms.settings.document_batches.title') }}</h3>
        <p class="hint">{{ __('dms.settings.document_batches.intro') }}</p>
        <template x-if="documentBatches">
            <div>
                <label for="document-batches-limit">{{ __('dms.settings.document_batches.limit') }}</label>
                <input type="number" id="document-batches-limit" class="batch-limit-input" min="1" max="{{ \App\Documents\DocumentBatchSettings::MAX_LIMIT }}" step="1" inputmode="numeric" required aria-describedby="document-batches-limit-help" :value="documentBatches.limit" :disabled="busy" @change="saveBatchLimit($event.target)">
                <p class="hint" id="document-batches-limit-help" x-text="t.documentBatches.limit_help.replace(':max', documentBatches.max).replace(':default', documentBatches.default)"></p>
            </div>
        </template>
    </div>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}" src="{{ asset('js/appearance.js') }}"></script>
<script nonce="{{ $cspNonce }}">
    function settingsPage() {
        const themes = @js($themes);
        let uid = 0;
        const companyRow = (row) => ({uid: ++uid, ico: row.ico || '', dic: row.dic || ''});
        const documentTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const locales = @js($locales);
        const t = @js([
            'locale' => __('dms.settings.locale'),
            'enabled' => __('dms.settings.enabled'), 'disabled' => __('dms.settings.disabled'), 'on' => __('dms.settings.four_eyes_on'), 'off' => __('dms.settings.four_eyes_off'),
            'saved' => __('dms.settings.saved'), 'names' => __('dms.settings.services.names'), 'supervisorRunning' => __('dms.settings.services.supervisor_running'), 'supervisorStopped' => __('dms.settings.services.supervisor_stopped'),
            'row' => __('dms.settings.our_company.row'), 'rememberedNames' => __('dms.settings.remembered_names'), 'identifierKinds' => __('dms.related.identifier_kinds'),
            'workers' => __('dms.settings.services.workers'), 'archiveCheck' => __('dms.settings.archive_check'), 'documentBatches' => __('dms.settings.document_batches'),
            'running' => __('dms.settings.services.running'), 'runningOutside' => __('dms.settings.services.running_outside'), 'stopped' => __('dms.settings.services.stopped'), 'unavailable' => __('dms.settings.services.unavailable'), 'restarts' => __('dms.settings.services.restarts'), 'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        return {
            t, fourEyes: true, theme: document.documentElement.dataset.theme, selected: document.documentElement.dataset.theme, services: null, archiveCheck: null, documentBatches: null, loading: true, busy: false, error: '', message: '', workersTimer: null, workersChain: 0,
            ourCompany: [], companyRows: [], companyErrors: {}, maxCompanyRows: @js($ourCompanyRows),
            names: [], nameForm: {name: '', ico: '', dic: ''}, nameErrors: {},
            defaultLocale: null, localeSelected: '', installLocale: '',
            async init() {
                try {
                    const r = await dms.request('GET', '/admin/settings');
                    if (r.ok) { this.fourEyes = r.data.data.four_eyes; this.theme = this.selected = r.data.data.appearance.theme; dmsAppearance.preview(this.theme); this.fillCompany(r.data.data.our_company); this.fillLocale(r.data); } else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                    const names = await dms.request('GET', '/admin/remembered-names');
                    if (names.ok) this.names = names.data.data;
                    const services = await dms.request('GET', '/admin/services');
                    if (services.ok) this.services = services.data.data;
                    const archiveCheck = await dms.request('GET', '/admin/archive-check/settings');
                    if (archiveCheck.ok) this.archiveCheck = archiveCheck.data.data;
                    const documentBatches = await dms.request('GET', '/admin/document-batches/settings');
                    if (documentBatches.ok) this.documentBatches = documentBatches.data.data;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
                if (window.location.hash === '#setting-archive-check') this.$nextTick(() => { const panel = document.getElementById('setting-archive-check'); if (panel) panel.scrollIntoView(); });
            },
            async save(value) {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('PUT', '/admin/settings', {four_eyes: value});
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.fourEyes = r.data.data.four_eyes; this.message = t.saved;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            chooseTheme(name) { this.selected = name; this.message = ''; dmsAppearance.preview(name); },
            moveTheme(step) {
                const next = themes[(themes.indexOf(this.selected) + step + themes.length) % themes.length];
                this.chooseTheme(next);
                this.$nextTick(() => document.getElementById('theme-' + next).focus());
            },
            cancelTheme() { this.selected = this.theme; dmsAppearance.preview(this.theme); },
            async saveTheme() {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('PUT', '/admin/settings', {appearance: {theme: this.selected}});
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.theme = this.selected = r.data.data.appearance.theme; dmsAppearance.preview(this.theme); this.message = t.saved;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            fillLocale(response) { this.defaultLocale = response.data.default_locale; this.localeSelected = this.defaultLocale || ''; this.installLocale = response.meta.install_locale; },
            localeName(code) { const found = locales.find(locale => locale.code === code); return found ? found.name : code; },
            installLabel() { return t.locale.install.replace(':name', () => this.localeName(this.installLocale)); },
            async saveLocale() {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('PUT', '/admin/settings', {default_locale: this.localeSelected === '' ? null : this.localeSelected});
                    if (r.status === 422) { this.error = Object.values((r.data && r.data.errors) || {}).flat()[0] || t.saveFailed; return; }
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.saveFailed; return; }
                    this.fillLocale(r.data); this.message = t.locale.saved;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            fillCompany(rows) { this.ourCompany = rows; this.companyRows = (rows.length > 0 ? rows : [{}]).map(companyRow); this.companyErrors = {}; },
            addCompany() { this.companyRows.push(companyRow({})); },
            companyError(i, field) { const errors = this.companyErrors['our_company.' + i + '.' + field]; return errors ? errors[0] : ''; },
            async saveOurCompany() {
                this.busy = true; this.error = ''; this.message = ''; this.companyErrors = {};
                const rows = this.companyRows.filter(row => row.ico.trim() !== '' || row.dic.trim() !== '');
                try {
                    const r = await dms.request('PUT', '/admin/settings', {our_company: rows.map(row => ({ico: row.ico.trim() || null, dic: row.dic.trim() || null}))});
                    if (r.status === 422) { this.companyRows = rows.length > 0 ? rows : [companyRow({})]; this.companyErrors = (r.data && r.data.errors) || {}; this.error = t.saveFailed; return; }
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.fillCompany(r.data.data.our_company); this.message = t.saved;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            documentUrl(id) { return documentTemplate.replace('__ID__', id); },
            identifiersText(identifiers) {
                return ['company', 'vat'].map(kind => identifiers.filter(identifier => identifier.kind === kind).map(identifier => t.identifierKinds[kind] + ' ' + identifier.value).join(', ')).filter(part => part !== '').join(', ');
            },
            whoText(name) {
                const parts = [];
                if (name.proposed_by) parts.push(t.rememberedNames.proposed_by.replace(':name', () => name.proposed_by.name).replace(':date', this.formatTime(name.created_at)));
                if (name.approved_by) parts.push(t.rememberedNames.approved_by.replace(':name', () => name.approved_by.name).replace(':date', this.formatTime(name.approved_at)));
                return parts.join(' · ');
            },
            nameError(field) { const errors = this.nameErrors[field]; return errors ? errors[0] : ''; },
            async changeNames(method, path, body) {
                this.busy = true; this.error = ''; this.message = ''; this.nameErrors = {};
                try {
                    const r = await dms.request(method, '/admin/remembered-names' + path, body);
                    if (r.ok) { this.names = r.data.data; this.message = t.saved; return true; }
                    if (r.status === 422) { this.nameErrors = (r.data && r.data.errors) || {}; this.error = Object.values(this.nameErrors).flat()[0] || t.saveFailed; return false; }
                    this.error = r.status === 403 ? t.forbidden : t.saveFailed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
                return false;
            },
            async approveName(name) { await this.changeNames('POST', '/' + name.id + '/approve'); },
            async deleteName(name) {
                if (await dms.confirm(t.rememberedNames.confirm_delete.replace(':name', () => name.name), 'danger')) await this.changeNames('DELETE', '/' + name.id);
            },
            async addName() {
                const body = {name: this.nameForm.name.trim(), ico: this.nameForm.ico.trim() || null, dic: this.nameForm.dic.trim() || null};
                if (await this.changeNames('POST', '', body)) this.nameForm = {name: '', ico: '', dic: ''};
            },
            formatTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            serviceState(service) {
                if (!service.available) return t.unavailable;
                const extraction = service.extraction;
                const state = extraction && (service.running || extraction.running > 0 || extraction.stopping > 0)
                    ? this.workersState(service)
                    : (service.running ? (service.managed || !this.services.supervisor.running ? t.running : t.runningOutside) : t.stopped);
                return service.restarts > 0 ? state + ', ' + t.restarts.replace(':count', service.restarts) : state;
            },
            workersState(service) {
                const extraction = service.extraction;
                const outside = service.running && !service.managed && this.services.supervisor.running;
                return t.workers.state.replace(':light', service.running ? 1 : 0).replace(':attachments', extraction.running)
                    + (extraction.stopping > 0 ? t.workers.stopping.replace(':count', extraction.stopping) : '')
                    + (outside ? ' (' + t.workers.outside + ')' : '');
            },
            automaticLabel(extraction) {
                return (extraction.automatic_source === 'supervisor' ? t.workers.automatic : t.workers.automatic_estimate).replace(':count', extraction.automatic);
            },
            workersReminder(service) { return !this.services.supervisor.running || (service.running && !service.managed); },
            workersError(code) {
                if (!code) return '';
                if (t.workers.errors[code]) return t.workers.errors[code];
                return code.startsWith('exited_') ? t.workers.errors.exited.replace(':code', code.slice(7)) : code;
            },
            workersSettled() {
                const queue = this.services && this.services.services.find(service => service.extraction);
                return !queue || !queue.enabled || !this.services.supervisor.running || (queue.extraction.running === queue.extraction.effective && queue.extraction.stopping === 0);
            },
            stopFollowingWorkers() {
                clearTimeout(this.workersTimer);
                this.workersChain++;
            },
            followWorkers() {
                this.stopFollowingWorkers();
                const chain = this.workersChain;
                const until = Date.now() + 6 * 60 * 1000;
                let failed = false;
                const next = () => {
                    if (chain !== this.workersChain || this.workersSettled() || Date.now() > until) return;
                    this.workersTimer = setTimeout(async () => {
                        let r = null;
                        try { r = await dms.request('GET', '/admin/services'); } catch (e) { r = null; }
                        if (chain !== this.workersChain) return;
                        if (r === null) { this.error = t.network; failed = true; }
                        else if (r.ok) { this.services = r.data.data; if (failed && this.error === t.network) this.error = ''; failed = false; }
                        next();
                    }, (this.services.supervisor.poll_seconds + 1) * 1000);
                };
                next();
            },
            async saveWorkers(select) {
                const queue = this.services.services.find(service => service.extraction);
                this.stopFollowingWorkers();
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('PUT', '/admin/services/' + queue.key, {extraction_workers: select.value === 'auto' ? 'auto' : Number(select.value)});
                    if (!r.ok) {
                        select.value = String(queue.extraction.setting);
                        this.error = r.status === 422 ? (Object.values((r.data && r.data.errors) || {}).flat()[0] || t.saveFailed) : (r.status === 403 ? t.forbidden : t.saveFailed);
                        return;
                    }
                    this.services = r.data.data; this.message = t.saved;
                } catch (e) { select.value = String(queue.extraction.setting); this.error = t.network; } finally { this.busy = false; this.followWorkers(); }
            },
            async saveArchiveCheck(body, input) {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('PUT', '/admin/archive-check/settings', body);
                    if (!r.ok) {
                        this.revertArchive(input);
                        this.error = r.status === 422 ? (Object.values((r.data && r.data.errors) || {}).flat()[0] || t.saveFailed) : (r.status === 403 ? t.forbidden : t.saveFailed);
                        return;
                    }
                    this.archiveCheck = r.data.data; this.message = t.saved;
                } catch (e) { this.revertArchive(input); this.error = t.network; } finally { this.busy = false; }
            },
            revertArchive(input) {
                if (!input) return;
                if (input.type === 'checkbox') input.checked = this.archiveCheck.enabled;
                else if (input.id === 'archive-check-time') input.value = this.archiveCheck.time;
                else if (input.id === 'archive-check-limit') input.value = this.archiveCheck.limit.setting === 'auto' ? 'auto' : 'fixed';
                else input.value = this.archiveCheck.limit.setting === 'auto' ? '' : String(this.archiveCheck.limit.setting);
            },
            saveArchiveTime(input) {
                if (input.value === '') { this.revertArchive(input); return; }
                this.saveArchiveCheck({time: input.value.slice(0, 5)}, input);
            },
            saveArchiveMode(select) {
                const fixed = Math.min(Math.max(this.archiveCheck.limit.automatic_gb, 1), @js(\App\System\ArchiveCheckSettings::MAX_GB));
                this.saveArchiveCheck({limit_gb: select.value === 'auto' ? 'auto' : fixed}, select);
            },
            saveArchiveLimit(input) {
                const value = input.value.trim();
                this.saveArchiveCheck({limit_gb: /^[0-9]+$/.test(value) ? Number(value) : value}, input);
            },
            async saveBatchLimit(input) {
                const value = input.value.trim();
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('PUT', '/admin/document-batches/settings', {limit: /^[0-9]+$/.test(value) ? Number(value) : value});
                    if (!r.ok) {
                        input.value = String(this.documentBatches.limit);
                        this.error = r.status === 422 ? (Object.values((r.data && r.data.errors) || {}).flat()[0] || t.saveFailed) : (r.status === 403 ? t.forbidden : t.saveFailed);
                        return;
                    }
                    this.documentBatches = r.data.data; this.message = t.saved;
                } catch (e) { input.value = String(this.documentBatches.limit); this.error = t.network; } finally { this.busy = false; }
            },
            archiveNextText() {
                const settings = this.archiveCheck;
                if (!settings || !settings.enabled || !settings.next_run_at) return t.archiveCheck.disabled;
                const options = {year: 'numeric', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit'};
                let time;
                try { time = new Date(settings.next_run_at).toLocaleString(document.documentElement.lang, {...options, timeZone: settings.timezone}); } catch (e) { time = new Date(settings.next_run_at).toLocaleString(document.documentElement.lang, options); }
                return t.archiveCheck.next_run.replace(':time', time).replace(':zone', settings.timezone);
            },
            async saveService(key, value) {
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('PUT', '/admin/services/' + key, {enabled: value});
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.services = r.data.data; this.message = t.saved;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({settingsPage});
</script>
@endpush
