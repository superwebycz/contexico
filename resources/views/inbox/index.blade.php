@extends('layouts.app')
@section('title', __('dms.inbox.title'))
@section('active', 'inbox')
@section('content')
<div x-data="inboxList()">
    <div class="toolbar">
        <h2>{{ __('dms.inbox.title') }}</h2>
        <span class="row-actions">
            <label for="inbox-status" class="inline-label">{{ __('dms.inbox.status') }}</label>
            <select id="inbox-status" x-model="status" @change="turnTo(1)">
                <template x-for="(label, value) in t.statuses" :key="value"><option :value="value" x-text="label" :selected="value === status"></option></template>
            </select>
        </span>
    </div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" id="inbox-submitted" x-show="submitted" x-cloak>
        <span x-text="t.submittedOk.replace(':id', submitted)"></span>
        <a :href="documentUrl(submitted)">{{ __('dms.inbox.open_document') }}</a> ·
        <a href="{{ route('approvals.index') }}">{{ __('dms.nav.approvals') }}</a>
    </div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    <div class="empty-state" id="inbox-empty" x-show="!loading && items.length === 0" x-cloak>
        <x-icon name="inbox" class="empty-icon" />
        <p class="empty-title">{{ __('dms.inbox.empty') }}</p>
        <p class="hint">{{ __('dms.inbox.empty_hint') }}</p>
    </div>
    <table x-show="items.length > 0" x-cloak id="inbox-table">
        <thead><tr><th>{{ __('dms.inbox.file_name') }}</th><th>{{ __('dms.inbox.size') }}</th><th>{{ __('dms.inbox.type') }}</th><th>{{ __('dms.inbox.received') }}</th><th>{{ __('dms.inbox.assigned') }}</th><th>{{ __('dms.inbox.status') }}</th></tr></thead>
        <tbody>
            <template x-for="item in items" :key="item.id">
                <tr :data-item="item.id">
                    <td>
                        <div class="inbox-name">
                            <span class="file-thumb" aria-hidden="true">
                                <template x-if="item.has_thumbnail && !failed[item.id]"><img :src="thumbnailUrl(item.id)" alt="" loading="lazy" width="32" height="45" x-on:error="failed[item.id] = true"></template>
                                <template x-if="!item.has_thumbnail || failed[item.id]"><svg class="icon" focusable="false"><use :href="$dms.icon($dms.fileIcon(item.mime_type))"></use></svg></template>
                            </span>
                            <div class="inbox-name-text">
                                <a :href="showUrl(item.id)" x-text="item.original_name"></a>
                                <span class="badge duplicate" x-show="item.duplicate_of_item_id" x-cloak>{{ __('dms.inbox.duplicate') }}</span>
                                <span class="chip suggestion-chip" x-show="item.suggestion && item.suggestion.document_type" :data-accent="item.suggestion && item.suggestion.document_type ? item.suggestion.document_type.color : null" :title="origin(item)" x-cloak><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon(item.suggestion && item.suggestion.module_name ? 'extension' : 'call_split')"></use></svg><span x-text="item.suggestion && item.suggestion.document_type ? t.suggestedType.replace(':type', item.suggestion.document_type.name) : ''"></span></span>
                                <span class="chip source-chip" data-source-label x-show="item.source && item.source.kind === 'mail'" :title="sourceTitle(item)" x-cloak><svg class="icon" aria-hidden="true" focusable="false"><use :href="$dms.icon('mail')"></use></svg><span x-text="sourceLabel(item)"></span></span>
                                <div class="hint" x-show="item.text_status" x-text="t.textStatuses[item.text_status] || ''" x-cloak></div>
                            </div>
                        </div>
                    </td>
                    <td x-text="item.size === null ? '–' : formatSize(item.size)"></td>
                    <td class="cell-wrap" x-text="item.mime_type || '–'"></td>
                    <td x-text="formatDateTime(item.imported_at || item.created_at)"></td>
                    <td x-text="item.assigned_to ? item.assigned_to.name : t.unassigned"></td>
                    <td>
                        <span class="badge" :data-status="item.status" x-text="t.statuses[item.status]"></span>
                        <span class="hint" x-show="item.error_code" x-text="t.errors[item.error_code]" x-cloak></span>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>
    <div class="pager" x-show="meta && meta.last_page > 1" x-cloak>
        <button type="button" class="small secondary" :disabled="page <= 1" @click="turnTo(page - 1)">{{ __('dms.documents.previous') }}</button>
        <span x-text="meta && t.pageOf.replace(':page', meta.current_page).replace(':last', meta.last_page).replace(':total', meta.total)"></span>
        <button type="button" class="small secondary" :disabled="!meta || page >= meta.last_page" @click="turnTo(page + 1)">{{ __('dms.documents.next') }}</button>
    </div>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function inboxList() {
        const t = @js([
            'statuses' => __('dms.inbox.statuses'), 'errors' => __('dms.inbox.errors'), 'unassigned' => __('dms.inbox.unassigned'),
            'suggestedType' => __('dms.classification.suggestion.type_badge'), 'textStatuses' => __('dms.classification.text_statuses'),
            'pageOf' => __('dms.documents.page_of'), 'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'),
            'submittedOk' => __('dms.inbox.submitted_ok'),
            'byRule' => __('dms.classification.suggestion.by_rule'), 'byModule' => __('dms.classification.suggestion.by_module'),
            'source' => __('dms.inbox.source'),
        ]);
        const showTemplate = @js(route('inbox.show', ['itemId' => '__ID__']));
        const documentTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const submitted = new URLSearchParams(window.location.search).get('submitted');
        return {
            t, items: [], failed: {}, meta: null, page: 1, status: 'new', loading: true, error: '', submitted: /^\d+$/.test(submitted || '') ? submitted : '',
            showUrl(id) { return showTemplate.replace('__ID__', id); },
            thumbnailUrl(id) { return dms.api + '/inbox/' + id + '/thumbnail'; },
            origin(item) {
                const s = item.suggestion;
                if (!s) return null;
                return s.module_name ? t.byModule.replace(':name', s.module_name) : t.byRule.replace(':name', s.rule_name || '');
            },
            sourceLabel(item) {
                const s = item.source;
                if (!s || s.kind !== 'mail') return '';
                const details = [s.from.address || s.from.name, s.subject].filter(Boolean).join(' · ');
                return details ? t.source.label.replace(':details', () => details) : t.source.mail;
            },
            sourceTitle(item) {
                const s = item.source;
                if (!s || s.kind !== 'mail') return null;
                return [this.sourceLabel(item), s.mailbox ? t.source.mailbox_title.replace(':name', () => s.mailbox.name) : ''].filter(Boolean).join('\n');
            },
            documentUrl(id) { return documentTemplate.replace('__ID__', id); },
            formatDateTime(value) { return value ? new Date(value).toLocaleString(document.documentElement.lang) : '–'; },
            formatSize(bytes) { return bytes < 1024 ? bytes + ' B' : (bytes < 1048576 ? (bytes / 1024).toFixed(1) + ' kB' : (bytes / 1048576).toFixed(1) + ' MB'); },
            async init() {
                if (this.submitted) history.replaceState(null, '', window.location.pathname);
                await this.load();
            },
            turnTo(page) { this.page = page; this.load(); },
            async load() {
                this.loading = true; this.error = '';
                try {
                    const r = await dms.request('GET', '/inbox?status=' + encodeURIComponent(this.status) + '&page=' + this.page);
                    if (r.ok) { this.items = r.data.data; this.meta = r.data.meta; } else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
        };
    }

    dms.register({inboxList});
</script>
@endpush
