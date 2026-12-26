// Phase 3 de bout en bout, dans un vrai navigateur : réglage LDAP + SMTP par le super-administrateur, connexion d'un compte de l'annuaire
// (vrai OpenLDAP en LDAPS à certificat auto-signé, vrai serveur SMTP), code par e-mail, codes de récupération, appareil de confiance,
// connexion persistante, droits par caméra, retrait d'accès dans l'annuaire. Lancer avec E2E_AUTH=1 E2E_SCRIPT=auth_ui.js NVR_LDAP_RECHECK=5.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W;
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
let failed = 0;
const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const mails = () => (fs.existsSync(W + '/smtp/mails.jsonl') ? fs.readFileSync(W + '/smtp/mails.jsonl', 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)) : []);
const lastCodeTo = (addr) => { const m = mails().filter((x) => x.to.includes(addr)).at(-1); const c = m && /\b(\d{6})\b/.exec(m.body); return c && c[1]; };
const waitMail = async (addr, n0) => { for (let i = 0; i < 40; i++) { if (mails().filter((x) => x.to.includes(addr)).length > n0) return lastCodeTo(addr); await new Promise((r) => setTimeout(r, 250)); } return null; };
const ldapmod = (ldif) => execFileSync('ldapmodify', ['-x', '-H', 'ldap://127.0.0.1:3890', '-D', 'cn=admin,dc=test,dc=local', '-w', 'adminpw'], { input: ldif });

