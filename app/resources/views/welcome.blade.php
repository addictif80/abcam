@extends('layouts.app')
@section('width','narrow')
@section('title', 'Bienvenue')
@section('content')
<h1>Bienvenue {{ $name }}</h1>
<p class="muted">Votre accès est prêt. Voici comment en profiter, en trois étapes.</p>

<div class="card">
    <h2 style="margin-top:0">1. Vos caméras</h2>
    @if(count($cameras))
        <ul style="margin:.2rem 0 0 1.1rem;padding:0">@foreach($cameras as $c)<li>{{ $c }}</li>@endforeach</ul>
    @elseif($admin)
        <p class="muted" style="margin:0">Vous êtes administrateur : vous voyez toutes les caméras.</p>
    @else
        <p class="muted" style="margin:0">Aucune caméra ne vous est encore attribuée : demandez à l'administrateur de régler vos droits.</p>
    @endif
</div>

<div class="card">
    <h2 style="margin-top:0">2. Installer l'application sur votre téléphone</h2>
    <p style="margin:.2rem 0"><b>iPhone / iPad (Safari)</b> : touchez <i>Partager</i> puis <i>Sur l'écran d'accueil</i>. C'est <b>indispensable</b> pour recevoir les notifications sur iOS ; ouvrez ensuite l'application depuis l'icône ajoutée.</p>
    <p style="margin:.2rem 0"><b>Android (Chrome)</b> : menu ⋮ puis <i>Installer l'application</i> (ou <i>Ajouter à l'écran d'accueil</i>).</p>
    <p style="margin:.2rem 0"><b>Ordinateur</b> : rien à installer, le navigateur suffit.</p>
</div>

<div class="card">
    <h2 style="margin-top:0">3. Les notifications</h2>
    <p style="margin:.2rem 0 .6rem">Choisissez les caméras et les types d'événements qui vous concernent (personne, véhicule…), vos heures calmes, et activez les notifications sur cet appareil.</p>
    <a class="btn" href="/notifications">Régler mes notifications</a>
</div>

<p class="muted" style="font-size:.88rem">Compte <b>{{ $login }}</b> · vos codes de récupération et vos appareils se gèrent dans <a href="/compte">Mon compte</a>.</p>
<p><a class="btn" href="/">Ouvrir le direct</a></p>
@endsection
