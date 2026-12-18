@extends('layouts.base')
@section('title', __('dms.auth.logout_title'))
@section('body')
<div class="center" x-data="logoutPage">{{ __('dms.auth.logging_out') }}</div>
@endsection
@push('scripts')
<script nonce="{{ $cspNonce }}">
    function logoutPage() {
        return {
            async init() {
                try { await fetch(dms.api + '/logout', {method: 'POST', headers: dms.headers()}); } catch (e) {}
                window.location = dms.loginUrl;
            },
        };
    }

    dms.register({logoutPage});
</script>
@endpush
