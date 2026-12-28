@extends('layouts.app')
@section('guest', '1')
@section('hero')<canvas id="hero" aria-hidden="true"></canvas>@endsection
@push('scripts')<script type="module" src="{{ \App\Support\Assets::js('scenes/hero.js') }}"></script>@endpush
@section('title', 'Invitation')
@section('content')
    <h1>Bienvenue {{ $name }}</h1>
    <p>Vous êtes invité(e) à utiliser le système de vidéosurveillance de la maison.</p>
    <ul style="margin:.6rem 0 .8rem 1.1rem;padding:0;line-height:1.6">
        <li>Connectez-vous avec <b>votre compte habituel</b> (identifiant : <b>{{ $login }}</b>) : aucun nouveau mot de passe n'est créé.</li>
        <li>Un <b>code de vérification</b> vous est envoyé par e-mail à chaque connexion sur un nouvel appareil.</li>
        @if($count > 0)<li>Vos accès à <b>{{ $count }} caméra{{ $count > 1 ? 's' : '' }}</b> ont été préparés : ils s'activent dès votre première connexion.</li>@endif
    </ul>
    <p class="muted" style="font-size:.88rem">Cette invitation est valable jusqu'au {{ \Carbon\CarbonImmutable::parse($until, 'UTC')->setTimezone($tz)->format('d/m/Y à H:i') }} et ne peut servir qu'une fois. Ce lien ne donne accès à rien sans votre mot de passe.</p>
    <form method="post" action="/invitation/connexion">@csrf<button>Me connecter</button></form>
@endsection
