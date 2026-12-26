@extends('layouts.app')
@section('title', 'Utilisateurs')
@section('bar')
<header class="bar">
    <a href="/" class="muted">← Direct</a><strong>Utilisateurs</strong>
    <span><a class="muted" href="/cameras">Caméras</a> · @if(auth()->user()->isSuperAdmin())<a class="muted" href="/admin/acces">Accès</a> · @endif<form method="post" action="/deconnexion" style="display:inline">@csrf<button class="link">Quitter</button></form></span>
</header>
@endsection
@section('content')
<h1>Utilisateurs</h1>
<p class="muted">Le rôle d'un compte de l'annuaire vient de ses groupes (administrateur, utilisateur, lecteur) ; ici vous choisissez les <b>caméras</b> qu'il peut voir, piloter et exporter. Un administrateur voit toutes les caméras. Un lecteur ne pilote ni n'exporte jamais.</p>
<div class="card">
    <label for="defaccess" style="margin-top:0">Nouveaux comptes de l'annuaire (à leur première connexion)</label>
    <select id="defaccess"><option value="none" @selected($default === 'none')>Aucune caméra (à autoriser un par un)</option><option value="view" @selected($default === 'view')>Voir toutes les caméras existantes</option></select>
    <span id="defmsg" class="muted" aria-live="polite"></span>
</div>
<div id="users" data-users='@json($users)' data-cameras='@json($cameras)' data-tz="{{ $tz }}"></div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('users.js') }}" defer></script>
@endpush