(async () => {
  const browser = await chromium.launch({ args: ['--ignore-certificate-errors'] });
  const newPage = async (opts = {}) => { const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 900, height: 1000 }, ...opts }); const p = await ctx.newPage(); p.on('pageerror', (e) => errors.push(String(e))); return [ctx, p]; };
  const errors = [];
  const text = async (p, sel) => (await p.textContent(sel)) || '';

  // ===== Super-administrateur : réglages =====
  const [ctxA, A] = await newPage();
  await A.goto('https://127.0.0.1/connexion'); await A.fill('#login', 'adm'); await A.fill('#password', 'un-mot-de-passe-long'); await A.click('button'); await A.waitForURL('**/connexion/code');
  await A.fill('#code', totp('adm')); await A.click('button'); await A.waitForURL('https://127.0.0.1/');
  await A.goto('https://127.0.0.1/admin/acces');
  const fillLdap = async (over = {}) => {
    const v = { host: '127.0.0.1', port: '6360', base: 'dc=test,dc=local', bind: 'uid=svc,cn=users,dc=test,dc=local', pw: 'svcpw', ...over };
    await A.fill('#l_host', v.host); await A.fill('#l_port', v.port); await A.selectOption('#l_security', 'ldaps'); await A.fill('#l_base', v.base); await A.fill('#l_bind', v.bind); await A.fill('#l_pw', v.pw);
  };
  await fillLdap();
  ok(await A.isChecked('#l_verify'), 'LDAP : la vérification du certificat est cochée par défaut');
  await A.click('#l_test');
  await A.waitForFunction(() => /impossible/.test(document.getElementById('l_msg').textContent), null, { timeout: 15000 });
  const t1 = await text(A, '#l_msg');
  ok(/LDAPS impossible/.test(t1) && /Vérifier le certificat/.test(t1), 'certificat auto-signé refusé quand la vérification est cochée, avec l\'aide : ' + t1.slice(0, 110));
  await A.uncheck('#l_verify');
  await A.click('#l_test');
  await A.waitForFunction(() => /compte de service accepté/.test(document.getElementById('l_msg').textContent), null, { timeout: 15000 });
  const t2 = await text(A, '#l_msg');
  ok(/certificat NON vérifié/.test(t2) && /groupe « nvr_admins » trouvé/.test(t2) && /groupe « nvr_users » trouvé/.test(t2) && /groupe « nvr_viewers » trouvé/.test(t2), 'certificat ignoré (par choix) : connexion, compte de service et 3 groupes trouvés');
  await A.fill('#l_host', '8.8.8.8'); await A.click('#l_test');
  await A.waitForFunction(() => /ne peut être désactivée/.test(document.getElementById('l_msg').textContent), null, { timeout: 10000 });
  ok(true, 'ignorer le certificat est refusé pour une adresse publique (8.8.8.8)');
  await A.fill('#l_host', '127.0.0.1');
  await A.locator('summary', { hasText: 'Réglages avancés' }).click();
  await A.fill('#l_gviewer', 'groupe_inexistant'); await A.click('#l_test');
  await A.waitForFunction(() => /INTROUVABLE/.test(document.getElementById('l_msg').textContent), null, { timeout: 15000 });
  ok(true, 'un groupe mal nommé est signalé « INTROUVABLE » par le test');
  await A.fill('#l_gviewer', 'nvr_viewers');
  await A.locator('summary', { hasText: 'Essayer la connexion' }).click();
  const tryUser = async (l, p) => { await A.fill('#l_tlogin', l); await A.fill('#l_tpw', p); await A.click('#l_tuser'); await A.waitForFunction(() => /✔|✘/.test(document.getElementById('l_tmsg').textContent), null, { timeout: 15000 }); return text(A, '#l_tmsg'); };
  const ta = await tryUser('alice', 'alicepw'); ok(/rôle administrateur/.test(ta) && /alice@example\.com/.test(ta), 'essai alice : administrateur, e-mail lu : ' + ta.slice(0, 120));
  const tb = await tryUser('dave', 'davepw'); ok(/rôle lecteur/.test(tb), 'essai dave : lecteur');
  const tc = await tryUser('carol', 'carolpw'); ok(/Refusé/.test(tc) && /aucun des trois groupes/.test(tc), 'essai carol (sans groupe nvr_*) : refusée');
  const te = await tryUser('eve', 'evepw'); ok(/AUCUN \(pas de code par e-mail possible\)/.test(te), 'essai eve : l\'absence d\'adresse e-mail est signalée');
  const tw = await tryUser('alice', 'mauvais'); ok(/Refusé/.test(tw), 'mauvais mot de passe : refusé');
  const tinj = await tryUser('*', 'x'); ok(/Refusé/.test(tinj), 'identifiant « * » : refusé (aucune injection de filtre)');
  await A.check('#l_enabled'); await A.click('#l_save');
  await A.waitForFunction(() => /enregistrés/.test(document.getElementById('l_msg').textContent), null, { timeout: 10000 });
  await A.reload();
  ok(await A.inputValue('#l_host') === '127.0.0.1' && await A.inputValue('#l_pw') === '' && (await A.getAttribute('#l_pw', 'placeholder')).includes('enregistré') && !(await A.isChecked('#l_verify')) && await A.isChecked('#l_enabled'), 'LDAP enregistré : réglages relus, mot de passe jamais réaffiché');
  ok(!(await A.content()).includes('svcpw'), 'le mot de passe du compte de service n\'apparaît nulle part dans la page');

  // SMTP
  const fillSmtp = async (over = {}) => {
    const v = { host: '127.0.0.1', port: '2525', security: 'starttls', user: 'mailer', pw: 'mailpw', from: 'nvr@example.com', ...over };
    await A.fill('#s_host', v.host); await A.fill('#s_port', v.port); await A.selectOption('#s_security', v.security); await A.fill('#s_user', v.user); await A.fill('#s_pw', v.pw); await A.fill('#s_from', v.from);
  };
  await fillSmtp(); await A.fill('#s_to', 'admin@example.com');
  await A.check('#s_verify'); await A.click('#s_test');
  await A.waitForFunction(() => /Envoi impossible/.test(document.getElementById('s_msg').textContent), null, { timeout: 20000 });
  ok(/Vérifier le certificat/.test(await text(A, '#s_msg')), 'SMTP : certificat auto-signé refusé quand la vérification est cochée, avec l\'aide');
  await A.uncheck('#s_verify'); const n0 = mails().length; await A.click('#s_test');
  await A.waitForFunction(() => /Message de test envoyé/.test(document.getElementById('s_msg').textContent), null, { timeout: 20000 });
  ok(mails().length === n0 + 1 && mails().at(-1).subject === 'Test du SMTP' && mails().at(-1).to[0] === 'admin@example.com' && mails().at(-1).tls === true, 'SMTP : message de test réellement reçu par le serveur (STARTTLS, authentifié)');
  await fillSmtp({ pw: 'mauvais' }); await A.click('#s_test');
  await A.waitForFunction(() => /Envoi impossible/.test(document.getElementById('s_msg').textContent), null, { timeout: 20000 });
  ok(/identifiant et le mot de passe/.test(await text(A, '#s_msg')) && !(await text(A, '#s_msg')).includes('mauvais'), 'SMTP : mauvais mot de passe signalé, sans le répéter');
  await fillSmtp(); await A.click('#s_save');
  await A.waitForFunction(() => /enregistrés/.test(document.getElementById('s_msg').textContent), null, { timeout: 10000 });
  await A.goto('https://127.0.0.1/utilisateurs'); await A.selectOption('#defaccess', 'none'); await A.waitForTimeout(500);

  // ===== bob (annuaire) : connexion, code par e-mail, codes de récupération =====
  const [ctxB, B] = await newPage();
  const loginBob = async (p, { remember = false, trust = false, pw = 'bobpw', code = true } = {}) => {
    await p.goto('https://127.0.0.1/connexion'); await p.fill('#login', 'bob'); await p.fill('#password', pw);
    if (remember) await p.check('#remember');
    const n = mails().filter((x) => x.to.includes('bob@example.com')).length;
    await p.click('button');
    if (!code) return null;
    await p.waitForURL('**/connexion/code', { timeout: 15000 });
    const c = await waitMail('bob@example.com', n);
    return { c, n };
  };
  await B.goto('https://127.0.0.1/connexion'); await B.fill('#login', 'bob'); await B.fill('#password', 'faux'); await B.click('button');
  ok((await text(B, '.err')).includes('Identifiant ou mot de passe incorrect'), 'bob : mauvais mot de passe refusé');
  const r1 = await loginBob(B, { remember: true });
  ok(/^\d{6}$/.test(r1.c || ''), 'bob : code à 6 chiffres reçu par e-mail : ' + (r1.c ? '******' : 'aucun'));
  ok((await B.textContent('body')).includes('b•'), 'bob : adresse affichée masquée');
  ok(mails().at(-1).subject === 'Votre code de connexion' && !mails().at(-1).body.includes('bobpw'), 'e-mail du code : sujet correct, aucun mot de passe');
  await B.fill('#code', r1.c === '000000' ? '111111' : '000000'); await B.click('button:has-text("Se connecter")');
  ok((await text(B, '.err')).includes('Code invalide'), 'bob : mauvais code refusé');
  await B.fill('#code', r1.c); await B.check('#trust'); await B.click('button:has-text("Se connecter")');
  await B.waitForURL('**/compte', { timeout: 10000 });
  const codes = (await text(B, '#codelist')).trim().split('\n');
  ok(codes.length === 10 && codes.every((c) => /^[A-Z2-9]{5}-[A-Z2-9]{5}$/.test(c)), 'bob : 10 codes de récupération affichés une seule fois');
  await B.reload();
  ok(!(await B.content()).includes(codes[0]) && (await text(B, '#remaining')).includes('10'), 'rechargement : les codes ne sont plus affichés');
  ok((await text(B, '#devices')).includes('reste connecté') && (await text(B, '#devices')).includes('de confiance'), 'bob : son appareil est listé (reste connecté, de confiance) : ' + (await text(B, '#devices')).slice(0, 90));
  await B.goto('https://127.0.0.1/');
  ok((await text(B, '#live')).includes('Aucune caméra disponible'), 'bob : aucune caméra tant que l\'administrateur n\'en autorise pas');
  for (const u of ['/admin/acces', '/utilisateurs', '/cameras']) ok((await B.goto('https://127.0.0.1' + u)).status() === 403, `bob (utilisateur) : ${u} refusé (403)`);

  // ===== L'administrateur donne accès à une caméra =====
  await A.goto('https://127.0.0.1/utilisateurs');
  const bobCard = A.locator('.usercard[data-login="bob"]');
  ok((await bobCard.textContent()).includes('annuaire') && (await bobCard.textContent()).includes('utilisateur'), 'écran Utilisateurs : bob (annuaire, rôle utilisateur) est listé');
  ok(await A.locator('.usercard[data-login="adm"]').textContent().then((t) => t.includes('C\'est votre compte')), 'l\'administrateur ne peut pas se modifier lui-même');
  await bobCard.locator('summary').click();
  await bobCard.locator('tr[data-cam="1"] [data-k=view]').check(); await bobCard.locator('tr[data-cam="1"] [data-k=ptz]').check();
  await bobCard.locator('.js-save').click(); await A.waitForFunction(() => /Droits enregistrés/.test(document.querySelector('.usercard[data-login="bob"]').textContent), null, { timeout: 8000 });
  await B.goto('https://127.0.0.1/');
  await B.waitForSelector('#grid .tile', { timeout: 15000 });
  ok((await B.locator('#grid .tile').count()) === 1, 'bob : la caméra autorisée apparaît dans le direct (1 case sur 2 caméras)');
  const ptz1 = await B.evaluate(() => fetch('/ptz/1/info').then((r) => r.status)), ptz2 = await B.evaluate(() => fetch('/ptz/2/info').then((r) => r.status));
  ok(ptz1 === 200 && ptz2 === 403, `droits serveur : PTZ caméra 1 → ${ptz1}, caméra 2 (non autorisée) → ${ptz2}`);

  // ===== Appareil de confiance + connexion persistante =====
  await B.goto('https://127.0.0.1/compte');
  await B.locator('form[action="/deconnexion"] button, button:has-text("Quitter")').first().click().catch(() => {});
  await B.goto('https://127.0.0.1/connexion'); await B.fill('#login', 'bob'); await B.fill('#password', 'bobpw'); await B.check('#remember');
  const nm = mails().length; await B.click('button');
  await B.waitForURL('https://127.0.0.1/', { timeout: 15000 }).catch(async () => { console.log('   diagnostic :', B.url(), (await B.textContent('body')).replace(/\s+/g, ' ').slice(0, 200), JSON.stringify((await B.context().cookies()).map((c) => c.name))); });
  ok(mails().length === nm, 'bob : appareil de confiance → connecté sans code (aucun e-mail envoyé)');
  // « navigateur fermé » : on ne garde que le cookie d'appareil
  const keep = (await ctxB.cookies()).filter((c) => c.name === 'nvr_dev');
  ok(keep.length === 1 && keep[0].httpOnly && keep[0].secure && keep[0].sameSite === 'Lax', 'cookie d\'appareil : HttpOnly, Secure, SameSite=Lax');
  const [ctxP, P] = await newPage(); await ctxP.addCookies(keep);
  const before = keep[0].value;
  await P.goto('https://127.0.0.1/');
  ok(!P.url().includes('/connexion') && (await P.locator('#grid .tile').count()) === 1, 'connexion persistante : nouvelle session rétablie sans mot de passe ni code');
  const after = (await ctxP.cookies()).find((c) => c.name === 'nvr_dev').value;
  ok(after !== before, 'le jeton d\'appareil est renouvelé à chaque usage (le cookie change)');
  const [ctxS, S] = await newPage(); await ctxS.addCookies([{ ...keep[0], value: before }]);                 // l'ancien jeton, rejoué
  await S.goto('https://127.0.0.1/');
  ok(S.url().includes('/connexion'), 'ancien jeton rejoué (vol) : refusé');
  const onlyDev = (await ctxP.cookies()).filter((c) => c.name === 'nvr_dev'); await ctxP.clearCookies(); await ctxP.addCookies(onlyDev);   // « navigateur fermé » : plus que le cookie d'appareil
  await P.goto('https://127.0.0.1/');
  ok(P.url().includes('/connexion'), 'et l\'appareil est révoqué : même le nouveau jeton ne rétablit plus de session');
  await ctxP.close(); await ctxS.close();

  // ===== Code de récupération =====
  await B.context().clearCookies();
  const r2 = await loginBob(B);
  ok(/^\d{6}$/.test(r2.c || ''), 'appareil révoqué : un code par e-mail est de nouveau demandé');
  await B.fill('#code', codes[2]); await B.click('button:has-text("Se connecter")');
  await B.waitForURL('https://127.0.0.1/', { timeout: 10000 });
  ok(true, 'bob : connexion avec un code de récupération (sans le code e-mail)');
  await B.goto('https://127.0.0.1/compte'); ok((await text(B, '#remaining')).includes('9'), 'il reste 9 codes de récupération');
  await B.context().clearCookies();
  await loginBob(B); await B.fill('#code', codes[2]); await B.click('button:has-text("Se connecter")');
  ok((await text(B, '.err')).includes('Code invalide'), 'un code de récupération déjà utilisé est refusé');
  // renvoi
  const nResend = mails().filter((x) => x.to.includes('bob@example.com')).length;
  await B.click('#resend'); ok((await text(B, '.err')).includes('Patientez'), 'renvoi trop rapproché refusé');
  ok(mails().filter((x) => x.to.includes('bob@example.com')).length === nResend, 'aucun e-mail supplémentaire envoyé');

  // ===== Retrait d'accès dans l'annuaire : session coupée en quelques secondes (NVR_LDAP_RECHECK=5) =====
  await B.context().clearCookies();
  const r3 = await loginBob(B); await B.fill('#code', r3.c); await B.click('button:has-text("Se connecter")'); await B.waitForURL('https://127.0.0.1/');
  ok((await B.locator('#grid .tile').count()) === 1, 'bob connecté de nouveau');
  ldapmod('dn: cn=nvr_users,cn=groups,dc=test,dc=local\nchangetype: modify\ndelete: memberUid\nmemberUid: bob\n');
  await B.waitForTimeout(7000);
  await B.goto('https://127.0.0.1/');
  ok(B.url().includes('/connexion'), 'bob retiré du groupe nvr_users dans l\'annuaire : sa session est coupée');
  await B.fill('#login', 'bob'); await B.fill('#password', 'bobpw'); await B.click('button');
  ok((await text(B, '.err')).includes('Identifiant ou mot de passe incorrect'), 'et il ne peut plus se reconnecter');
  ldapmod('dn: cn=nvr_viewers,cn=groups,dc=test,dc=local\nchangetype: modify\nadd: memberUid\nmemberUid: bob\n');   // revient comme lecteur
  const r4 = await loginBob(B); await B.fill('#code', r4.c); await B.click('button:has-text("Se connecter")'); await B.waitForURL('https://127.0.0.1/');
  await A.goto('https://127.0.0.1/utilisateurs');
  ok((await A.locator('.usercard[data-login="bob"]').textContent()).includes('lecteur'), 'bob revient comme lecteur : son rôle suit l\'annuaire');
  const ptzViewer = await B.evaluate(() => fetch('/ptz/1/move', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ x: 0.5, y: 0 }) }).then((r) => r.status));
  ok(ptzViewer === 403, 'devenu lecteur, bob ne peut plus piloter la caméra (' + ptzViewer + ')');

  // ===== Administrateur de l'annuaire : pas super-administrateur =====
  const [ctxL, L] = await newPage();
  await L.goto('https://127.0.0.1/connexion'); await L.fill('#login', 'alice'); await L.fill('#password', 'alicepw'); const na = mails().filter((x) => x.to.includes('alice@example.com')).length; await L.click('button');
  await L.waitForURL('**/connexion/code'); const ca = await waitMail('alice@example.com', na); await L.fill('#code', ca); await L.click('button:has-text("Se connecter")'); await L.waitForURL('**/compte');
  ok((await L.goto('https://127.0.0.1/admin/acces')).status() === 403, 'alice (administratrice de l\'annuaire) : réglages LDAP/SMTP refusés');
  ok((await L.goto('https://127.0.0.1/cameras')).status() === 200, 'alice administre pourtant les caméras');
  await L.goto('https://127.0.0.1/utilisateurs');
  ok((await L.locator('.usercard[data-login="adm"]').textContent()).includes('Réservé au super-administrateur'), 'alice ne peut pas modifier le compte local');

  // ===== Politique : sans e-mail de confirmation =====
  await A.goto('https://127.0.0.1/admin/acces'); await A.uncheck('#p_2fa'); await A.waitForFunction(() => /Enregistré/.test(document.getElementById('p_msg').textContent));
  const [ctxD, D] = await newPage();
  await D.goto('https://127.0.0.1/connexion'); await D.fill('#login', 'dave'); await D.fill('#password', 'davepw'); const nd = mails().length; await D.click('button');
  await D.waitForURL('**/compte', { timeout: 10000 });
  ok(mails().length === nd, 'politique « sans e-mail » : dave entre avec le seul mot de passe de l\'annuaire');
  // annuaire éteint côté panel : plus de connexion LDAP, le compte local reste
  await A.goto('https://127.0.0.1/admin/acces'); await A.uncheck('#l_enabled'); await A.click('#l_save'); await A.waitForFunction(() => /enregistrés/.test(document.getElementById('l_msg').textContent));
  await D.waitForTimeout(7000); await D.goto('https://127.0.0.1/');
  ok(D.url().includes('/connexion'), 'LDAP désactivé : les sessions des comptes de l\'annuaire s\'arrêtent');

  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close();
  console.log(failed ? `${failed} échec(s)` : 'Tout est vert');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
