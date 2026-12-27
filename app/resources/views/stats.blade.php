@extends('layouts.app')
@section('title', 'Statistiques')
@section('content')
<div id="stats" data-admin="{{ $admin ? 1 : 0 }}" data-super="{{ $super ? 1 : 0 }}" data-tz="{{ $tz }}">
    <div class="pagehead">
        <div><h1>Statistiques</h1><p class="sub" id="st_sub">Détections, activité et usage.</p></div>
        <div class="sp"></div>
        <div class="seg" id="st_tabs" role="tablist" aria-label="Rubrique">
            <button type="button" role="tab" data-tab="det" aria-pressed="true">Détections</button>
            @if($admin)<button type="button" role="tab" data-tab="use" aria-pressed="false">Utilisation</button>@endif
            @if($super)<button type="button" role="tab" data-tab="ai" aria-pressed="false">IA</button>@endif
        </div>
        <div class="seg" id="st_range" role="group" aria-label="Période">
            <button type="button" data-range="24h" aria-pressed="false">24 h</button>
            <button type="button" data-range="7j" aria-pressed="true">7 j</button>
            <button type="button" data-range="30j" aria-pressed="false">30 j</button>
            <button type="button" data-range="90j" aria-pressed="false">90 j</button>
        </div>
    </div>
    <div id="st_msg" class="err" aria-live="polite"></div>

    <section id="tab_det">
        <div class="kpis" id="k_det"></div>
        <div class="cols">
            <div class="card c8"><h2>Activité</h2><div id="ch_series"></div><div class="legend" id="lg_series"></div></div>
            <div class="card c4"><h2>Répartition</h2><div id="ch_donut" style="display:grid;place-items:center"></div><div class="legend" id="lg_donut" style="justify-content:center"></div></div>
            <div class="card c8" style="padding:.7rem">
                <div style="display:flex;align-items:baseline;gap:.6rem;padding:.3rem .5rem 0"><h2 style="margin:0">Carte de chaleur</h2><span class="muted" style="font-size:.8rem">jour de la semaine × heure · glisser pour tourner</span></div>
                <div class="scene" id="heatscene" style="height:380px;margin-top:.5rem"><canvas id="heatcv"></canvas><div class="tip" id="heattip" hidden></div><div class="fallback" id="heatfb" hidden>La 3D n'est pas disponible sur cet appareil : voir la répartition par heure.</div></div>
            </div>
            <div class="card c4"><h2>Par caméra</h2><div class="bars" id="by_cam"></div></div>
            <div class="card c7"><h2>Par heure de la journée</h2><div id="ch_hours"></div></div>
            <div class="card c5"><h2>À retenir</h2><div id="records" class="bars" style="gap:.8rem"></div></div>
        </div>
        <p class="muted" id="st_note" style="font-size:.8rem;margin-top:1rem"></p>
    </section>

    @if($admin)
    <section id="tab_use" hidden>
        <div class="kpis" id="k_use"></div>
        <div class="cols">
            <div class="card c8"><h2>Connexions</h2><div id="ch_logins"></div><div class="legend" id="lg_logins"></div></div>
            <div class="card c4"><h2>Caméras les plus regardées</h2><div class="bars" id="by_view"></div></div>
            <div class="card c12"><h2>Utilisateurs</h2><div class="tablewrap" style="overflow-x:auto"><table id="tb_users"></table></div></div>
        </div>
        <p class="muted" style="font-size:.8rem;margin-top:1rem">Le visionnage est compté en minutes actives (une minute où la personne regardait la caméra). Il commence à être mesuré à partir de cette version.</p>
    </section>
    @endif

    @if($super)
    <section id="tab_ai" hidden>
        <div class="kpis" id="k_ai"></div>
        <div class="cols"><div class="card c12"><h2>Verdicts de l'analyse</h2><div id="ai_split"></div><p class="muted" id="ai_note" style="margin-bottom:0"></p></div></div>
    </section>
    @endif
</div>
<script src="{{ \App\Support\Assets::js('stats.js') }}" defer></script>
@endsection
