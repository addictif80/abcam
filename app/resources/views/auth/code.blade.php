@extends('layouts.app')
@section('guest', '1')
@section('hero')<canvas id="hero" aria-hidden="true"></canvas>@endsection
@push('scripts')<script type="module" src="{{ \App\Support\Assets::js('scenes/hero.js') }}"></script>@endpush
@section('title', 'Code de vérification')
@section('content')
    <h1>Code de vérification</h1>
    @if($method === 'email')
        <p class="muted">Un code à 6 chiffres vient d'être envoyé à <b>{{ $maskedEmail }}</b>. Il est valable 10 minutes.</p>
    @else
        <p class="muted">Saisissez le code à 6 chiffres de votre application d'authentification.</p>
    @endif
    <form method="post" action="/connexion/code">
        @csrf
        <label for="code">{{ $method === 'email' ? 'Code reçu (ou code de récupération)' : 'Code' }}</label>
        <input id="code" name="code" inputmode="{{ $method === 'email' ? 'text' : 'numeric' }}" autocomplete="one-time-code" {!! $method === 'email' ? '' : 'pattern="[0-9 ]*"' !!} maxlength="24" required autofocus>
        @if($method === 'email')
            <label style="display:flex;gap:.5rem;align-items:center;font-weight:400;margin-top:.6rem"><input id="trust" name="trust" type="checkbox" value="1" style="width:auto"> Ne plus me demander de code sur cet appareil pendant 30 jours</label>
        @endif
        @error('code')<p class="err">{{ $message }}</p>@enderror
        @if(session('status'))<p class="muted" role="status">{{ session('status') }}</p>@endif
        <button>Se connecter</button>
    </form>
    @if($method === 'email')
        <form method="post" action="/connexion/renvoyer">@csrf<button id="resend" class="sec sm" type="submit">Renvoyer un code</button></form>
    @endif
    <p><a class="muted" href="/connexion">Annuler</a></p>
@endsection
