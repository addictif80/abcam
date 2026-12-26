@extends('layouts.app')
@section('title', 'Modes Maison / Absent')
@section('bar')
<header class="bar">
    <a href="/" class="muted">← Direct</a><strong>Modes</strong>
    <span><a class="muted" href="/cameras">Caméras</a> · <a class="muted" href="/utilisateurs">Utilisateurs</a> · <form method="post" action="/deconnexion" style="display:inline">@csrf<button class="link">Quitter</button></form></span>
</header>
@endsection
@section('content')
<div id="modes" data-cameras='@json($cameras)' data-windows='@json($windows)' data-state='@json($state)'>
<h1>Mode actuel</h1>
<div class="card">
    <div id="m_buttons" class="row" role="group" aria-label="Mode">
        <button id="m_home" class="chip" type="button" aria-pressed="false">🏠 Maison</button>
        <button id="m_away" class="chip" type="button" aria-pressed="false">🚪 Absent</button>
        <button id="m_auto" class="chip" type="button" aria-pressed="false">⏱ Automatique (planning)</button>
    </div>
    <p id="m_status" class="muted" aria-live="polite"></p>
</div>

<h1>Planning « Absent »</h1>
<div class="card">
    <p class="muted" style="margin-top:0">Heures locales du serveur. Pendant ces plages le mode est « Absent » (en mode automatique) ; en dehors, « Maison ».</p>
    <div id="p_rows"></div>
    <div class="row" style="gap:.3rem;margin:.4rem 0"><button id="p_add" class="sec sm" type="button">+ Ajouter une plage</button><button id="p_work" class="sec sm" type="button">Jours ouvrés 8 h–18 h</button></div>
    <div class="row" style="gap:.3rem"><button id="p_save" class="sm" type="button">Enregistrer le planning</button><span id="p_msg" class="muted" aria-live="polite"></span></div>
</div>

<h1>Effet sur chaque caméra</h1>
<p class="muted">« Comme d'habitude » = le réglage propre de la caméra (écran Caméras). Un choix ici ne s'applique que pendant ce mode.</p>
<div id="m_cams"></div>
</div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('modes.js') }}" defer></script>
@endpush
