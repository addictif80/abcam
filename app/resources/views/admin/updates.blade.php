@extends('layouts.app')
@section('title', 'Mises à jour')
@section('content')
<div id="upd" data-tz="{{ $tz }}">
    <div class="pagehead"><div><h1>Mises à jour</h1><p class="sub">Versions <b>taguées</b> du dépôt. Avant chaque mise à jour : copie de la base de données. En cas de problème (installation, migration, test de santé), le <b>retour à la version précédente est automatique</b>.</p></div></div>

    <div id="upd_banner"></div>
    <div id="upd_current" class="card"></div>
    <div id="upd_avail"></div>
    <div id="upd_run" class="card" hidden>
        <h2 style="margin-top:0">Mise à jour en cours</h2>
        <p id="upd_step" aria-live="polite" style="margin:.2rem 0"></p>
        <p class="muted" style="font-size:.85rem;margin:.2rem 0">Le site peut devenir indisponible quelques instants pendant les redémarrages : cette page se reconnecte toute seule. N'éteignez pas la machine.</p>
        <pre id="upd_log" style="max-height:16rem;overflow:auto;white-space:pre-wrap;font-size:.75rem;margin:.5rem 0 0"></pre>
    </div>
    <div class="card"><h2 style="margin-top:0">Historique</h2><div id="upd_hist" class="stack"></div></div>
</div>
<script src="{{ \App\Support\Assets::js('updates.js') }}" defer></script>
@endsection
