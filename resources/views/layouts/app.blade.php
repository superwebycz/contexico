@extends('layouts.base')
@section('body')
@php($active = trim($__env->yieldContent('active')))
<div x-data="appShell" x-cloak x-show="user">
    <header class="topbar">
        <span class="brand">{{ config('app.name') }}</span>
        @php($listSearch = request()->routeIs('documents.index'))
        <form class="topsearch" action="{{ route('documents.index') }}" method="get" role="search"@if ($listSearch) data-list-search x-data="listSearch" @submit="submit($event)" @dms-list-q.window="show($event.detail.q)"@endif>
            <x-icon name="search" class="topsearch-icon" />
            <input type="search" name="q" id="topsearch-q" maxlength="{{ (int) config('contexico.search.max_query_length') }}" placeholder="{{ __('dms.search.placeholder') }}" aria-label="{{ __('dms.search.title') }}"@if ($listSearch) x-ref="input" x-model="text" autocomplete="off" spellcheck="false" :aria-describedby="applied !== '' ? 'documents-q-hint' : null"@endif>
            @if ($listSearch)
                <button type="button" class="icon-button topsearch-clear" id="topsearch-clear" x-show="text !== '' || applied !== ''" x-cloak aria-label="{{ __('dms.search.clear') }}" title="{{ __('dms.search.clear') }}" @mousedown.prevent @click="clear()"><x-icon name="close" /></button>
            @endif
            @if (request()->routeIs('documents.show'))
                <input type="hidden" name="context_document" value="{{ (int) request()->route('documentId') }}">
            @endif
        </form>
        <span class="user">
            <span class="avatar" :data-accent="user && $dms.accent(user.name)" x-text="user && $dms.initials(user.name)" aria-hidden="true"></span>
            <span class="user-text"><span class="user-name" x-text="user && user.name"></span><span class="user-role" x-text="user && user.role ? user.role.name : ''"></span></span>
            @php($currentLocale = app()->getLocale())
            <span class="locale-switch" x-data="localeSwitch" @click.outside="outside()" @keydown.escape="escape()">
                <button type="button" id="locale-button" class="locale-button" x-ref="button" aria-haspopup="menu" aria-expanded="false" :aria-expanded="open ? 'true' : 'false'" aria-controls="locale-menu" aria-label="{{ __('dms.locale.menu') }}" title="{{ __('dms.locale.current', ['name' => \App\Settings\Locales::name($currentLocale)]) }}" @click="toggle()" @keydown.arrow-down.prevent="show()"><x-icon name="translate" /><span class="locale-code">{{ strtoupper($currentLocale) }}</span></button>
                <span id="locale-menu" class="locale-menu" role="menu" aria-label="{{ __('dms.locale.menu') }}" x-ref="menu" hidden :hidden="!open" @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)" @keydown.home.prevent="items()[0].focus()" @keydown.end.prevent="items()[items().length - 1].focus()" @keydown.tab="close(false)">
                    @foreach (\App\Settings\Locales::codes() as $code)
                        <button type="button" role="menuitemradio" lang="{{ $code }}" data-locale="{{ $code }}" aria-checked="{{ $code === $currentLocale ? 'true' : 'false' }}" tabindex="-1" @click="choose(@js($code))">@if ($code === $currentLocale)<x-icon name="check" />@else<span class="icon" aria-hidden="true"></span>@endif<span>{{ \App\Settings\Locales::name($code) }}</span></button>
                    @endforeach
                </span>
                <span id="locale-error" class="locale-error" role="alert" x-show="error" x-text="error" x-cloak @click="error = ''"></span>
            </span>
            <a class="btn" href="{{ route('logout') }}"><x-icon name="exit_to_app" /> {{ __('dms.nav.logout') }}</a>
        </span>
    </header>
    <div class="layout">
        <nav class="sidebar" :class="{collapsed: nav.collapsed}" aria-label="{{ __('dms.nav.main') }}" @dms-list-filter.window="listFilter($event.detail)" @dms-document-filters.window="filtersChanged($event.detail)">
            <div class="nav-section">
                <a href="{{ route('dashboard') }}" @class(['active' => $active === 'dashboard'])><x-icon name="dashboard" /><span class="nav-label">{{ __('dms.nav.dashboard') }}</span></a>
            </div>
            <div class="nav-section nav-documents">
                <div class="nav-row">
                    <a href="{{ route('documents.index') }}" id="nav-documents" :class="{active: @js($active === 'documents') && !subActive()}"><x-icon name="description" /><span class="nav-label">{{ __('dms.nav.documents') }}</span></a>
                    <button type="button" class="nav-toggle" x-show="(navGroups().length > 0 || myFilters.length > 0) && !nav.collapsed" @click="nav.toggleDocuments()" :aria-expanded="nav.documentsOpen ? 'true' : 'false'" aria-controls="nav-document-groups" :aria-label="toggleLabel()"><x-icon name="expand_more" /></button>
                </div>
                <div id="nav-document-groups" x-show="nav.documentsOpen && !nav.collapsed">
                    <template x-for="group in navGroups()" :key="group.id">
                        <a class="sub" :href="groupUrl(group)" :data-group="group.id" :class="{active: groupActive(group)}"><x-icon name="folder" /><span class="nav-label" x-text="group.name"></span></a>
                    </template>
                    <div class="nav-filters" id="nav-document-filters" role="group" aria-labelledby="nav-document-filters-title" x-show="myFilters.length > 0" x-cloak>
                        <div class="nav-subheading" id="nav-document-filters-title">{{ __('dms.nav.my_filters') }}</div>
                        <template x-for="filter in myFilters" :key="filter.id">
                            <a class="sub" :href="filterUrl(filter)" :data-filter="filter.id" :title="filter.name" :class="{active: filterActive(filter)}" :aria-current="filterActive(filter) ? 'page' : null"><x-icon name="filter_list" /><span class="nav-label" x-text="filter.name"></span></a>
                        </template>
                    </div>
                </div>
            </div>
            <div class="nav-section">
                <div class="nav-heading">{{ __('dms.nav.groups.processing') }}</div>
                <a href="{{ route('counterparties.index') }}" id="nav-counterparties" x-show="user && (user.is_admin || counterpartiesAvailable)" x-cloak @class(['active' => $active === 'counterparties'])><x-icon name="corporate_fare" /><span class="nav-label">{{ __('dms.nav.counterparties') }}</span></a>
                <a href="{{ route('approvals.index') }}" id="nav-approvals" @class(['active' => $active === 'approvals'])><x-icon name="assignment_turned_in" /><span class="nav-label">{{ __('dms.nav.approvals') }}</span> <small class="count" x-show="approvalsCount > 0" x-text="approvalsCount" x-cloak></small></a>
                <a href="{{ route('inbox.index') }}" id="nav-inbox" x-show="user && user.can_process_inbox" @class(['active' => $active === 'inbox'])><x-icon name="move_to_inbox" /><span class="nav-label">{{ __('dms.nav.inbox') }}</span> <small class="count" x-show="inboxCount > 0" x-text="inboxCount" x-cloak></small></a>
            </div>
            <template x-if="user && user.is_admin">
                <div>
                    <div class="nav-section">
                        <div class="nav-heading">{{ __('dms.nav.groups.catalog') }}</div>
                        <a href="{{ route('document-types.index') }}" @class(['active' => $active === 'document-types'])><x-icon name="style" /><span class="nav-label">{{ __('dms.nav.document_types') }}</span></a>
                        <a href="{{ route('departments.index') }}" @class(['active' => $active === 'departments'])><x-icon name="business" /><span class="nav-label">{{ __('dms.nav.departments') }}</span></a>
                        <a href="{{ route('classification.index') }}" @class(['active' => $active === 'classification'])><x-icon name="call_split" /><span class="nav-label">{{ __('dms.nav.classification') }}</span></a>
                    </div>
                    <div class="nav-section">
                        <div class="nav-heading">{{ __('dms.nav.groups.people') }}</div>
                        <a href="{{ route('users.index') }}" id="nav-users" @class(['active' => $active === 'users'])><x-icon name="people" /><span class="nav-label">{{ __('dms.nav.users') }}</span></a>
                        <a href="{{ route('roles.index') }}" id="nav-roles" @class(['active' => $active === 'roles'])><x-icon name="verified_user" /><span class="nav-label">{{ __('dms.nav.roles') }}</span></a>
                    </div>
                    <div class="nav-section">
                        <div class="nav-heading">{{ __('dms.nav.groups.system') }}</div>
                        <a href="{{ route('indexing.index') }}" @class(['active' => $active === 'indexing'])><x-icon name="find_in_page" /><span class="nav-label">{{ __('dms.nav.indexing') }}</span></a>
                        <a href="{{ route('inbox.import') }}" @class(['active' => $active === 'inbox-import'])><x-icon name="file_upload" /><span class="nav-label">{{ __('dms.nav.inbox_import') }}</span></a>
                        <a href="{{ route('audit.index') }}" id="nav-audit" @class(['active' => $active === 'audit'])><x-icon name="history" /><span class="nav-label">{{ __('dms.nav.audit') }}</span></a>
                        <a href="{{ route('modules.index') }}" id="nav-modules" @class(['active' => $active === 'modules'])><x-icon name="extension" /><span class="nav-label">{{ __('dms.nav.modules') }}</span></a>
                        <a href="{{ route('reports.index') }}" id="nav-reports" x-show="reportsAvailable" x-cloak @class(['active' => $active === 'reports'])><x-icon name="grid_on" /><span class="nav-label">{{ __('dms.nav.reports') }}</span></a>
                        <a href="{{ route('system.index') }}" id="nav-system" @class(['active' => $active === 'system'])><x-icon name="assessment" /><span class="nav-label">{{ __('dms.nav.system') }}</span></a>
                        <a href="{{ route('settings.index') }}" @class(['active' => $active === 'settings'])><x-icon name="settings" /><span class="nav-label">{{ __('dms.nav.settings') }}</span></a>
                    </div>
                </div>
            </template>
            <div class="nav-section">
                <div class="nav-heading">{{ __('dms.nav.groups.account') }}</div>
                <a href="{{ route('password.edit') }}" id="nav-password" @class(['active' => $active === 'password'])><x-icon name="vpn_key" /><span class="nav-label">{{ __('dms.nav.password') }}</span></a>
            </div>
            <button type="button" class="nav-collapse" @click="nav.toggle()" :aria-expanded="nav.collapsed ? 'false' : 'true'" :aria-label="nav.collapsed ? @js(__('dms.nav.expand')) : @js(__('dms.nav.collapse'))"><x-icon name="first_page" /></button>
        </nav>
        <main class="content">
            @yield('content')
        </main>
    </div>
