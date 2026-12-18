@extends('layouts.base')
@section('title', __('dms.inbox.import.mailboxes.microsoft_return.title'))
@push('head')
<script nonce="{{ $cspNonce }}">
    (() => {
        const query = new URLSearchParams(window.location.search);
        window.history.replaceState(null, '', window.location.pathname);
        const importUrl = @js(route('inbox.import'));
        const leave = (result) => window.location.replace(importUrl + '?' + new URLSearchParams(result).toString());
        const expired = () => {
            const show = () => {
                const message = document.createElement('div');
                message.className = 'error';
                message.textContent = @js(__('dms.inbox.import.mailboxes.errors.session_expired'));
                document.getElementById('ms-return-status').replaceChildren(message);
                document.getElementById('ms-return-sign-in').hidden = false;
            };
            if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', show, {once: true}); else show();
        };
        const state = query.get('state');
        const code = query.get('code');
        const error = query.get('error');
        if (!state || (!code && !error)) {
            leave({ms_result: 'ms_state_invalid'});
            return;
        }
        const described = /\bAADSTS(\d{1,9})\b/.exec(query.get('error_description') || '');
        const body = error ? {state, error, aadsts: described ? Number(described[1]) : null} : {state, code};
        fetch(@js(url('/api/admin/mail-accounts/microsoft/complete')), {
            method: 'POST',
            credentials: 'same-origin',
            referrerPolicy: 'same-origin',
            cache: 'no-store',
            headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content},
            body: JSON.stringify(body),
        }).then(async (response) => {
            if (response.status === 401 || response.status === 419) {
                expired();
                return;
            }
            const answer = response.ok ? await response.json().catch(() => null) : null;
            const result = answer && answer.data ? answer.data : null;
            if (!result) {
                leave({ms_result: response.status === 429 ? 'too_many' : 'ms_sign_in_failed'});
                return;
            }
            const params = {ms_result: result.ok ? 'connected' : String(result.error || 'ms_sign_in_failed')};
            if (result.mailbox && result.mailbox.id) params.ms_mailbox = String(result.mailbox.id);
            if (result.aadsts) params.ms_aadsts = String(result.aadsts);
            if (result.ok && result.test && !result.test.ok) params.ms_test = String(result.test.error || 'server_error');
            leave(params);
        }, () => leave({ms_result: 'ms_sign_in_failed'}));
    })();
</script>
@endpush
@section('body')
<div class="center">
    <main class="box" aria-labelledby="ms-return-title">
        <h1 id="ms-return-title">{{ __('dms.inbox.import.mailboxes.microsoft_return.title') }}</h1>
        <div id="ms-return-status" role="status" aria-live="polite"><p>{{ __('dms.inbox.import.mailboxes.microsoft_return.waiting') }}</p></div>
        <p id="ms-return-sign-in" hidden><a class="btn" href="{{ route('login') }}">{{ __('dms.inbox.import.mailboxes.microsoft_return.sign_in') }}</a></p>
    </main>
</div>
@endsection
