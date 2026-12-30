@extends('layouts.app')
@section('title', 'Direct')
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
        <button id="diag" class="sec sm" type="button" title="Mode de lecture de chaque caméra (WebRTC ou MSE) et raison du repli">Diagnostic</button>
        <button id="save" class="sec sm" type="button">Enregistrer</button>
        <button id="del" class="sec sm" type="button" hidden>Supprimer</button>
    </div>
    <pre id="diagbox" class="card" hidden style="white-space:pre-wrap;font-size:.78rem;margin:.5rem 0"></pre>
    <div id="grid" class="grid" role="list"></div>
    <div class="pager"><button id="prev" class="sec sm" type="button">‹</button><span id="page" class="muted"></span><button id="next" class="sec sm" type="button">›</button></div>
    <div id="full" class="full" hidden>
        <video id="fullvideo" muted playsinline autoplay></video>
        <div id="ptz" class="ptz" hidden>
            <p id="ptzerr" class="err" style="width:100%;margin:0;background:#000a;padding:.3rem .5rem;border-radius:.4rem"></p>
            <div id="pad" class="pad" hidden aria-label="Joystick" role="application"><div id="knob" class="knob"></div></div>
            <div id="zoombtns" class="zoombtns" hidden><button id="zin" class="sec" type="button" aria-label="Zoom avant">＋</button><button id="zout" class="sec" type="button" aria-label="Zoom arrière">－</button></div>
            <div id="lightbox" class="presetbox" hidden>
                <div class="row"><strong style="flex:2">Lumière et sirène</strong><span id="lightmsg" class="muted" aria-live="polite"></span></div>
                <div class="row" style="gap:.4rem;margin-top:.4rem">
                    <button id="lton" class="sec sm" type="button" hidden style="margin:0"><svg class="ic"><use href="#i-light"/></svg><span id="ltlabel">Allumer la lumière</span></button>
                    <select id="ltdur" aria-label="Extinction automatique" hidden style="width:auto"><option value="60">1 min</option><option value="120" selected>2 min</option><option value="300">5 min</option><option value="600">10 min</option><option value="900">15 min</option></select>
                    <button id="siren" class="sec sm danger" type="button" hidden style="margin:0"><svg class="ic"><use href="#i-siren"/></svg><span id="sirenlabel">Sirène</span></button>
                </div>
                <div class="muted" style="font-size:.76rem;margin-top:.3rem">Extinction automatique garantie. Chaque commande est inscrite au journal.</div>
            </div>
            <div id="presetbox" class="presetbox" hidden>
                <div class="row"><button id="psave" class="sec sm" type="button">Mémoriser la position</button><button id="pmanage" class="sec sm" type="button">Gérer</button></div>
                <form id="pform" class="row" hidden><input id="pname" maxlength="40" placeholder="Nom de la position" autocomplete="off"><button class="sm" style="margin:0">OK</button></form>
                <p id="pmsg" class="err"></p>
                <div id="plist" class="plist"></div>
            </div>
            <div id="patrolbox" class="presetbox" hidden>
                <div class="row"><strong style="flex:2">Patrouilles</strong><span id="patrolstate" class="badge"></span><button id="pnew" class="sec sm" type="button">Nouvelle</button></div>
                <div id="patrollist"></div>
                <form id="pedit" hidden>
                    <label>Nom<input id="pe_name" maxlength="40"></label>
                    <label>Vitesse<select id="pe_speed"><option value="">Par défaut</option><option value="0.3">Lente</option><option value="0.6">Moyenne</option><option value="1">Rapide</option></select></label>
                    <strong>Étapes (dans l'ordre)</strong><div id="pe_steps"></div><button id="pe_addstep" class="sec sm" type="button">+ étape</button>
                    <strong>Plages horaires (heure locale)</strong><div id="pe_wins"></div><button id="pe_addwin" class="sec sm" type="button">+ plage</button>
                    <div class="row"><button class="sm">Enregistrer</button><button id="pe_cancel" class="sec sm" type="button">Annuler</button></div>
                    <p id="pe_msg" class="err"></p>
                </form>
                <details><summary class="muted">Réglages de reprise</summary>
                    <label>Reprise après une commande manuelle (s)<input id="rs_resume" type="number" min="10" max="3600"></label>
                    <label>Retour à la position de repos après inactivité (s, 0 = jamais)<input id="rs_rest" type="number" min="0" max="86400"></label>
                    <button id="rs_save" class="sec sm" type="button">Enregistrer les réglages</button>
                </details>
            </div>
        </div>
        <div class="fullbar"><span id="fulltitle"></span><span id="fullstate" class="badge"></span><button id="fullsnd" class="sec sm" type="button" hidden aria-pressed="false" aria-label="Activer le son" title="Son de la caméra (coupé par défaut)"><svg class="ic"><use href="#i-mute"/></svg></button><button id="ptztoggle" class="sec sm" type="button" hidden>Commandes</button><button id="fullclose" class="sec sm" type="button">Fermer</button></div>
    </div>
    @endif
</div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('player.js') }}" defer></script>
<script src="{{ \App\Support\Assets::js('live.js') }}" defer></script>
@endpush
