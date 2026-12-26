'use strict';
/* Écran « Accès » (super-administrateur) : réglages LDAP et SMTP, essais, politique de connexion. Aucun mot de passe n'est relu depuis le serveur. */
(function () {
  const $ = (id) => document.getElementById(id);
  if (!$('l_host')) return;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  async function post(url, body) {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body), credentials: 'same-origin' });
    let data = {}; try { data = await r.json(); } catch (e) { /* corps vide */ }
    return { status: r.status, data };
  }
  function show(el, ok, lines) {
    el.replaceChildren();
    (Array.isArray(lines) ? lines : [lines]).forEach((t) => { const p = document.createElement('div'); p.className = ok ? '' : 'err'; p.textContent = (ok ? '✔ ' : '✘ ') + t; el.appendChild(p); });
  }
  const ldap = () => ({
    enabled: $('l_enabled').checked, host: $('l_host').value, port: $('l_port').value, security: $('l_security').value, tls_verify: $('l_verify').checked,
    base_dn: $('l_base').value, bind_dn: $('l_bind').value, bind_password: $('l_pw').value, user_base: $('l_ubase').value, group_base: $('l_gbase').value, user_filter: $('l_filter').value,
    group_admin: $('l_gadmin').value, group_user: $('l_guser').value, group_viewer: $('l_gviewer').value, attr_mail: $('l_amail').value, attr_name: $('l_aname').value,
  });
  // En passant de LDAPS à StartTLS (et inversement), le port usuel suit tant qu'il n'a pas été personnalisé.
  $('l_security').addEventListener('change', () => { if (['636', '389'].includes($('l_port').value)) $('l_port').value = $('l_security').value === 'ldaps' ? '636' : '389'; });
  $('s_security').addEventListener('change', () => { if (['587', '465', '25'].includes($('s_port').value)) $('s_port').value = { starttls: '587', tls: '465', none: '25' }[$('s_security').value]; });

  $('l_test').addEventListener('click', async () => {
    $('l_msg').textContent = 'Test en cours…';
    const r = await post('/admin/acces/ldap/test', ldap());
    if (r.status === 422) show($('l_msg'), false, r.data.errors || ['Réglages invalides.']);
    else if (r.data.ok) show($('l_msg'), true, r.data.steps.map((s) => s));
    else show($('l_msg'), false, r.data.error || 'Échec.');
  });
  $('l_save').addEventListener('click', async () => {
    const r = await post('/admin/acces/ldap', ldap());
    if (r.status === 200) { show($('l_msg'), true, 'Réglages LDAP enregistrés.'); $('l_pw').value = ''; }
    else show($('l_msg'), false, r.data.errors || ['Enregistrement refusé.']);
  });
  $('l_tuser').addEventListener('click', async () => {
    $('l_tmsg').textContent = 'Essai en cours…';
    const r = await post('/admin/acces/ldap/test-connexion', { ...ldap(), test_login: $('l_tlogin').value, test_password: $('l_tpw').value });
    $('l_tpw').value = '';
    if (r.status === 422) show($('l_tmsg'), false, (r.data.errors || ['Saisie invalide.']));
    else if (r.data.ok) show($('l_tmsg'), true, 'Connexion acceptée : ' + r.data.name + ' (' + r.data.login + ') · rôle ' + ({ admin: 'administrateur', user: 'utilisateur', viewer: 'lecteur' }[r.data.role]) + ' · groupes : ' + r.data.groups.join(', ') + ' · e-mail : ' + (r.data.email || 'AUCUN (pas de code par e-mail possible)'));
    else show($('l_tmsg'), false, r.data.error || 'Échec.');
  });

  const smtp = () => ({ host: $('s_host').value, port: $('s_port').value, security: $('s_security').value, tls_verify: $('s_verify').checked, username: $('s_user').value, password: $('s_pw').value, from: $('s_from').value, from_name: $('s_fname').value });
  $('s_save').addEventListener('click', async () => {
    const r = await post('/admin/acces/smtp', smtp());
    if (r.status === 200) { show($('s_msg'), true, 'Réglages SMTP enregistrés.'); $('s_pw').value = ''; }
    else show($('s_msg'), false, r.data.errors || ['Enregistrement refusé.']);
  });
  $('s_test').addEventListener('click', async () => {
    $('s_msg').textContent = 'Envoi du message de test…';
    const r = await post('/admin/acces/smtp/test', { ...smtp(), to: $('s_to').value });
    if (r.status === 422) show($('s_msg'), false, r.data.errors || ['Saisie invalide (adresse du destinataire ?).']);
    else if (r.data.ok) show($('s_msg'), true, 'Message de test envoyé à ' + $('s_to').value + '.');
    else show($('s_msg'), false, r.data.error || 'Échec.');
  });
  $('p_2fa').addEventListener('change', async () => {
    const r = await post('/admin/acces/politique', { ldap_2fa: $('p_2fa').checked });
    show($('p_msg'), r.status === 200, r.status === 200 ? 'Enregistré.' : 'Refusé.');
  });
})();
