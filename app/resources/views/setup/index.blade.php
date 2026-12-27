@extends('layouts.app')
@section('title', 'Installation')
@section('guest', '1')
@section('hero')<canvas id="hero" aria-hidden="true"></canvas>@endsection
@push('scripts')<script type="module" src="{{ \App\Support\Assets::js('scenes/hero.js') }}"></script>@endpush
@section('guestclass', 'guestwide')
@section('content')
    <h1>Installation du NVR</h1>
@if(! $unlocked)
    <p>Saisissez le jeton d'installation affiché dans le terminal par <code>install.sh</code>.</p>
    <form method="post" action="/installation/jeton">
        @csrf
        <label for="token">Jeton d'installation</label>
        <input id="token" name="token" type="password" autocomplete="off" required>
        @error('token')<p class="err">{{ $message }}</p>@enderror
        <button>Continuer</button>
    </form>
@else
    <form method="post" action="/installation/terminer">
        @csrf
        <label for="domain">Nom de domaine public</label>
        <input id="domain" name="domain" value="{{ old('domain') }}" placeholder="cameras.exemple.fr" required>
        <small class="muted">Utilisé pour les liens, les cookies et les notifications. Le certificat est géré par Nginx Proxy Manager.</small>
        @error('domain')<p class="err">{{ $message }}</p>@enderror

        <label for="trusted_proxies">IP de Nginx Proxy Manager</label>
        <textarea id="trusted_proxies" name="trusted_proxies" rows="2" required>{{ old('trusted_proxies') }}</textarea>
        <small class="muted">Seules ces adresses sont crues pour l'IP réelle du visiteur (X-Forwarded-For).</small>
        @error('trusted_proxies')<p class="err">{{ $message }}</p>@enderror

        <label for="scan_subnets">Sous-réseaux caméras autorisés au balayage</label>
        <textarea id="scan_subnets" name="scan_subnets" rows="2" placeholder="192.168.10.0/24" required>{{ old('scan_subnets') }}</textarea>
        @error('scan_subnets')<p class="err">{{ $message }}</p>@enderror

        <button>Terminer l'installation</button>
    </form>
@endif
@endsection
