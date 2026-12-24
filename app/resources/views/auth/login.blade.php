@extends('layouts.app')
@section('title', 'Connexion')
@section('content')
    <h1>Connexion</h1>
    <form method="post" action="/connexion">
        @csrf
        <label for="login">Identifiant</label>
        <input id="login" name="login" value="{{ old('login') }}" autocomplete="username" autocapitalize="none" required autofocus>
        <label for="password">Mot de passe</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        @error('login')<p class="err">{{ $message }}</p>@enderror
        <button>Continuer</button>
    </form>
@endsection
