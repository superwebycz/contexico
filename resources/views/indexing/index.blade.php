@extends('layouts.app')
@section('title', __('dms.indexing.title'))
@section('active', 'indexing')
@section('content')
<div x-data="indexingPage()">
    <div class="toolbar"><h2>{{ __('dms.indexing.title') }}</h2></div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>

    <template x-if="info">
        <div>
            <div class="indexing-warnings">
                <template x-for="warning in warnings" :key="warning"><div class="soon" x-text="warning"></div></template>
                <div class="success" x-show="warnings.length === 0">{{ __('dms.indexing.tools_ok') }}</div>
            </div>
            <p class="hint" id="indexing-office-note" x-show="officeNote" x-cloak><span x-text="officeNote"></span> <code>php artisan contexico:index-files --skipped</code></p>

            <h3>{{ __('dms.indexing.counts') }}</h3>
            <div class="cards counts">
                <template x-for="(count, status) in info.counts" :key="status">
                    <div class="card" :data-count="status"><div class="label" x-text="t.statuses[status]"></div><div class="value" x-text="count"></div></div>
                </template>
            </div>

            <section id="indexing-stuck">
                <div class="toolbar">
                    <h3>{{ __('dms.indexing.stuck.title') }}</h3>
                    <button type="button" id="indexing-requeue" :disabled="busy || stuckTotal === 0" @click="requeue()"><x-icon name="refresh" />{{ __('dms.indexing.stuck.requeue') }}</button>
                </div>
                <p id="indexing-stuck-counts" x-text="stuckText"></p>
                <p class="hint">{{ __('dms.indexing.stuck.hint') }}</p>
                <div class="success" id="indexing-stuck-message" x-show="stuckMessage" x-text="stuckMessage" x-cloak></div>
            </section>

            <div class="toolbar">
                <h3>{{ __('dms.indexing.failed') }}</h3>
                <button type="button" id="indexing-retry" :disabled="busy || info.retryable === 0" @click="retry()">{{ __('dms.indexing.retry') }}</button>
            </div>
            <p class="hint" id="indexing-retry-missing" x-show="info.counts.failed > info.retryable" x-cloak>{{ __('dms.indexing.retry_skips_missing') }}</p>
            <div class="success" x-show="message" x-text="message" x-cloak></div>
            <p x-show="info.failed.length === 0">{{ __('dms.indexing.no_failed') }}</p>
            <table x-show="info.failed.length > 0" x-cloak>
                <thead><tr><th>{{ __('dms.indexing.document') }}</th><th>{{ __('dms.indexing.file') }}</th><th>{{ __('dms.indexing.error') }}</th><th>{{ __('dms.indexing.attempts') }}</th></tr></thead>
                <tbody>
                    <template x-for="row in info.failed" :key="row.file_id">
                        <tr>
                            <td><a :href="showUrl(row.document_id)" x-text="row.document_name"></a></td>
                            <td x-text="row.file_name"></td>
                            <td><span x-text="t.errors[row.error_code] || row.error_code"></span> <a class="archive-check-link" x-show="row.error_code === 'file_missing'" :href="archiveUrl" x-cloak>{{ __('dms.indexing.archive_check') }}</a></td>
                            <td x-text="row.attempts"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </template>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function indexingPage() {
        const t = @js([
            'statuses' => __('dms.files.text_statuses'), 'errors' => __('dms.files.error_codes'), 'requeued' => __('dms.indexing.requeued'),
            'warningTool' => __('dms.indexing.warning_tool'), 'warningLanguage' => __('dms.indexing.warning_language'),
            'warningDisabled' => __('dms.indexing.warning_disabled'), 'warningOcrDisabled' => __('dms.indexing.warning_ocr_disabled'),
            'warningOfficeExtensions' => __('dms.indexing.warning_office_extensions'), 'warningOfficeStart' => __('dms.indexing.warning_office_start'), 'officeNote' => __('dms.indexing.office_note'),
            'stuckCounts' => __('dms.indexing.stuck.counts'), 'stuckConfirm' => __('dms.indexing.stuck.confirm', ['limit' => (int) config('contexico.extraction.retry_failed_limit')]),
            'stuckQueued' => __('dms.indexing.stuck.queued'), 'stuckRemaining' => __('dms.indexing.stuck.remaining'),
            'loadFailed' => __('dms.common.load_failed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'forbidden' => __('dms.common.forbidden'),
        ]);
        const showTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const archiveUrl = @js(route('system.index').'#system-archive');
        return {
            t, archiveUrl, info: null, loading: true, busy: false, error: '', message: '', stuckMessage: '',
            showUrl(id) { return showTemplate.replace('__ID__', id); },
            get warnings() {
                if (!this.info) return [];
                const warnings = [];
                if (!this.info.extraction_enabled) warnings.push(t.warningDisabled);
                if (!this.info.ocr_enabled) warnings.push(t.warningOcrDisabled);
                for (const [tool, available] of Object.entries(this.info.tools)) { if (!available) warnings.push(t.warningTool.replace(':tool', tool)); }
                if (this.info.tools.tesseract && this.info.ocr_languages.missing.length > 0) warnings.push(t.warningLanguage.replace(':languages', this.info.ocr_languages.missing.join(', ')));
                if (!this.info.office.available) warnings.push(this.info.office.problem === 'extensions' ? t.warningOfficeExtensions : t.warningOfficeStart);
                return warnings;
            },
            get officeNote() {
                const skipped = this.info ? this.info.office.skipped : null;
                if (!skipped || skipped.attachments + skipped.inbox_items === 0) return '';
                return t.officeNote.replace(':attachments', skipped.attachments).replace(':items', skipped.inbox_items);
            },
            stuckOf(kind) { const counts = this.info && this.info.stuck ? this.info.stuck[kind] : null; return counts ? counts.stuck + counts.unprocessed : 0; },
            get stuckTotal() { return this.stuckOf('attachments') + this.stuckOf('inbox_items'); },
            get stuckText() { return t.stuckCounts.replace(':attachments', this.stuckOf('attachments')).replace(':items', this.stuckOf('inbox_items')); },
            async init() { await this.load(); },
            async load() {
                try {
                    const r = await dms.request('GET', '/admin/indexing');
                    if (r.ok) this.info = r.data.data; else this.error = r.status === 403 ? t.forbidden : t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
            async retry() {
                this.busy = true; this.message = ''; this.stuckMessage = ''; this.error = '';
                try {
                    const r = await dms.request('POST', '/admin/indexing/retry-failed');
                    if (r.ok) { this.message = t.requeued.replace(':count', r.data.data.requeued); await this.load(); } else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            async requeue() {
                if (!(await dms.confirm(t.stuckConfirm, 'warning'))) return;
                this.busy = true; this.message = ''; this.stuckMessage = ''; this.error = '';
                try {
                    const r = await dms.request('POST', '/admin/indexing/requeue-stuck');
                    if (!r.ok) { this.error = r.status === 403 ? t.forbidden : t.saveFailed; return; }
                    const result = r.data.data;
                    const queued = t.stuckQueued.replace(':attachments', result.queued.attachments).replace(':items', result.queued.inbox_items);
                    this.stuckMessage = result.remaining > 0 ? queued + ' ' + t.stuckRemaining.replace(':remaining', result.remaining) : queued;
                    await this.load();
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({indexingPage});
</script>
@endpush
