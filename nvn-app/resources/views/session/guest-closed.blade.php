@extends('layouts.app', ['title' => 'Link no longer works'])

{{--
    One page for every link that does not open a call: never made, turned off,
    replaced, or belonging to a request that is finished. Telling these apart
    would help somebody guessing links more than it would help a guest.
--}}

@section('content')
<div class="shell" style="padding-top:48px;">
    <div class="card" style="max-width:460px; margin:0 auto; padding:24px; text-align:center;">
        <x-heroicon-o-link-slash style="width:28px;height:28px; color:var(--muted); margin:0 auto 10px;"/>
        <h1 style="font-size:18px; margin-bottom:8px;">This call link no longer works</h1>
        <p style="font-size:13.5px; color:var(--muted); line-height:1.6;">
            It may have been turned off or replaced, or the call may be over.
            Ask the person who sent it to you for a new link.
        </p>
    </div>
</div>
@endsection
