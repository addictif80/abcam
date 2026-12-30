@extends('layouts.app')
@section('title', 'Caméras')
@section('content')
    <h1>Caméras</h1>

    <div id="existing">
    @forelse($cameras as $c)
        <div class="card row" data-id="{{ $c->id }}">
            <div style="flex:3"><strong>{{ $c->name }}</strong><br><span class="muted">{{ $c->ip }}{{ $c->model ? ' · '.$c->model : '' }}</span></div>
            <button class="sec sm js-del" data-id="{{ $c->id }}">Supprimer</button>
            <div class="row" style="flex-basis:100%">
                <label style="margin:0;font-weight:400">Enregistrement
                    <select class="js-rec" data-id="{{ $c->id }}" data-saved="{{ $c->record_mode }}" style="width:auto"><option value="off" @selected($c->record_mode === 'off')>Arrêté</option><option value="continuous" @selected($c->record_mode === 'continuous')>Continu</option><option value="event" @selected($c->record_mode === 'event')>Sur événement</option><option value="schedule" @selected($c->record_mode === 'schedule')>Selon un planning</option></select></label>
                <button type="button" class="sec sm js-plan" data-id="{{ $c->id }}" data-name="{{ $c->name }}" data-windows='@json($c->record_schedule["windows"] ?? [])'>Planning…</button>
                <label style="margin:0;font-weight:400;display:flex;gap:.3rem;align-items:center"><input type="checkbox" class="js-audio" data-id="{{ $c->id }}" style="width:auto" @checked($c->record_audio)> Enregistrer le son</label>
                <span class="muted" style="font-size:.78rem">Le son en direct n'a pas besoin de cette case. Enregistrer le son est plus sensible que l'image (conversations) : voir docs/RGPD.md.</span>
                <label style="margin:0;font-weight:400;display:flex;gap:.3rem;align-items:center" title="Caméras Tapo : lumière / projecteur et sirène depuis le direct. Exige parfois le mot de passe du compte TP-Link ; à n'activer qu'après le diagnostic (docs/LUMIERE.md)."><input type="checkbox" class="js-light" data-id="{{ $c->id }}" style="width:auto" @checked(($c->light['enabled'] ?? false))> Lumière et sirène (Tapo)</label>
                <span class="js-recmsg muted" data-id="{{ $c->id }}"></span>
            </div>
            <div class="row js-detbox" data-id="{{ $c->id }}" data-zones='@json($c->detect["zones"] ?? [])' data-masks='@json($c->detect["masks"] ?? [])' style="flex-basis:100%">
                <label style="margin:0;font-weight:400;display:flex;gap:.3rem;align-items:center"><input type="checkbox" class="js-det-on" style="width:auto" @checked($c->detect['enabled'] ?? false)> Détection de mouvement</label>
                <label style="margin:0;font-weight:400">Sensibilité <input type="number" class="js-det-sens" min="1" max="10" value="{{ $c->detect['sensitivity'] ?? 5 }}" style="width:4.5rem"></label>
                <label style="margin:0;font-weight:400">Avant <input type="number" class="js-det-pre" min="0" max="30" value="{{ $c->pre_roll_s }}" style="width:4.5rem"> s</label>
                <label style="margin:0;font-weight:400">Après <input type="number" class="js-det-post" min="0" max="120" value="{{ $c->post_roll_s }}" style="width:4.5rem"> s</label>
                <button type="button" class="sec sm js-zones" data-id="{{ $c->id }}" data-name="{{ $c->name }}">Zones et masques</button>
                <span class="js-detmsg muted"></span>
            </div>
        </div>
    @empty
        <p class="muted">Aucune caméra pour l'instant.</p>
    @endforelse
    </div>

    <h1>Stockage</h1>
    <div class="card">
        <label for="ret" style="margin-top:0">Conservation des enregistrements (jours)</label>
        <div class="row"><input id="ret" type="number" min="1" max="365" value="{{ (int) \App\Support\Settings::get('retention_days', (string) config('nvr.retention_days')) }}"><button id="retsave" class="sec sm" type="button">Enregistrer</button></div>
        <p id="recstate" class="muted"></p>
        <p class="muted">Les segments et événements plus anciens sont supprimés automatiquement, sauf ceux que vous verrouillez.</p>
    </div>
    @if(auth()->user()->isSuperAdmin())
    <div class="card" id="purgebox" style="border-color:var(--bad)">
        <h2 style="margin-top:0">Tout purger maintenant</h2>
        <p style="margin:.2rem 0 .6rem">Supprime <b>immédiatement et définitivement</b> tous les enregistrements et événements (images, clips) de <b>cette machine</b>. La copie hors site n'est pas touchée. Le segment en cours d'écriture est épargné.</p>
        <label class="row" style="gap:.5rem;margin:0 0 .6rem"><input type="checkbox" id="purge_locked"> Inclure aussi les éléments <b>verrouillés</b> (qui sont normalement protégés)</label>
        <label style="display:block;max-width:22rem">Pour confirmer, saisissez <b id="purge_need">PURGER</b><input id="purge_confirm" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="20"></label>
        <div class="row" style="margin-top:.6rem"><button type="button" id="purge_go" class="danger" disabled style="margin:0">Tout purger maintenant</button><span id="purge_msg" class="muted" aria-live="polite"></span></div>
    </div>
    @endif

    <h1>Ajouter</h1>
    @if(count($subnets) === 0)
        <p class="err">Aucun sous-réseau autorisé : configurez-les dans l'assistant d'installation.</p>
    @else
    <p class="muted">Sous-réseaux explorés : {{ implode(', ', $subnets) }}</p>
    <button id="scan" type="button">Rechercher des caméras</button>
    <progress id="prog" max="100" value="0" hidden></progress>
    <p id="scanmsg" class="muted"></p>

    <div id="found" hidden>
        <div class="card">
            <strong>Identifiants communs</strong>
            <p class="muted">Compte caméra créé dans l'application Tapo. Aucun essai automatique : ils ne sont utilisés qu'une fois, pour les caméras cochées.</p>
            <label for="cu">Compte</label><input id="cu" autocomplete="off" autocapitalize="none">
            <label for="cp">Mot de passe</label><input id="cp" type="password" autocomplete="new-password">
        </div>
        <div id="list"></div>
        <div class="row"><button id="detect" type="button" class="sec">Détecter les flux</button><button id="addsel" type="button">Ajouter la sélection</button></div>
    </div>

    <details class="card"><summary>Ajout manuel</summary>
        <label>Nom</label><input id="mn"><label>Adresse IP</label><input id="mi" inputmode="decimal">
        <label>Compte</label><input id="mu" autocomplete="off" autocapitalize="none"><label>Mot de passe</label><input id="mp" type="password" autocomplete="new-password">
        <button id="madd" type="button">Ajouter</button><p id="mmsg" class="muted"></p>
    </details>
    @endif
