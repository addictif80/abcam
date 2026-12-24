@extends('layouts.app')
@section('title', 'Direct')
@section('bar')
<header class="bar">
    <strong>NVR</strong>
    <span>@if(auth()->user()->isAdmin())<a class="muted" href="/cameras">Caméras</a> · @endif
    <form method="post" action="/deconnexion" style="display:inline">@csrf<button class="link">Déconnexion ({{ auth()->user()->login }})</button></form></span>
</header>
@endsection
@section('content')
<div id="live" data-cameras='@json($cameras)' data-layouts='@json($layouts)' data-max-cols="4">
    @if(count($cameras) === 0)
        <h1>Direct</h1>
        <p class="muted">Aucune caméra disponible pour votre compte.@if(auth()->user()->isAdmin()) <a href="/cameras">Ajouter une caméra</a>@endif</p>
    @else
    <div class="toolbar">
        <select id="size" aria-label="Cases par page">@foreach([1,4,6,9,16] as $n)<option value="{{ $n }}">{{ $n }} case{{ $n>1?'s':'' }}</option>@endforeach</select>
        <select id="layouts" aria-label="Disposition"><option value="">Disposition par défaut</option></select>
        <button id="edit" class="sec sm" type="button">Réorganiser</button>
        <button id="save" class="sec sm" type="button">Enregistrer</button>
        <button id="del" class="sec sm" type="button" hidden>Supprimer</button>
    </div>
    <div id="grid" class="grid" role="list"></div>
    <div class="pager"><button id="prev" class="sec sm" type="button">‹</button><span id="page" class="muted"></span><button id="next" class="sec sm" type="button">›</button></div>
    <div id="full" class="full" hidden>
        <video id="fullvideo" muted playsinline autoplay></video>
        <div id="ptz" class="ptz" hidden>
            <p id="ptzerr" class="err" style="width:100%;margin:0;background:#000a;padding:.3rem .5rem;border-radius:.4rem"></p>
            <div id="pad" class="pad" hidden aria-label="Joystick" role="application"><div id="knob" class="knob"></div></div>
            <div id="zoombtns" class="zoombtns" hidden><button id="zin" class="sec" type="button" aria-label="Zoom avant">＋</button><button id="zout" class="sec" type="button" aria-label="Zoom arrière">－</button></div>
            <div id="presetbox" class="presetbox" hidden>
                <div class="row"><button id="psave" class="sec sm" type="button">Mémoriser la position</button><button id="pmanage" class="sec sm" type="button">Gérer</button></div>
                <form id="pform" class="row" hidden><input id="pname" maxlength="40" placeholder="Nom de la position" autocomplete="off"><button class="sm" style="margin:0">OK</button></form>
                <p id="pmsg" class="err"></p>
                <div id="plist" class="plist"></div>
            </div>
        </div>
        <div class="fullbar"><span id="fulltitle"></span><span id="fullstate" class="badge"></span><button id="fullclose" class="sec sm" type="button">Fermer</button></div>
    </div>
    @endif
</div>
@endsection
@push('scripts')
<script src="/js/player.js" defer></script>
<script src="/js/live.js" defer></script>
@endpush
