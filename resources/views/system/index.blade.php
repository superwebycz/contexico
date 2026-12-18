@extends('layouts.app')
@section('title', __('dms.system.title'))
@section('active', 'system')
@section('content')
<div x-data="systemPage()">
    <div class="toolbar">
        <h2>{{ __('dms.system.title') }}</h2>
        <button type="button" id="system-refresh" :disabled="loading" @click="load()">{{ __('dms.system.refresh') }}</button>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" id="system-message" x-show="message" x-text="message" x-cloak></div>
    <p x-show="loading && !data">{{ __('dms.common.loading') }}</p>

    <template x-if="data">
        <div>
            <dl class="details" id="system-overview">
                <div class="details-row"><dt>{{ __('dms.system.version') }}</dt><dd id="system-version" x-text="data.version"></dd></div>
                <template x-for="(beat, name) in data.heartbeat" :key="name">
                    <div class="details-row" :data-heartbeat="name">
                        <dt x-text="t[name]"></dt>
                        <dd><span class="badge" :data-check-status="beat.status" x-text="t.statuses[beat.status]"></span> <span class="hint" x-text="t.lastRecord + ': ' + (beat.at ? formatDateTime(beat.at) : t.never)"></span></dd>
                    </div>
                </template>
                <div class="details-row"><dt>{{ __('dms.system.last_inbox_scan') }}</dt><dd x-text="data.last_inbox_scan ? formatDateTime(data.last_inbox_scan) : t.never"></dd></div>
                <div class="details-row" id="system-last-mail" x-show="data.mail && (data.mail.enabled > 0 || data.mail.last_run_at)" x-cloak><dt>{{ __('dms.system.last_mail_fetch') }}</dt><dd x-text="data.mail && data.mail.last_run_at ? formatDateTime(data.mail.last_run_at) : t.never"></dd></div>
                <div class="details-row"><dt>{{ __('dms.system.last_module_scan') }}</dt><dd x-text="data.last_module_scan ? formatDateTime(data.last_module_scan) : t.never"></dd></div>
            </dl>

            <h3>{{ __('dms.system.queues.title') }}</h3>
            <dl class="details" id="system-queues">
                <div class="details-row" data-queue="default"><dt>{{ __('dms.system.queues.default') }}</dt><dd x-text="queueText(data.queues.default, false)"></dd></div>
                <div class="details-row" data-queue="extraction">
                    <dt>{{ __('dms.system.queues.extraction') }}</dt>
                    <dd>
                        <span x-text="queueText(data.queues.extraction, true)"></span>
                        <div class="hint warning" id="system-queues-stuck" x-show="stuck()" x-text="stuck() ? stuck().message + ' ' + stuck().advice : ''"></div>
                    </dd>
                </div>
            </dl>

            <section id="system-archive" class="system-archive" x-data="archiveCheck()">
                <h3>{{ __('dms.system.archive.title') }} <span class="badge" id="archive-status" x-show="data.archive && data.archive.status" :data-check-status="data.archive && data.archive.status" x-text="data.archive && t.statuses[data.archive.status]" x-cloak></span></h3>
                <div class="error" id="archive-error" x-show="archiveError" x-text="archiveError" x-cloak></div>
                <div class="success" id="archive-message" x-show="archiveMessage" x-text="archiveMessage" x-cloak></div>
                <p x-show="!report && !archiveError">{{ __('dms.common.loading') }}</p>
                <template x-if="report">
                    <div>
                        <dl class="details" id="archive-overview">
                            <div class="details-row" id="archive-last"><dt>{{ __('dms.system.archive.last') }}</dt><dd x-text="lastText()"></dd></div>
                            <div class="details-row" id="archive-running" x-show="report.running" x-cloak><dt>{{ __('dms.system.archive.running') }}</dt><dd x-text="progressText()"></dd></div>
                            <div class="details-row" id="archive-next">
                                <dt>{{ __('dms.system.archive.next_run') }}</dt>
                                <dd><span id="archive-next-text" x-text="nextText()"></span> <a class="archive-settings-link" href="{{ route('settings.index') }}#setting-archive-check"><x-icon name="settings" />{{ __('dms.system.archive.settings_link') }}</a></dd>
                            </div>
                        </dl>
                        <p class="hint warning" id="archive-unfinished" x-show="report.unfinished" x-cloak>{{ __('dms.system.archive.state_unfinished') }}</p>
                        <dl class="details" id="archive-summary">
                            <template x-for="row in rows()" :key="row.key">
                                <div class="details-row" :data-archive-row="row.key">
                                    <dt x-text="at.rows[row.key]"></dt>
                                    <dd><span class="badge" :data-check-status="row.status" x-text="t.statuses[row.status]"></span> <span class="archive-row-text" x-text="row.text"></span></dd>
                                </div>
                            </template>
                            <div class="details-row" data-archive-row="texts">
                                <dt>{{ __('dms.system.archive.rows.texts') }}</dt>
                                <dd><span class="badge" :data-check-status="textsStatus()" x-text="t.statuses[textsStatus()]"></span> <span class="archive-row-text" x-text="textsText()"></span> <a id="archive-texts-link" href="{{ route('indexing.index') }}">{{ __('dms.system.archive.texts_link') }}</a></dd>
                            </div>
                        </dl>
                        <template x-if="report.last">
                            <div>
                                <h4>{{ __('dms.system.archive.findings_title') }}</h4>
                                <p id="archive-findings-none" x-show="report.findings.meta.total === 0">{{ __('dms.system.archive.findings_none') }}</p>
                                <p class="hint" id="archive-findings-cap" x-show="report.last.findings_stored < report.last.findings_total" x-text="at.findingsCap.replace(':stored', report.last.findings_stored).replace(':total', report.last.findings_total)" x-cloak></p>
                                <table id="archive-findings" x-show="report.findings.data.length > 0">
                                    <thead><tr><th>{{ __('dms.system.archive.columns.kind') }}</th><th>{{ __('dms.system.archive.columns.severity') }}</th><th>{{ __('dms.system.archive.columns.subject') }}</th><th>{{ __('dms.system.archive.columns.sizes') }}</th></tr></thead>
                                    <tbody>
                                        <template x-for="finding in report.findings.data" :key="finding.id">
                                            <tr :data-finding="finding.kind" :data-check-status="finding.severity">
                                                <td x-text="at.kinds[finding.kind] || finding.kind"></td>
                                                <td><span class="badge" :data-check-status="finding.severity" x-text="at.severities[finding.severity] || finding.severity"></span></td>
                                                <td>
                                                    <a class="archive-finding-link" x-show="subjectUrl(finding)" :href="subjectUrl(finding) || '#'" x-text="subjectText(finding)"></a>
                                                    <span x-show="!subjectUrl(finding)" x-text="subjectText(finding)"></span>
                                                </td>
                                                <td x-text="sizesText(finding)"></td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                                <div class="pager" id="archive-pager" x-show="report.findings.meta.last_page > 1" x-cloak>
                                    <button type="button" class="small secondary" :disabled="archivePage <= 1" @click="turnArchive(archivePage - 1)">{{ __('dms.system.archive.previous') }}</button>
                                    <span x-text="at.page.replace(':page', report.findings.meta.current_page).replace(':pages', report.findings.meta.last_page)"></span>
                                    <button type="button" class="small secondary" :disabled="archivePage >= report.findings.meta.last_page" @click="turnArchive(archivePage + 1)">{{ __('dms.system.archive.next') }}</button>
                                </div>
                            </div>
                        </template>
                        <div class="row-actions">
                            <button type="button" id="archive-run" :disabled="archiveBusy || !!report.running" @click="runArchive()"><x-icon name="verified_user" />{{ __('dms.system.archive.run') }}</button>
                            <button type="button" id="archive-thumbnails" class="secondary" :disabled="archiveBusy || !!report.running" @click="queueThumbnails()"><x-icon name="image" />{{ __('dms.system.archive.thumbnails') }}</button>
                        </div>
                    </div>
                </template>
            </section>

            <h3>{{ __('dms.system.counts_title') }}</h3>
            <dl class="details" id="system-counts">
                <template x-for="(label, key) in t.counts" :key="key">
                    <div class="details-row" :data-count="key"><dt x-text="label"></dt><dd x-text="data.counts[key]"></dd></div>
                </template>
            </dl>

            <h3>{{ __('dms.system.modules.title') }}</h3>
            <p id="system-modules-none" x-show="data.modules.length === 0">{{ __('dms.system.modules.none') }}</p>
            <table id="system-modules" x-show="data.modules.length > 0">
                <thead><tr><th>{{ __('dms.system.modules.module') }}</th><th>{{ __('dms.system.modules.state') }}</th><th>{{ __('dms.system.modules.last_delivered') }}</th><th>{{ __('dms.system.modules.queue') }}</th><th>{{ __('dms.system.modules.last_usage') }}</th></tr></thead>
                <tbody>
                    <template x-for="module in data.modules" :key="module.slug">
                        <tr :data-module="module.slug" :data-check-status="module.status">
                            <td><span x-text="module.name"></span><div class="hint" x-show="module.host" x-text="module.host"></div></td>
                            <td><span class="badge" :data-check-status="module.status" x-text="t.statuses[module.status]"></span> <span x-text="module.message"></span><div class="hint" data-module-advice x-show="module.advice" x-text="module.advice"></div></td>
                            <td x-text="module.last_delivered_at ? formatDateTime(module.last_delivered_at) : t.never"></td>
                            <td x-text="module.pending + ' / ' + module.failed"></td>
                            <td x-text="module.reports_usage ? (module.last_usage_report_at ? formatDateTime(module.last_usage_report_at) : t.never) : '–'"></td>
                        </tr>
                    </template>
                </tbody>
            </table>

            <h3>{{ __('dms.system.checks_title') }}</h3>
            <table id="system-checks">
                <tbody>
                    <template x-for="(check, index) in data.checks" :key="index">
                        <tr :data-check="check.key" :data-check-status="check.status">
                            <td x-text="t.areas[check.area] || check.area"></td>
                            <td><span class="badge" :data-check-status="check.status" x-text="t.statuses[check.status]"></span></td>
                            <td><span x-text="check.message"></span><div class="hint" x-show="check.advice" x-text="check.advice"></div></td>
                        </tr>
                    </template>
                </tbody>
            </table>

            <h3>{{ __('dms.system.failed_title') }}</h3>
            <p id="system-failed-none" x-show="data.failed_jobs.length === 0">{{ __('dms.system.failed_none') }}</p>
            <table id="system-failed" x-show="data.failed_jobs.length > 0">
                <thead><tr><th>{{ __('dms.system.failed_job') }}</th><th>{{ __('dms.system.failed_at') }}</th><th>{{ __('dms.system.failed_error') }}</th></tr></thead>
                <tbody>
                    <template x-for="job in data.failed_jobs" :key="job.id">
                        <tr :data-failed-job="job.id"><td x-text="job.job"></td><td x-text="formatDateTime(job.failed_at)"></td><td><code x-text="job.error"></code></td></tr>
                    </template>
                </tbody>
            </table>
            <button type="button" id="system-retry" x-show="data.counts.failed_jobs > 0" :disabled="busy" @click="retry()">{{ __('dms.system.retry') }}</button>
        </div>
    </template>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function systemPage() {
        const t = @js([
            'statuses' => __('dms.system.statuses'), 'areas' => __('dms.system.areas'), 'counts' => __('dms.system.counts'),
            'scheduler' => __('dms.system.scheduler'), 'queue' => __('dms.system.queue'), 'lastRecord' => __('dms.system.last_record'), 'never' => __('dms.system.never'),
            'queues' => __('dms.system.queues'),
            'retryConfirm' => __('dms.system.retry_confirm', ['limit' => \App\System\SystemStatus::RETRY_LIMIT]), 'retried' => __('dms.system.retried'),
            'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        return {
            t, data: null, loading: true, busy: false, error: '', message: '',
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            formatStart(value) {
                const at = new Date(value);
                return at.toDateString() === new Date().toDateString() ? at.toLocaleTimeString(document.documentElement.lang, { hour: '2-digit', minute: '2-digit' }) : this.formatDateTime(value);
            },
            queueText(queue, attachments) {
                const parts = [t.queues.counts.replace(':waiting', queue.waiting).replace(':running', queue.running)];
                if (attachments) {
                    if (queue.oldest_wait_seconds !== null) parts.push(t.queues.oldest.replace(':minutes', Math.floor(queue.oldest_wait_seconds / 60)));
                    parts.push(queue.last_started_at ? t.queues.last_started.replace(':time', this.formatStart(queue.last_started_at)) : t.queues.never_started);
                }
                return parts.join(', ');
            },
            stuck() { return (this.data && this.data.checks.find((check) => check.key === 'queue_extraction' && check.status !== 'ok')) || null; },
            async init() { await this.load(); },
            async load() {
                this.loading = true; this.error = '';
                try {
                    const r = await dms.request('GET', '/admin/system-status');
                    if (r.ok) this.data = r.data.data; else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async retry() {
                if (!(await dms.confirm(t.retryConfirm, 'warning'))) return;
                this.busy = true; this.error = ''; this.message = '';
                try {
                    const r = await dms.request('POST', '/admin/system-status/retry-failed');
                    if (!r.ok) { this.error = (r.data && r.data.message) || t.saveFailed; return; }
                    this.message = t.retried.replace(':count', r.data.data.retried);
                    await this.load();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    function archiveCheck() {
        const at = @js([
            'title' => __('dms.system.archive.title'), 'never' => __('dms.system.archive.state_never'), 'lastText' => __('dms.system.archive.last_text'),
            'kindNames' => __('dms.system.archive.kind_names'), 'sources' => __('dms.system.archive.sources'), 'seconds' => __('dms.system.archive.duration_seconds'), 'minutes' => __('dms.system.archive.duration_minutes'),
            'nextRunAt' => __('dms.system.archive.next_run_at'), 'nightlyOff' => __('dms.system.archive.nightly_off'),
            'progressQueued' => __('dms.system.archive.progress_queued'), 'progressLight' => __('dms.system.archive.progress_light'), 'progressHash' => __('dms.system.archive.progress_hash'),
            'rows' => __('dms.system.archive.rows'), 'rowOk' => __('dms.system.archive.row_ok'), 'orphansText' => __('dms.system.archive.orphans_text'), 'orphansNone' => __('dms.system.archive.orphans_none'),
            'textsText' => __('dms.system.archive.texts_text'), 'findingsCap' => __('dms.system.archive.findings_cap'), 'kinds' => __('dms.system.archive.kinds'), 'severities' => __('dms.system.archive.severities'),
            'skipped' => __('dms.system.archive.skipped'), 'inboxItem' => __('dms.system.archive.inbox_item'), 'file' => __('dms.system.archive.file'), 'page' => __('dms.system.archive.page'),
            'runConfirm' => __('dms.system.archive.run_confirm'), 'runStarted' => __('dms.system.archive.run_started'), 'runFinished' => __('dms.system.archive.run_finished'), 'alreadyRunning' => __('dms.system.archive.already_running'),
            'thumbnailsConfirm' => __('dms.system.archive.thumbnails_confirm', ['limit' => (int) config('contexico.extraction.retry_failed_limit')]), 'thumbnailsQueued' => __('dms.system.archive.thumbnails_queued'),
            'thumbnailsMore' => __('dms.system.archive.thumbnails_more'), 'thumbnailsBusy' => __('dms.system.archive.thumbnails_busy'), 'thumbnailsOff' => __('dms.system.archive.thumbnails_off'),
            'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        const documentTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const itemTemplate = @js(route('inbox.show', ['itemId' => '__ID__']));
        const groups = {
            files: {kinds: ['storage_unavailable', 'file_missing', 'file_size', 'file_hash', 'file_unreadable'], skipped: ['content']},
            thumbnails: {kinds: ['thumbnail_lost', 'thumbnail_none', 'thumbnail_orphans'], skipped: ['thumbnails_off', 'thumbnails_unavailable']},
            orphans: {kinds: ['orphan_files'], skipped: []},
            originals: {kinds: ['inbox_original', 'inbox_archive_unavailable'], skipped: ['inbox_off']},
        };
        const order = ['ok', 'warning', 'error'];
        return {
            at, report: null, archivePage: 1, archiveBusy: false, archiveError: '', archiveMessage: '', archiveTimer: null, archiveScrolled: false,
            async init() { await this.loadArchive(); },
            destroy() { clearTimeout(this.archiveTimer); },
            turnArchive(page) { this.archivePage = page; this.loadArchive(); },
            async loadArchive() {
                clearTimeout(this.archiveTimer);
                const wasRunning = !!(this.report && this.report.running);
                try {
                    let r = await dms.request('GET', '/admin/archive-check?page=' + this.archivePage);
                    if (r.ok && this.archivePage > r.data.data.findings.meta.last_page) {
                        this.archivePage = r.data.data.findings.meta.last_page;
                        r = await dms.request('GET', '/admin/archive-check?page=' + this.archivePage);
                    }
                    if (!r.ok) {
                        this.archiveError = r.status === 403 ? at.forbidden : at.loadFailed;
                        if (r.status !== 403 && wasRunning) this.archiveTimer = setTimeout(() => this.loadArchive(), 4000);
                        return;
                    }
                    this.report = r.data.data;
                    if (this.archiveError === at.network || this.archiveError === at.loadFailed) this.archiveError = '';
                } catch (e) { this.archiveError = at.network; }
                if (this.report && this.report.running) this.archiveTimer = setTimeout(() => this.loadArchive(), 4000);
                else if (wasRunning) { this.archiveError = ''; this.archiveMessage = at.runFinished; this.load(); }
                if (!this.archiveScrolled && window.location.hash === '#system-archive') { this.archiveScrolled = true; this.$nextTick(() => this.$el.scrollIntoView()); }
            },
            async runArchive() {
                if (!(await dms.confirm(at.runConfirm, 'warning'))) return;
                this.archiveBusy = true; this.archiveError = ''; this.archiveMessage = '';
                try {
                    const r = await dms.request('POST', '/admin/archive-check/run');
                    if (r.status === 409) this.archiveError = (r.data && r.data.message) || at.alreadyRunning;
                    else if (!r.ok) { this.archiveError = r.status === 403 ? at.forbidden : at.saveFailed; return; }
                    else this.archiveMessage = at.runStarted;
                    this.archivePage = 1;
                    const run = r.data && r.data.data ? r.data.data.run : null;
                    if (this.report && run && ['queued', 'running'].includes(run.status)) this.report.running = run;
                    await this.loadArchive();
                } catch (e) { this.archiveError = at.network; } finally { this.archiveBusy = false; }
            },
            async queueThumbnails() {
                if (!(await dms.confirm(at.thumbnailsConfirm, 'warning'))) return;
                this.archiveBusy = true; this.archiveError = ''; this.archiveMessage = '';
                try {
                    const r = await dms.request('POST', '/admin/archive-check/thumbnails');
                    if (r.status === 409) { this.archiveError = r.data && r.data.code === 'thumbnails_off' ? at.thumbnailsOff : at.thumbnailsBusy; return; }
                    if (!r.ok) { this.archiveError = r.status === 403 ? at.forbidden : at.saveFailed; return; }
                    const result = r.data.data;
                    const queued = at.thumbnailsQueued.replace(':queued', result.queued).replace(':remaining', result.remaining);
                    this.archiveMessage = result.remaining > 0 ? queued + ' ' + at.thumbnailsMore : queued;
                } catch (e) { this.archiveError = at.network; } finally { this.archiveBusy = false; }
            },
            size(bytes) {
                const units = [[1024 ** 3, 'GB'], [1024 ** 2, 'MB'], [1024, 'kB']];
                for (const [unit, name] of units) {
                    if (bytes >= unit) return (bytes / unit).toLocaleString(document.documentElement.lang, {maximumFractionDigits: 1}) + ' ' + name;
                }
                return bytes + ' B';
            },
            duration(run) {
                if (!run.started_at || !run.finished_at) return '–';
                const seconds = Math.max(0, Math.round((new Date(run.finished_at) - new Date(run.started_at)) / 1000));
                return seconds < 120 ? at.seconds.replace(':count', seconds) : at.minutes.replace(':count', Math.round(seconds / 60));
            },
            lastText() {
                const last = this.report.last;
                if (!last) return at.never;
                return at.lastText.replace(':time', this.formatDateTime(last.finished_at)).replace(':kind', at.kindNames[last.kind] || last.kind).replace(':source', at.sources[last.source] || last.source)
                    .replace(':duration', this.duration(last)).replace(':files', last.files_done).replace(':size', this.size(last.bytes_done));
            },
            progressText() {
                const run = this.report.running;
                if (!run) return '';
                if (run.status === 'queued') return at.progressQueued;
                if (run.phase !== 'hash') return at.progressLight;
                return at.progressHash.replace(':files_total', run.files_total).replace(':files', run.files_done).replace(':size_total', this.size(run.bytes_total)).replace(':size', this.size(run.bytes_done));
            },
            zoned(iso, zone) {
                const options = {year: 'numeric', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit'};
                try { return new Date(iso).toLocaleString(document.documentElement.lang, {...options, timeZone: zone}); } catch (e) { return new Date(iso).toLocaleString(document.documentElement.lang, options); }
            },
            nextText() {
                const settings = this.report.settings;
                if (!settings.enabled || !settings.next_run_at) return at.nightlyOff;
                return at.nextRunAt.replace(':time', this.zoned(settings.next_run_at, settings.timezone)).replace(':zone', settings.timezone);
            },
            rows() {
                const last = this.report.last;
                if (!last) return [];
                return Object.entries(groups).map(([key, group]) => {
                    let status = 'ok';
                    const parts = [];
                    for (const kind of group.kinds) {
                        const severities = last.kinds[kind] || {};
                        const count = (severities.error || 0) + (severities.warning || 0) + (severities.info || 0);
                        if (count === 0) continue;
                        if (key === 'orphans') parts.push(at.orphansText.replace(':count', count).replace(':size', this.size(last.orphan_bytes)));
                        else parts.push((at.kinds[kind] || kind) + ': ' + count);
                        const worst = severities.error ? 'error' : (severities.warning ? 'warning' : 'ok');
                        if (order.indexOf(worst) > order.indexOf(status)) status = worst;
                    }
                    for (const skipped of group.skipped) if (last.skipped.includes(skipped)) parts.push(at.skipped[skipped] || skipped);
                    return {key, status, text: parts.length ? parts.join(', ') : (key === 'orphans' ? at.orphansNone : at.rowOk)};
                });
            },
            textsCounts() {
                const texts = this.report.texts;
                return {stuck: texts.attachments.stuck + texts.inbox_items.stuck, unprocessed: texts.attachments.unprocessed + texts.inbox_items.unprocessed};
            },
            textsStatus() { const counts = this.textsCounts(); return counts.stuck + counts.unprocessed > 0 ? 'warning' : 'ok'; },
            textsText() { const counts = this.textsCounts(); return at.textsText.replace(':stuck', counts.stuck).replace(':unprocessed', counts.unprocessed); },
            subjectUrl(finding) {
                if (finding.document_id) return documentTemplate.replace('__ID__', finding.document_id);
                if (finding.inbox_item_id) return itemTemplate.replace('__ID__', finding.inbox_item_id);
                return null;
            },
            subjectText(finding) {
                if (finding.name) return finding.name;
                if (finding.inbox_item_id) return at.inboxItem.replace(':id', finding.inbox_item_id);
                if (finding.file_id) return at.file.replace(':id', finding.file_id);
                return '–';
            },
            sizesText(finding) {
                if (finding.expected_size === null && finding.actual_size === null) return '–';
                return (finding.expected_size === null ? '–' : this.size(finding.expected_size)) + ' / ' + (finding.actual_size === null ? '–' : this.size(finding.actual_size));
            },
        };
    }

    dms.register({systemPage, archiveCheck});
</script>
@endpush
