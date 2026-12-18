<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ $theme }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
@stack('head')
    <title>@yield('title') – {{ config('app.name') }}</title>
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <script nonce="{{ $cspNonce }}" src="{{ asset('js/alpine-csp-3.17.6.min.js') }}" defer></script>
</head>
<body>
@yield('body')
<script nonce="{{ $cspNonce }}">
    window.dms = {
        api: @json(url('/api')),
        loginUrl: @json(route('login')),
        passwordUrl: @json(route('password.edit')),
        iconSprite: @json(asset(\App\View\Icons::SPRITE)),
        icon(name) { return this.iconSprite + '#' + name; },
        fileIcon(mime) {
            if (!mime) return 'insert_drive_file';
            if (mime === 'application/pdf') return 'picture_as_pdf';
            if (mime.startsWith('image/')) return 'image';
            if (mime === 'text/plain') return 'subject';
            if (mime.includes('spreadsheet')) return 'grid_on';
            if (mime.includes('presentation')) return 'slideshow';
            return 'description';
        },
        thumbnailUrl(documentId, fileId) {
            return this.api + '/documents/' + documentId + (fileId ? '/files/' + fileId : '') + '/thumbnail';
        },
        statusIcon(status) { return {draft: 'edit', in_approval: 'hourglass_empty', approved: 'check_circle', rejected: 'cancel'}[status] || 'description'; },
        stepIcon(status) { return {waiting: 'schedule', active: 'hourglass_empty', approved: 'check_circle', rejected: 'cancel', cancelled: 'block'}[status] || 'schedule'; },
        eventIcons: {
            'document.created': 'note_add', 'document.updated': 'edit', 'document.file_uploaded': 'attach_file', 'document.file_downloaded': 'file_download',
            'document.file_removed': 'delete', 'document.submitted': 'send', 'document.approved': 'check_circle', 'approval.step_approved': 'check_circle',
            'document.rejected': 'cancel', 'approval.step_rejected': 'cancel', 'approval.approver_added': 'person', 'workflow.updated': 'call_split',
            'file.text_extracted': 'find_in_page', 'inbox.text_extracted': 'find_in_page', 'file.extraction_failed': 'error', 'inbox.text_extraction_failed': 'error',
            'inbox.item_failed': 'error', 'webhook.delivery_failed': 'error', 'module.invalid': 'error',
            'document.linked': 'link', 'document.unlinked': 'link_off', 'document.link_kept': 'link', 'document.link_conflict_kept': 'link', 'document.hint_rejected': 'link_off',
        },
        eventPrefixIcons: {inbox: 'move_to_inbox', classification: 'call_split', settings: 'settings', user: 'person', role: 'verified_user', document_group: 'folder', document_type: 'style', module: 'extension', report: 'grid_on', system: 'assessment', file: 'find_in_page', indexing: 'find_in_page', mailbox: 'mail', document_batch: 'playlist_add_check'},
        eventIcon(event) { return this.eventIcons[event] || this.eventPrefixIcons[String(event).split('.')[0]] || 'history'; },
        systemName: @json(__('dms.dashboard.system')),
        actorName(row) { return row.actor ? row.actor.name : (row.client ? row.client.module : this.systemName); },
        confirm(message, severity = 'danger') {
            const dialog = document.getElementById('confirm-dialog');
            if (!dialog || typeof dialog.showModal !== 'function') return Promise.resolve(window.confirm(message));
            dialog.dataset.severity = severity;
            dialog.querySelector('.confirm-icon use').setAttribute('href', this.icon({danger: 'error', warning: 'warning'}[severity] || 'help'));
            dialog.querySelector('#confirm-dialog-message').textContent = message;
            dialog.returnValue = '';
            return new Promise((resolve) => {
                dialog.addEventListener('close', () => resolve(dialog.returnValue === 'ok'), {once: true});
                dialog.showModal();
                dialog.querySelector('#confirm-dialog-cancel').focus();
            });
        },
        initials(name) {
            return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((part) => Array.from(part)[0].toUpperCase()).join('');
        },
        accent(name) {
            let hash = 0;
            for (const char of String(name || '')) hash = (hash * 31 + char.codePointAt(0)) >>> 0;
            return hash % 8 + 1;
        },
        ago(value) {
            if (!value) return '–';
            const seconds = Math.round((new Date(value).getTime() - Date.now()) / 1000);
            const format = new Intl.RelativeTimeFormat(document.documentElement.lang, {numeric: 'auto'});
            for (const [unit, size] of [['day', 86400], ['hour', 3600], ['minute', 60]]) {
                if (Math.abs(seconds) >= size) return format.format(Math.round(seconds / size), unit);
            }
            return format.format(seconds, 'second');
        },
        locales: @json(\App\Settings\Locales::codes()),
        localeCookieName: @js(\App\Settings\Locales::COOKIE),
        localeCookie() {
            const prefix = this.localeCookieName + '=';
            const pair = document.cookie.split(';').map((part) => part.trim()).find((part) => part.startsWith(prefix));
            const code = pair === undefined ? null : pair.slice(prefix.length);
            return this.locales.includes(code) ? code : null;
        },
        setLocaleCookie(code) {
            if (!this.locales.includes(code)) return false;
            document.cookie = this.localeCookieName + '=' + code + '; Path=/; Max-Age=31536000; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
            return true;
        },
        headers() {
            return {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
            };
        },
        async request(method, path, body, signal) {
            const r = await fetch(this.api + path, {method, headers: this.headers(), body: body === undefined ? undefined : JSON.stringify(body), signal});
            if (r.status === 401) window.location = this.loginUrl;
            let data = null;
            try { data = await r.json(); } catch (e) { data = null; }
            if (r.status === 403 && data && data.code === 'password_change_required') window.location = this.passwordUrl;
            return {ok: r.ok, status: r.status, data};
        },
        upload(path, file, options = {}) {
            const body = new FormData();
            body.append('file', file);
            const headers = this.headers();
            delete headers['Content-Type'];
            return new Promise((resolve) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', this.api + path);
                Object.entries(headers).forEach(([name, value]) => xhr.setRequestHeader(name, value));
                if (typeof options.onProgress === 'function') xhr.upload.onprogress = (event) => options.onProgress(event.loaded, event.total);
                xhr.onloadend = () => {
                    if (xhr.status === 0) { resolve({ok: false, status: 0, data: null, retryAfter: null}); return; }
                    if (xhr.status === 401) window.location = this.loginUrl;
                    let data = null;
                    try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
                    if (xhr.status === 403 && data && data.code === 'password_change_required') window.location = this.passwordUrl;
                    const wait = String(xhr.getResponseHeader('Retry-After') || '').trim();
                    resolve({ok: xhr.status >= 200 && xhr.status < 300, status: xhr.status, data, retryAfter: /^\d+$/.test(wait) ? Number(wait) : null});
                };
                if (options.signal) {
                    if (options.signal.aborted) { resolve({ok: false, status: 0, data: null, retryAfter: null}); return; }
                    options.signal.addEventListener('abort', () => xhr.abort(), {once: true});
                }
                xhr.send(body);
            });
        },
        fileMessages: @js(['file_missing' => __('dms.files.file_missing'), 'storage_unavailable' => __('dms.files.storage_unavailable'), 'download_failed' => __('dms.files.download_failed'), 'preview_failed' => __('dms.files.preview_failed')]),
        async download(url, name) {
            const r = await fetch(url, {method: 'HEAD', headers: {Accept: '*/*'}});
            if (r.status === 401) window.location = this.loginUrl;
            if (!r.ok) return this.fileMessages[r.status === 410 ? 'file_missing' : (r.status === 503 ? 'storage_unavailable' : 'download_failed')];
            const link = document.createElement('a');
            link.href = url;
            link.download = name || '';
            document.body.appendChild(link);
            link.click();
            link.remove();
            return '';
        },
        reveal(id) {
            window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
                const box = document.getElementById(id);
                if (box) box.scrollIntoView({block: 'nearest'});
            }));
        },
        async downloadFirstFile(item) {
            try { return await this.download(this.api + '/documents/' + item.id + '/files/' + item.first_file.id, item.first_file.name); } catch (e) { return this.fileMessages.download_failed; }
        },
        async previewFailure(response) {
            let data = null;
            try { data = await response.json(); } catch (e) { data = null; }
            return this.fileMessages[data && data.code === 'file_missing' ? 'file_missing' : (response.status === 503 ? 'storage_unavailable' : 'preview_failed')];
        },
        register(components) {
            document.addEventListener('alpine:init', () => Object.entries(components).forEach(([name, factory]) => window.Alpine.data(name, factory)));
        },
        view: {
            api: @json(url('/api')),
            icon: (name) => dms.icon(name),
            fileIcon: (mime) => dms.fileIcon(mime),
            statusIcon: (status) => dms.statusIcon(status),
            stepIcon: (status) => dms.stepIcon(status),
            eventIcon: (event) => dms.eventIcon(event),
            accent: (name) => dms.accent(name),
            initials: (name) => dms.initials(name),
            actorName: (row) => dms.actorName(row),
            thumbnailUrl: (documentId, fileId) => dms.thumbnailUrl(documentId, fileId),
            fill: (text, name, value) => text.replace(':' + name, () => value),
            names: (items) => items.map((item) => item.name).join(', '),
            ids: (items) => items.map((item) => item.id).join(','),
            same: (a, b) => String(a) === String(b),
            element: (id) => document.getElementById(id),
            total: (groups) => groups.reduce((sum, group) => sum + group.count, 0),
            number: (value) => value.toLocaleString(document.documentElement.lang),
            dateTime: (value) => new Date(value).toLocaleString(document.documentElement.lang),
            frame(box, url) {
                const frame = box.querySelector('iframe');
                if (url === null) frame.removeAttribute('src'); else frame.setAttribute('src', url);
            },
        },
    };
    document.addEventListener('alpine:init', () => window.Alpine.magic('dms', () => dms.view));
</script>
@stack('scripts')
</body>
</html>
