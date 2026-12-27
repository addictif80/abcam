@extends('layouts.app')
@section('title', 'Relecture')
@section('bar')
<header class="bar">
    <a href="/" class="muted">← Direct</a><strong>Relecture</strong>
    <span><a class="muted" href="/evenements">Événements</a> · @if(auth()->user()->isAdmin())<a class="muted" href="/cameras">Caméras</a> · <a class="muted" href="/utilisateurs">Utilisateurs</a> · <a class="muted" href="/modes">Modes</a> · @endif @if(auth()->user()->isSuperAdmin())<a class="muted" href="/admin/acces">Accès</a> · <a class="muted" href="/admin/ia">IA</a> · @endif <a class="muted" href="/notifications">Notifications</a> · <a class="muted" href="/compte">Compte</a> · 
    <form method="post" action="/deconnexion" style="display:inline">@csrf<button class="link">Quitter</button></form></span>
</header>
@endsection
@section('content')
<div id="pb" data-cameras='@json($cameras)' data-tz="{{ $tz }}">
@if(count($cameras) === 0)
    <p class="muted">Aucune caméra disponible pour votre compte.</p>
@else
    <div id="camchips" class="chips" role="group" aria-label="Caméras (4 au plus, lues en même temps)"></div>
    <div class="toolbar">
        <button id="dprev" class="sec sm" type="button" aria-label="Jour précédent">‹</button>
        <input id="day" type="date" aria-label="Jour" style="flex:2;width:auto">
        <button id="dnext" class="sec sm" type="button" aria-label="Jour suivant">›</button>
        <button id="today" class="sec sm" type="button">Aujourd'hui</button>
    </div>
    <div id="pbgrid" class="pbgrid"></div>
    <div id="pbmsg" class="muted" style="min-height:1.3rem;text-align:center"></div>
    <div class="tlwrap" id="tlwrap">
        <div id="tlpop" class="tlpop" hidden><img id="tlpopimg" alt="Aperçu"><span id="tlpoptxt"></span></div>
        <canvas id="tl" class="tl" height="72" aria-label="Chronologie : glisser pour parcourir, pincer ou molette pour zoomer"></canvas>
    </div>
    <div class="row" style="justify-content:space-between;align-items:center">
        <span id="clock" class="muted">--:--:--</span>
        <span>
            <button id="zout" class="sec sm" type="button" aria-label="Dézoomer">−</button>
            <span id="zlabel" class="muted" style="display:inline-block;min-width:3.2rem;text-align:center">Jour</span>
            <button id="zin" class="sec sm" type="button" aria-label="Zoomer">+</button>
        </span>
        <span id="cover" class="muted"></span>
    </div>
    <div id="typefilter" class="chips" role="group" aria-label="Types d'événements affichés" style="margin-top:.4rem"></div>
    <div id="evsel" class="evsel" hidden>
        <img id="evselimg" alt="Événement">
        <div style="flex:1"><b id="evseltxt"></b><div class="row" style="margin-top:.3rem"><button id="evselplay" class="sm" type="button">Relire</button><button id="evselclose" class="sec sm" type="button">Fermer</button></div></div>
    </div>
    <div class="row pbctl">
        <button id="back1m" class="sec sm" type="button" title="Reculer d'une minute">−1 min</button>
        <button id="back10" class="sec sm" type="button" title="Reculer de 10 secondes">−10 s</button>
        <button id="fprev" class="sec sm" type="button" title="Image précédente">⏮</button>
        <button id="play" class="sm" type="button">▶</button>
        <button id="fnext" class="sec sm" type="button" title="Image suivante">⏭</button>
        <button id="fwd10" class="sec sm" type="button" title="Avancer de 10 secondes">+10 s</button>
        <button id="fwd1m" class="sec sm" type="button" title="Avancer d'une minute">+1 min</button>
        <select id="speed" aria-label="Vitesse"><option>0.5</option><option selected>1</option><option>2</option><option>4</option><option>8</option><option>16</option></select>
    </div>
    <div class="row pbctl">
        <button id="evprev" class="sec sm" type="button" title="Événement précédent">‹ Événement</button>
        <button id="evnext" class="sec sm" type="button" title="Événement suivant">Événement ›</button>
        <label style="margin:0;font-weight:400;display:flex;gap:.3rem;align-items:center"><input id="evonly" type="checkbox" style="width:auto"> Événements seulement</label>
        <a id="golive" class="sec" href="/" style="text-decoration:none;padding:.4rem .8rem;border:1px solid var(--line);border-radius:.6rem">Retour au direct</a>
    </div>
    <div id="actions" class="actions" hidden>
        <b>Extrait, signet, conservation</b>
        <div class="row">
            <button id="markin" class="sec sm" type="button">[ Début</button><button id="markout" class="sec sm" type="button">Fin ]</button><button id="markclear" class="sec sm" type="button">Effacer</button>
            <span id="marktxt" class="muted"></span>
        </div>
        <div class="row">
            <button id="snap" class="sec sm" type="button">📷 Instantané</button>
            <button id="export" class="sec sm" type="button">⬇ Exporter l'extrait</button>
            <button id="lock" class="sec sm" type="button">🔒 Conserver</button>
            <button id="unlock" class="sec sm" type="button">Ne plus conserver</button>
        </div>
        <div class="row"><input id="bmlabel" type="text" maxlength="80" placeholder="Nom du signet" aria-label="Nom du signet"><button id="bmadd" class="sec sm" type="button">⚑ Ajouter un signet</button></div>
        <div id="bmlist"></div>
        <div id="actmsg" class="muted" aria-live="polite"></div>
    </div>
@endif
</div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('playback.js') }}" defer></script>
@endpush
