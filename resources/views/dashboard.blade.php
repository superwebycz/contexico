@extends('layouts.app')
@section('title', __('dms.dashboard.title'))
@section('active', 'dashboard')
@section('content')
<h2>{{ __('dms.dashboard.overview') }}</h2>
<div class="cards">
    <a class="card" href="{{ route('documents.index') }}" title="{{ __('dms.dashboard.show_list') }}" x-data="dashboardCard('documentsTotal')"><span class="card-head"><span class="label">{{ __('dms.dashboard.documents_total') }}</span><x-icon name="description" /></span><span class="value" x-text="total" data-card="documents-total"></span></a>
    <a class="card" href="{{ route('approvals.index') }}" title="{{ __('dms.dashboard.show_list') }}" x-data="dashboardCard('approvalsPending')"><span class="card-head"><span class="label">{{ __('dms.dashboard.awaiting_approval') }}</span><x-icon name="hourglass_empty" /></span><span class="value" x-text="total" data-card="approvals-pending"></span></a>
    <a class="card" href="{{ route('inbox.index') }}" title="{{ __('dms.dashboard.show_list') }}" x-data="inboxCard" x-show="show" x-cloak @dms-me.window="read($event.detail)"><span class="card-head"><span class="label">{{ __('dms.dashboard.inbox_pending') }}</span><x-icon name="move_to_inbox" /></span><span class="value" x-text="total" data-card="inbox-pending"></span></a>
    <a class="card" href="{{ route('documents.index') }}" title="{{ __('dms.dashboard.show_list') }}" x-data="dashboardCard('documentsWeek')"><span class="card-head"><span class="label">{{ __('dms.dashboard.new_this_week') }}</span><x-icon name="fiber_new" /></span><span class="value" x-text="total" data-card="documents-week"></span></a>
    <a class="card card-alert" id="dashboard-mailboxes-failing" href="{{ route('inbox.import') }}#mailboxes" x-data="mailboxesFailing()" x-show="count > 0" x-cloak @dms-me.window="read($event.detail)"><span class="card-head"><span class="label">{{ __('dms.dashboard.mailboxes_failing_label') }}</span><x-icon name="error" /></span><span class="value" x-text="$dms.number(count)" data-card="mailboxes-failing"></span><span class="card-text" id="dashboard-mailboxes-failing-text" x-text="text()"></span></a>
