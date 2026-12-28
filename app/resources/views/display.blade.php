<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#000000">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png">
    <link rel="stylesheet" href="{{ \App\Support\Assets::css('display.css') }}">
    <title>Affichage</title>
</head>
<body data-paired="{{ $paired ? 1 : 0 }}" data-tz="{{ $tz }}">
<main id="pair" @if($paired) hidden @endif>
    <div class="pairbox">
        <div class="eyebrow">Écran d'affichage</div>
        <div id="pair_code" class="code" aria-live="polite">· · · ·</div>
        <p id="pair_help">Dans le panneau d'administration, ouvrez <b>Écrans</b> et saisissez ce code pour associer cet écran.</p>
        <p id="pair_state" class="muted"></p>
    </div>
</main>
<div id="wall" hidden>
    <div id="grid" class="grid"></div>
    <div id="clock" class="clock" hidden></div>
    <div id="msg" class="msg" hidden></div>
</div>
<script src="{{ \App\Support\Assets::js('player.js') }}"></script>
<script src="{{ \App\Support\Assets::js('display.js') }}"></script>
</body>
</html>
