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
        </div>
    @empty
        <p class="muted">Aucune caméra pour l'instant.</p>
    @endforelse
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
<script src="/js/cameras.js" defer></script>
@endpush
