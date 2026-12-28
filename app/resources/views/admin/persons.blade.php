@extends('layouts.app')
@section('title', 'Personnes')
@section('content')
<div id="prs" data-super="{{ $super ? 1 : 0 }}" data-cameras='@json($cameras)' data-enabled="{{ $enabled ? 1 : 0 }}" data-days="{{ $days }}" data-tz="{{ config('nvr.timezone') }}">
    <div class="pagehead"><div><h1>Personnes</h1><p class="sub">Reconnaissance de visages <b>100 % locale</b> : rien ne quitte ce serveur. Nommez les personnes que vous connaissez ; leur nom et leur nombre de passages du jour accompagnent alors les notifications.</p></div></div>

    <div class="card" style="border-color:var(--warn)">
        <b>Données biométriques.</b> Un visage est une donnée sensible (RGPD, art. 9). L'usage strictement domestique est toléré ; il ne l'est pas si une caméra filme la voie publique ou le terrain d'un voisin : utilisez les <b>masques de confidentialité</b> (ces zones ne sont jamais analysées), informez vos proches et visiteurs.
        Les visages <b>jamais nommés</b> sont supprimés au bout de <b id="prs_days">{{ $days }}</b> jours ; chaque personne peut être effacée à tout moment.
    </div>

    <div id="prs_engine" class="card" hidden></div>

    @if($super)
    <div class="card" id="prs_settings">
        <h2 style="margin-top:0">Réglages</h2>
        <label class="row" style="gap:.5rem;margin:0"><input type="checkbox" id="s_on"> Activer la reconnaissance de visages</label>
        <label style="display:block;max-width:20rem;margin-top:.6rem">Conserver les visages jamais nommés (jours)<input id="s_days" type="number" min="1" max="30" value="{{ $days }}"></label>
        <label class="row" style="gap:.5rem;margin:.6rem 0 0" id="s_erase_row"><input type="checkbox" id="s_erase"> À la désactivation, effacer aussi toutes les personnes enregistrées</label>
        <h3 style="margin:1rem 0 .3rem">Caméras concernées</h3>
        <div id="s_cams" class="stack" style="gap:.5rem"></div>
        <div class="row" style="margin-top:.8rem"><button type="button" id="s_save" style="margin:0">Enregistrer les réglages</button><span id="s_msg" class="muted" aria-live="polite"></span></div>
        <details style="margin-top:1rem"><summary class="muted">Tout effacer</summary>
            <p style="margin:.5rem 0">Supprime <b>toutes</b> les personnes : empreintes, vignettes, passages (y compris les personnes nommées). Irréversible.</p>
            <div class="row"><input id="e_confirm" placeholder="Saisissez EFFACER" autocomplete="off" maxlength="20" style="max-width:14rem"><button type="button" class="danger" id="e_go" disabled style="margin:0">Tout effacer</button><span id="e_msg" class="muted"></span></div>
        </details>
    </div>
    @endif

    <div class="row" style="gap:.4rem;margin:.6rem 0"><button type="button" class="sec sm js-f active" data-f="all" style="margin:0">Toutes</button><button type="button" class="sec sm js-f" data-f="named" style="margin:0">Nommées</button><button type="button" class="sec sm js-f" data-f="unnamed" style="margin:0">Non nommées</button></div>
    <div id="prs_list" class="prs-grid"></div>
    <p id="prs_empty" class="muted" hidden>Aucune personne pour l'instant. Elles apparaissent ici quand un visage est détecté sur un événement (caméra activée ci-dessus).</p>
</div>
<style>
.prs-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(17rem,1fr));gap:.8rem}
.prs-card{padding:.8rem}
.prs-thumbs{display:flex;gap:.3rem;flex-wrap:wrap;margin-bottom:.5rem}
.prs-thumbs img{width:4.2rem;height:4.2rem;object-fit:cover;border-radius:.6rem;background:#0b0f14;border:1px solid var(--line,#222)}
.prs-thumbs .big{width:7rem;height:7rem}
.prs-thumbs button{padding:0;border:0;background:none;margin:0;cursor:pointer;position:relative}
.prs-thumbs button .x{position:absolute;right:2px;top:2px;background:rgba(0,0,0,.65);color:#fff;border-radius:50%;width:1.2rem;height:1.2rem;font-size:.8rem;line-height:1.2rem;text-align:center;opacity:0;transition:opacity .15s}
.prs-thumbs button:hover .x,.prs-thumbs button:focus .x{opacity:1}
.prs-stat{display:flex;gap:.8rem;font-size:.85rem;margin:.3rem 0}
button.active{outline:2px solid var(--accent,#5ea0ff)}
</style>
<script src="{{ \App\Support\Assets::js('persons.js') }}" defer></script>
@endsection
