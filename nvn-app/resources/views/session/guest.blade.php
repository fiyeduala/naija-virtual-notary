@extends('layouts.app', ['title' => 'Join the verification call'])

{{--
    The guest link: a second signatory, a witness or an interpreter joining a
    call they are not booked on. First a name, then the call. Nothing about
    the request is shown beyond what someone invited to it would expect to
    know — the reference and who the notary is. Never the documents.
--}}

@push('styles')
<style>
:root { --page-w: 1000px; }
@include('session.partials.stage-styles')
.guest-grid { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 18px; align-items: start; }
@media (max-width: 900px) { .guest-grid { grid-template-columns: 1fr; } }
.guest-card { max-width: 460px; margin: 0 auto; padding: 24px; }
.guest-card h2 { font-size: 17px; margin-bottom: 6px; }
.guest-card p { font-size: 13.5px; color: var(--muted); line-height: 1.6; }
.guest-note { font-size: 12.5px; color: var(--muted); line-height: 1.55; margin-top: 12px; }
</style>
@endpush

@section('content')
<div class="page-hd">
    <div class="page-hd-inner">
        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
            <h1>Verification call</h1>
            <span class="pill" style="background:rgba(255,255,255,.12); color:#fff;">{{ $request->reference }}</span>
        </div>
        <div class="sub">
            You were invited to join this call
            @if ($request->notary?->user)
                with notary {{ $request->notary->user->full_name }}
            @endif
        </div>
    </div>
</div>

<div class="shell">
    @if (! $stage)
        <form method="POST" action="{{ route('session.guest.join', $token) }}" class="card guest-card">
            @csrf
            <h2>Who is joining?</h2>
            <p>Type your full name as it appears on your ID. The notary sees it on your video tile.</p>

            {{-- A validation error shows in the layout's own error box. --}}
            <div style="margin-top:14px;">
                <label for="guest-name">Your name</label>
                <input id="guest-name" name="name" type="text" maxlength="60" autocomplete="name"
                       value="{{ old('name') }}" required autofocus>
            </div>

            <button class="btn btn-block" type="submit" style="margin-top:14px;">
                <x-heroicon-o-video-camera style="width:15px;height:15px;"/>
                Join the call
            </button>

            <p class="guest-note">
                Your browser will ask to use your camera and microphone. The call is
                for identity verification and is not recorded. Have your ID with you
                in case the notary asks to see it.
            </p>
        </form>
    @else
        <div class="guest-grid">
            @include('session.partials.stage', ['credentials' => $credentials, 'isNotary' => false])

            <div class="card" style="padding:18px 20px;">
                <h2 style="font-size:12px; text-transform:uppercase; letter-spacing:.06em; color:var(--muted); font-weight:600; margin-bottom:12px;">You are joining as</h2>
                <div style="font-weight:600;">{{ $guest->name }}</div>
                <p class="guest-note">
                    Please stay on the call until the notary says you are done. If the
                    notary needs to see your ID, hold it up to the camera.
                </p>
                <p class="guest-note">
                    If the call drops, reload this page to rejoin. Closing the page
                    leaves the call.
                </p>
            </div>
        </div>
    @endif
</div>
@endsection

@if ($stage && ! empty($credentials['token']) && ! empty($credentials['url']))
@push('scripts')
@include('session.partials.stage-scripts')
@endpush
@endif