@endsection
<div id="pland" hidden style="position:fixed;inset:0;z-index:50;background:#000c;overflow:auto;padding:.6rem">
    <div class="card" style="max-width:44rem;margin:0 auto">
        <strong>Planning d'enregistrement : <span id="planname"></span></strong>
        <p class="muted" style="margin:.3rem 0">Heures locales du serveur. Hors des plages ci-dessous, rien n'est enregistré. <b>Continu</b> : enregistrement permanent. <b>Sur événement</b> : seulement autour des mouvements détectés (avant et après réglables) ; la détection de mouvement doit être activée. Si deux plages se chevauchent, « continu » l'emporte. « 00:00 » en fin de plage signifie minuit.</p>
        <div id="planrows"></div>
        <div class="row" style="gap:.3rem;margin:.4rem 0">
            <button id="planadd" class="sec sm" type="button">+ Ajouter une plage</button>
            <button id="planall" class="sec sm" type="button">24 h/24 en continu</button>
            <button id="planwork" class="sec sm" type="button">Jours ouvrés 8 h–18 h</button>
            <button id="plannight" class="sec sm" type="button">Nuit sur événement</button>
        </div>
        <div class="row" style="gap:.3rem"><button id="plansave" class="sm" type="button">Enregistrer et activer</button><button id="planclose" class="sec sm" type="button">Fermer</button><span id="planmsg" class="muted" aria-live="polite"></span></div>
    </div>
</div>
<div id="zoned" hidden style="position:fixed;inset:0;z-index:50;background:#000c;overflow:auto;padding:.6rem">
    <div class="card" style="max-width:56rem;margin:0 auto">
        <strong>Zones et masques : <span id="zname"></span></strong>
        <p class="muted" style="margin:.3rem 0"><b>Zone surveillée</b> : si vous en tracez, seules ces zones sont analysées. <b>Masque</b> : partie ignorée (voie publique, voisins, arbre, ciel). Choisissez le type, touchez <b>Tracer une forme</b>, puis posez des points sur l'image : ils se relient par des lignes. Touchez le premier point (cerclé) ou <b>Fermer la forme</b> pour terminer. Ensuite, <b>déplacez</b> un point en le faisant glisser, <b>double-touchez</b> un côté pour ajouter un point.</p>
        <div class="row" style="gap:.3rem;margin:.3rem 0">
            <button id="zmodezone" class="chip" type="button" aria-pressed="true" style="border-color:#2ecc71">⬡ Zone surveillée</button>
            <button id="zmodemask" class="chip" type="button" aria-pressed="false" style="border-color:#ff4d4d">⬡ Masque</button>
        </div>
        <div class="row" style="gap:.3rem;margin:.3rem 0">
            <button id="zdraw" class="sm" type="button" aria-pressed="false">✎ Tracer une forme</button>
            <button id="zshut" class="sec sm" type="button" disabled>Fermer la forme</button>
            <button id="zrect" class="sec sm" type="button">▭ Ajouter un rectangle</button>
            <button id="zundo" class="sec sm" type="button">Annuler la dernière forme</button>
        </div>
        <div class="row" style="gap:.3rem;margin:.3rem 0">
            <button id="zdelpt" class="sec sm" type="button" disabled>Supprimer le point</button>
            <button id="zdelshape" class="sec sm" type="button" disabled>Supprimer la forme</button>
            <button id="zclear" class="sec sm" type="button">Tout effacer</button>
        </div>
        <div style="position:relative;background:#111;aspect-ratio:16/9;border-radius:.4rem;overflow:hidden">
            <img id="zimg" alt="Image de la caméra" style="position:absolute;inset:0;width:100%;height:100%;object-fit:fill">
            <canvas id="zcv" style="position:absolute;inset:0;width:100%;height:100%;touch-action:none;cursor:crosshair"></canvas>
        </div>
        <div id="zcount" class="muted" style="margin:.3rem 0"></div>
        <div id="zlist" style="margin:.2rem 0"></div>
        <div class="row" style="gap:.3rem"><button id="zsave" class="sm" type="button">Enregistrer</button><button id="zclose" class="sec sm" type="button">Fermer</button><span id="zmsg" class="muted" aria-live="polite"></span></div>
    </div>
</div>
@push('scripts')
<script src="{{ \App\Support\Assets::js('zones.js') }}" defer></script>
<script src="{{ \App\Support\Assets::js('schedule.js') }}" defer></script>
<script src="{{ \App\Support\Assets::js('cameras.js') }}" defer></script>
@endpush
