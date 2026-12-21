@extends('layouts.app', ['title' => 'Verification call'])

@push('styles')
<style>:root { --page-w: 1000px; }</style>
@endpush

@push('styles')
<style>
.call-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 340px;
    gap: 18px;
    align-items: start;
}
@media (max-width: 900px) { .call-grid { grid-template-columns: 1fr; } }

@include('session.partials.stage-styles')

/* ── Side panel ────────────────────────────────────────────────── */
.side-card + .side-card { margin-top: 14px; }
.side-card h2 {
    font-size: 12px;
    text-transform: uppercase;
    letter-spacing: .06em;
    color: var(--muted);
    font-weight: 600;
    margin-bottom: 12px;
}
.meta-row {
    display: flex;
    justify-content: space-between;
    gap: 14px;
    padding: 7px 0;
    font-size: 13px;
    border-bottom: 1px solid var(--line);
}
.meta-row:last-child { border-bottom: none; padding-bottom: 0; }
.meta-row dt { color: var(--muted); flex-shrink: 0; }
.meta-row dd { font-weight: 500; text-align: right; word-break: break-word; }

/* ── Verification choices ──────────────────────────────────────── */
.choice {
    display: flex;
    gap: 10px;
    align-items: flex-start;
    padding: 12px 13px;
    border: 1.5px solid var(--line);
    border-radius: var(--radius-sm);
    cursor: pointer;
    font-weight: 400;
    margin: 0 0 9px;
    transition: border-color .15s, background .15s;
}
.choice:hover { border-color: var(--brand); background: var(--brand-light); }
.choice:has(input:checked) { border-color: var(--brand); background: var(--brand-light); }
.choice input { width: auto; margin-top: 3px; flex-shrink: 0; accent-color: var(--brand); }
.choice .label { font-size: 13px; font-weight: 500; display: block; line-height: 1.4; }
.choice .hint  { font-size: 12px; color: var(--muted); display: block; margin-top: 2px; line-height: 1.45; }

.wait-note {
    display: flex;
    gap: 10px;
    align-items: flex-start;
    padding: 13px 14px;
    border-radius: var(--radius-sm);
    background: var(--brand-light);
    border: 1px solid rgba(84,180,53,.3);
    font-size: 13px;
    line-height: 1.55;
}
.wait-note svg { flex-shrink: 0; margin-top: 1px; color: var(--brand-dark); }
</style>
@endpush

@section('content')
@php
    $viewer = auth()->user();

    // notary.requests.show is scoped to the assigned notary, so an admin acting as
    // fallback goes to their own dashboard rather than hitting a 403.
    $isAssignedNotary = $viewer->notaryProfile && $request->notary_id === $viewer->notaryProfile->id;

    if (! $isNotary) {
        $backRoute = route('client.dashboard');
        $backLabel = 'Back to dashboard';
    } elseif ($isAssignedNotary) {
        $backRoute = route('notary.requests.show', $request);
        $backLabel = 'Back to request';
    } else {
        $backRoute = route('dashboard');
        $backLabel = 'Back to dashboard';
    }
@endphp

<div class="page-hd">
    <div class="page-hd-inner">
        <a href="{{ $backRoute }}" class="page-back">
            <x-heroicon-o-arrow-left style="width:13px;height:13px;"/>
            {{ $backLabel }}
        </a>
        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
            <h1>Verification call</h1>
            <span class="pill" style="background:rgba(255,255,255,.12); color:#fff;">{{ $request->reference }}</span>
        </div>
        <div class="sub">{{ $session->scheduled_start_at?->format('l, j M Y · g:i A') ?? 'No fixed time — starting on demand' }}</div>
    </div>
</div>

