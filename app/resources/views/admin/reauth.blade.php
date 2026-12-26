@extends('layouts.app')
@section('title', 'Reconnexion nécessaire')
@section('content')
    <h1>Reconnexion nécessaire</h1>
    <p>Pour modifier l'annuaire, la messagerie ou la politique de connexion, il faut s'être connecté <b>avec le mot de passe et le code</b> il y a moins de 30 minutes.
        Votre session actuelle a été rétablie automatiquement (« rester connecté » ou session ancienne).</p>
    <form method="post" action="/deconnexion">@csrf<button>Se déconnecter puis se reconnecter</button></form>
    <p><a class="muted" href="/">← Direct</a></p>
@endsection
