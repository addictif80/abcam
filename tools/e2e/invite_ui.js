// Invitation par e-mail de bout en bout : vrai OpenLDAP, vrai serveur SMTP de test, vrai navigateur. L'administrateur invite une personne par son adresse (vérifiée dans l'annuaire),
// elle ouvre le lien, se connecte avec SON mot de passe habituel + le code reçu par e-mail, et ses caméras préparées s'appliquent. Lancer avec E2E_AUTH=1 E2E_SCRIPT=invite_ui.js.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W;
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const mails = () => (fs.existsSync(W + '/smtp/mails.jsonl') ? fs.readFileSync(W + '/smtp/mails.jsonl', 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const to = (addr) => mails().filter((x) => x.to.includes(addr));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const waitMail = async (addr, n0) => { for (let i = 0; i < 60; i++) { if (to(addr).length > n0) return to(addr).at(-1); await sleep(250); } return null; };
const sql = (q) => JSON.parse(execFileSync(process.env.NVR_PY, ['-c', `import sqlite3, json; c = sqlite3.connect("${W}/db.sqlite"); c.row_factory = sqlite3.Row; print(json.dumps([dict(r) for r in c.execute(${JSON.stringify(q)})]))`]).toString());
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const errors = [];
  const newPage = async () => { const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1000, height: 1700 } }); const p = await ctx.newPage(); p.on('pageerror', (e) => errors.push(String(e))); return p; };
  const A = await newPage();
  await A.goto('https://127.0.0.1/connexion'); await A.fill('#login', 'adm'); await A.fill('#password', 'un-mot-de-passe-long'); await A.click('button'); await A.waitForURL('**/connexion/code');
  await A.fill('#code', totp('adm')); await A.click('button'); await A.waitForURL('https://127.0.0.1/');

  // réglages LDAP + SMTP (comme l'administrateur le ferait)
  await A.goto('https://127.0.0.1/admin/acces');
  await A.fill('#l_host', '127.0.0.1'); await A.fill('#l_port', '6360'); await A.selectOption('#l_security', 'ldaps'); await A.fill('#l_base', 'dc=test,dc=local'); await A.fill('#l_bind', 'uid=svc,cn=users,dc=test,dc=local'); await A.fill('#l_pw', 'svcpw');
  await A.uncheck('#l_verify'); await A.check('#l_enabled'); await A.click('#l_save'); await A.waitForFunction(() => /enregistrés/.test(document.getElementById('l_msg').textContent), null, { timeout: 15000 });
  await A.fill('#s_host', '127.0.0.1'); await A.fill('#s_port', '2525'); await A.selectOption('#s_security', 'starttls'); await A.fill('#s_user', 'mailer'); await A.fill('#s_pw', 'mailpw'); await A.fill('#s_from', 'nvr@example.com'); await A.uncheck('#s_verify');
  await A.click('#s_save'); await A.waitForFunction(() => /enregistrés/.test(document.getElementById('s_msg').textContent), null, { timeout: 15000 });
  await A.goto('https://127.0.0.1/utilisateurs'); await A.selectOption('#defaccess', 'none'); await A.waitForTimeout(500);

  // ===== invitations refusées =====
  await A.goto('https://127.0.0.1/invitations'); await A.waitForSelector('#i_cams input');
  const invite = async (email) => { await A.fill('#i_email', email); await A.click('#i_go'); await A.waitForFunction(() => /✔|Aucun|aucun|Plusieurs|déjà|injoignable|impossible|Seul/.test(document.getElementById('i_msg').textContent), null, { timeout: 20000 }); const t = await A.textContent('#i_msg'); await sleep(300); return t; };
  const n0 = mails().length;
  let t = await invite('personne@example.com'); ok(/Aucun compte de l'annuaire/.test(t) && /ne crée jamais de compte/.test(t), 'adresse inconnue de l\'annuaire refusée : « ' + t.slice(0, 90) + ' »');
  t = await invite('carol@example.com'); ok(/aucun groupe NVR/.test(t), 'compte de l\'annuaire hors des groupes nvr_* refusé : « ' + t.slice(0, 90) + ' »');
  t = await invite('dup@example.com'); ok(/Plusieurs comptes/.test(t), 'adresse partagée par deux comptes refusée (jamais de choix au hasard)');
  ok(mails().length === n0, 'aucun e-mail n\'est parti pour ces refus');

  // ===== invitation de bob =====
  await A.fill('#i_email', 'bob@example.com');
  await A.locator('#i_cams > div').nth(0).locator('input').nth(1).check();            // Entrée : voir + PTZ
  await A.locator('#i_cams > div').nth(1).locator('input').nth(2).check();            // Jardin : voir + export
  const nb = to('bob@example.com').length;
  await A.click('#i_go'); await A.waitForFunction(() => /✔/.test(document.getElementById('i_msg').textContent), null, { timeout: 20000 });
  ok(/Bob/.test(await A.textContent('#i_msg')), 'invitation envoyée à bob : ' + (await A.textContent('#i_msg')));
  const m = await waitMail('bob@example.com', nb);
  ok(m && /^Invitation/.test(m.subject) && /identifiant : bob/.test(m.body) && /ne peut servir qu'une fois/.test(m.body), 'e-mail reçu par le vrai serveur SMTP : « ' + (m && m.subject) + ' »');
  const token = m && (/\/invitation\/([A-Za-z0-9_-]{43})/.exec(m.body) || [])[1];
  ok(!!token && !m.body.includes('bobpw'), 'le lien est dans l\'e-mail, aucun mot de passe');
  ok(sql('select token_hash from invitations')[0].token_hash !== token && sql('select count(*) as n from users where login = "bob"')[0].n === 0, 'jeton non stocké ; le compte NVR n\'est pas créé par l\'envoi');
  await A.waitForSelector('#inv_list .badge'); ok(/en attente/.test(await A.textContent('#inv_list')) && /Entrée \(PTZ\)/.test(await A.textContent('#inv_list')), 'la liste montre l\'invitation en attente et ses caméras');

  // ===== bob ouvre le lien =====
  const B = await newPage();
  await B.goto('https://127.0.0.1/invitation/' + token);
  ok(/Bienvenue Bob/.test(await B.textContent('body')) && /2 caméras/.test(await B.textContent('body')) && !/Entrée|Jardin/.test(await B.textContent('body')), 'page d\'invitation : accueil, nombre de caméras, aucun nom de caméra avant connexion');
  await B.click('button:has-text("Me connecter")'); await B.waitForURL('**/connexion');
  ok((await B.inputValue('#login')) === 'bob', 'la connexion s\'ouvre avec l\'identifiant de l\'invitation');
  await B.fill('#password', 'bobpw'); const c0 = to('bob@example.com').length; await B.click('button:has-text("Continuer")'); await B.waitForURL('**/connexion/code');
  const codeMail = await waitMail('bob@example.com', c0); const code = codeMail && /\b(\d{6})\b/.exec(codeMail.body)[1];
  await B.fill('#code', code); await B.click('button'); await B.waitForURL('**/compte');
  ok(await B.isVisible('#newcodes') && await B.isVisible('a:has-text("la suite")'), 'premier passage : codes de récupération affichés, puis lien « la suite »');
  const rights = sql('select camera_id, can_view, can_ptz, can_export from camera_user where user_id = (select id from users where login = "bob") order by camera_id');
  ok(rights.length === 2 && rights[0].can_ptz === 1 && rights[0].can_export === 0 && rights[1].can_export === 1 && rights[1].can_ptz === 0 && rights.every((r) => r.can_view === 1), 'droits préparés appliqués à bob : ' + JSON.stringify(rights.map((r) => [r.camera_id, r.can_ptz, r.can_export])));
  await B.click('a:has-text("la suite")'); await B.waitForURL('**/bienvenue');
  const w = await B.textContent('main'); ok(/Entrée · PTZ/.test(w) && /Jardin · export/.test(w) && /Sur l'écran d'accueil/.test(w) && /notifications/i.test(w), 'accueil guidé : ses caméras, installation sur le téléphone, notifications');
  ok(sql('select used_at from invitations')[0].used_at !== null, 'invitation marquée utilisée');
  const D = await newPage(); await D.goto('https://127.0.0.1/invitation/' + token);
  ok(/Invitation invalide ou expirée/.test(await D.textContent('body')), 'le même lien ne sert plus (usage unique)');
  await A.reload(); await A.waitForSelector('#inv_list .badge'); ok(/acceptée/.test(await A.textContent('#inv_list')), 'la liste de l\'administrateur montre « acceptée »');

  // ===== invitation obligatoire pour les nouveaux comptes =====
  await A.check('#inv_required'); await A.waitForFunction(() => /Enregistré/.test(document.getElementById('inv_req_msg').textContent), null, { timeout: 10000 });
  const E = await newPage(); await E.goto('https://127.0.0.1/connexion'); await E.fill('#login', 'dave'); await E.fill('#password', 'davepw'); const nd = to('dave@example.com').length; await E.click('button');
  await E.waitForFunction(() => /nécessite une invitation/.test(document.body.textContent), null, { timeout: 10000 });
  ok(to('dave@example.com').length === nd && sql('select count(*) as n from users where login = "dave"')[0].n === 0, 'obligation activée : un nouveau compte sans invitation est refusé (aucun code envoyé, aucune fiche créée)');
  await A.fill('#i_email', 'dave@example.com'); await A.locator('#i_cams > div').nth(0).locator('input').nth(0).check(); const nv = to('dave@example.com').length; await A.click('#i_go');
  await A.waitForFunction(() => /✔/.test(document.getElementById('i_msg').textContent), null, { timeout: 20000 });
  const dm = await waitMail('dave@example.com', nv); const dt = (/\/invitation\/([A-Za-z0-9_-]{43})/.exec(dm.body) || [])[1];
  await E.goto('https://127.0.0.1/invitation/' + dt); await E.click('button:has-text("Me connecter")'); await E.waitForURL('**/connexion'); await E.fill('#password', 'davepw'); const cd = to('dave@example.com').length; await E.click('button:has-text("Continuer")');
  await E.waitForURL('**/connexion/code'); const dcode = /\b(\d{6})\b/.exec((await waitMail('dave@example.com', cd)).body)[1]; await E.fill('#code', dcode); await E.click('button'); await E.waitForURL('**/compte');
  ok(sql('select count(*) as n from camera_user where user_id = (select id from users where login = "dave")')[0].n === 1, 'avec le lien de SON invitation, dave entre et reçoit la caméra préparée (rôle « lecteur » de l\'annuaire : lecture seule)');
  ok(sql('select can_ptz, can_export from camera_user where user_id = (select id from users where login = "dave")').every((r) => r.can_ptz === 0 && r.can_export === 0), 'dave est lecteur : ni PTZ ni export');
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
