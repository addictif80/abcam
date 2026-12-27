@extends('layouts.app')
@section('title', 'Vue d\'ensemble')
@section('content')
<div id="site" data-admin="{{ $admin ? 1 : 0 }}" data-tz="{{ $tz }}">
    <div class="pagehead">
        <div><h1>Vue d'ensemble</h1><p class="sub">Vos caméras sur le plan du site. Une onde colorée apparaît à chaque détection.</p></div>
        <div class="sp"></div>
        <div class="seg" role="group" aria-label="Point de vue">
            <button type="button" id="v_persp" aria-pressed="true">Perspective</button>
            <button type="button" id="v_top" aria-pressed="false">Dessus</button>
        </div>
        @if($admin)<button type="button" id="v_edit" class="sec sm" style="margin:0">Placer les caméras</button>@endif
    </div>
    <div id="s_msg" class="err" aria-live="polite"></div>
    <div class="scene" id="sitescene" style="height:min(68vh,640px);min-height:360px">
        <canvas id="sitecv"></canvas>
        <div class="hud" id="s_hud"><span class="badge live" id="s_badge">Direct</span></div>
        <div class="fallback" id="sitefb" hidden>La 3D n'est pas disponible sur cet appareil : la liste ci-dessous reste complète.</div>
        <div id="s_card" class="card" hidden style="position:absolute;left:.8rem;bottom:.8rem;margin:0;max-width:min(22rem,calc(100% - 1.6rem));background:rgba(10,13,18,.88);backdrop-filter:blur(14px)"></div>
    </div>
    <div id="s_edit" class="card" hidden>
        <b>Placement</b> <span class="muted">— glissez une caméra sur le plan, puis réglez son orientation. Le placement est enregistré pour tout le monde.</span>
        <div class="row" style="margin-top:.6rem"><label for="s_rot" style="margin:0;flex:0 0 auto">Orientation</label><input id="s_rot" type="range" min="0" max="359" value="0" disabled style="flex:1 1 14rem"><span id="s_rotv" class="muted" style="flex:0 0 3rem">—</span><span id="s_who" class="muted"></span></div>
        <div class="row" id="s_ptzrow" style="margin-top:.5rem" hidden>
            <label for="s_range" style="margin:0;flex:0 0 auto">Amplitude du pan</label><input id="s_range" type="number" min="90" max="720" step="10" value="360" style="width:6rem;flex:0 0 auto"><span class="muted" style="flex:0 0 auto">°</span>
            <label style="margin:0;font-weight:400;display:flex;gap:.4rem;align-items:center;flex:0 0 auto"><input id="s_rev" type="checkbox" style="width:auto"> Inverser le sens</label>
            <span class="muted" style="flex:1 1 20rem;font-size:.8rem">Orientez le marqueur dans la direction où la caméra regarde <b>maintenant</b> : il suivra ensuite ses mouvements PTZ. Si le marqueur tourne dans le mauvais sens ou trop peu, inversez ou ajustez l'amplitude.</span>
        </div>
    </div>
    <h2>Caméras</h2>
    <div class="cols" id="s_list"></div>
</div>
<script src="{{ \App\Support\Assets::js('site.js') }}" defer></script>
@endsection
