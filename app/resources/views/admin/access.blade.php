@extends('layouts.app')
@section('title', 'Accès')
@section('bar')
<header class="bar">
    <a href="/" class="muted">← Direct</a><strong>Accès</strong>
    <form method="post" action="/deconnexion" style="display:inline">@csrf<button class="link">Quitter</button></form>
</header>
@endsection
@section('content')
<h1>Annuaire LDAP</h1>
<div class="card">
    @unless($ldapExt)<p class="err">L'extension PHP « ldap » n'est pas installée sur ce serveur : relancez <code>install.sh</code>.</p>@endunless
    <label style="display:flex;gap:.5rem;align-items:center;font-weight:400"><input id="l_enabled" type="checkbox" style="width:auto" @checked($ldap['enabled'] === '1')> Autoriser la connexion avec les comptes de l'annuaire</label>
    <p class="muted" style="margin:.3rem 0">Le compte <b>local</b> de secours reste toujours utilisable, même si l'annuaire est en panne. Rien n'est jamais écrit dans l'annuaire.</p>
    <div class="row">
        <div style="flex:3"><label for="l_host">Serveur (IP Tailscale ou nom)</label><input id="l_host" value="{{ $ldap['host'] }}" autocomplete="off" placeholder="100.x.y.z"></div>
        <div style="flex:1"><label for="l_port">Port</label><input id="l_port" inputmode="numeric" value="{{ $ldap['port'] }}"></div>
    </div>
    <label for="l_security">Chiffrement</label>
    <select id="l_security"><option value="ldaps" @selected($ldap['security'] === 'ldaps')>LDAPS (port 636)</option><option value="starttls" @selected($ldap['security'] === 'starttls')>StartTLS (port 389)</option></select>
    <label style="display:flex;gap:.5rem;align-items:center;font-weight:400;margin-top:.6rem"><input id="l_verify" type="checkbox" style="width:auto" @checked($ldap['tls_verify'] !== '0')> Vérifier le certificat du serveur</label>
    <p class="muted" style="margin:.2rem 0">À décocher si le serveur utilise un certificat auto-signé (cas par défaut du Serveur LDAP Synology). Accepté <b>uniquement</b> pour une adresse privée ou Tailscale ; la liaison reste chiffrée.</p>
    <label for="l_base">DN de base</label><input id="l_base" value="{{ $ldap['base_dn'] }}" autocomplete="off" placeholder="dc=exemple,dc=local">
    <label for="l_bind">DN du compte de service (lecture seule)</label><input id="l_bind" value="{{ $ldap['bind_dn'] }}" autocomplete="off" placeholder="uid=nvr-lecture,cn=users,dc=exemple,dc=local">
    <label for="l_pw">Mot de passe du compte de service</label><input id="l_pw" type="password" autocomplete="new-password" placeholder="{{ $ldap['bind_password_set'] === '1' ? '•••••••• (enregistré : laisser vide pour le conserver)' : '' }}">
    <details style="margin-top:.6rem"><summary>Réglages avancés (groupes, filtres)</summary>
        <label for="l_gadmin">Groupe des administrateurs</label><input id="l_gadmin" value="{{ $ldap['group_admin'] }}">
        <label for="l_guser">Groupe des utilisateurs</label><input id="l_guser" value="{{ $ldap['group_user'] }}">
        <label for="l_gviewer">Groupe des lecteurs</label><input id="l_gviewer" value="{{ $ldap['group_viewer'] }}">
        <label for="l_ubase">Base des utilisateurs (vide = cn=users,&lt;DN de base&gt;)</label><input id="l_ubase" value="{{ $ldap['user_base'] }}">
        <label for="l_gbase">Base des groupes (vide = cn=groups,&lt;DN de base&gt;)</label><input id="l_gbase" value="{{ $ldap['group_base'] }}">
        <label for="l_filter">Filtre de recherche de l'utilisateur ({login} = identifiant saisi)</label><input id="l_filter" value="{{ $ldap['user_filter'] }}">
        <div class="row"><div><label for="l_amail">Attribut e-mail</label><input id="l_amail" value="{{ $ldap['attr_mail'] }}"></div><div><label for="l_aname">Attribut nom</label><input id="l_aname" value="{{ $ldap['attr_name'] }}"></div></div>
    </details>
    <div class="row" style="margin-top:.8rem"><button id="l_test" class="sec sm" type="button">Tester la connexion</button><button id="l_save" class="sm" type="button">Enregistrer</button></div>
    <div id="l_msg" aria-live="polite" style="margin-top:.4rem"></div>
    <details style="margin-top:.6rem"><summary>Essayer la connexion d'une personne</summary>
        <p class="muted">Vérifie le mot de passe, les groupes et le rôle qui en résultent, sans ouvrir de session. Le mot de passe n'est pas conservé.</p>
        <div class="row"><input id="l_tlogin" placeholder="identifiant" autocomplete="off" autocapitalize="none"><input id="l_tpw" type="password" placeholder="mot de passe" autocomplete="new-password"><button id="l_tuser" class="sec sm" type="button">Essayer</button></div>
        <div id="l_tmsg" aria-live="polite"></div>
    </details>