</div>
<dialog id="confirm-dialog" class="confirm-dialog" aria-labelledby="confirm-dialog-message" data-severity="danger">
    <form method="dialog">
        <div class="confirm-body">
            <x-icon name="error" class="confirm-icon" />
            <p id="confirm-dialog-message"></p>
        </div>
        <div class="confirm-actions">
            <button type="submit" value="cancel" class="secondary" id="confirm-dialog-cancel">{{ __('dms.common.cancel') }}</button>
            <button type="submit" value="ok" id="confirm-dialog-ok">{{ __('dms.common.confirm') }}</button>
        </div>
    </form>
</dialog>
@endsection
@prepend('scripts')
<script nonce="{{ $cspNonce }}" src="{{ asset('js/navigation.js') }}"></script>
<script nonce="{{ $cspNonce }}">
    function appShell() {
        return {
            user: null, inboxCount: 0, approvalsCount: 0, reportsAvailable: false, counterpartiesAvailable: false, filterAssistant: false, documentAssistant: false, activeGroup: new URLSearchParams(window.location.search).get('group') || '', nav: dmsNav.state(),
            myFilters: [], activeFilter: ((values) => values.length === 1 ? values[0].replace(/\D/g, '').replace(/^0+/, '') : '')(new URLSearchParams(window.location.search).getAll('filter')),
            groupUrl(group) { return @js(route('documents.index')) + '?group=' + encodeURIComponent(group.id); },
            filterUrl(filter) { return @js(route('documents.index')) + '?filter=' + encodeURIComponent(filter.id); },
            navGroups() { return this.user && this.user.navigation ? this.user.navigation.document_groups : []; },
            groupActive(group) { return @js($active === 'documents') && !this.activeFilter && this.activeGroup === String(group.id); },
            filterActive(filter) { return @js($active === 'documents') && this.activeFilter === String(filter.id); },
            subActive() {
                if (!this.nav.documentsOpen || this.nav.collapsed) return false;
                if (this.activeFilter) return this.myFilters.some((filter) => String(filter.id) === this.activeFilter);
                return this.activeGroup !== '' && this.navGroups().some((group) => String(group.id) === this.activeGroup);
            },
            toggleLabel() {
                const texts = this.nav.documentsOpen
                    ? @js(['groups' => __('dms.nav.hide_groups'), 'filters' => __('dms.nav.hide_filters'), 'both' => __('dms.nav.hide_groups_filters')])
                    : @js(['groups' => __('dms.nav.show_groups'), 'filters' => __('dms.nav.show_filters'), 'both' => __('dms.nav.show_groups_filters')]);
                return this.myFilters.length === 0 ? texts.groups : (this.navGroups().length === 0 ? texts.filters : texts.both);
            },
            listFilter(detail) {
                this.activeFilter = detail && detail.filter ? String(detail.filter) : '';
                this.activeGroup = detail && detail.group ? String(detail.group) : '';
            },
            filtersChanged(detail) {
                if (!detail) return;
                if (Array.isArray(detail.filters)) { this.myFilters = detail.filters.map((filter) => ({id: filter.id, name: filter.name})); return; }
                const changed = detail.filter;
                if (!changed) return;
                if (detail.action === 'deleted') this.myFilters = this.myFilters.filter((filter) => filter.id !== changed.id);
                else if (detail.action === 'created') this.myFilters = [...this.myFilters.filter((filter) => filter.id !== changed.id), {id: changed.id, name: changed.name}];
                else this.myFilters = this.myFilters.map((filter) => filter.id === changed.id ? {id: filter.id, name: changed.name} : filter);
            },
            async init() {
                dmsNav.listen(this.nav);
                try {
                    const r = await fetch(dms.api + '/me', {headers: dms.headers()});
                    if (!r.ok) return window.location = dms.loginUrl;
                    const me = await r.json();
                    this.user = me.data;
                    this.inboxCount = me.meta ? me.meta.inbox_new : 0;
                    this.reportsAvailable = !!(me.meta && me.meta.reports_available);
                    this.counterpartiesAvailable = !!(me.meta && me.meta.counterparties_available);
                    this.filterAssistant = !!(me.meta && me.meta.filter_assistant);
                    this.documentAssistant = !!(me.meta && me.meta.document_assistant);
                    this.myFilters = me.meta && Array.isArray(me.meta.document_filters) ? me.meta.document_filters : [];
                    window.dispatchEvent(new CustomEvent('dms-me', {detail: me}));
                    if (!me.data.must_change_password) {
                        const pending = await fetch(dms.api + '/approvals/pending?per_page=1', {headers: dms.headers()});
                        if (pending.ok) this.approvalsCount = (await pending.json()).meta.total;
                    }
                } catch (e) { window.location = dms.loginUrl; }
            },
        };
    }

