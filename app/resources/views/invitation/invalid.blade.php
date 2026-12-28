@extends('layouts.app')
@section('guest', '1')
@section('title', 'Invitation')
@section('content')
    <h1>Invitation invalide ou expirée</h1>
    <p>Ce lien ne fonctionne plus : il a peut-être déjà servi, expiré (les invitations sont valables 48 heures) ou été annulé.</p>
    <p class="muted">Si vous avez déjà accès, <a href="/connexion">connectez-vous ici</a>. Sinon, demandez une nouvelle invitation à la personne qui administre le système.</p>
@endsection
