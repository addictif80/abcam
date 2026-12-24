@extends('layouts.app')
@section('title', 'Code de vérification')
@section('content')
    <h1>Code de vérification</h1>
    <p class="muted">Saisissez le code à 6 chiffres de votre application d'authentification.</p>
    <form method="post" action="/connexion/code">
        @csrf
        <label for="code">Code</label>
        <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="12" required autofocus>
        @error('code')<p class="err">{{ $message }}</p>@enderror
        <button>Se connecter</button>
    </form>
    <p><a class="muted" href="/connexion">Annuler</a></p>
@endsection
