@extends('layouts.app', ['title' => 'Notarize document'])

@push('styles')
<style>:root { --page-w: 1000px; }</style>
@endpush

@push('styles')
<style>
.tool-active { background: var(--brand-light) !important; border-color: var(--brand) !important; color: var(--brand-dark) !important; }

/* ── Placed item ───────────────────────────────────────────────── */
.nvn-placement {
    position: absolute;
    box-sizing: border-box;
    cursor: move;
    user-select: none;
    -webkit-user-select: none;
    touch-action: none;
    border: 1.5px dashed rgba(84,180,53,.7);
    border-radius: 3px;
    z-index: 5;
    transition: box-shadow .12s, border-color .12s;
}
.nvn-placement:hover { border-color: var(--brand); box-shadow: 0 0 0 2px rgba(84,180,53,.35); z-index: 10; }
.nvn-placement.is-selected {
    border-style: solid;
    border-color: var(--brand);
    box-shadow: 0 0 0 2px rgba(84,180,53,.45);
    z-index: 20;
}
.nvn-placement.is-broken {
    display: flex; align-items: center; justify-content: center;
    background: rgba(255,200,200,.75);
    font-size: 11px;
}

.nvn-placement-img {
    display: block;
    width: 100%; height: 100%;
    object-fit: contain;      /* mirrors the PDF's fitbox — never distorts a stamp */
    pointer-events: none;
}
.nvn-placement--text {
    display: flex; align-items: center;
    padding: 2px 7px;
    background: rgba(255,252,180,.9);
    /* No overflow:hidden here — it would clip the × button and the corner handles,
       which sit outside the box. The inner span does the clipping instead. */
}
.nvn-placement-text {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    font-family: inherit;
    font-weight: 600;
    line-height: 1.1;
    white-space: nowrap;
    pointer-events: none;
}

/* ── Delete button ─────────────────────────────────────────────── */
.nvn-placement .del-btn {
    position: absolute; top: -9px; right: -9px;
    width: 18px; height: 18px;
    background: var(--danger); color: #fff;
    border-radius: 50%; border: none; cursor: pointer;
    font-size: 11px; font-weight: 700; line-height: 1;
    display: none; align-items: center; justify-content: center;
    padding: 0; z-index: 2;
}
.nvn-placement:hover .del-btn,
.nvn-placement.is-selected .del-btn { display: flex; }

/* ── Resize handles ────────────────────────────────────────────── */
.nvn-handle {
    position: absolute;
    width: 11px; height: 11px;
    background: #fff;
    border: 1.5px solid var(--brand);
    border-radius: 2px;
    display: none;
    z-index: 3;
    touch-action: none;
}
.nvn-placement:hover .nvn-handle,
.nvn-placement.is-selected .nvn-handle { display: block; }
.nvn-handle--nw { top: -6px; left:  -6px; cursor: nwse-resize; }
.nvn-handle--ne { top: -6px; right: -6px; cursor: nesw-resize; }
.nvn-handle--sw { bottom: -6px; left:  -6px; cursor: nesw-resize; }
.nvn-handle--se { bottom: -6px; right: -6px; cursor: nwse-resize; }

/* ── Toolbar help text ─────────────────────────────────────────── */
.editor-help {
    margin-top: 12px;
    padding-top: 12px;
    border-top: 1px solid var(--line);
    display: grid;
    gap: 5px;
}
.editor-help p { margin: 0; font-size: 12px; color: var(--muted); line-height: 1.55; }
.editor-help strong { color: var(--ink); font-weight: 600; }
.editor-help kbd {
    display: inline-block;
    padding: 1px 5px;
    border: 1px solid var(--line);
    border-bottom-width: 2px;
    border-radius: 4px;
    background: #fff;
    font-family: inherit;
    font-size: 11px;
    font-weight: 600;
    color: var(--ink);
}

/* ── Turn knob: a dot on a stem above the mark ─────────────────── */
.nvn-rot {
    position: absolute; left: 50%; top: -30px;
    width: 14px; height: 14px; margin-left: -7px;
    border-radius: 50%;
    background: #fff; border: 2px solid var(--brand);
    display: none; z-index: 3;
    cursor: grab; touch-action: none;
}
.nvn-rot::after {
    /* The stem, drawn down to the mark's top edge. */
    content: ''; position: absolute; left: 50%; top: 100%;
    width: 1.5px; height: 16px; margin-left: -.75px;
    background: var(--brand); pointer-events: none;
}
.nvn-placement.is-selected .nvn-rot { display: block; }

