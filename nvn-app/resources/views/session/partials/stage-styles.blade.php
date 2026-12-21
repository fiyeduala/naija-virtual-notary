{{-- The video stage's CSS. Shared by the call screen and the guest's view of it. --}}
/* ── Video stage ───────────────────────────────────────────────── */
.stage {
    background: #0e1116;
    border: 1px solid #1c222b;
    border-radius: var(--radius-lg);
    overflow: hidden;
}
.stage-screen {
    position: relative;
    aspect-ratio: 16 / 10;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 32px 28px;
    text-align: center;
}
@media (max-width: 560px) { .stage-screen { aspect-ratio: 4 / 3; padding: 24px 18px; } }

.stage-preview { max-width: 380px; }
.stage-preview .icon {
    width: 46px; height: 46px;
    margin: 0 auto 14px;
    border-radius: 50%;
    background: rgba(84,180,53,.14);
    border: 1px solid rgba(84,180,53,.3);
    display: flex; align-items: center; justify-content: center;
    color: #78d44a;
}
.stage-preview h2 { color: #fff; font-size: 15px; margin-bottom: 6px; }
.stage-preview p { color: rgba(255,255,255,.5); font-size: 13px; line-height: 1.6; }
.stage-room {
    display: inline-block;
    margin-top: 14px;
    padding: 5px 12px;
    border-radius: 6px;
    background: rgba(255,255,255,.07);
    border: 1px solid rgba(255,255,255,.1);
    font-size: 11.5px;
    color: rgba(255,255,255,.62);
    letter-spacing: .02em;
}
/* A live call fills the stage edge to edge; the preview keeps its padding. */
.stage-screen.is-live { padding: 0; }
#video-mount { position: absolute; inset: 0; }
#video-mount iframe { width: 100%; height: 100%; border: 0; display: block; }
.stage-msg {
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 12px; height: 100%; padding: 28px; text-align: center;
    color: rgba(255,255,255,.6); font-size: 13px; line-height: 1.6;
}
.stage-msg button {
    padding: 9px 18px; border-radius: 8px; cursor: pointer;
    border: 1px solid rgba(120,212,74,.45); background: rgba(84,180,53,.16);
    color: #9ae06f; font: inherit; font-weight: 600; font-size: 13px;
}
.stage-msg button:hover { background: rgba(84,180,53,.26); }

.stage-bar {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 11px 16px;
    border-top: 1px solid #1c222b;
    background: #12161d;
    font-size: 12px;
    color: rgba(255,255,255,.5);
}
.stage-bar svg { flex-shrink: 0; color: rgba(255,255,255,.35); }
.stage-bar .bar-note { min-width: 0; }
.live-dot {
    width: 7px; height: 7px; border-radius: 50%;
    background: #78d44a; flex-shrink: 0;
    box-shadow: 0 0 0 3px rgba(120,212,74,.18);
}

/* ── Stage size controls ───────────────────────────────────────── */
/* Opt-in, both ways: the call starts at its normal size and the notary
   or client chooses to grow it. Nothing here changes the call itself —
   it is the same iframe either way. */
.stage-tools { margin-left: auto; display: flex; gap: 6px; flex-shrink: 0; }
/* An author display rule beats the UA's [hidden], so hidden has to be said
   again here or the buttons show before the script has wired them up. */
.stage-tools[hidden], .stage-tool[hidden] { display: none; }
.stage-tool {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 5px 10px; border-radius: 7px; cursor: pointer;
    border: 1px solid rgba(255,255,255,.14);
    background: rgba(255,255,255,.06);
    color: rgba(255,255,255,.72);
    font: inherit; font-size: 12px; font-weight: 500;
    white-space: nowrap;
    transition: background .15s, color .15s, border-color .15s;
}
.stage-tool:hover { background: rgba(255,255,255,.13); color: #fff; border-color: rgba(255,255,255,.25); }
.stage-tool svg { width: 14px; height: 14px; color: inherit; }
/* One button, two states — the icon flips with aria-pressed so the
   control always shows the way out of wherever you are. */
.stage-tool .tool-out { display: inline-flex; }
.stage-tool .tool-in  { display: none; }
.stage-tool[aria-pressed="true"] .tool-out { display: none; }
.stage-tool[aria-pressed="true"] .tool-in  { display: inline-flex; }
@media (max-width: 560px) {
    .stage-tool .tool-label { display: none; }
    .stage-tool { padding: 6px 9px; }
}

/* Maximized: the stage covers the window without leaving the page, so
   the notary is one click from the verification form again. */
.stage.is-maximized {
    position: fixed;
    inset: 0;
    /* Above the sticky navbar, which sits at 200. */
    z-index: 300;
    border: 0;
    border-radius: 0;
    display: flex;
    flex-direction: column;
}
.stage.is-maximized .stage-screen,
.stage:fullscreen .stage-screen {
    flex: 1 1 auto;
    aspect-ratio: auto;
    min-height: 0;
    padding: 0;
}
.stage:fullscreen { display: flex; flex-direction: column; background: #0e1116; }
body.stage-is-maximized { overflow: hidden; }

