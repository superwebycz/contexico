@extends('layouts.app')
@section('title', __('dms.users.password_title'))
@section('active', 'password')
@section('content')
<div x-data="passwordPage()">
    <div class="toolbar"><h2>{{ __('dms.users.password_title') }}</h2></div>
    @if (auth()->user()?->must_change_password)
        <div class="soon" id="password-forced">{{ __('dms.users.password_forced') }}</div>
    @endif
    <div class="error" x-show="error" x-text="error" x-cloak></div>
    <div class="success" x-show="message" x-text="message" x-cloak></div>
    <form class="form-panel" id="password-form" @submit.prevent="save()">
        <label for="current-password">{{ __('dms.users.current_password') }}</label>
        <input type="password" id="current-password" autocomplete="current-password" x-model="form.current_password" required>
        <div class="field-error" x-show="errors.current_password" x-text="errors.current_password && errors.current_password[0]" x-cloak></div>
        <label for="new-password">{{ __('dms.users.new_password') }}</label>
        <input type="password" id="new-password" autocomplete="new-password" x-model="form.password" required>
        <p class="hint">{{ __('dms.users.password_rules', ['min' => config('contexico.users.password_min_length')]) }}</p>
        <div class="field-error" x-show="errors.password" x-text="errors.password && errors.password.join(' ')" x-cloak></div>
        <label for="confirm-password">{{ __('dms.users.confirm_password') }}</label>
        <input type="password" id="confirm-password" autocomplete="new-password" x-model="form.password_confirmation" required>
        <button type="submit" :disabled="busy">{{ __('dms.users.change_password') }}</button>
    </form>
</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function passwordPage() {
        const t = @js(['changed' => __('dms.users.password_changed'), 'saveFailed' => __('dms.common.save_failed'), 'network' => __('dms.common.network_error'), 'tooMany' => __('dms.auth.too_many_attempts')]);
        const blank = () => ({current_password: '', password: '', password_confirmation: ''});
        return {
            form: blank(), errors: {}, busy: false, error: '', message: '',
            async save() {
                this.busy = true; this.error = ''; this.message = ''; this.errors = {};
                try {
                    const r = await dms.request('PUT', '/me/password', this.form);
                    if (r.status === 422) { this.errors = r.data.errors || {}; this.error = t.saveFailed; return; }
                    if (r.status === 429) { this.error = t.tooMany; return; }
                    if (!r.ok) { this.error = t.saveFailed; return; }
                    this.form = blank(); this.message = t.changed;
                    setTimeout(() => { window.location = @js(route('dashboard')); }, 1500);
                } catch (e) { this.error = t.network; } finally { this.busy = false; }
            },
        };
    }

    dms.register({passwordPage});
</script>
@endpush
