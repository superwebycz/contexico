@extends('layouts.app')
@section('title', __('dms.counterparties.title'))
@section('active', 'counterparties')
@section('content')
<div x-data="counterpartiesPage()" id="counterparties-page" @dms-me.window="me($event.detail)">
    <div class="toolbar"><h2>{{ __('dms.counterparties.title') }}</h2></div>
    <div class="error" role="alert" x-show="error" x-text="error" x-cloak></div>

    <div class="empty-state" id="counterparties-our-company" x-show="ourCompanyMissing" x-cloak>
        <x-icon name="corporate_fare" class="empty-icon" />
        <p class="empty-title">{{ __('dms.counterparties.our_company_missing') }}</p>
        <a class="btn" id="counterparties-our-company-link" href="{{ route('settings.index') }}#setting-our-company" x-show="isAdmin"><x-icon name="settings" />{{ __('dms.counterparties.our_company_action') }}</a>
    </div>
    <div class="empty-state" id="counterparties-no-types" x-show="noTypes()" x-cloak>
        <x-icon name="corporate_fare" class="empty-icon" />
        <p class="empty-title">{{ __('dms.counterparties.no_types') }}</p>
        <a class="btn" id="counterparties-no-types-link" href="{{ route('document-types.index') }}" x-show="isAdmin"><x-icon name="style" />{{ __('dms.counterparties.no_types_action') }}</a>
    </div>

    <form class="filters" role="search" :aria-label="t.search" x-show="loaded && !ourCompanyMissing" x-cloak @submit.prevent="search()">
        <div class="wide">
            <label for="counterparties-q">{{ __('dms.counterparties.search') }}</label>
            <input type="search" id="counterparties-q" maxlength="100" autocomplete="off" spellcheck="false" aria-describedby="counterparties-search-hint" x-model="q" @input.debounce.300ms="search()">
        </div>
        <label class="check" x-show="isAdmin" x-cloak><input type="checkbox" id="counterparties-without-documents" x-model="withoutDocuments" @change="search()"> {{ __('dms.counterparties.without_documents') }}</label>
    </form>
    <p class="hint" id="counterparties-search-hint" aria-live="polite" x-show="loaded && !ourCompanyMissing" :class="{warning: tooShort !== ''}" x-text="tooShort !== '' ? tooShort : t.searchHint" x-cloak></p>

    <p x-show="loading">{{ __('dms.common.loading') }}</p>
    <div class="empty-state" id="counterparties-empty" x-show="loaded && !loading && !ourCompanyMissing && !noTypes() && items.length === 0" x-cloak>
        <x-icon name="corporate_fare" class="empty-icon" />
        <p class="empty-title" x-text="filtered() ? t.noneFound : t.empty"></p>
        <p class="hint" x-show="!filtered()">{{ __('dms.counterparties.empty_hint') }}</p>
    </div>
    <table class="counterparties-table" id="counterparties-table" x-show="items.length > 0" x-cloak>
        <thead><tr><th>{{ __('dms.counterparties.counterparty') }}</th><th>{{ __('dms.counterparties.identifiers') }}</th><th class="num">{{ __('dms.counterparties.documents_count') }}</th></tr></thead>
        <tbody>
            <template x-for="item in items" :key="item.id">
                <tr :data-counterparty="item.id">
                    <td class="counterparty-name">
                        <span class="related-line">
                            <span class="type-avatar" aria-hidden="true"><x-icon name="corporate_fare" /></span>
                            <a :href="showUrl(item.id)" x-text="label(item)"></a>
                            <span class="chip unnamed-chip" x-show="item.name === null"><span>{{ __('dms.counterparties.unnamed') }}</span></span>
                            <span class="chip review-chip name-proposed" x-show="item.name_proposed"><x-icon name="help" /><span>{{ __('dms.counterparties.proposed') }}</span></span>
                        </span>
                    </td>
                    <td class="counterparty-identifiers" x-text="identifiersText(item)"></td>
                    <td class="num">
                        <a class="counterparty-documents" x-show="item.documents_count > 0" :href="documentsUrl(item.id)" x-text="item.documents_count" :aria-label="documentsLabel(item)" :title="documentsLabel(item)"></a>
                        <span class="counterparty-documents" x-show="item.documents_count === 0">0</span>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>
    <div class="pager" x-show="meta && meta.last_page > 1" x-cloak>
        <button type="button" class="small secondary" :disabled="loading || !meta || meta.current_page <= 1" @click="go(meta.current_page - 1)">{{ __('dms.documents.previous') }}</button>
        <span x-text="meta && t.pageOf.replace(':page', meta.current_page).replace(':last', meta.last_page).replace(':total', meta.total)"></span>
        <button type="button" class="small secondary" :disabled="loading || !meta || meta.current_page >= meta.last_page" @click="go(meta.current_page + 1)">{{ __('dms.documents.next') }}</button>
    </div>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function counterpartiesPage() {
        const t = @js([
            'search' => __('dms.counterparties.search'), 'searchHint' => __('dms.counterparties.search_hint'), 'unnamed' => __('dms.counterparties.unnamed_title'),
            'empty' => __('dms.counterparties.empty'), 'noneFound' => __('dms.counterparties.none_found'), 'documentsOf' => __('dms.counterparties.documents_of'),
            'pageOf' => __('dms.documents.page_of'), 'loadFailed' => __('dms.common.load_failed'), 'network' => __('dms.common.network_error'),
        ]);
        const kinds = @js(__('dms.related.identifier_kinds'));
        const showTemplate = @js(route('counterparties.show', ['counterpartyId' => '__ID__']));
        const documentsList = @js(route('documents.index'));
        return {
            t, items: [], meta: null, page: 1, q: '', withoutDocuments: false, shown: {q: '', without: false},
            loading: true, loaded: false, error: '', tooShort: '', ourCompanyMissing: false, isAdmin: false, available: null, token: 0,
            me(detail) { this.isAdmin = !!(detail.data && detail.data.is_admin); this.available = !!(detail.meta && detail.meta.counterparties_available); },
            noTypes() { return this.loaded && !this.ourCompanyMissing && this.available === false; },
            filtered() { return this.shown.q !== '' || this.shown.without; },
            identifierLabel(identifier) { return (kinds[identifier.kind] || identifier.kind) + ' ' + identifier.value; },
            identifiersText(item) { return item.identifiers.map((identifier) => this.identifierLabel(identifier)).join(', '); },
            label(item) { return item.name !== null ? item.name : (item.identifiers.length > 0 ? this.identifierLabel(item.identifiers[0]) : t.unnamed); },
            documentsLabel(item) { return t.documentsOf.replace(':name', () => this.label(item)).replace(':count', item.documents_count); },
            showUrl(id) { return showTemplate.replace('__ID__', id); },
            documentsUrl(id) { return documentsList + '?counterparty_id=' + encodeURIComponent(id); },
            init() { this.load(); },
            search() { this.page = 1; this.load(); },
            go(page) { this.page = page; this.load(); },
            async load() {
                const token = ++this.token;
                const q = this.q.trim();
                const without = this.isAdmin && this.withoutDocuments;
                const params = new URLSearchParams({page: this.page});
                if (q !== '') params.set('q', q);
                if (without) params.set('without_documents', '1');
                this.loading = true; this.error = '';
                try {
                    const r = await dms.request('GET', '/counterparties?' + params.toString());
                    if (token !== this.token) return;
                    if (r.status === 422 && r.data && r.data.error && r.data.error.code === 'query_too_short') {
                        this.tooShort = r.data.error.message; this.page = this.meta ? this.meta.current_page : 1;
                        return;
                    }
                    this.tooShort = '';
                    if (!r.ok) { this.error = (r.data && r.data.error && r.data.error.message) || t.loadFailed; return; }
                    this.items = r.data.data; this.meta = r.data.meta; this.page = r.data.meta.current_page;
                    this.ourCompanyMissing = !!r.data.meta.our_company_missing; this.shown = {q, without}; this.loaded = true;
                } catch (e) { if (token === this.token) this.error = t.network; } finally { if (token === this.token) this.loading = false; }
            },
        };
    }

    dms.register({counterpartiesPage});
</script>
@endpush
