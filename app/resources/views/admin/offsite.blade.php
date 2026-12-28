@extends('layouts.app')
@section('title', 'Sauvegarde hors site')
@section('content')
<div id="off" data-tz="{{ $tz }}" data-configured="{{ $cfg['has_key'] && $cfg['host'] ? '1' : '0' }}">
    <div class="pagehead"><div><h1>Sauvegarde hors site</h1><p class="sub">Les événements (image, clip), tout ce que vous verrouillez, la base de données et la configuration sont envoyés <b>à la volée</b>, <b>chiffrés avant l'envoi</b>, vers un partage réseau (SMB) d'un autre lieu : ZimaOS, Synology, Windows, Samba…</p></div></div>

    <div id="off_alerts"></div>
    <div id="off_status"></div>

    <div class="card" id="off_form_card">
        <h2 style="margin-top:0" id="off_form_title">{{ $cfg['host'] ? 'Destination' : 'Choisir la destination' }}</h2>
        <p class="muted" style="margin:0 0 .6rem">Saisissez l'adresse du serveur (nom ou IP Tailscale), puis un compte <b>dédié</b> qui n'a accès qu'à ce partage. Le mot de passe est chiffré en base ; il n'est jamais réaffiché.</p>
        <form id="off_form" autocomplete="off" class="stack" style="max-width:34rem">
            <label>Adresse du serveur<input id="f_host" name="host" required maxlength="253" placeholder="100.x.y.z ou zimaos.tail1234.ts.net" value="{{ $cfg['host'] }}" autocapitalize="off" spellcheck="false"></label>
            <div class="row" style="gap:.6rem">
                <label style="flex:1">Utilisateur<input id="f_user" name="user" required maxlength="100" value="{{ $cfg['user'] }}" autocomplete="off" autocapitalize="off"></label>
                <label style="width:6.5rem">Port<input id="f_port" name="port" type="number" min="1" max="65535" value="{{ $cfg['port'] }}"></label>
            </div>
            <label>Mot de passe<input id="f_password" name="password" type="password" maxlength="200" autocomplete="new-password" placeholder="{{ $cfg['has_password'] ? '•••••••• (déjà enregistré : laisser vide pour le conserver)' : '' }}"></label>
            <div class="row"><button type="submit" id="f_connect" style="margin:0">Se connecter et lister les partages</button><span id="f_msg" class="muted" aria-live="polite"></span></div>
        </form>

        <div id="f_shares" hidden style="margin-top:1rem">
            <h3 style="margin:.2rem 0">Partage</h3>
            <div id="f_share_list" class="stack" role="radiogroup" aria-label="Partages disponibles"></div>
        </div>

        <div id="f_browse" hidden style="margin-top:1rem">
            <h3 style="margin:.2rem 0">Dossier de destination</h3>
            <div id="f_crumbs" class="muted" style="margin-bottom:.3rem"></div>
            <div id="f_dirs" class="stack" style="max-height:16rem;overflow:auto"></div>
            <div class="row" style="gap:.4rem;margin-top:.5rem"><input id="f_newdir" placeholder="Nouveau dossier (ex. NVR-Maison)" maxlength="80" style="max-width:16rem"><button type="button" class="sec sm" id="f_mk" style="margin:0">Créer</button></div>
            <p style="margin:.7rem 0 0">Destination choisie : <code id="f_dest">—</code></p>
            <label style="margin-top:.6rem;display:block;max-width:20rem">Limite de débit (ko/s, 0 = illimité)<input id="f_kbps" type="number" min="0" max="10000000" value="{{ $cfg['kbps'] }}"></label>
            <div class="row" style="margin-top:.7rem"><button type="button" class="sec" id="f_test" style="margin:0">Tester l'écriture</button><button type="button" id="f_save" style="margin:0" disabled>Enregistrer et activer</button></div>
            <div id="f_result" class="muted" style="margin-top:.5rem" aria-live="polite"></div>
        </div>
    </div>

    <div id="off_key" class="card" hidden style="border-color:var(--warn)" role="alert">
        <b>Clé de chiffrement — à conserver HORS de cette machine</b>
        <p style="margin:.4rem 0">Sans cette clé, les copies sont <b>illisibles</b>, y compris pour vous après un sinistre. Notez-la dans votre gestionnaire de mots de passe ou imprimez-la.</p>
        <code id="off_keyval" style="display:block;padding:.6rem;word-break:break-all;user-select:all;font-size:1rem"></code>
        <div class="row" style="margin-top:.6rem"><button type="button" class="sec sm" id="off_keycopy" style="margin:0">Copier</button><label style="margin:0"><input type="checkbox" id="off_keyok"> J'ai conservé la clé ailleurs</label><button type="button" class="sec sm" id="off_keyhide" style="margin:0" disabled>Masquer</button></div>
    </div>
</div>
<script src="{{ \App\Support\Assets::js('offsite.js') }}" defer></script>
@endsection
