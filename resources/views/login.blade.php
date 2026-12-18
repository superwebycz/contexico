@extends('layouts.base')
@section('title', __('dms.auth.login_title'))
@section('body')
<div class="center" x-data="loginForm">
    <div class="login-stack">
        <form class="box" @submit.prevent="submit">
            <h1>{{ config('app.name') }}</h1>
            <div class="error" x-show="error" x-text="error" x-cloak></div>
            <label for="email">{{ __('dms.auth.email') }}</label>
            <input id="email" type="email" x-model="email" required autofocus autocomplete="username">
            <label for="password">{{ __('dms.auth.password') }}</label>
            <input id="password" type="password" x-model="password" required autocomplete="current-password">
            <button type="submit" id="login-submit" :disabled="busy">{{ __('dms.auth.submit') }}</button>
        </form>
        <nav class="login-languages" aria-label="{{ __('dms.locale.menu') }}">
            @foreach (\App\Settings\Locales::codes() as $code)
                @if ($code === app()->getLocale())
                    <span class="login-language-current" lang="{{ $code }}" aria-current="true">{{ \App\Settings\Locales::name($code) }}</span>
                @else
                    <button type="button" class="login-language" lang="{{ $code }}" data-locale="{{ $code }}" @click="chooseLocale(@js($code))">{{ \App\Settings\Locales::name($code) }}</button>
                @endif
            @endforeach
        </nav>
    </div>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function loginForm() {
        return {
            email: '', password: '', error: '', busy: false,
            async submit() {
                this.busy = true; this.error = '';
                try {
                    const r = await fetch(dms.api + '/login', {method: 'POST', headers: dms.headers(), body: JSON.stringify({email: this.email, password: this.password, device_name: 'web'})});
                    if (!r.ok) {
                        this.error = r.status === 429 ? @js(__('dms.auth.too_many_attempts')) : (r.status === 401 ? @js(__('dms.auth.invalid_credentials')) : (r.status === 403 ? @js(__('dms.auth.deactivated')) : @js(__('dms.auth.check_input'))));
                        return;
                    }
                    const body = await r.json().catch(() => null);
                    const locale = body && body.user ? body.user.locale : null;
                    if (locale) dms.setLocaleCookie(locale);
                    window.location = @js(route('dashboard'));
                } catch (e) { this.error = @js(__('dms.common.network_error')); } finally { this.busy = false; }
            },
            chooseLocale(code) {
                dms.setLocaleCookie(code);
                window.location.reload();
            },
        };
    }

    dms.register({loginForm});
</script>
@endpush
