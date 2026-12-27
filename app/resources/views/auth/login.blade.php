@extends('layouts.app')
@section('guest', '1')
@section('hero')<canvas id="hero" aria-hidden="true"></canvas>@endsection
@push('scripts')<script type="module" src="{{ \App\Support\Assets::js('scenes/hero.js') }}"></script>@endpush
@section('title', 'Connexion')
@section('content')
    <h1>Connexion</h1>
    <form method="post" action="/connexion">
        @csrf
        <label for="login">Identifiant</label>
        <input id="login" name="login" value="{{ old('login') }}" autocomplete="username" autocapitalize="none" required autofocus>
        <label for="password">Mot de passe</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <label style="display:flex;gap:.5rem;align-items:center;font-weight:400;margin-top:.6rem"><input id="remember" name="remember" type="checkbox" value="1" style="width:auto"> Rester connecté sur cet appareil (90 jours)</label>
        @error('login')<p class="err">{{ $message }}</p>@enderror
        <button>Continuer</button>
    </form>
@endsection
