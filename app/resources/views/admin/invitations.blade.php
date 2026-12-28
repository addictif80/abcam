@extends('layouts.app')
@section('title', 'Invitations')
@section('content')
<div id="inv" data-cameras='@json($cameras)' data-tz="{{ config('nvr.timezone') }}" data-ttl="{{ $ttl }}">
    <div class="pagehead"><div><h1>Invitations</h1><p class="sub">Invitez par e-mail une personne qui <b>a déjà un compte dans l'annuaire LDAP</b> (son adresse est vérifiée dans l'annuaire, en lecture seule : l'invitation ne crée jamais de compte). Vous préparez ses caméras ; elles s'activent à sa première connexion, après quoi une page d'accueil la guide. Le lien est <b>à usage unique</b>, valable {{ $ttl }} h, et <b>n'ouvre aucun accès sans son mot de passe</b>.</p></div></div>

    @if(! $dirOk)<div class="card" style="border-color:var(--warn)"><b>L'annuaire LDAP n'est pas activé.</b> Les invitations ne concernent que ses comptes : activez-le dans <a href="/admin/acces">Accès et annuaire</a>.</div>@endif
    @if(! $mailOk)<div class="card" style="border-color:var(--warn)"><b>Le SMTP n'est pas configuré.</b> Sans lui, aucune invitation (ni code de connexion par e-mail) ne peut partir : <a href="/admin/acces">Accès et annuaire</a>.</div>@endif

    <div class="card">
        <h2 style="margin-top:0">Inviter quelqu'un</h2>
        <form id="inv_form" class="stack" style="max-width:36rem" autocomplete="off">
            <label>Adresse e-mail (celle de son compte dans l'annuaire)<input id="i_email" type="email" required maxlength="254" placeholder="prenom@exemple.fr" autocapitalize="off" spellcheck="false"></label>
            <fieldset style="border:0;padding:0;margin:0"><legend class="muted" style="padding:0 0 .3rem">Caméras préparées <button type="button" class="sec sm" id="i_all" style="margin:0 0 0 .5rem">Tout en lecture</button><button type="button" class="sec sm" id="i_none" style="margin:0 0 0 .3rem">Aucune</button></legend>
                <div id="i_cams" class="stack" style="gap:.2rem"></div></fieldset>
            <p class="muted" style="margin:0;font-size:.85rem">« Voir » est toujours donné avec la caméra. PTZ et export sont ignorés pour un compte « lecteur » de l'annuaire. Les droits de rôle restent ceux des groupes LDAP.</p>
            <div class="row"><button type="submit" id="i_go" style="margin:0" @disabled(! $dirOk || ! $mailOk)>Vérifier et envoyer l'invitation</button><span id="i_msg" class="muted" aria-live="polite"></span></div>
        </form>
    </div>

    <div class="card"><h2 style="margin-top:0">Invitations</h2><div id="inv_list" class="stack"></div></div>

    @if($super)
    <div class="card">
        <h2 style="margin-top:0">Réglage</h2>
        <label class="row" style="gap:.5rem;margin:0"><input type="checkbox" id="inv_required" @checked($required)> Exiger une invitation pour <b>tout nouveau compte</b> de l'annuaire</label>
        <p class="muted" style="font-size:.85rem;margin:.4rem 0 0">Désactivé par défaut. Activé, un compte de l'annuaire qui ne s'est jamais connecté est refusé tant qu'il n'est pas passé par le lien d'une invitation qui lui est destinée ; les comptes existants ne changent pas.</p>
        <span id="inv_req_msg" class="muted" aria-live="polite"></span>
    </div>
    @endif
</div>
<script src="{{ \App\Support\Assets::js('invitations.js') }}" defer></script>
@endsection
