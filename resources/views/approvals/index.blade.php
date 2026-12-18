@extends('layouts.app')
@section('title', __('dms.approval.pending.title'))
@section('active', 'approvals')
@section('content')
<div x-data="pendingApprovalsPage()">
    <div class="toolbar"><h2>{{ __('dms.approval.pending.title') }}</h2></div>
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    <div class="empty-state" id="approvals-empty" x-show="!loading && items.length === 0" x-cloak>
        <x-icon name="assignment_turned_in" class="empty-icon" />
        <p class="empty-title">{{ __('dms.approval.pending.empty') }}</p>
    </div>
    <table x-show="items.length > 0" x-cloak>
        <thead><tr><th>{{ __('dms.documents.name') }}</th><th>{{ __('dms.documents.type') }}</th><th>{{ __('dms.documents.department') }}</th><th>{{ __('dms.documents.author') }}</th><th>{{ __('dms.approval.pending.level') }}</th><th>{{ __('dms.approval.pending.waiting_since') }}</th></tr></thead>
        <tbody>
            <template x-for="item in items" :key="item.step.id">
                <tr>
                    <td><a :href="showUrl(item.document.id)" x-text="item.document.name"></a></td>
                    <td><x-type-chip type="item.document.document_type" /></td>
                    <td><x-department-chip name="item.document.department.name" /></td>
                    <td x-text="item.document.author.name"></td>
                    <td x-text="item.step.level_order + '. ' + item.step.name"></td>
                    <td x-text="waiting(item.step.activated_at)"></td>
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
    function pendingApprovalsPage() {
        const t = @js(['pageOf' => __('dms.documents.page_of'), 'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error')]);
        const showTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        return {
            t, items: [], meta: null, page: 1, loading: true, error: '',
            showUrl(id) { return showTemplate.replace('__ID__', id); },
            waiting(value) {
                const minutes = Math.round((new Date(value).getTime() - Date.now()) / 60000);
                const rtf = new Intl.RelativeTimeFormat(document.documentElement.lang, {numeric: 'auto'});
                if (Math.abs(minutes) < 60) return rtf.format(minutes, 'minute');
                if (Math.abs(minutes) < 1440) return rtf.format(Math.round(minutes / 60), 'hour');
                return rtf.format(Math.round(minutes / 1440), 'day');
            },
            async init() { await this.load(); },
            turnTo(page) { this.page = page; this.load(); },
            async load() {
                this.loading = true; this.error = '';
                try {
                    const r = await dms.request('GET', '/approvals/pending?page=' + this.page);
                    if (r.ok) { this.items = r.data.data; this.meta = r.data.meta; } else this.error = t.loadFailed;
                } catch (e) { this.error = t.network; } finally { this.loading = false; }
            },
        };
    }

    dms.register({pendingApprovalsPage});
</script>
@endpush