<div class="shell">
    <div class="call-grid">

        {{-- ── Video stage ─────────────────────────────────────── --}}
        @include('session.partials.stage', ['credentials' => $credentials, 'isNotary' => $isNotary])

        {{-- ── Side panel ──────────────────────────────────────── --}}
        <div>
            <div class="card side-card" style="padding:18px 20px;">
                <h2>Session details</h2>
                <dl style="margin:0;">
                    <div class="meta-row">
                        <dt>Reference</dt>
                        <dd>{{ $request->reference }}</dd>
                    </div>
                    <div class="meta-row">
                        <dt>{{ $isNotary ? 'Client' : 'Notary' }}</dt>
                        <dd>{{ $isNotary ? $request->client->full_name : ($request->notary?->user?->full_name ?? 'Assigning…') }}</dd>
                    </div>
                    @if ($request->service)
                    <div class="meta-row">
                        <dt>Service</dt>
                        <dd>{{ $request->service->service_type }}</dd>
                    </div>
                    @endif
                    <div class="meta-row">
                        <dt>Scheduled</dt>
                        <dd>{{ $session->scheduled_start_at?->format('j M · g:i A') ?? 'On demand' }}</dd>
                    </div>
                </dl>

                <a class="btn btn-ghost btn-block btn-sm" style="margin-top:14px; justify-content:center;"
                   href="{{ route('messages.show', $request) }}">
                    <x-heroicon-o-chat-bubble-left-right style="width:14px;height:14px;"/>
                    Message {{ $isNotary ? 'the client' : 'your notary' }}
                </a>
            </div>

            {{-- ── Invite others: the guest link ──────────────────── --}}
            @if (\App\Http\Controllers\Session\GuestLinkController::joinable($request, $session))
                @php
                    $guestUrl = $session->guest_token ? route('session.guest', $session->guest_token) : null;
                    $guests   = $session->guests()->latest('joined_at')->latest('id')->limit(10)->get();
                @endphp
                <div class="card side-card" style="padding:18px 20px;">
                    <h2>Invite others</h2>

                    @if ($guestUrl)
                        <p class="text-sm muted" style="margin:0 0 10px; font-size:12.5px; line-height:1.5;">
                            Anyone with this link can join this call (not the documents) until it is over.
                            Send it only to the people who need to be here.
                        </p>
                        <div style="display:flex; gap:6px;">
                            <input type="text" readonly value="{{ $guestUrl }}" id="guest-url"
                                   style="flex:1; min-width:0; font-size:12px;" onfocus="this.select()">
                            <button type="button" class="btn btn-sm" data-copy-guest-url title="Copy link">
                                <x-heroicon-o-clipboard-document style="width:14px;height:14px;"/>
                                <span data-copy-label>Copy</span>
                            </button>
                        </div>
                        <div style="display:flex; gap:6px; flex-wrap:wrap; margin-top:8px;">
                            <button type="button" class="btn btn-ghost btn-sm" data-share-guest-url hidden>
                                <x-heroicon-o-share style="width:13px;height:13px;"/> Share
                            </button>
                            <form method="POST" action="{{ route('session.guest-link', $request) }}"
                                  onsubmit="return confirm('Make a new link? The current one will stop working.');">
                                @csrf
                                <button class="btn btn-ghost btn-sm" type="submit">New link</button>
                            </form>
                            <form method="POST" action="{{ route('session.guest-link.revoke', $request) }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-ghost btn-sm" type="submit" style="color:var(--danger);">Turn off</button>
                            </form>
                        </div>
                    @else
                        <p class="text-sm muted" style="margin:0 0 12px; font-size:12.5px; line-height:1.5;">
                            Need a second signatory, a witness or an interpreter on the call? Make a link and send it to them.
                            They type their name and join. No account needed.
                        </p>
                        <form method="POST" action="{{ route('session.guest-link', $request) }}">
                            @csrf
                            <button class="btn btn-ghost btn-block btn-sm" type="submit" style="justify-content:center;">
                                <x-heroicon-o-user-plus style="width:14px;height:14px;"/>
                                Make a guest link
                            </button>
                        </form>
                    @endif

                    @if ($guests->isNotEmpty())
                        <div style="margin-top:14px; font-size:12px; color:var(--muted); font-weight:600;">Joined on the link</div>
                        <ul style="list-style:none; margin:6px 0 0; padding:0; font-size:13px;">
                            @foreach ($guests as $g)
                                <li style="display:flex; justify-content:space-between; gap:10px; padding:4px 0; border-bottom:1px solid var(--line);">
                                    <span style="word-break:break-word;">{{ $g->name }}</span>
                                    <span class="muted" style="font-size:12px; flex-shrink:0;">{{ $g->joined_at->format('g:i A') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            @if ($isNotary)
                <form method="POST" action="{{ route('session.verify', $request) }}" class="card side-card" style="padding:18px 20px;">
                    @csrf
                    <h2>Confirm the client's identity</h2>

                    <label class="choice">
                        <input type="radio" name="method" value="live_visual" checked>
                        <span>
                            <span class="label">Verified live on camera</span>
                            <span class="hint">I checked the client's ID during this call.</span>
                        </span>
                    </label>

                    <label class="choice">
                        <input type="radio" name="method" value="uploaded_id">
                        <span>
                            <span class="label">Uploaded ID is sufficient</span>
                            <span class="hint">The document on file meets the requirement.</span>
                        </span>
                    </label>

                    <p class="text-sm muted" style="margin:2px 0 14px; font-size:12px; line-height:1.5;">
                        Either is valid — this is your professional judgement, and it is recorded in the audit trail.
                    </p>

                    <button class="btn btn-block" type="submit">
                        <x-heroicon-o-check-circle style="width:15px;height:15px;"/>
                        Confirm &amp; proceed to notarize
                    </button>
                </form>
            @else
                <div class="card side-card" style="padding:18px 20px;">
                    <h2>What happens next</h2>
                    <div class="wait-note">
                        <x-heroicon-o-identification style="width:17px;height:17px;"/>
                        <span>Please stay on the call while the notary verifies your identity. Have your ID ready to show on camera if asked.</span>
                    </div>
                </div>
            @endif
        </div>

    </div>
</div>
@endsection

@push('scripts')
<script>
/* Copy and share for the guest link. The share sheet is offered only where
   the browser has one, which on a phone is how the link gets to WhatsApp. */
(function () {
    var input = document.getElementById('guest-url');
    if (!input) { return; }

    var copyBtn  = document.querySelector('[data-copy-guest-url]');
    var shareBtn = document.querySelector('[data-share-guest-url]');

    copyBtn.addEventListener('click', function () {
        var label = copyBtn.querySelector('[data-copy-label]');
        function done() { label.textContent = 'Copied'; setTimeout(function () { label.textContent = 'Copy'; }, 1800); }

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(input.value).then(done, function () { input.select(); });
        } else {
            input.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
        }
    });

    if (navigator.share) {
        shareBtn.hidden = false;
        shareBtn.addEventListener('click', function () {
            navigator.share({
                title: 'Join the verification call',
                text: 'You have been invited to a notarization video call. Open this link and type your name to join:',
                url: input.value
            }).catch(function () {});
        });
    }
})();
</script>
@endpush

@if (! empty($credentials['token']) && ! empty($credentials['url']))
@push('scripts')
@include('session.partials.stage-scripts')
@endpush
@endif
