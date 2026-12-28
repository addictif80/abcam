@extends('layouts.app')
@section('title', 'Écrans d\'affichage')
@section('content')
<div id="dsp" data-cameras='@json($cameras)'>
    <div class="pagehead"><div><h1>Écrans d'affichage</h1><p class="sub">Tablette ou télévision <b>sans compte ni connexion</b> : ouvrez <code id="dsp_url"></code> sur l'écran, il affiche un code ; saisissez-le ici. L'écran reste associé <b>sans expiration</b> jusqu'à ce que vous le révoquiez. Lecture seule : aucun PTZ, aucune relecture, aucun export.</p></div></div>

    <div class="card" style="border-color:var(--warn)">
        <b>À savoir.</b> Quiconque obtient l'accès au navigateur de cet écran voit ses caméras. Choisissez seulement les caméras nécessaires, laissez les flux <b>secondaires</b> (le principal est réservé à l'option ci-dessous), limitez si possible au <b>réseau local / Tailscale</b>, et révoquez l'écran en cas de perte ou de vol.
    </div>

    <div class="card">
        <h2 style="margin-top:0" id="dsp_title">Associer un écran</h2>
        <form id="dsp_form" class="stack" style="max-width:38rem" autocomplete="off">
            <label id="dsp_code_row">Code affiché sur l'écran<input id="d_code" maxlength="12" placeholder="K7M2-9QXA" autocapitalize="characters" spellcheck="false" style="font-size:1.4rem;letter-spacing:.12em;text-transform:uppercase"></label>
            <label>Nom de l'écran<input id="d_name" required maxlength="60" placeholder="Salon, Entrée, Bureau…"></label>
            <fieldset style="border:0;padding:0;margin:0"><legend class="muted" style="padding:0 0 .3rem">Caméras affichées</legend><div id="d_cams" class="stack" style="gap:.2rem"></div></fieldset>
            <div class="row" style="gap:.6rem;flex-wrap:wrap">
                <label style="flex:1;min-width:10rem">Cases<select id="d_size"><option value="auto">Automatique</option>@foreach([1,4,6,9,16] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach</select></label>
                <label style="flex:1;min-width:10rem">Rotation (s’il y a plus de caméras que de cases)<select id="d_rotate"><option value="0">Aucune</option>@foreach([10,15,30,60] as $n)<option value="{{ $n }}">toutes les {{ $n }} s</option>@endforeach</select></label>
            </div>
            <label class="row" style="gap:.5rem;margin:0"><input type="checkbox" id="d_main"> Flux principal (haute qualité) quand une seule caméra occupe l'écran</label>
            <label class="row" style="gap:.5rem;margin:0"><input type="checkbox" id="d_clock" checked> Afficher l'heure</label>
            <label class="row" style="gap:.5rem;margin:0"><input type="checkbox" id="d_names" checked> Afficher le nom des caméras</label>
            <label>Réseaux autorisés (facultatif, séparés par des virgules)<input id="d_nets" maxlength="200" placeholder="192.168.1.0/24, 100.64.0.0/10" autocapitalize="off" spellcheck="false"></label>
            <label id="dsp_replace_row">Cet écran remplace<select id="d_replace"><option value="">— nouvel écran —</option></select></label>
            <div class="row"><button type="submit" id="d_save" style="margin:0">Associer</button><button type="button" class="sec" id="d_cancel" style="margin:0" hidden>Annuler la modification</button><span id="d_msg" class="muted" aria-live="polite"></span></div>
        </form>
    </div>

    <div class="card"><h2 style="margin-top:0">Écrans associés</h2><div id="dsp_list" class="stack"></div></div>
</div>
<script src="{{ \App\Support\Assets::js('displays.js') }}" defer></script>
@endsection
