@extends('layouts.app')
@section('title', 'Relecture')
@section('bar')
<header class="bar">
    <a href="/" class="muted">← Direct</a><strong>Relecture</strong>
    <span><a class="muted" href="/evenements">Événements</a> · @if(auth()->user()->isAdmin())<a class="muted" href="/cameras">Caméras</a> · @endif
    <form method="post" action="/deconnexion" style="display:inline">@csrf<button class="link">Quitter</button></form></span>
</header>
@endsection
@section('content')
<div id="pb" data-cameras='@json($cameras)' data-tz="{{ $tz }}">
@if(count($cameras) === 0)
    <p class="muted">Aucune caméra disponible pour votre compte.</p>
@else
    <div class="toolbar">
        <select id="cam" aria-label="Caméra">@foreach($cameras as $c)<option value="{{ $c['id'] }}">{{ $c['name'] }}</option>@endforeach</select>
        <button id="dprev" class="sec sm" type="button" aria-label="Jour précédent">‹</button>
        <input id="day" type="date" aria-label="Jour" style="flex:2;width:auto">
        <button id="dnext" class="sec sm" type="button" aria-label="Jour suivant">›</button>
        <button id="today" class="sec sm" type="button">Aujourd'hui</button>
    </div>
    <div class="pbwrap">
        <video id="pv0" class="pbvideo" playsinline muted></video>
        <video id="pv1" class="pbvideo" playsinline muted hidden></video>
        <div id="pbmsg" class="pbmsg"></div>
    </div>
    <canvas id="tl" class="tl" height="72" aria-label="Chronologie du jour"></canvas>
    <div class="row" style="justify-content:space-between"><span id="clock" class="muted">--:--:--</span><span id="cover" class="muted"></span></div>
    <div class="row pbctl">
        <button id="back1m" class="sec sm" type="button" title="Reculer d'une minute">−1 min</button>
        <button id="back10" class="sec sm" type="button" title="Reculer de 10 secondes">−10 s</button>
        <button id="fprev" class="sec sm" type="button" title="Image précédente">⏮</button>
        <button id="play" class="sm" type="button">▶</button>
        <button id="fnext" class="sec sm" type="button" title="Image suivante">⏭</button>
        <button id="fwd10" class="sec sm" type="button" title="Avancer de 10 secondes">+10 s</button>
        <button id="fwd1m" class="sec sm" type="button" title="Avancer d'une minute">+1 min</button>
        <select id="speed" aria-label="Vitesse"><option>0.5</option><option selected>1</option><option>2</option><option>4</option><option>8</option><option>16</option></select>
        <a id="golive" class="sec" href="/" style="text-decoration:none;padding:.4rem .8rem;border:1px solid var(--line);border-radius:.6rem">Direct</a>
    </div>
@endif
</div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('playback.js') }}" defer></script>
@endpush
