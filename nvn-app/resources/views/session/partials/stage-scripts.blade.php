{{-- The stage's size controls and the Daily call. Include inside @push('scripts'), only when the call is live. --}}
{{-- Daily Prebuilt. The URL comes from config so the CDN/version is swappable
     and so no literal @ ends up in this template. --}}
<script crossorigin src="{{ config('video.daily.js_url') }}"></script>
<script>
/*
 * Stage size controls.
 *
 * Deliberately separate from the Daily setup below and running first: if the
 * video library fails to load, the call is dead but nothing here needs to be,
 * and the reverse — a browser with no Fullscreen API — must not stop a call
 * from starting.
 *
 * Maximize is ours and always available: fixed over the page, still the same
 * page, so the notary's verification form is one click away. Full screen is the
 * browser's and only offered where it exists. Daily Prebuilt keeps its own
 * fullscreen button inside the iframe for the video area alone.
 */
(function () {
    var stage = document.getElementById('video-stage');
    var tools = document.getElementById('stage-tools');
    if (!stage || !tools) { return; }

    var maximizeBtn  = tools.querySelector('[data-stage-maximize]');
    var fullscreenBtn = tools.querySelector('[data-stage-fullscreen]');

    function setState(button, on, label) {
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        button.querySelector('.tool-label').textContent = label;
        button.title = label;
    }

    // ── Maximize ─────────────────────────────────────────────────────
    function isMaximized() { return stage.classList.contains('is-maximized'); }

    function setMaximized(on) {
        stage.classList.toggle('is-maximized', on);
        // Without this the page behind keeps scrolling under the overlay.
        document.body.classList.toggle('stage-is-maximized', on);
        setState(maximizeBtn, on, on ? 'Minimize' : 'Maximize');
    }

    maximizeBtn.addEventListener('click', function () { setMaximized(!isMaximized()); });

    // ── Full screen ──────────────────────────────────────────────────
    var canFullscreen = !!(stage.requestFullscreen || stage.webkitRequestFullscreen);

    function fullscreenElement() {
        return document.fullscreenElement || document.webkitFullscreenElement || null;
    }

    if (canFullscreen) {
        fullscreenBtn.hidden = false;

        fullscreenBtn.addEventListener('click', function () {
            if (fullscreenElement() === stage) {
                (document.exitFullscreen || document.webkitExitFullscreen).call(document);

                return;
            }

            // Two overlays at once is one too many — going full screen from a
            // maximized stage drops the maximized state on the way in.
            if (isMaximized()) { setMaximized(false); }

            var request = stage.requestFullscreen || stage.webkitRequestFullscreen;
            var result = request.call(stage);

            // Safari's older form returns nothing; only a real promise can reject.
            if (result && typeof result.catch === 'function') {
                result.catch(function () { setMaximized(true); });
            }
        });

        // The browser can leave fullscreen without us — Escape, the OS, another
        // element taking it — so the label follows the document, not the click.
        ['fullscreenchange', 'webkitfullscreenchange'].forEach(function (event) {
            document.addEventListener(event, function () {
                setState(fullscreenBtn, fullscreenElement() === stage,
                    fullscreenElement() === stage ? 'Exit full screen' : 'Full screen');
            });
        });
    }

    // Escape gets you out of the maximized stage too, because every other
    // full-window thing on the web works that way. Fullscreen is the browser's
    // to close and is left alone here.
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && isMaximized() && !fullscreenElement()) {
            setMaximized(false);
        }
    });

    // Sets the tooltips as well as the labels, so a button that is only an icon
    // on a narrow screen still says what it does.
    setState(maximizeBtn, false, 'Maximize');
    if (canFullscreen) { setState(fullscreenBtn, false, 'Full screen'); }

    tools.hidden = false;
})();
</script>
<script>
(function () {
    var mount = document.getElementById('video-mount');
    if (!mount) { return; }

    function message(text, buttonLabel, onClick) {
        mount.innerHTML = '';
        var box = document.createElement('div');
        box.className = 'stage-msg';
        var p = document.createElement('p');
        p.textContent = text;
        box.appendChild(p);
        if (buttonLabel) {
            var button = document.createElement('button');
            button.type = 'button';
            button.textContent = buttonLabel;
            button.addEventListener('click', onClick);
            box.appendChild(button);
        }
        mount.appendChild(box);
    }

    var credentials;
    try {
        credentials = JSON.parse(mount.dataset.credentials);
    } catch (e) {
        message('The call could not be set up. Please refresh the page.');
        return;
    }

    if (typeof window.DailyIframe === 'undefined') {
        message('The video library could not be loaded. Check your connection and refresh.',
            'Reload', function () { window.location.reload(); });
        return;
    }

    var frame = window.DailyIframe.createFrame(mount, {
        showLeaveButton: true,
        showFullscreenButton: true,
        iframeStyle: { width: '100%', height: '100%', border: '0' }
    });

    // Rejoining needs a fresh meeting token, so the page is reloaded rather
    // than the old one replayed.
    frame.on('left-meeting', function () {
        frame.destroy();
        message('You have left the call.', 'Rejoin', function () { window.location.reload(); });
    });

    frame.on('error', function (event) {
        frame.destroy();
        message((event && event.errorMsg) ? event.errorMsg : 'The call ended unexpectedly.',
            'Try again', function () { window.location.reload(); });
    });

    frame.join({
        url: credentials.url,
        token: credentials.token,
        userName: credentials.userName
    });
})();
</script>
