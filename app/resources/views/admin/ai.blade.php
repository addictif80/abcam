@extends('layouts.app')
@section('width','narrow')
@section('title', 'Analyse par IA')
@section('content')
<div id="ai" data-cameras='@json($cameras)' data-provider="{{ $settings['provider'] }}">
<h1>Analyse par IA</h1>
<div class="card" id="info-local" @if($settings['provider'] !== 'local') hidden @endif>
    <b>Modèle local : rien ne quitte cette machine</b>
    <ul style="margin:.3rem 0 0 1.1rem;padding:0">
        <li>Un modèle de détection d'objets (YOLOX, licence Apache-2.0) tourne <b>sur ce serveur</b> : aucune image n'est envoyée à un tiers, aucun compte, aucun coût par analyse. Fichiers contrôlés par somme de contrôle à l'installation et au chargement.</li>
        <li>Il reconnaît <b>personne, véhicule et animal</b>, avec la position exacte de chaque objet. Il <b>ne reconnaît pas les colis</b> et ne décrit pas la scène (la description est fabriquée : « Détecté : 2 personnes, 1 voiture. »). Aucune identification de personne.</li>
        <li>Vos <b>masques de confidentialité</b> et zones surveillées sont appliqués avant l'analyse, comme pour le service tiers. Coût : quelques dixièmes de seconde de processeur par image, seulement quand un mouvement est détecté.</li>
    </ul>