/* Fingers are not mouse pointers: everything that is grabbed gets bigger, and
   the 11px corners that were impossible to hit on a phone become 24px. */
@media (pointer: coarse) {
    .nvn-handle { width: 24px; height: 24px; border-radius: 50%; border-width: 2px; }
    .nvn-handle--nw { top: -13px; left:  -13px; }
    .nvn-handle--ne { top: -13px; right: -13px; }
    .nvn-handle--sw { bottom: -13px; left:  -13px; }
    .nvn-handle--se { bottom: -13px; right: -13px; }
    .nvn-rot { width: 26px; height: 26px; margin-left: -13px; top: -46px; }
    .nvn-rot::after { height: 20px; }
    /* Moved off the corner, where it sat under the resize handle. */
    .nvn-placement .del-btn { width: 26px; height: 26px; top: -44px; right: auto; left: 50%; margin-left: 20px; font-size: 15px; }
    .nvn-placement:hover .nvn-handle,
    .nvn-placement:hover .del-btn { display: none; }
    .nvn-placement.is-selected .nvn-handle { display: block; }
    .nvn-placement.is-selected .del-btn { display: flex; }
}

/* ── Viewer ────────────────────────────────────────────────────── */
#pdf-loading { text-align:center; padding: 40px 0; color: rgba(255,255,255,.7); font-size: 14px; }
#pdf-viewer {
    border: 1px solid var(--line); border-radius: var(--radius-sm);
    background: #525659; padding: 14px;
    /* A box of its own that scrolls both ways, so a zoomed page can be panned
       and the controls above it stay in reach. Native pinch is off in here
       (the editor's own pinch zooms the document, not the whole website), but
       one-finger scrolling still works. */
    height: min(78vh, 1100px); min-height: 320px;
    overflow: auto; overscroll-behavior: contain;
    touch-action: pan-x pan-y;
}
#pdf-wrap { width: max-content; min-width: 100%; padding-top: 34px; }
.nvn-page-box { margin: 0 auto 22px; width: max-content; }
.nvn-page-head {
    display: flex; justify-content: space-between; align-items: center; gap: 8px;
    margin: 0 auto 6px; min-height: 26px;
    color: rgba(255,255,255,.7); font-size: 11.5px;
}
.nvn-page-turn {
    display: inline-flex; align-items: center; gap: 5px;
    padding: 4px 9px; border-radius: 6px;
    border: 1px solid rgba(255,255,255,.25); background: rgba(255,255,255,.08);
    color: #fff; font-size: 11.5px; cursor: pointer;
}
.nvn-page-turn:hover { background: rgba(255,255,255,.18); }
.nvn-page {
    position: relative; margin: 0 auto;
    background: #fff; box-shadow: 0 2px 12px rgba(0,0,0,.3);
    /* Not hidden: a selected mark's knob and handles stick out past its box,
       and near the top edge they would be cut off and ungrabbable. The canvas
       is exactly the page's size, so nothing else can spill. */
    overflow: visible;
}
.nvn-canvas { display: block; width: 100%; height: 100%; }
.nvn-overlay { position: absolute; inset: 0; z-index: 3; }

