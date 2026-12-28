<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#07090c">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="NVR">
    <link rel="preload" href="/fonts/inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ \App\Support\Assets::css('app.css') }}">
    <script src="{{ \App\Support\Assets::js('pwa.js') }}" defer></script>
    <title>@yield('title', 'NVR')</title>
</head>
@hasSection('guest')
<body class="guest" data-auth="{{ auth()->check() ? 1 : 0 }}">
@include('partials.icons')
@yield('hero')
<main class="guestcard @yield('guestclass')">
    <a class="brand" href="/" aria-label="NVR"><i><svg class="ic"><use href="#i-logo"/></svg></i>NVR</a>
    @yield('content')
</main>
@stack('scripts')
</body>
@else
<body data-auth="{{ auth()->check() ? 1 : 0 }}">
@include('partials.icons')
@php
    $u = auth()->user();
    $on = fn (string $p) => $p === '/' ? request()->is('/') : request()->is(ltrim($p, '/'), ltrim($p, '/').'/*');
    $main = [['/', 'Direct', 'live'], ['/vue', 'Vue d\'ensemble', 'site'], ['/lecture', 'Relecture', 'play'], ['/evenements', 'Événements', 'events'], ['/statistiques', 'Statistiques', 'stats']];
    $admin = $u->isAdmin() ? [['/cameras', 'Caméras', 'cam'], ['/modes', 'Modes', 'home'], ['/utilisateurs', 'Utilisateurs', 'users'], ['/personnes', 'Personnes', 'face'], ['/invitations', 'Invitations', 'mail']] : [];
    if ($u->isSuperAdmin()) { $admin[] = ['/admin/ia', 'Analyse par IA', 'ai']; $admin[] = ['/admin/ecrans', 'Écrans d\'affichage', 'site']; $admin[] = ['/admin/sauvegarde', 'Sauvegarde', 'backup']; $admin[] = ['/admin/mises-a-jour', 'Mises à jour', 'update']; $admin[] = ['/admin/acces', 'Accès et annuaire', 'shield']; }
    $acct = [['/notifications', 'Notifications', 'bell'], ['/compte', 'Mon compte', 'user']];
    $tabs = [['/', 'Direct', 'live'], ['/lecture', 'Relecture', 'play'], ['/evenements', 'Événements', 'events'], ['/statistiques', 'Stats', 'stats']];
    $roleLabel = $u->isSuperAdmin() ? 'Super-administrateur' : ['admin' => 'Administrateur', 'user' => 'Utilisateur', 'viewer' => 'Lecture seule'][$u->role] ?? $u->role;
@endphp
<div class="app">
    <aside class="rail" aria-label="Navigation">
        <a class="brand" href="/"><i><svg class="ic"><use href="#i-logo"/></svg></i>NVR</a>
        <nav class="nav">
            @foreach($main as [$href, $label, $ic])<a href="{{ $href }}" @if($on($href)) aria-current="page" @endif><svg class="ic"><use href="#i-{{ $ic }}"/></svg>{{ $label }}</a>@endforeach
            @if($admin)<div class="grp">Administration</div>
            @foreach($admin as [$href, $label, $ic])<a href="{{ $href }}" @if($on($href)) aria-current="page" @endif><svg class="ic"><use href="#i-{{ $ic }}"/></svg>{{ $label }}</a>@endforeach @endif
        </nav>
        <div class="spacer"></div>
        <nav class="nav">
            @foreach($acct as [$href, $label, $ic])<a href="{{ $href }}" @if($on($href)) aria-current="page" @endif><svg class="ic"><use href="#i-{{ $ic }}"/></svg>{{ $label }}</a>@endforeach
        </nav>
        <div class="me">
            <div class="av" aria-hidden="true">{{ mb_substr($u->login, 0, 2) }}</div>
            <div class="who"><b>{{ $u->login }}</b><span>{{ $roleLabel }}</span></div>
            <form method="post" action="/deconnexion">@csrf<button class="link" title="Déconnexion" aria-label="Déconnexion"><svg class="ic"><use href="#i-out"/></svg></button></form>
        </div>
    </aside>
    <div class="mainpane">
        <header class="topbar">
            <a class="brand mini" href="/" aria-label="NVR" style="padding:0"><i><svg class="ic"><use href="#i-logo"/></svg></i></a>
            <h1>@yield('title', 'NVR')</h1>
            <div class="sp"></div>
            @yield('actions')
            @if($u->role !== 'viewer' || true)
            <div id="housemode" class="seg" role="group" aria-label="Mode Maison / Absent">
                <button id="hm_home" type="button" aria-pressed="false" @disabled($u->role === 'viewer')>Maison</button>
                <button id="hm_away" type="button" aria-pressed="false" @disabled($u->role === 'viewer')>Absent</button>
                <button id="hm_auto" type="button" aria-pressed="false" @disabled($u->role === 'viewer') hidden>Auto</button>
                <span class="sr" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)">Mode : <b id="hm_state">…</b></span>
            </div>
            @endif
        </header>
        <main class="page @yield('width')">@yield('content')</main>
    </div>
</div>
<nav class="tabbar" aria-label="Navigation principale">
    @foreach($tabs as [$href, $label, $ic])<a href="{{ $href }}" @if($on($href)) aria-current="page" @endif><svg class="ic"><use href="#i-{{ $ic }}"/></svg>{{ $label }}</a>@endforeach
    <button type="button" id="moreBtn" aria-haspopup="dialog" aria-controls="moreSheet"><svg class="ic"><use href="#i-more"/></svg>Plus</button>
</nav>
<div id="moreSheet" class="sheet" role="dialog" aria-modal="true" aria-label="Plus" hidden>
    <div class="panel">
        <div class="grab"></div>
        <a href="/vue"><svg class="ic"><use href="#i-site"/></svg>Vue d'ensemble</a>
        <a href="/notifications"><svg class="ic"><use href="#i-bell"/></svg>Notifications</a>
        <a href="/compte"><svg class="ic"><use href="#i-user"/></svg>Mon compte</a>
        @if($admin)<div class="grp">Administration</div>
        @foreach($admin as [$href, $label, $ic])<a href="{{ $href }}"><svg class="ic"><use href="#i-{{ $ic }}"/></svg>{{ $label }}</a>@endforeach @endif
        <form method="post" action="/deconnexion">@csrf<button class="link" style="width:100%;justify-content:flex-start;gap:.8rem;padding:.8rem .6rem;color:var(--txt)"><svg class="ic"><use href="#i-out"/></svg>Déconnexion ({{ $u->login }})</button></form>
    </div>
</div>
<script src="{{ \App\Support\Assets::js('shell.js') }}" defer></script>
<script src="{{ \App\Support\Assets::js('housemode.js') }}" defer></script>
@stack('scripts')
</body>
@endif
</html>