</div>

<h1>Messagerie (SMTP)</h1>
<div class="card">
    <div class="row">
        <div style="flex:3"><label for="s_host">Serveur SMTP</label><input id="s_host" value="{{ $smtp['host'] }}" autocomplete="off" placeholder="smtp.exemple.fr"></div>
        <div style="flex:1"><label for="s_port">Port</label><input id="s_port" inputmode="numeric" value="{{ $smtp['port'] }}"></div>
    </div>
    <label for="s_security">Chiffrement</label>
    <select id="s_security"><option value="starttls" @selected($smtp['security'] === 'starttls')>STARTTLS (587)</option><option value="tls" @selected($smtp['security'] === 'tls')>TLS implicite (465)</option><option value="none" @selected($smtp['security'] === 'none')>Aucun (réseau privé uniquement)</option></select>
    <label style="display:flex;gap:.5rem;align-items:center;font-weight:400;margin-top:.6rem"><input id="s_verify" type="checkbox" style="width:auto" @checked($smtp['tls_verify'] !== '0')> Vérifier le certificat du serveur</label>
    <label for="s_user">Identifiant</label><input id="s_user" value="{{ $smtp['username'] }}" autocomplete="off">
    <label for="s_pw">Mot de passe</label><input id="s_pw" type="password" autocomplete="new-password" placeholder="{{ $smtp['password_set'] === '1' ? '•••••••• (enregistré : laisser vide pour le conserver)' : '' }}">
    <div class="row"><div style="flex:2"><label for="s_from">Adresse d'expédition</label><input id="s_from" type="email" value="{{ $smtp['from'] }}" placeholder="nvr@exemple.fr"></div><div style="flex:1"><label for="s_fname">Nom affiché</label><input id="s_fname" value="{{ $smtp['from_name'] }}"></div></div>
    <div class="row" style="margin-top:.8rem"><input id="s_to" type="email" placeholder="envoyer un test à…" autocomplete="off"><button id="s_test" class="sec sm" type="button">Envoyer un test</button><button id="s_save" class="sm" type="button">Enregistrer</button></div>
    <div id="s_msg" aria-live="polite" style="margin-top:.4rem"></div>
</div>

<h1>Politique de connexion</h1>
<div class="card">
    <label style="display:flex;gap:.5rem;align-items:center;font-weight:400"><input id="p_2fa" type="checkbox" style="width:auto" @checked($twofa)> Exiger un code reçu par e-mail pour les comptes de l'annuaire</label>
    <p class="muted" style="margin:.3rem 0">Code à 6 chiffres, valable 10 minutes, à usage unique. Une personne peut déclarer un appareil « de confiance » pendant 30 jours. Sans adresse e-mail dans l'annuaire ou sans SMTP, la connexion est refusée (le compte local de secours reste disponible).</p>
    <div id="p_msg" aria-live="polite"></div>
</div>
@endsection
@push('scripts')
<script src="{{ \App\Support\Assets::js('access.js') }}" defer></script>
@endpush
