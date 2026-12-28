@extends('layouts.app')
@section('width','narrow')
@section('title', 'Notifications')
@section('content')
<div id="np" data-cameras='@json($cameras)' data-prefs='@json($prefs)' data-types='@json($types)' data-devices='@json($devices)' data-tz="{{ $tz }}">
<h1>Cet appareil</h1>
<div class="card">
    <p id="n_status" class="muted" aria-live="polite">Vérification…</p>
    <div id="n_ios" class="err" hidden style="color:var(--txt);border:1px solid #d9a21b;border-radius:.5rem;padding:.6rem">
        <b>Sur iPhone ou iPad</b>, les notifications ne fonctionnent que pour l'application <b>ajoutée à l'écran d'accueil</b> (iOS 16.4 ou plus récent) :
        <ol style="margin:.3rem 0 0 1.1rem;padding:0"><li>Ouvrez ce site dans <b>Safari</b>.</li><li>Touchez <b>Partager</b> (le carré avec une flèche) puis <b>Sur l'écran d'accueil</b>.</li><li>Ouvrez l'application <b>NVR</b> depuis l'écran d'accueil, revenez sur cette page et touchez « Activer ».</li></ol>
    </div>
    <div class="row" style="gap:.3rem;margin-top:.4rem">
        <button id="n_install" class="sec sm" type="button" hidden>📲 Installer l'application</button>
        <button id="n_enable" class="sm" type="button" hidden>🔔 Activer sur cet appareil</button>
        <button id="n_disable" class="sec sm" type="button" hidden>Désactiver sur cet appareil</button>
        <button id="n_test" class="sec sm" type="button" hidden>Envoyer un test</button>
    </div>
    <p id="n_msg" class="muted" aria-live="polite"></p>
</div>

<h2>Mes appareils</h2>
<div id="n_devices"></div>

<h1>Préférences</h1>
<div class="card">
    <label style="display:flex;gap:.5rem;align-items:center;font-weight:400;margin-top:0"><input id="n_on" type="checkbox" style="width:auto"> Recevoir les notifications</label>
    <div class="row" style="gap:.3rem;align-items:center;margin:.4rem 0">
        <span>Pause :</span><button class="sec sm n-pause" data-for="1h" type="button">1 h</button><button class="sec sm n-pause" data-for="8h" type="button">8 h</button><button class="sec sm n-pause" data-for="tomorrow" type="button">Jusqu'à demain 7 h</button><button class="sec sm n-pause" data-for="cancel" type="button">Reprendre</button>
        <span id="n_pause" class="muted"></span>
    </div>
    <div class="row" style="gap:.5rem;align-items:center">
        <label for="n_qs" style="margin:0;font-weight:400">Heures calmes de</label><input id="n_qs" type="time" style="width:auto"><label for="n_qe" style="margin:0;font-weight:400">à</label><input id="n_qe" type="time" style="width:auto">
        <button id="n_qclear" class="sec sm" type="button">Aucune</button>
    </div>
    <label style="display:flex;gap:.5rem;align-items:center;font-weight:400;margin-top:.6rem"><input id="n_img" type="checkbox" style="width:auto"> Joindre l'image de l'événement à la notification</label>
    <p class="muted" style="margin:.2rem 0">Désactivé par défaut : l'image transite par le service de notification de votre téléphone (Google, Apple, Mozilla). Le lien de l'image expire en 5 minutes.</p>
    <label style="display:flex;gap:.5rem;align-items:center;font-weight:400;margin-top:.6rem"><input id="n_hide" type="checkbox" style="width:auto"> Masquer les noms des personnes reconnues (affiche « Une personne connue »)</label>
    <p class="muted" style="margin:.2rem 0">Utile si l'écran de verrouillage de votre téléphone peut être lu par d'autres. Ne concerne que la reconnaissance de visages, si elle est activée.</p>
    <h2 style="margin-top:.8rem">Quoi, sur quelle caméra</h2>
    <div id="n_rules" style="overflow-x:auto"></div>
    <div class="row" style="gap:.3rem;margin-top:.6rem;align-items:center"><button id="n_save" class="sm" type="button">Enregistrer</button><span id="n_smsg" class="muted" aria-live="polite"></span></div>
</div>

<h2>Dernières notifications</h2>
<div class="card" id="n_log">
    @forelse($log as $l)
        <div class="muted">{{ \Carbon\CarbonImmutable::parse($l['at'], 'UTC')->setTimezone($tz)->format('d/m H:i') }} · {{ $l['camera'] ?? '—' }} · {{ ['alert' => 'alerte', 'summary' => 'résumé', 'test' => 'test'][$l['kind']] ?? $l['kind'] }} · {{ ['queued' => 'envoyée', 'skipped:grouped' => 'regroupée', 'skipped:paused' => 'en pause', 'skipped:quiet' => 'heures calmes', 'skipped:no-device' => 'aucun appareil'][$l['outcome']] ?? $l['outcome'] }}</div>
    @empty
        <p class="muted" style="margin:0">Aucune notification pour l'instant.</p>
    @endforelse
</div>
</div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('notifications.js') }}" defer></script>
@endpush