/* ── Bar above the viewer: zoom, and what to do with the selected mark ── */
.editor-bar {
    position: sticky; top: 0; z-index: 30;
    display: flex; gap: 10px; align-items: center; justify-content: space-between; flex-wrap: wrap;
    margin-bottom: 8px; padding: 8px 10px;
    background: var(--surface, #fff); border: 1px solid var(--line); border-radius: var(--radius-sm);
}
.editor-bar .grp { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.editor-bar .grp[hidden] { display: none; }
.editor-bar .lbl { font-size: 12px; color: var(--muted); font-weight: 600; margin-right: 2px; }
.editor-bar .btn { min-width: 36px; justify-content: center; }
#zoom-label { min-width: 62px; }
@media (pointer: coarse) {
    .editor-bar .btn { min-height: 38px; min-width: 42px; }
}

/* ── Document tabs ─────────────────────────────────────────────── */
.doc-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
.doc-tab {
    display: inline-flex; align-items: center; gap: 7px;
    max-width: 100%;
    padding: 7px 12px;
    border: 1px solid var(--line);
    border-radius: 7px;
    background: #fff;
    font-size: 12.5px;
    color: var(--ink);
    text-decoration: none;
    transition: border-color .12s, background .12s;
}
.doc-tab:hover { border-color: var(--brand); }
.doc-tab.is-current { border-color: var(--brand); background: var(--brand-light); font-weight: 600; }
.doc-tab-n {
    display: inline-flex; align-items: center; justify-content: center;
    width: 18px; height: 18px; flex-shrink: 0;
    border-radius: 50%;
    background: var(--line);
    font-size: 11px; font-weight: 700;
}
.doc-tab.is-current .doc-tab-n { background: var(--brand); color: #fff; }
.doc-tab-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 220px; }
.doc-tab-flag {
    flex-shrink: 0;
    padding: 1px 6px;
    border-radius: 20px;
    background: rgba(217,119,6,.13);
    color: #b45309;
    font-size: 10.5px; font-weight: 600;
}
</style>
@endpush

@section('content')
@php
    // notary.requests.show is scoped to the assigned notary, so an admin acting as
    // fallback goes to their own dashboard rather than hitting a 403.
    $viewer    = auth()->user();
    $isAssigned = $viewer->notaryProfile && $request->notary_id === $viewer->notaryProfile->id;
    $backRoute = $isAssigned ? route('notary.requests.show', $request) : route('dashboard');
    $backLabel = $isAssigned ? 'Back to request' : 'Back to dashboard';
@endphp

<div class="page-hd">
    <div class="page-hd-inner">
        <a href="{{ $backRoute }}" class="page-back">
            <x-heroicon-o-arrow-left style="width:13px;height:13px;"/>
            {{ $backLabel }}
        </a>
        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
            <h1>Notarize document</h1>
            <span class="pill" style="background:rgba(255,255,255,.12); color:#fff;">{{ $request->reference }}</span>
        </div>
        <div class="sub">Tap a tool below, then tap the page to place it. Drag corners to resize, the round knob to turn, double-click to remove.</div>
    </div>
</div>

<div class="shell">

    {{-- Document tabs — only when there is more than one to move between --}}
    @if ($documents->count() > 1)
        @php $pendingIds = $pending->pluck('id')->all(); @endphp
        <div class="card" style="margin-bottom:14px;">
            <div style="display:flex; justify-content:space-between; align-items:baseline; gap:12px; flex-wrap:wrap; margin-bottom:10px;">
                <span class="text-sm" style="font-weight:600;">
                    {{ $documents->count() }} documents to notarise
                </span>
                <span class="text-sm muted">
                    Each gets its own seal and its own finished PDF. All of them must be
                    marked up before you can finalize.
                </span>
            </div>
            <div class="doc-tabs">
                @foreach ($documents as $i => $doc)
                    @php $isCurrent = $doc->id === $document->id; @endphp
                    <a class="doc-tab @if($isCurrent) is-current @endif"
                       href="{{ route('session.notarize', [$request, 'document' => $doc->id]) }}"
                       @if($isCurrent) aria-current="page" @endif>
                        <span class="doc-tab-n">{{ $i + 1 }}</span>
                        <span class="doc-tab-name">{{ $doc->label() }}</span>
                        @if (in_array($doc->id, $pendingIds, true))
                            <span class="doc-tab-flag" title="Nothing placed yet">not marked up</span>
                        @else
                            <x-heroicon-s-check-circle style="width:14px;height:14px;color:var(--brand);flex-shrink:0;"/>
                        @endif
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Toolbar card --}}
    <div class="card" style="margin-bottom:14px;">
        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
            <span class="text-sm muted" style="font-weight:600; margin-right:4px;">Tools:</span>

            @foreach ($assetSets as $set)
                <span class="text-sm muted" style="width:100%; margin: 4px 0 2px; font-size:11px; text-transform:uppercase; letter-spacing:.06em;">
                    {{ $set['label'] }}
                    @if ($set['substitute'] ?? false)
                        <span style="text-transform:none; letter-spacing:0; color:#b45309; font-weight:600;">· substitute</span>
                    @endif
                </span>
                @if ($set['note'] ?? null)
                    {{-- Said here rather than in the label, because the person
                         reading it is choosing between two seals and needs the
                         reason, not just the name. --}}
                    <span class="text-sm" style="width:100%; margin:0 0 4px; font-size:11px; color:#b45309;">{{ $set['note'] }}</span>
                @endif
                @foreach ($set['assets'] as $asset)
                    @if ($asset->type === 'initials')
                        <button type="button" class="btn btn-ghost btn-sm tool"
                                data-tool="text"
                                data-text="{{ $asset->text_value }}"
                                draggable="true"
                                title="Click or drag onto the document">
                            <x-heroicon-o-cursor-arrow-rays style="width:13px;height:13px;"/>
                            Initials
                        </button>
                    @else
                        <button type="button" class="btn btn-ghost btn-sm tool"
                                data-tool="asset"
                                data-asset-id="{{ $asset->id }}"
                                data-asset-url="{{ route('session.asset', [$request, $asset]) }}"
                                draggable="true"
                                title="Click or drag onto the document">
                            @if ($asset->type === 'signature')
                                <x-heroicon-o-pencil style="width:13px;height:13px;"/>
                            @elseif ($asset->type === 'stamp')
                                <x-heroicon-o-bookmark-square style="width:13px;height:13px;"/>
                            @else
                                <x-heroicon-o-shield-check style="width:13px;height:13px;"/>
                            @endif
                            {{ ucfirst($asset->type) }}
                        </button>
                    @endif
                @endforeach
            @endforeach

            @if ($clientSignatures->isNotEmpty())
                {{-- The client's own signature. Offered as its own set, never
                     mixed in with the notary's marks, because the two mean
                     completely different things on a finished document. --}}
                <span class="text-sm muted" style="width:100%; margin: 4px 0 2px; font-size:11px; text-transform:uppercase; letter-spacing:.06em;">
                    Client’s own signature
                </span>
                <span class="text-sm" style="width:100%; margin:0 0 4px; font-size:11px; color:#b45309;">
                    Uploaded by {{ $request->client?->full_name ?? 'the client' }} to be signed on their behalf. Place it only
                    where they asked for it — it is recorded as your act, and it does not count as your seal.
                </span>
                @foreach ($clientSignatures as $signature)
                    <button type="button" class="btn btn-ghost btn-sm tool"
                            data-tool="asset"
                            data-client-doc-id="{{ $signature->id }}"
                            data-asset-url="{{ route('session.client-signature', [$request, $signature]) }}"
                            draggable="true"
                            title="Click or drag onto the document">
                        <x-heroicon-o-pencil-square style="width:13px;height:13px;"/>
                        {{ $signature->file_type === 'client_signature'
                            ? 'Client signature'
                            : Str::limit($signature->label(), 20) }}
                    </button>
                @endforeach
            @endif

            <div style="width:1px; height:28px; background:var(--line); margin: 0 4px;"></div>
            <button type="button" class="btn btn-ghost btn-sm tool" data-tool="text" data-text="" draggable="true" title="Click or drag to add custom text">
                <x-heroicon-o-bars-3-bottom-left style="width:13px;height:13px;"/>
                Text
            </button>
            <button type="button" class="btn btn-ghost btn-sm tool" data-tool="text" data-text="{{ now()->format('j M Y') }}" draggable="true" title="Click or drag to add today's date">
                <x-heroicon-o-calendar style="width:13px;height:13px;"/>
                Date
            </button>
        </div>
        <div class="editor-help">
            <p><strong>Place</strong> — click a tool above (it turns green), then click the document. Or drag the tool straight onto the page to place several in a row.</p>
            <p><strong>Move &amp; resize</strong> — drag an item to reposition it; drag a corner handle to resize. Corners keep the original proportions — hold <kbd>Shift</kbd> while dragging to stretch freely. Arrow keys nudge the selected item; <kbd>+</kbd> and <kbd>−</kbd> resize it.</p>
            <p><strong>Turn</strong> — drag the round knob above a selected item. It clicks into place at upright and each quarter turn; hold <kbd>Shift</kbd> for any angle. <kbd>R</kbd> turns a quarter. On a phone, put two fingers on an item and pinch to resize, twist to turn.</p>
            <p><strong>The page itself</strong> — zoom with the buttons above the document, <kbd>Ctrl</kbd> + scroll, or pinch with two fingers. If a scan came in sideways, press <em>Turn page</em> above it; the sealed copy is turned the same way.</p>
            <p><strong>Remove</strong> — hover an item and click the red ×, double-click it, or select it and press <kbd>Delete</kbd>.</p>
        </div>
    </div>

    {{-- Zoom, and the selected mark's controls. Buttons as well as gestures,
         because a twist of two fingers on a 30px stamp is a lot to ask, and a
         mouse has no second finger at all. --}}
    <div class="editor-bar">
        <div class="grp">
            <span class="lbl">Zoom</span>
            <button type="button" class="btn btn-ghost btn-sm" data-zoom="out" title="Zoom out" aria-label="Zoom out">−</button>
            <button type="button" class="btn btn-ghost btn-sm" data-zoom="fit" id="zoom-label" title="Fit to width">100%</button>
            <button type="button" class="btn btn-ghost btn-sm" data-zoom="in" title="Zoom in" aria-label="Zoom in">+</button>
        </div>
        <div class="grp" id="sel-ctl" hidden>
            <span class="lbl">Selected mark</span>
            <button type="button" class="btn btn-ghost btn-sm" data-sel="rot-left" title="Turn left 90°" aria-label="Turn left">⟲</button>
            <button type="button" class="btn btn-ghost btn-sm" data-sel="rot-right" title="Turn right 90°" aria-label="Turn right">⟳</button>
            <button type="button" class="btn btn-ghost btn-sm" data-sel="rot-reset" title="Make upright again">Upright</button>
            <button type="button" class="btn btn-ghost btn-sm" data-sel="smaller" title="Smaller" aria-label="Smaller">A−</button>
            <button type="button" class="btn btn-ghost btn-sm" data-sel="larger" title="Larger" aria-label="Larger">A+</button>
            <button type="button" class="btn btn-ghost btn-sm" data-sel="delete" title="Remove" style="color:var(--danger);">Remove</button>
        </div>
    </div>

    {{-- Document viewer --}}
    <div id="pdf-viewer">
        <div id="pdf-loading">Loading document…</div>
        <div id="pdf-wrap"></div>
    </div>

    {{-- Action bar --}}
    <div style="display:flex; gap:10px; margin-top:14px;">
        <button id="save-btn" class="btn btn-ghost" type="button">
            <x-heroicon-o-cloud-arrow-up style="width:15px;height:15px;"/>
            Save placements
        </button>
        {{-- The editor intercepts this submit and persists placements first — see notarize-editor.js --}}
        <form id="finalize-form" method="POST" action="{{ route('session.finalize', $request) }}" style="flex:1;">
            @csrf
            <button class="btn btn-block" type="submit" style="justify-content:center;">
                <x-heroicon-o-check-badge style="width:15px;height:15px;"/>
                Finalize &amp; seal
                {{ $documents->count() > 1 ? 'all ' . $documents->count() . ' documents' : 'document' }}
            </button>
        </form>
    </div>
    <p id="editor-status" class="muted text-sm" style="margin-top:8px; min-height:18px;"></p>

