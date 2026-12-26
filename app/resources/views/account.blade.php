@extends('layouts.app')
@section('title', 'Mon compte')
@section('bar')
<header class="bar">
    <a href="/" class="muted">← Direct</a><strong>Mon compte</strong>
    <form method="post" action="/deconnexion" style="display:inline">@csrf<button class="link">Quitter</button></form>
</header>
@endsection
@section('content')
<h1>{{ auth()->user()->login }}</h1>
<p class="muted">Rôle : <b>{{ ['admin' => 'administrateur', 'user' => 'utilisateur', 'viewer' => 'lecteur'][auth()->user()->role] ?? auth()->user()->role }}</b>
    · compte {{ $isLdap ? 'de l\'annuaire' : 'local' }}@if(auth()->user()->email) · {{ auth()->user()->email }}@endif</p>

@if($codes)
<div class="card" id="newcodes" style="border-color:#d9a21b">
    <strong>Vos codes de récupération</strong>
    <p class="muted">Gardez-les en lieu sûr (gestionnaire de mots de passe, papier). Chacun ne sert qu'une fois et remplace le code reçu par e-mail si vous n'avez plus accès à votre messagerie.
        <b>Ils ne seront plus jamais affichés.</b></p>
    <pre id="codelist" style="font-size:1.05rem;line-height:1.6">{{ implode("\n", $codes) }}</pre>
</div>
@endif

@if($isLdap)
<h2>Codes de récupération</h2>
<p class="muted" id="remaining">{{ $remaining }} code(s) non utilisé(s).</p>
<form method="post" action="/compte/codes" onsubmit="return confirm('Les anciens codes seront invalidés. Continuer ?')">@csrf<button class="sec sm">Générer de nouveaux codes</button></form>
@endif

<h2>Appareils</h2>
<p class="muted">Un appareil « reste connecté » (jusqu'à 90 jours sans l'utiliser) et/ou est « de confiance » (pas de code par e-mail pendant 30 jours). Retirez ceux que vous ne reconnaissez pas.</p>
<div id="devices" data-devices='@json($devices)' data-tz="{{ $tz }}"></div>
<button id="revokeothers" class="sec sm" type="button">Déconnecter tous les autres appareils</button>
<p id="devmsg" class="muted" aria-live="polite"></p>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('account.js') }}" defer></script>
@endpush
