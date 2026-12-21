{{--
    The video stage: the live call, or the preview card that stands in for it.
    Shared by the call screen (session.join) and the guest link (session.guest).
    Needs $credentials from a VideoProvider and $isNotary for the wording.
--}}
{{-- ── Video stage ─────────────────────────────────────── --}}
@php
    // A live call needs both halves. Anything else is preview mode, and
    // the notary can still verify from the uploaded ID.
    $live = ! empty($credentials['token']) && ! empty($credentials['url']);

    // Matches the reasons DailyVideoProvider hands back. The manual
    // provider sends none, which lands on the default.
    $reason = $credentials['unavailable'] ?? null;

    // A guest has uploaded no ID and verifies nothing, so the client's
    // wording below would tell them something untrue.
    if (($credentials['role'] ?? null) === 'guest' && in_array($reason, ['not_configured', 'unreachable'], true)) {
        $reason = 'guest_down';
    }

    [$previewTitle, $previewNote] = match ($reason) {
        'not_configured' => ['Video not connected yet', $isNotary
            ? 'Add your Daily.co API key and domain to .env, then run php artisan nvn:video-check. Until then you can still verify from the uploaded ID.'
            : 'Your notary will verify your identity from the ID you uploaded. Nothing is needed from you here.'],
        'unreachable' => ['Could not reach the video service', $isNotary
            ? 'Refresh to try again. If it keeps failing, verify from the uploaded ID — that is equally valid, and the reason is in the application log.'
            : 'Please refresh in a moment. If it still will not connect, your notary can verify from the ID you uploaded instead.'],
        'guest_down' => ['The call is not available right now',
            'Please refresh in a moment. If it still will not connect, let the person who sent you the link know.'],
        'guests_unsupported' => ['Video is not open to guests',
            'This call is not running on a video service that guests can join. Please let the person who sent you the link know.'],
        default => ['Video preview mode',
            'No video provider is connected yet. Once one is configured the live call appears here — the rest of the flow works now.'],
    };
@endphp
<div class="stage" id="video-stage">
    <div class="stage-screen @if ($live) is-live @endif">
        @if ($live)
            {{-- {{ }} escapes the quotes, so the JSON survives the attribute intact. --}}
            <div id="video-mount" data-credentials="{{ json_encode($credentials, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}"></div>
        @else
            <div class="stage-preview">
                <div class="icon">
                    <x-heroicon-o-video-camera style="width:22px;height:22px;"/>
                </div>
                <h2>{{ $previewTitle }}</h2>
                <p>{{ $previewNote }}</p>
                <span class="stage-room">Room · {{ $credentials['room'] ?? $credentials['channel'] ?? '' }}</span>
            </div>
        @endif
    </div>
    <div class="stage-bar">
        @if ($live)
            <span class="live-dot"></span>
        @else
            <x-heroicon-o-lock-closed style="width:13px;height:13px;"/>
        @endif
        <span class="bar-note">This call is for identity verification only and is not recorded.</span>

        @if ($live)
            {{-- Hidden until the script wires them up: a button that does
                 nothing is worse than no button, and the fullscreen one
                 is removed outright where the browser has no API for it. --}}
            <div class="stage-tools" id="stage-tools" hidden>
                <button type="button" class="stage-tool" data-stage-maximize aria-pressed="false">
                    <span class="tool-out"><x-heroicon-o-arrows-pointing-out/></span>
                    <span class="tool-in"><x-heroicon-o-arrows-pointing-in/></span>
                    <span class="tool-label">Maximize</span>
                </button>
                <button type="button" class="stage-tool" data-stage-fullscreen aria-pressed="false" hidden>
                    <span class="tool-out"><x-heroicon-o-tv/></span>
                    <span class="tool-in"><x-heroicon-o-x-mark/></span>
                    <span class="tool-label">Full screen</span>
                </button>
            </div>
        @endif
    </div>
</div>