</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
@if (in_array($fileExt, ['docx', 'doc']))
<script src="https://cdnjs.cloudflare.com/ajax/libs/mammoth/1.6.0/mammoth.browser.min.js"></script>
@endif
<script>
  window.NVN_EDITOR = {
    {{-- The document id rides along on both, so the editor keeps working on the
         tab the notary opened without notarize-editor.js needing to know that a
         request can have more than one document. --}}
    documentUrl: "{{ route('session.document', [$request, 'document' => $document->id]) }}",
    saveUrl:     "{{ route('session.placements', [$request, 'document' => $document->id]) }}",
    assetUrl:    "{{ url('session/' . $request->id . '/asset') }}",
    // Saved client-signature placements are re-drawn from here, the same way
    // asset placements are re-drawn from assetUrl.
    clientSigUrl: "{{ url('session/' . $request->id . '/client-signature') }}",
    csrf:        "{{ csrf_token() }}",
    fileExt:     "{{ $fileExt }}",
    existing:    @json($placements),
    // Pages already turned upright, and the file this editor was opened on —
    // a save is refused if the uploader has swapped it since.
    pageRotations: @json((object) ($document->page_rotations ?? [])),
    documentVersion: @json($document->file_hash_sha256),
  };
</script>
{{-- Fingerprinted by modification time. Without it, a notary whose browser (or
     Cloudflare) had cached the old file kept running it after a deploy: the
     editor looked right, the marks it sent were the old shape, and what was
     missing from them only showed up on the finished document. --}}
<script src="{{ asset('js/notarize-editor.js') }}?v={{ @filemtime(public_path('js/notarize-editor.js')) ?: 1 }}"></script>
@if ($documents->count() > 1)
<script>
  // Switching tabs is a page load, so anything not yet persisted would be lost.
  // Save first, then follow the link. The editor's own beforeunload prompt is
  // the backstop for when the save itself fails.
  document.querySelectorAll('.doc-tab').forEach(function (tab) {
      tab.addEventListener('click', function (e) {
          var cfg = window.NVN_EDITOR;
          if (!cfg || !cfg.isDirty || !cfg.isDirty()) return;

          e.preventDefault();
          var href = tab.getAttribute('href');
          var status = document.getElementById('editor-status');
          if (status) status.textContent = 'Saving before switching document…';

          cfg.save().then(function () {
              window.location.href = href;
          }).catch(function (err) {
              if (status) status.textContent = 'Could not save this document: ' + err.message
                  + ' — your placements are still here. Try "Save placements" again.';
          });
      });
  });
</script>
@endif
@endsection