@if ($listSearch)
    function listSearch() {
        return {
            text: '', applied: '',
            send(q) {
                const search = new CustomEvent('dms-list-search', {detail: {q}, cancelable: true});
                window.dispatchEvent(search);
                return search.defaultPrevented;
            },
            submit(event) { if (this.send(this.text)) event.preventDefault(); },
            clear() { this.text = ''; if (this.applied !== '') this.send(''); this.$refs.input.focus(); },
            show(q) { this.text = q; this.applied = q; },
        };
    }

    dms.register({listSearch});
@endif

    function localeSwitch() {
        return {
            open: false, busy: false, error: '',
            items() { return Array.from(this.$refs.menu.querySelectorAll('[role=menuitemradio]')); },
            toggle() { if (this.open) this.close(true); else this.show(); },
            show() {
                this.open = true; this.error = '';
                this.$nextTick(() => (this.items().find((item) => item.getAttribute('aria-checked') === 'true') || this.items()[0]).focus());
            },
            close(focus) { this.open = false; if (focus) this.$refs.button.focus(); },
            outside() {
                this.error = '';
                if (!this.open) return;
                this.open = false;
                if (document.activeElement === document.body || this.$root.contains(document.activeElement)) this.$refs.button.focus();
            },
            move(step) {
                const items = this.items();
                items[(items.indexOf(document.activeElement) + step + items.length) % items.length].focus();
            },
            async choose(code) {
                if (this.busy) return;
                if (code === @js($currentLocale)) { this.close(true); return; }
                this.busy = true; this.error = '';
                try {
                    const r = await dms.request('PUT', '/me/locale', {locale: code});
                    if (!r.ok) { this.error = @js(__('dms.locale.save_failed')); this.close(this.open); return; }
                    dms.setLocaleCookie(code);
                    window.location.reload();
                } catch (e) { this.error = @js(__('dms.locale.save_failed')); this.close(this.open); } finally { this.busy = false; }
            },
            escape() { this.error = ''; if (this.open) this.close(true); },
        };
    }

    dms.register({appShell, localeSwitch});
</script>
@endprepend
