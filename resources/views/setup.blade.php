@extends('layouts.base')
@section('title', __('dms.setup.title'))
@section('body')
<div class="center" x-data="setupForm">
    <div class="login-stack">
        <nav class="login-languages setup-languages" aria-label="{{ __('dms.locale.menu') }}">
            @foreach (\App\Settings\Locales::codes() as $code)
                @if ($code === app()->getLocale())
                    <span class="login-language-current" lang="{{ $code }}" aria-current="true">{{ \App\Settings\Locales::name($code) }}</span>
                @else
                    <button type="button" class="login-language" lang="{{ $code }}" data-locale="{{ $code }}" @click="chooseLocale(@js($code))">{{ \App\Settings\Locales::name($code) }}</button>
                @endif
            @endforeach
        </nav>
        <form class="box" id="setup-form" @submit.prevent="submit">
            <h1>{{ config('app.name') }}</h1>
            <p>{{ __('dms.setup.intro') }}</p>
            <p class="hint">{{ __('dms.setup.language_hint') }}</p>
            <div class="error" x-show="error" x-text="error" x-cloak></div>
            <label for="setup-name">{{ __('dms.setup.name') }}</label>
            <input id="setup-name" type="text" x-model="form.name" required autofocus maxlength="255" autocomplete="name">
            <div class="field-error" x-show="errors.name" x-text="first('name')" x-cloak></div>
            <label for="setup-email">{{ __('dms.auth.email') }}</label>
            <input id="setup-email" type="email" x-model="form.email" required maxlength="255" autocomplete="username">
            <p class="hint">{{ __('dms.setup.email_hint') }}</p>
            <div class="field-error" x-show="errors.email" x-text="first('email')" x-cloak></div>
            <label for="setup-password">{{ __('dms.auth.password') }}</label>
            <input id="setup-password" type="password" x-model="form.password" required autocomplete="new-password">
            <p class="hint">{{ __('dms.users.password_rules', ['min' => config('contexico.users.password_min_length')]) }}</p>
            <div class="field-error" x-show="errors.password" x-text="first('password')" x-cloak></div>
            <label for="setup-password-again">{{ __('dms.setup.password_again') }}</label>
            <input id="setup-password-again" type="password" x-model="form.password_confirmation" required autocomplete="new-password">
            <button type="submit" id="setup-submit" :disabled="busy">{{ __('dms.setup.submit') }}</button>
        </form>
    </div>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function setupForm() {
        const t = @js(['check' => __('dms.auth.check_input'), 'tooMany' => __('dms.auth.too_many_attempts'), 'failed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error')]);
        return {
            form: {locale: @js(app()->getLocale()), name: '', email: '', password: '', password_confirmation: ''}, errors: {}, error: '', busy: false,
            first(field) { return this.errors[field] ? this.errors[field].join(' ') : ''; },
            async submit() {
                this.busy = true; this.error = ''; this.errors = {};
                try {
                    const r = await fetch(dms.api + '/setup', {method: 'POST', headers: dms.headers(), body: JSON.stringify(this.form)});
                    if (r.status === 201) { dms.setLocaleCookie(this.form.locale); window.location = @js(route('dashboard')); return; }
                    if (r.status === 409) { window.location = dms.loginUrl; return; }
                    if (r.status === 419) { window.location.reload(); return; }
                    const data = await r.json().catch(() => null);
                    if (r.status === 422) { this.errors = data && data.errors ? data.errors : {}; this.error = t.check; return; }
                    this.error = r.status === 429 ? t.tooMany : t.failed;
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
            chooseLocale(code) {
                dms.setLocaleCookie(code);
                window.location.reload();
            },
        };
    }

    dms.register({setupForm});
</script>
@endpush
