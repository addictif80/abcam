@extends('layouts.app')
@section('title', 'Caméras')
@section('bar')
<header class="bar">
    <a href="/" class="muted">← Direct</a><strong>Caméras</strong>
    <form method="post" action="/deconnexion">@csrf<button class="link">Quitter</button></form>
</header>
@endsection
@section('content')
    <h1>Caméras</h1>

    <div id="existing">
    @forelse($cameras as $c)
        <div class="card row" data-id="{{ $c->id }}">
            <div style="flex:3"><strong>{{ $c->name }}</strong><br><span class="muted">{{ $c->ip }}{{ $c->model ? ' · '.$c->model : '' }}</span></div>
            <button class="sec sm js-del" data-id="{{ $c->id }}">Supprimer</button>
            <div class="row" style="flex-basis:100%">
                <label style="margin:0;font-weight:400">Enregistrement
                    <select class="js-rec" data-id="{{ $c->id }}" style="width:auto"><option value="off" @selected($c->record_mode === 'off')>Arrêté</option><option value="continuous" @selected($c->record_mode === 'continuous')>Continu</option></select></label>
                <label style="margin:0;font-weight:400;display:flex;gap:.3rem;align-items:center"><input type="checkbox" class="js-audio" data-id="{{ $c->id }}" style="width:auto" @checked($c->record_audio)> Audio</label>
                <span class="js-recmsg muted" data-id="{{ $c->id }}"></span>
            </div>
            <div class="row js-detbox" data-id="{{ $c->id }}" data-zones='@json($c->detect["zones"] ?? [])' data-masks='@json($c->detect["masks"] ?? [])' style="flex-basis:100%">
                <label style="margin:0;font-weight:400;display:flex;gap:.3rem;align-items:center"><input type="checkbox" class="js-det-on" style="width:auto" @checked($c->detect['enabled'] ?? false)> Détection de mouvement</label>
                <label style="margin:0;font-weight:400">Sensibilité <input type="number" class="js-det-sens" min="1" max="10" value="{{ $c->detect['sensitivity'] ?? 5 }}" style="width:4.5rem"></label>
                <label style="margin:0;font-weight:400">Avant <input type="number" class="js-det-pre" min="0" max="30" value="{{ $c->pre_roll_s }}" style="width:4.5rem"> s</label>
                <label style="margin:0;font-weight:400">Après <input type="number" class="js-det-post" min="0" max="120" value="{{ $c->post_roll_s }}" style="width:4.5rem"> s</label>
                <span class="js-detmsg muted"></span>
            </div>
        </div>
    @empty
        <p class="muted">Aucune caméra pour l'instant.</p>
    @endforelse
    </div>

    <h1>Stockage</h1>
    <div class="card">
        <label for="ret" style="margin-top:0">Conservation des enregistrements (jours)</label>
        <div class="row"><input id="ret" type="number" min="1" max="365" value="{{ (int) \App\Support\Settings::get('retention_days', (string) config('nvr.retention_days')) }}"><button id="retsave" class="sec sm" type="button">Enregistrer</button></div>
        <p id="recstate" class="muted"></p>
        <p class="muted">Les segments et événements plus anciens sont supprimés automatiquement, sauf ceux que vous verrouillez.</p>
    </div>

    <h1>Ajouter</h1>
    @if(count($subnets) === 0)
        <p class="err">Aucun sous-réseau autorisé : configurez-les dans l'assistant d'installation.</p>
    @else
    <p class="muted">Sous-réseaux explorés : {{ implode(', ', $subnets) }}</p>
    <button id="scan" type="button">Rechercher des caméras</button>
    <progress id="prog" max="100" value="0" hidden></progress>
    <p id="scanmsg" class="muted"></p>

    <div id="found" hidden>
        <div class="card">
            <strong>Identifiants communs</strong>
            <p class="muted">Compte caméra créé dans l'application Tapo. Aucun essai automatique : ils ne sont utilisés qu'une fois, pour les caméras cochées.</p>
            <label for="cu">Compte</label><input id="cu" autocomplete="off" autocapitalize="none">
            <label for="cp">Mot de passe</label><input id="cp" type="password" autocomplete="new-password">
        </div>
        <div id="list"></div>
        <div class="row"><button id="detect" type="button" class="sec">Détecter les flux</button><button id="addsel" type="button">Ajouter la sélection</button></div>
    </div>

    <details class="card"><summary>Ajout manuel</summary>
        <label>Nom</label><input id="mn"><label>Adresse IP</label><input id="mi" inputmode="decimal">
        <label>Compte</label><input id="mu" autocomplete="off" autocapitalize="none"><label>Mot de passe</label><input id="mp" type="password" autocomplete="new-password">
        <button id="madd" type="button">Ajouter</button><p id="mmsg" class="muted"></p>
    </details>
    @endif
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('cameras.js') }}" defer></script>
@endpush