</div>
<div class="card" id="warn-1min" style="border-color:#d9a21b" @if($settings['provider'] === 'local') hidden @endif>
    <b>Avant de l'activer : ce qui quitte votre domicile</b>
    <ul style="margin:.3rem 0 0 1.1rem;padding:0">
        <li>Désactivée par défaut, activée <b>caméra par caméra</b>. L'enregistrement, la détection de mouvement et les notifications <b>ne dépendent jamais</b> de l'IA : si 1min.ai est lent, en panne ou sans crédit, l'événement est enregistré et notifié quand même.</li>
        <li>Seulement <b>quand un mouvement est détecté</b>, 1 à 3 images de l'instant sont envoyées à <b>1min.ai</b> (société tierce, qui les transmet au modèle choisi, par exemple OpenAI) pour dire s'il y a une personne, un véhicule, un animal ou un colis.</li>
        <li><b>Vos masques de confidentialité sont appliqués avant l'envoi</b> (zones noircies), ainsi que tout ce qui est hors de vos zones surveillées ; l'image est réduite et ses métadonnées retirées. <b>Aucune reconnaissance faciale.</b> Aucune copie des images envoyées n'est gardée sur ce serveur.</li>
        <li>Chaque envoi est inscrit dans le journal ci-dessous (quand, quelle caméra, combien d'images) — jamais leur contenu. Voir <code>docs/RGPD.md</code> : information des personnes filmées, voie publique, voisins.</li>
    </ul>
</div>

<div class="card">
    <label style="display:flex;gap:.5rem;align-items:center;font-weight:400;margin-top:0"><input id="a_enabled" type="checkbox" style="width:auto" @checked($settings['enabled'])> Autoriser l'analyse par IA (les caméras doivent encore être activées une à une)</label>
    <label for="a_provider">Qui analyse les images ?</label>
    <select id="a_provider">
        <option value="local" @selected($settings['provider'] === 'local')>Un modèle local sur ce serveur (rien ne sort, gratuit)</option>
        <option value="1min" @selected($settings['provider'] === '1min')>Le service 1min.ai (images envoyées à un tiers, payant)</option>
    </select>
    <div id="p-local" @if($settings['provider'] !== 'local') hidden @endif>
        <div class="row">
            <div style="flex:2"><label for="a_lmodel">Modèle local</label><select id="a_lmodel">@foreach($settings['local_models'] as $k => $label)<option value="{{ $k }}" @selected($settings['local_model'] === $k)>{{ $label }}</option>@endforeach</select>
                <span class="muted">Installé par <code>install.sh</code> dans <code>/opt/nvr/models</code>.@if(isset($live['local_models'])) @foreach($live['local_models'] as $k => $present) {{ $k }} : {!! $present ? 'présent' : '<b>absent</b>' !!}. @endforeach @endif</span></div>
            <div style="flex:1"><label for="a_lconf">Seuil de confiance</label><input id="a_lconf" inputmode="numeric" value="{{ $settings['local_conf'] }}"><span class="muted">% (20 à 90) : plus haut = moins de fausses alertes, plus d'oublis</span></div>
        </div>
    </div>
    <div id="p-1min" @if($settings['provider'] === 'local') hidden @endif>
        <label for="a_key">Clé API 1min.ai</label><input id="a_key" type="password" autocomplete="new-password" placeholder="{{ $settings['key_set'] ? '•••••••• (enregistrée : laisser vide pour la conserver)' : '' }}">
        <div class="row">
            <div style="flex:2"><label for="a_model">Modèle</label><input id="a_model" value="{{ $settings['model'] }}" autocomplete="off"><span class="muted">Un modèle qui comprend les images (ex. gpt-4o-mini).</span></div>
        </div>
    </div>
    <div class="row"><div style="flex:1"><label for="a_quota">Quota par jour</label><input id="a_quota" inputmode="numeric" value="{{ $settings['quota'] }}"><span class="muted">analyses ; 0 = illimité</span></div></div>
    <div class="row" style="margin-top:.8rem;gap:.3rem"><button id="a_test" class="sec sm" type="button">Tester la connexion</button><button id="a_save" class="sm" type="button">Enregistrer</button></div>
    <div id="a_msg" aria-live="polite" style="margin-top:.4rem"></div>
</div>

<h1>Par caméra</h1>
<div id="a_cams"></div>

<h1>Consommation</h1>
<div class="card" id="a_usage">
    <div>Aujourd'hui : <b>{{ $today['requests'] }}</b> analyse(s), <b>{{ $today['images'] }}</b> image(s) {{ $settings['provider'] === 'local' ? 'analysée(s) ici' : 'envoyée(s)' }} · réussies {{ $today['ok'] }} · sans objet {{ $today['none'] }} · échecs {{ $today['failed'] }} · non envoyées (quota, délai, coupure) {{ $today['skipped'] }}@if($settings['quota']) · quota {{ $settings['quota'] }}/jour @endif</div>
    @if(isset($state['credit_used']))<div class="muted">Crédits 1min.ai : {{ number_format((int) $state['credit_used'], 0, ',', ' ') }}@if(isset($state['credit_limit'])) sur {{ number_format((int) $state['credit_limit'], 0, ',', ' ') }}@endif (valeurs annoncées par le fournisseur à la dernière réponse)</div>@endif
    @if(($live['blocked'] ?? '') !== '')<div class="err">Analyses suspendues : {{ $codes[$live['blocked']] ?? $live['blocked'] }}</div>@endif
    @if(!empty($state['last_error']))<div class="muted">Dernière erreur : {{ $state['last_error'] }}</div>@endif
    @if(!empty($state['last_ok_at']))<div class="muted">Dernière analyse réussie : {{ \Carbon\CarbonImmutable::parse($state['last_ok_at'], 'UTC')->setTimezone($tz)->format('d/m H:i:s') }}</div>@endif
    @if(count($days))<table style="width:100%;border-collapse:collapse;margin-top:.5rem"><tr><th style="text-align:left">Jour</th><th>Analyses</th><th>Images</th><th>Réussies</th><th>Échecs</th></tr>@foreach($days as $d)<tr><td>{{ $d['day'] }}</td><td style="text-align:center">{{ $d['requests'] }}</td><td style="text-align:center">{{ $d['images'] }}</td><td style="text-align:center">{{ $d['ok'] }}</td><td style="text-align:center">{{ $d['failed'] }}</td></tr>@endforeach</table>@endif
</div>

<h1>{{ $settings['provider'] === 'local' ? 'Journal des analyses' : 'Journal des envois' }}</h1>
<div class="card" id="a_log">
    @forelse($log as $l)
        <div class="muted">{{ \Carbon\CarbonImmutable::parse($l['at'], 'UTC')->setTimezone($tz)->format('d/m H:i:s') }} · {{ $l['camera'] }} · événement {{ $l['event'] ?? '—' }} · {{ $l['images'] }} image(s), {{ $l['kb'] }} Ko · {{ $l['model'] }} · {{ $l['outcome'] }}@if($l['ms']) · {{ $l['ms'] }} ms @endif</div>
    @empty
        <p class="muted" style="margin:0">Aucun envoi pour l'instant.</p>
    @endforelse
</div>
</div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('ai.js') }}" defer></script>
@endpush
