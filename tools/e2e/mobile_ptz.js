// Téléphone : les commandes PTZ ne doivent JAMAIS recouvrir l'image ; captures d'écran pour contrôle visuel.
const { chromium, devices } = require('playwright');
const { execFileSync } = require('child_process');
const W = process.env.W;
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
let failed = 0;
const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const rect = (p, sel) => p.evaluate((s) => { const e = document.querySelector(s); if (!e) return null; const r = e.getBoundingClientRect(); return { x: r.x, y: r.y, w: r.width, h: r.height, b: r.bottom, r: r.right, vis: !e.hidden && r.width > 0 }; }, sel);
(async () => {
  const b = await chromium.launch({ args: ['--ignore-certificate-errors'] });
  // une seule connexion (le code TOTP n'est utilisable qu'une fois par fenêtre de 30 s : anti-rejeu) ; la session est réutilisée
  const c0 = await b.newContext({ ignoreHTTPSErrors: true }); const p0 = await c0.newPage();
  await p0.goto('https://127.0.0.1/connexion'); await p0.fill('#login', 'adm'); await p0.fill('#password', 'un-mot-de-passe-long'); await p0.click('button'); await p0.waitForURL('**/connexion/code');
  await p0.fill('#code', totp('adm')); await p0.click('button'); await p0.waitForURL('https://127.0.0.1/');
  const state = await c0.storageState();
  for (const [name, dev] of [['iPhone 13 portrait', devices['iPhone 13']], ['Pixel 7 portrait', devices['Pixel 7']]]) {
    const ctx = await b.newContext({ ...dev, ignoreHTTPSErrors: true, storageState: state });
    const p = await ctx.newPage();
    await p.goto('https://127.0.0.1/');
    await p.waitForSelector('.tile video');
    await p.tap('.tile:nth-child(1)');
    await p.waitForSelector('#ptz:not([hidden])', { timeout: 20000 });
    await p.waitForFunction(() => { const v = document.getElementById('fullvideo'); return v.videoWidth > 0 && v.currentTime > 0.3; }, null, { timeout: 20000 });
    await p.waitForSelector('#patrolbox:not([hidden])', { timeout: 15000 }).catch(() => {});
    const vp = p.viewportSize(); const v = await rect(p, '#fullvideo'), c = await rect(p, '#ptz'), pad = await rect(p, '#pad'), bar = await rect(p, '.fullbar');
    console.log(`   [${name}] écran ${vp.width}×${vp.height} | image ${Math.round(v.h)} px de haut, commandes de ${Math.round(c.y)} à ${Math.round(c.b)}, barre ${Math.round(bar.y)}`);
    ok(c.y >= v.b - 1, name + ' : les commandes commencent sous l\'image (pas de recouvrement)');
    ok(v.h >= vp.height * 0.28, name + ' : l\'image garde au moins 28 % de la hauteur (' + Math.round(100 * v.h / vp.height) + ' %)');
    ok(bar.b <= vp.height + 1 && pad.r <= vp.width + 1, name + ' : barre et joystick entièrement à l\'écran');
    ok(await p.evaluate(() => { const e = document.getElementById('ptz'); return e.scrollHeight > e.clientHeight ? getComputedStyle(e).overflowY === 'auto' : true; }), name + ' : la zone des commandes défile si elle est trop haute');
    await p.screenshot({ path: `${W}/mobile_${name.split(' ')[0]}.png` });
    // joystick au doigt
    const padBox = await p.locator('#pad').boundingBox();
    await p.touchscreen.tap(padBox.x + padBox.width * 0.8, padBox.y + padBox.height * 0.5);
    await p.tap('#ptztoggle'); await p.waitForTimeout(300);
    const c2 = await rect(p, '#ptz');
    ok(!c2.vis || getComputedStyleHidden(c2), name + ' : « Commandes » replie le panneau');
    const v2 = await rect(p, '#fullvideo');
    ok(v2.h > v.h, name + ' : l\'image occupe plus de place une fois les commandes repliées (' + Math.round(v.h) + ' → ' + Math.round(v2.h) + ' px)');
    await ctx.close();
  }
  // Téléphone en paysage : commandes en surimpression mais repliables
  const ctx = await b.newContext({ ...devices['iPhone 13 landscape'], ignoreHTTPSErrors: true, storageState: state });
  const p = await ctx.newPage();
  await p.goto('https://127.0.0.1/');
  await p.waitForSelector('.tile video'); await p.tap('.tile:nth-child(1)'); await p.waitForSelector('#ptztoggle:not([hidden])', { timeout: 20000 });
  const vis = () => p.evaluate(() => getComputedStyle(document.getElementById('ptz')).display !== 'none');
  ok(!(await vis()), 'paysage : commandes repliées à l\'ouverture (l\'image d\'abord)');
  await p.waitForFunction(() => { const v = document.getElementById('fullvideo'); return v.videoWidth > 0 && v.currentTime > 0.3; }, null, { timeout: 20000 });
  await p.screenshot({ path: `${W}/mobile_paysage.png` });
  await p.tap('#ptztoggle'); await p.waitForTimeout(300);
  ok(await vis(), 'paysage : « Commandes » les affiche à la demande');
  await p.tap('#ptztoggle'); await p.waitForTimeout(300);
  ok(!(await vis()), 'paysage : et les replie de nouveau');
  await b.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
function getComputedStyleHidden(c) { return !c.vis; }
