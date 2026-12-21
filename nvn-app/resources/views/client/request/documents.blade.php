@extends('layouts.app', ['title' => 'My documents'])

@push('styles')
<style>
    :root { --page-w: 720px; }

    .doc-list { display: flex; flex-direction: column; gap: 12px; }
    .doc-row {
        border: 1px solid var(--line); border-radius: var(--radius-sm);
        background: var(--surface); padding: 14px 16px;
    }
    .doc-top { display: flex; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
    .doc-body { flex: 1; min-width: 0; }
    .doc-name { font-weight: 600; font-size: 14px; word-break: break-word; }
    .doc-meta { font-size: 12.5px; color: var(--muted); margin-top: 3px; }
    .doc-kind {
        display: inline-block; padding: 2px 8px; border-radius: 999px; margin-right: 6px;
        font-size: 11px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase;
        background: var(--brand-light); color: var(--brand-dark);
    }
    .doc-locked { font-size: 12.5px; color: var(--muted); margin-top: 10px; }

    /* The replace form is folded away until asked for: a picker open on every
       row invites replacing the wrong one. <details> needs no script. */
    .doc-replace summary { list-style: none; cursor: pointer; }
    .doc-replace summary::-webkit-details-marker { display: none; }
    .doc-replace[open] summary { display: none; }
    .doc-form {
        margin-top: 12px; padding-top: 12px; border-top: 1px dashed var(--line);
        display: flex; flex-direction: column; gap: 10px;
    }
    .doc-form input[type=file] { font-size: 13px; max-width: 100%; }
    .doc-form .actions { display: flex; gap: 8px; flex-wrap: wrap; }
</style>
@endpush

@section('content')
<div class="page-hd">
    <div class="page-hd-inner">
        <a href="{{ route('client.dashboard') }}" class="page-back">
            <x-heroicon-o-arrow-left style="width:13px;height:13px;"/>
            Back to my requests
        </a>
        <h1>My documents</h1>
        <div class="sub">{{ $request->reference }}</div>
    </div>
</div>

<div class="shell">
    <div class="card" style="margin-bottom:16px;">
        <p class="text-sm" style="line-height:1.6;">
            Uploaded the wrong file, or spotted a mistake? You can replace any document you sent
            until the notary seals it, even after you have paid. Your payment stays on this request,
            and the price does not change.
        </p>
        @if ($request->notary_id || $request->handled_by)
            <p class="text-sm muted" style="margin-top:8px;line-height:1.6;">
                Your notary will get a message saying the file has changed.
            </p>
        @endif
    </div>

    <div class="doc-list">
        @forelse ($documents as $doc)
            @php
                $refusal = $refusals[$doc->id] ?? null;
                $kind = match ($doc->file_type) {
                    'document'       => 'Main document',
                    'additional'     => 'Additional document',
                    'identification' => 'ID document',
                    default          => ucfirst($doc->file_type),
                };
                $accept = $doc->file_type === 'identification'
                    ? '.pdf,.jpg,.jpeg,.png'
                    : '.pdf,.doc,.docx,.jpg,.jpeg,.png';
            @endphp
            <div class="doc-row" id="doc-{{ $doc->id }}">
                <div class="doc-top">
                    <div class="doc-body">
                        <div class="doc-name">{{ $doc->label() }}</div>
                        <div class="doc-meta">
                            <span class="doc-kind">{{ $kind }}</span>
                            @if ($doc->replaced_at)
                                Replaced {{ $doc->replaced_at->diffForHumans() }}
                            @else
                                Uploaded {{ $doc->created_at?->diffForHumans() }}
                            @endif
                        </div>
                    </div>
                </div>

                @if ($refusal)
                    <div class="doc-locked">{{ $refusal }}</div>
                @else
                    <details class="doc-replace" @if ($errors->has('replacement_' . $doc->id) || old('document_id') == $doc->id) open @endif>
                        <summary><span class="btn btn-sm btn-ghost" style="margin-top:10px;">Replace this file</span></summary>
                        <form class="doc-form" method="POST" action="{{ route('documents.replace', $doc) }}" enctype="multipart/form-data">
                            @csrf
                            <input type="hidden" name="document_id" value="{{ $doc->id }}">
                            <label class="text-sm" for="file-{{ $doc->id }}">
                                Choose the corrected file
                                ({{ $doc->file_type === 'identification' ? 'PDF, JPG or PNG, up to 10 MB' : 'PDF, Word, JPG or PNG, up to 15 MB' }})
                            </label>
                            <input id="file-{{ $doc->id }}" type="file" name="file" accept="{{ $accept }}" required>
                            <p class="text-sm muted" style="line-height:1.5;">
                                The old file is kept on record but will no longer be used.
                                Any stamps already placed on it will have to be placed again.
                            </p>
                            <div class="actions">
                                <button type="submit" class="btn btn-sm">Upload replacement</button>
                            </div>
                        </form>
                    </details>
                @endif
            </div>
        @empty
            <div class="card text-sm muted">There are no documents on this request yet.</div>
        @endforelse
    </div>
</div>
@endsection
