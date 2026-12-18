@extends('layouts.app')
@section('title', __('dms.reports.title'))
@section('active', 'reports')
@section('content')
<div x-data="reportsPage()" id="reports-page">
    <div class="toolbar">
        <h2>{{ __('dms.reports.title') }}</h2>
        <div x-show="modules.length > 1" x-cloak>
            <label for="reports-module" class="visually-hidden">{{ __('dms.reports.module') }}</label>
            <select id="reports-module" x-model="module" @change="moduleChanged()">
                <template x-for="item in modules" :key="item.slug"><option :value="item.slug" x-text="item.name" :selected="item.slug === module"></option></template>
            </select>
        </div>
    </div>
    <p class="hint">{{ __('dms.reports.intro') }}</p>
    <p x-show="loading" x-cloak>{{ __('dms.common.loading') }}</p>

    <div class="soon" id="reports-empty" x-show="!loading && modules.length === 0" x-cloak>
        <span>{{ __('dms.reports.empty') }}</span> <a href="{{ route('modules.index') }}">{{ __('dms.reports.empty_link') }}</a>
    </div>

    <template x-if="listError">
        <div class="error" id="reports-list-error"><span x-text="listError ? listError.message : ''"></span> <a x-show="listError && listError.unreachable" :href="servicesUrl" x-text="t.unreachableLink"></a></div>
    </template>

    <div class="report-tabs" id="reports-tabs" x-show="reports.length > 0" x-cloak role="group" :aria-label="t.title">
        <template x-for="item in reports" :key="item.key">
            <button type="button" :data-report="item.key" :class="{secondary: report !== item.key}" :aria-pressed="report === item.key ? 'true' : 'false'" @click="choose(item.key)">
                <span x-text="t.catalog[item.key].title"></span>
                <span class="badge off" x-show="!item.configured" x-text="t.notConfiguredBadge"></span>
            </button>
        </template>
    </div>

    <template x-if="reportListed()">
        <section class="report" :data-report="report">
            <h3 x-text="catalog().title"></h3>
            <p class="hint" x-text="catalog().description"></p>
            <p class="report-header" id="report-header" x-show="report === 'overdue_invoices' && result()" x-text="report === 'overdue_invoices' && result() ? header() : ''"></p>

            <form class="filters" id="report-params" @submit.prevent="turnTo(1)">
                <div x-show="report === 'overdue_invoices'">
                    <label for="report-group">{{ __('dms.reports.params.group') }}</label>
                    <select id="report-group" x-model="params.group" @change="turnTo(1)">
                        <template x-for="(label, key) in t.groups" :key="key"><option :value="key" x-text="label" :selected="params.group === key"></option></template>
                    </select>
                </div>
                <div x-show="report !== 'overdue_invoices'">
                    <label for="report-from">{{ __('dms.reports.params.from') }}</label>
                    <input type="date" id="report-from" x-model="params.from">
                </div>
                <div x-show="report !== 'overdue_invoices'">
                    <label for="report-to">{{ __('dms.reports.params.to') }}</label>
                    <input type="date" id="report-to" x-model="params.to">
                </div>
                <div x-show="report === 'documents_created'">
                    <label for="report-bucket">{{ __('dms.reports.params.bucket') }}</label>
                    <select id="report-bucket" x-model="params.bucket">
                        <option value="">{{ __('dms.reports.params.default_bucket') }}</option>
                        <template x-for="bucket in buckets()" :key="bucket"><option :value="bucket" x-text="t.buckets[bucket]" :selected="params.bucket === bucket"></option></template>
                    </select>
                </div>
                <div x-show="report !== 'overdue_invoices'">
                    <label for="report-department">{{ __('dms.reports.params.department') }}</label>
                    <select id="report-department" x-model="params.department_id">
                        <option value="">{{ __('dms.reports.params.all_departments') }}</option>
                        <template x-for="department in departments" :key="department.id"><option :value="department.id" x-text="department.name" :selected="$dms.same(department.id, params.department_id)"></option></template>
                    </select>
                </div>
                <div class="filter-actions" x-show="report !== 'overdue_invoices'">
                    <button type="submit" id="report-show" :disabled="busy">{{ __('dms.reports.show') }}</button>
                </div>
            </form>
            <template x-for="(messages, field) in fieldErrors" :key="field"><div class="field-error" x-text="messages[0]"></div></template>

            <template x-if="error">
                <div class="error" id="report-error" :data-error="error ? error.code : null"><span x-text="error ? error.message : ''"></span> <a x-show="error && error.unreachable" :href="servicesUrl" x-text="t.unreachableLink"></a></div>
            </template>
            <template x-if="stateError()">
                <div class="error" id="report-state-error" :data-error="(stateError() || {}).code">
                    <span x-text="(stateError() || {}).message"></span>
                    <a x-show="(stateError() || {}).code === 'not_configured'" :href="settingsUrl()" x-text="t.notConfiguredLink"></a>
                    <button type="button" class="small secondary" id="report-error-refresh" x-show="['failed', 'core_unreachable'].includes((stateError() || {}).code)" :disabled="busy" @click="loadReport(true)"><x-icon name="refresh" /> {{ __('dms.reports.refresh') }}</button>
                </div>
            </template>
            <div class="soon" id="report-computing" x-show="view && view.state === 'computing'" x-cloak>
                <span x-show="!stillComputing" x-text="view && view.result ? t.computingLast : t.computing"></span>
                <span x-show="stillComputing">{{ __('dms.reports.still_computing') }}</span>
                <button type="button" class="small" id="report-try-again" x-show="stillComputing" @click="loadReport(false, false, true)">{{ __('dms.reports.try_again') }}</button>
            </div>
            <div class="csv-error error" id="report-csv-error" x-show="csvError" x-text="csvError" x-cloak></div>
            <div id="report-csv-notice" :class="csvNotice === 'refreshed' ? 'success' : 'soon'" :data-notice="csvNotice" x-show="csvNotice" x-text="csvNotice === 'refreshed' ? t.csvRefreshed : (csvNotice === 'waiting' ? t.csvWaiting : '')" x-cloak></div>

            <template x-if="result()">
                <div>
                    <div class="report-updated">
                        <span id="report-updated" x-text="updated()"></span> ·
                        <button type="button" class="small secondary" id="report-refresh" :disabled="busy" @click="loadReport(true)"><x-icon name="refresh" /> {{ __('dms.reports.refresh') }}</button>
                        <button type="button" class="small secondary" id="report-csv" :disabled="busy || !view || view.state !== 'ready'" @click="downloadCsv()"><x-icon name="file_download" /> {{ __('dms.reports.download_csv') }}</button>
                    </div>
                    <p class="hint" id="report-csv-truncated" x-show="truncated()" x-text="truncated() ? t.csvTruncated.replace(':count', number(total())).replace(':max', number(view.csv_max_rows)) : ''"></p>

                    <div class="cards report-tiles" id="report-tiles">
                        <template x-for="tile in tiles()" :key="tile.key">
                            <div class="card" :data-tile="tile.key">
                                <span class="card-head"><span class="label" x-text="tile.label"></span></span>
                                <span class="value" x-text="tile.value"></span>
                                <template x-for="(line, index) in tile.lines" :key="index"><span class="sum" x-text="line"></span></template>
                            </div>
                        </template>
                    </div>

                    <p x-show="rows().length === 0">{{ __('dms.reports.rows_empty') }}</p>
                    <table id="report-table" x-show="rows().length > 0">
                        <thead>
                            <tr x-show="report === 'overdue_invoices'"><th>{{ __('dms.reports.columns.document') }}</th><th>{{ __('dms.reports.columns.department') }}</th><th>{{ __('dms.reports.columns.status') }}</th><th>{{ __('dms.reports.columns.due_date') }}</th><th class="num">{{ __('dms.reports.columns.days_overdue') }}</th><th class="num">{{ __('dms.reports.columns.amount') }}</th></tr>
                            <tr x-show="report === 'documents_created'"><th>{{ __('dms.reports.columns.period') }}</th><th>{{ __('dms.reports.columns.type') }}</th><th class="num">{{ __('dms.reports.columns.count') }}</th></tr>
                            <tr x-show="report === 'approvals_by_person'"><th>{{ __('dms.reports.columns.approver') }}</th><th class="num">{{ __('dms.reports.columns.approved') }}</th><th class="num">{{ __('dms.reports.columns.rejected') }}</th><th class="num">{{ __('dms.reports.columns.total') }}</th><th class="num">{{ __('dms.reports.columns.avg') }}</th><th class="num">{{ __('dms.reports.columns.max') }}</th></tr>
                        </thead>
                        <tbody>
                            <template x-for="(row, index) in rows()" :key="index">
                                <tr :data-row="row.document_id || row.user_id || index">
                                    <template x-if="report === 'overdue_invoices'">
                                        <td>
                                            <template x-if="documentOf(row)"><a :href="documentUrl(row.document_id)" x-text="(documentOf(row) || {}).name"></a></template>
                                            <span class="hint" x-show="!documentOf(row)" x-text="t.notAvailable"></span>
                                        </td>
                                    </template>
                                    <template x-if="report === 'overdue_invoices'"><td><x-department-chip name="departmentName(row.department_id)" /></td></template>
                                    <template x-if="report === 'overdue_invoices'">
                                        <td>
                                            <x-status-chip status="row.status" label="t.statuses[row.status] || row.status" />
                                            <div class="hint" data-waiting x-show="waiting(row)" x-text="waiting(row)"></div>
                                        </td>
                                    </template>
                                    <template x-if="report === 'overdue_invoices'"><td class="date" x-text="date(row.date)"></td></template>
                                    <template x-if="report === 'overdue_invoices'"><td class="num" x-text="number(row.days_overdue)"></td></template>
                                    <template x-if="report === 'overdue_invoices'"><td class="num" x-text="row.value ? money(row.value.value, row.value.currency) : '–'"></td></template>
                                    <template x-if="report === 'documents_created'"><td x-text="period(row.period)"></td></template>
                                    <template x-if="report === 'documents_created'"><td><x-type-chip type="typeOf(row.document_type_id)" /></td></template>
                                    <template x-if="report === 'documents_created'"><td class="num" x-text="number(row.count)"></td></template>
                                    <template x-if="report === 'approvals_by_person'">
                                        <td><span x-text="userName(row.user_id)"></span> <span class="badge off" x-show="userInactive(row.user_id)" x-text="t.deactivated"></span></td>
                                    </template>
                                    <template x-if="report === 'approvals_by_person'"><td class="num" x-text="number(row.approved)"></td></template>
                                    <template x-if="report === 'approvals_by_person'"><td class="num" x-text="number(row.rejected)"></td></template>
                                    <template x-if="report === 'approvals_by_person'"><td class="num" x-text="number(row.total)"></td></template>
                                    <template x-if="report === 'approvals_by_person'"><td class="num" x-text="duration(row.avg_seconds)"></td></template>
                                    <template x-if="report === 'approvals_by_person'"><td class="num" x-text="duration(row.max_seconds)"></td></template>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p class="hint" id="report-note" x-show="report === 'approvals_by_person'" x-text="t.catalog.approvals_by_person.note"></p>
                    <div class="pager" x-show="pages() > 1">
                        <button type="button" class="small secondary" :disabled="busy || page <= 1" @click="turnTo(page - 1)">{{ __('dms.reports.previous') }}</button>
                        <span x-text="t.page.replace(':page', number(page)).replace(':pages', number(pages())).replace(':count', number(total()))"></span>
                        <button type="button" class="small secondary" :disabled="busy || page >= pages()" @click="turnTo(page + 1)">{{ __('dms.reports.next') }}</button>
                    </div>
                </div>
            </template>
        </section>
    </template>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function reportsPage() {
        const t = @js([
            'title' => __('dms.reports.title'), 'catalog' => __('dms.reports.catalog'), 'groups' => __('dms.reports.groups'), 'buckets' => __('dms.reports.buckets'), 'tiles' => __('dms.reports.tiles'),
            'statuses' => __('dms.documents.statuses'), 'computing' => __('dms.reports.computing'), 'computingLast' => __('dms.reports.computing_last'), 'updatedAt' => __('dms.reports.updated_at'), 'asOf' => __('dms.reports.as_of'),
            'csvTruncated' => __('dms.reports.csv_truncated'), 'csvWaiting' => __('dms.reports.csv_waiting'), 'csvRefreshed' => __('dms.reports.csv_refreshed'), 'page' => __('dms.reports.page'), 'notAvailable' => __('dms.reports.not_available'), 'unknownUser' => __('dms.reports.unknown_user'), 'deactivated' => __('dms.reports.deactivated'),
            'notConfiguredBadge' => __('dms.reports.not_configured_badge'), 'withoutCurrency' => __('dms.reports.without_currency'), 'withoutAmount' => __('dms.reports.without_amount'), 'weekOf' => __('dms.reports.week_of'),
            'level' => __('dms.reports.level'), 'waitingFor' => __('dms.reports.waiting_for'), 'since' => __('dms.reports.since'), 'rejectedBy' => __('dms.reports.rejected_by'), 'durations' => __('dms.reports.durations'),
            'notConfiguredLink' => __('dms.reports.errors.not_configured_link'), 'unreachableLink' => __('dms.reports.errors.unreachable_link'), 'deletedRecord' => __('dms.audit.deleted_record'),
            'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'),
        ]);
        const limits = @js(\App\Reports\TimeBuckets::LIMITS);
        const tileKeys = @js(\App\Reports\ReportCatalog::OVERDUE_TILES);
        const reportsUrl = @js(route('reports.index'));
        const query = new URLSearchParams(window.location.search);
        const lang = document.documentElement.lang;
        return {
            t, modules: [], module: query.get('module') || '', reports: [], listError: null, loading: true, departments: [],
            report: Object.keys(t.catalog).includes(query.get('report')) ? query.get('report') : '', page: Math.max(1, Number(query.get('page')) || 1),
            params: {group: query.get('group') || 'all', from: query.get('from') || '', to: query.get('to') || '', bucket: query.get('bucket') || '', department_id: query.get('department_id') || ''},
            view: null, error: null, fieldErrors: {}, busy: false, stillComputing: false, pollStarted: 0, timer: null, csvError: '', csvNotice: '',
            servicesUrl: @js(route('settings.index')) + '#setting-services',
            async init() {
                try {
                    const r = await dms.request('GET', '/departments');
                    if (r.ok) this.departments = r.data.data;
                } catch (e) { this.departments = []; }
                await this.loadList();
            },
            moduleChanged() { this.report = ''; this.view = null; this.loadList(); },
            reportListed() { return this.report && this.reports.some((item) => item.key === this.report); },
            turnTo(page) { this.page = page; this.loadReport(); },
            async loadList() {
                this.loading = true; this.listError = null;
                try {
                    const r = await dms.request('GET', '/admin/reports' + (this.module ? '?module=' + encodeURIComponent(this.module) : ''));
                    if (!r.ok) { this.listError = {message: t.loadFailed, unreachable: false}; return; }
                    const data = r.data.data;
                    this.modules = data.modules; this.module = data.module || ''; this.reports = data.reports; this.listError = data.error;
                    if (!this.reports.some((item) => item.key === this.report)) { this.report = this.reports.length ? this.reports[0].key : ''; this.page = 1; }
                    if (this.report) await this.loadReport();
                } catch (e) { this.listError = {message: t.network, unreachable: false}; } finally { this.loading = false; }
            },
            choose(key) {
                if (this.report === key) return;
                this.report = key; this.page = 1; this.view = null; this.error = null; this.fieldErrors = {};
                this.loadReport();
            },
            apiParams() {
                const keys = {overdue_invoices: ['group'], documents_created: ['from', 'to', 'bucket', 'department_id'], approvals_by_person: ['from', 'to', 'department_id']}[this.report] || [];
                const params = {};
                for (const key of keys) if (this.params[key]) params[key] = this.params[key];
                return params;
            },
            remember() {
                const search = new URLSearchParams({module: this.module, report: this.report, ...this.apiParams()});
                if (this.page > 1) search.set('page', String(this.page));
                window.history.replaceState(null, '', reportsUrl + '?' + search.toString());
            },
            path() { return '/admin/reports/' + encodeURIComponent(this.module) + '/' + encodeURIComponent(this.report); },
            async loadReport(refresh = false, polling = false, keepNotice = false) {
                clearTimeout(this.timer);
                if (!this.report || !this.module) return false;
                if (!polling) { this.pollStarted = Date.now(); this.stillComputing = false; this.csvError = ''; if (!keepNotice) this.csvNotice = ''; }
                this.busy = true; this.error = null; this.fieldErrors = {};
                this.remember();
                const report = this.report;
                try {
                    const search = new URLSearchParams({...this.apiParams(), page: String(this.page)});
                    const r = refresh ? await dms.request('POST', this.path() + '/refresh', {...this.apiParams(), page: this.page}) : await dms.request('GET', this.path() + '?' + search.toString());
                    if (report !== this.report) return false;
                    if (r.status === 422) { this.fieldErrors = (r.data && r.data.errors) || {}; this.csvNotice = ''; return false; }
                    if (!r.ok) { this.error = (r.data && r.data.error) || {code: 'failed', message: t.loadFailed, unreachable: false}; this.view = null; this.csvNotice = ''; return false; }
                    this.view = r.data.data;
                    if (this.csvNotice === 'waiting') this.csvNotice = {ready: 'refreshed', computing: 'waiting'}[this.view.state] || '';
                    if (this.view.state === 'computing') {
                        if (Date.now() - this.pollStarted < 60000) this.timer = setTimeout(() => this.loadReport(false, true), 3000);
                        else this.stillComputing = true;
                    }
                    return true;
                } catch (e) { this.error = {code: 'network', message: t.network, unreachable: false}; this.csvNotice = ''; return false; } finally { this.busy = false; }
            },
            async downloadCsv() {
                this.csvError = ''; this.csvNotice = '';
                const report = this.report;
                const search = new URLSearchParams({...this.apiParams(), computed_at: this.view.computed_at});
                try {
                    const r = await fetch(dms.api + this.path() + '/csv?' + search.toString(), {headers: dms.headers()});
                    if (!r.ok) {
                        let data = null;
                        try { data = await r.json(); } catch (e) { data = null; }
                        if (report !== this.report) return;
                        if (data && data.error && ['not_ready', 'changed'].includes(data.error.code)) {
                            if (await this.loadReport()) this.csvNotice = {ready: 'refreshed', computing: 'waiting'}[this.view.state] || '';
                            return;
                        }
                        this.csvError = data && data.error ? data.error.message : t.loadFailed;
                        return;
                    }
                    const blob = await r.blob();
                    const match = /filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '');
                    const link = document.createElement('a');
                    link.href = URL.createObjectURL(blob);
                    link.download = match ? match[1] : this.report + '.csv';
                    document.body.appendChild(link);
                    link.click();
                    link.remove();
                    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
                } catch (e) { this.csvError = t.network; }
            },
            settingsUrl() { return @js(route('modules.index')) + '?settings=' + encodeURIComponent(this.module); },
            documentUrl(id) { return @js(url('/documents')) + '/' + id; },
            buckets() {
                if (!this.params.from || !this.params.to || this.params.from > this.params.to) return ['month', 'week', 'day'];
                const from = new Date(this.params.from + 'T00:00:00Z'), to = new Date(this.params.to + 'T00:00:00Z');
                const days = Math.round((to - from) / 86400000) + 1;
                const weekday = (from.getUTCDay() + 6) % 7;
                const weeks = Math.floor((days - 1 + weekday) / 7) + 1;
                const months = (to.getUTCFullYear() - from.getUTCFullYear()) * 12 + to.getUTCMonth() - from.getUTCMonth() + 1;
                return ['month', 'week', 'day'].filter((bucket) => ({day: days, week: weeks, month: months})[bucket] <= limits[bucket]);
            },
            result() { return this.view && this.view.report === this.report && this.view.result ? this.view.result : null; },
            rows() { const result = this.result(); return result && Array.isArray(result.rows) ? result.rows : []; },
            total() { const result = this.result(); return result ? result.total_rows : 0; },
            truncated() { return !!this.result() && this.total() > this.view.csv_max_rows; },
            stateError() { return this.view && this.view.state === 'error' && this.view.error ? this.view.error : null; },
            catalog() { return t.catalog[this.report] || {}; },
            pages() { return this.result() ? Math.max(1, Math.min(Math.ceil(this.total() / this.view.page_size), Math.ceil(this.view.csv_max_rows / this.view.page_size))) : 1; },
            number(value) { return Number(value).toLocaleString(lang); },
            money(value, currency) {
                const amount = Number(value);
                if (currency) {
                    try { return new Intl.NumberFormat(lang, {style: 'currency', currency, maximumFractionDigits: 4}).format(amount); } catch (e) { return amount.toLocaleString(lang) + ' ' + currency; }
                }
                return amount.toLocaleString(lang, {minimumFractionDigits: 2, maximumFractionDigits: 4}) + ' (' + t.withoutCurrency + ')';
            },
            date(value) {
                if (!value) return '–';
                const [year, month, day] = String(value).slice(0, 10).split('-').map(Number);
                return new Date(year, month - 1, day).toLocaleDateString(lang);
            },
            period(value) {
                const result = this.result();
                const bucket = result && result.params ? result.params.bucket : 'day';
                const [year, month] = String(value).split('-').map(Number);
                if (bucket === 'month') return new Date(year, month - 1, 1).toLocaleDateString(lang, {month: 'long', year: 'numeric'});
                return bucket === 'week' ? t.weekOf.replace(':date', this.date(value)) : this.date(value);
            },
            duration(seconds) {
                if (seconds === null || seconds === undefined) return '–';
                const minutes = Math.round(Number(seconds) / 60);
                if (minutes < 60) return t.durations.minutes.replace(':count', minutes.toLocaleString(lang));
                const hours = Math.round(Number(seconds) / 360) / 10;
                if (hours < 48) return t.durations.hours.replace(':count', hours.toLocaleString(lang));
                return t.durations.days.replace(':count', (Math.round(Number(seconds) / 8640) / 10).toLocaleString(lang));
            },
            updated() {
                if (!this.view || !this.view.computed_at) return '';
                const text = t.updatedAt.replace(':time', new Date(this.view.computed_at).toLocaleString(lang));
                return this.view.as_of ? text + ' (' + t.asOf.replace(':date', this.date(this.view.as_of)) + ')' : text;
            },
            names(kind) { return (this.view && this.view.names && this.view.names[kind]) || {}; },
            documentOf(row) { return this.names('documents')[row.document_id] || null; },
            departmentName(id) { return this.names('departments')[id] || t.deletedRecord; },
            userName(id) { const user = this.names('users')[id]; return user ? user.name : t.unknownUser; },
            userInactive(id) { const user = this.names('users')[id]; return !!user && !user.active; },
            fieldName(key) { return this.names('fields')[key] || key; },
            typeOf(id) { return this.names('types')[id] || null; },
            header() {
                const result = this.result();
                if (!result || !result.config) return '';
                const config = result.config;
                const type = this.names('types')[config.document_type_id];
                return t.catalog.overdue_invoices.header.replace(':type', type ? type.name : t.deletedRecord).replace(':date_field', this.fieldName(config.date_field))
                    .replace(':value_field', config.value_field ? this.fieldName(config.value_field) : t.catalog.overdue_invoices.no_value_field);
            },
            waiting(row) {
                const approval = row.approval || {};
                if (row.status === 'in_approval' && approval.level_order) {
                    const level = t.level.replace(':level', approval.level_order).replace(':levels', approval.levels);
                    const who = (approval.approver_ids || []).map((id) => this.userName(id)).join(', ');
                    return level + ' · ' + t.waitingFor + ': ' + who + (approval.activated_at ? ' · ' + t.since.replace(':date', new Date(approval.activated_at).toLocaleDateString(lang)) : '');
                }
                if (row.status === 'rejected' && (approval.decided_by_id || approval.decided_at)) {
                    return t.rejectedBy.replace(':name', this.userName(approval.decided_by_id)).replace(':date', approval.decided_at ? new Date(approval.decided_at).toLocaleDateString(lang) : '–');
                }
                return '';
            },
            tiles() {
                const result = this.result();
                if (!result || !result.tiles) return [];
                if (this.report === 'overdue_invoices') {
                    return tileKeys.filter((key) => result.tiles[key]).map((key) => {
                        const tile = result.tiles[key];
                        const lines = tile.sums.map((sum) => this.money(sum.value, sum.currency));
                        if (tile.without_amount > 0) lines.push(t.withoutAmount.replace(':count', this.number(tile.without_amount)));
                        return {key, label: t.tiles[key].replace(':days', result.config.days_ahead), value: this.number(tile.count), lines};
                    });
                }
                if (this.report === 'documents_created') return [{key: 'total', label: t.tiles.total, value: this.number(result.tiles.total), lines: []}];
                return [
                    {key: 'decisions', label: t.tiles.decisions, value: this.number(result.tiles.decisions), lines: []},
                    {key: 'approved', label: t.tiles.approved, value: this.number(result.tiles.approved), lines: []},
                    {key: 'rejected', label: t.tiles.rejected_decisions, value: this.number(result.tiles.rejected), lines: []},
                    {key: 'avg_seconds', label: t.tiles.avg_seconds, value: this.duration(result.tiles.avg_seconds), lines: []},
                ];
            },
        };
    }

    dms.register({reportsPage});
</script>
@endpush