</div>
<div class="dashboard-grid">
    <div class="panel" id="recent-activity" x-data="recentActivity()">
        <h3>{{ __('dms.dashboard.recent_activity') }}</h3>
        <p x-show="loaded && rows.length === 0" x-cloak>{{ __('dms.audit.activity_empty') }}</p>
        <template x-for="group in groups" :key="group.label">
            <section class="activity-day">
                <h4 class="activity-day-label" x-text="group.label"></h4>
                <ul>
                    <template x-for="row in group.rows" :key="row.id">
                        <li :data-event="row.event">
                            <span class="activity-icon" aria-hidden="true"><svg class="icon" focusable="false"><use :href="$dms.icon($dms.eventIcon(row.event))"></use></svg></span>
                            <span class="avatar small" :data-accent="$dms.accent($dms.actorName(row))" x-text="$dms.initials($dms.actorName(row))" :title="$dms.actorName(row)" aria-hidden="true"></span>
                            <span class="activity-text"><template x-if="row.document"><a :href="documentUrl(row.document.id)" x-text="row.sentence"></a></template><template x-if="!row.document"><span x-text="row.sentence"></span></template></span>
                            <time class="activity-time" :datetime="row.created_at" :title="$dms.dateTime(row.created_at)" x-text="exact(row.created_at)"></time>
                        </li>
                    </template>
                </ul>
            </section>
        </template>
    </div>
    <div class="panel" id="recent-documents" x-data="recentDocuments()">
        <h3>{{ __('dms.dashboard.recent_documents') }}</h3>
        <div class="error" id="recent-documents-error" x-show="error" x-text="error" x-cloak></div>
        <p class="hint" x-show="loaded && items.length === 0" x-cloak>{{ __('dms.dashboard.recent_documents_empty') }}</p>
        <div class="doc-cards compact" x-ref="grid">
            <template x-for="item in items.slice(0, columns)" :key="item.id">
                @include('documents._card')
            </template>
        </div>
    </div>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function dashboardCard(kind) {
        const paths = {
            documentsTotal: () => '/documents?per_page=1',
            approvalsPending: () => '/approvals/pending?per_page=1',
            documentsWeek: () => '/documents?per_page=1&created_after=' + encodeURIComponent(new Date(Date.now() - 7 * 86400000).toISOString()),
        };
        return {
            total: '…',
            async init() {
                try {
                    const r = await dms.request('GET', paths[kind]());
                    this.total = r.ok ? r.data.meta.total.toLocaleString(document.documentElement.lang) : '–';
                } catch (e) { this.total = '–'; }
            },
        };
    }

    function inboxCard() {
        return {
            total: '…', show: false,
            read(me) {
                this.show = !!me.data.can_process_inbox;
                this.total = (me.meta ? me.meta.inbox_new : 0).toLocaleString(document.documentElement.lang);
            },
        };
    }

    function mailboxesFailing() {
        const t = @js(['one' => __('dms.dashboard.mailboxes_failing_one'), 'many' => [trans_choice('dms.dashboard.mailboxes_failing', 1), trans_choice('dms.dashboard.mailboxes_failing', 2, ['count' => ':count']), trans_choice('dms.dashboard.mailboxes_failing', 5, ['count' => ':count'])]]);
        const pick = (forms, n) => n === 1 ? forms[0] : (n > 1 && n < 5 ? forms[1] : forms[2]);
        return {
            count: 0, first: '',
            read(me) {
                const failing = me && me.meta ? me.meta.mailboxes_failing : null;
                this.count = failing && Number.isInteger(failing.count) && failing.count > 0 ? failing.count : 0;
                this.first = failing && typeof failing.first === 'string' ? failing.first : '';
            },
            text() {
                if (this.count === 1 && this.first !== '') return t.one.replace(':name', () => this.first);
                return pick(t.many, this.count).replace(':count', () => this.count.toLocaleString(document.documentElement.lang));
            },
        };
    }

    function recentActivity() {
        const documentTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const t = @js(['today' => __('dms.dashboard.today'), 'yesterday' => __('dms.dashboard.yesterday'), 'earlier' => __('dms.dashboard.earlier'), 'todayAt' => __('dms.dashboard.today_at'), 'yesterdayAt' => __('dms.dashboard.yesterday_at')]);
        const day = (value) => { const date = new Date(value); date.setHours(0, 0, 0, 0); return date.getTime(); };
        return {
            t, rows: [], loaded: false,
            documentUrl(id) { return documentTemplate.replace('__ID__', id); },
            get groups() {
                const today = day(Date.now());
                const groups = [{label: t.today, rows: []}, {label: t.yesterday, rows: []}, {label: t.earlier, rows: []}];
                this.rows.forEach((row) => { const age = Math.round((today - day(row.created_at)) / 86400000); groups[age <= 0 ? 0 : (age === 1 ? 1 : 2)].rows.push(row); });
                return groups.filter((group) => group.rows.length > 0);
            },
            exact(value) {
                const date = new Date(value);
                const time = date.toLocaleTimeString(document.documentElement.lang, {hour: 'numeric', minute: '2-digit'});
                const age = Math.round((day(Date.now()) - day(value)) / 86400000);
                if (age <= 0) return t.todayAt.replace(':time', time);
                if (age === 1) return t.yesterdayAt.replace(':time', time);
                return date.toLocaleDateString(document.documentElement.lang, {day: 'numeric', month: 'numeric', year: 'numeric'}) + ' ' + time;
            },
            async init() {
                try { const r = await dms.request('GET', '/activity'); if (r.ok) this.rows = r.data.data; } catch (e) { this.rows = []; } finally { this.loaded = true; }
            },
        };
    }

    function recentDocuments() {
        const showTemplate = @js(route('documents.show', ['documentId' => '__ID__']));
        const t = @js(['statuses' => __('dms.documents.statuses')]);
        return {
            t, items: [], loaded: false, failed: {}, columns: 4, error: '',
            showUrl(id) { return showTemplate.replace('__ID__', id); },
            hasThumbnail(item) { return !!(item.first_file && item.first_file.has_thumbnail) && !this.failed[item.id]; },
            async downloadFirst(item) {
                this.error = await dms.downloadFirstFile(item);
                if (this.error) dms.reveal('recent-documents-error');
            },
            formatDate(value) { return new Date(value).toLocaleDateString(document.documentElement.lang); },
            fit(width) {
                const card = 11.5 * parseFloat(getComputedStyle(document.documentElement).fontSize), gap = 12;
                this.columns = Math.max(3, Math.min(6, Math.floor((width + gap) / (card + gap))));
            },
            async init() {
                this.fit(this.$refs.grid.clientWidth);
                new ResizeObserver((entries) => this.fit(entries[0].contentRect.width)).observe(this.$refs.grid);
                try { const r = await dms.request('GET', '/documents?per_page=6'); if (r.ok) this.items = r.data.data; } catch (e) { this.items = []; } finally { this.loaded = true; }
            },
        };
    }

    dms.register({dashboardCard, inboxCard, mailboxesFailing, recentActivity, recentDocuments});
</script>
@endpush
