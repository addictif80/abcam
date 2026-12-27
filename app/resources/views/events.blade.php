@extends('layouts.app')
@section('title', 'Événements')
@section('bar')
<header class="bar">
    <a href="/" class="muted">← Direct</a><strong>Événements</strong>
    <span><a class="muted" href="/lecture">Relecture</a> · <form method="post" action="/deconnexion" style="display:inline">@csrf<button class="link">Quitter</button></form></span>
</header>
@endsection
@section('content')
<div id="ev" data-cameras='@json($cameras)' data-tz="{{ $tz }}" data-lock="{{ $canLock ? 1 : 0 }}">
@if(count($cameras) === 0)
    <p class="muted">Aucune caméra disponible pour votre compte.</p>
@else
    <div class="toolbar">
        <select id="f_cam" aria-label="Caméra"><option value="">Toutes les caméras</option>@foreach($cameras as $c)<option value="{{ $c['id'] }}">{{ $c['name'] }}</option>@endforeach</select>
        <select id="f_type" aria-label="Type"><option value="">Tous les types</option><option value="motion">Mouvement</option><option value="person">Personne</option><option value="vehicle">Véhicule</option><option value="animal">Animal</option><option value="package">Colis</option></select>
        <input id="f_day" type="date" aria-label="Jour" style="width:auto;flex:1 1 8rem">
        <label style="margin:0;font-weight:400;display:flex;gap:.3rem;align-items:center;flex:0 0 auto"><input id="f_lock" type="checkbox" style="width:auto"> verrouillés</label>
    </div>
    <div id="gallery" class="gallery"></div>
    <p id="evmsg" class="muted"></p>
    <button id="more" class="sec" type="button" hidden>Charger plus</button>

    <div id="detail" class="full" hidden>
        <div class="evmedia">
            <div class="evimg" id="evimgbox"><p id="evnoimg" class="muted" style="padding:2rem;text-align:center" hidden>Image indisponible pour cet événement.<br>Le clip, s'il existe, reste lisible.</p><img id="evimg" alt="Image de l'événement"><svg id="evbox" class="evbox" viewBox="0 0 1 1" preserveAspectRatio="none" hidden><rect id="evrect" fill="none" stroke="#ffb020" stroke-width="0.006" vector-effect="non-scaling-stroke"/></svg></div>
            <video id="evclip" controls playsinline muted hidden></video>
        </div>
        <div class="fullbar" style="flex-wrap:wrap;gap:.4rem">
            <span id="evtitle" style="flex:1 1 100%"></span>
            <span id="evai" class="muted" style="flex:1 1 100%" hidden></span>
            <button id="evprev" class="sec sm" type="button">‹ Plus ancien</button>
            <button id="evnext" class="sec sm" type="button">Plus récent ›</button>
            <button id="evclipbtn" class="sec sm" type="button">Clip</button>
            <a id="evreplay" class="sec" href="#" style="text-decoration:none;padding:.4rem .8rem;border:1px solid var(--line);border-radius:.6rem">Relire</a>
            <button id="evlock" class="sec sm" type="button" hidden>Verrouiller</button>
            <button id="evclose" class="sec sm" type="button">Fermer</button>
        </div>
    </div>
@endif
</div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('events.js') }}" defer></script>
@endpush
