// Cadre rouge autour du mouvement (vrai navigateur, vraie détection sur la scène simulée) : galerie, détail, relecture, image annotée servie.
// Lancer : E2E_SCRIPT=box_ui.js NVR_GO2RTC_BIN=… NVR_PY=… bash tools/e2e/run.sh
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W;
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
let failed = 0; const ok = (c, m) => { console.log((c ? 'OK   ' : 'ÉCHEC') + ' ' + m); if (!c) failed++; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors'] });
  const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1280, height: 900 } }); const page = await ctx.newPage(); const errors = []; page.on('pageerror', (e) => errors.push(String(e)));
  await page.goto('https://127.0.0.1/connexion'); await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
  await page.fill('#code', totp()); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
  const post = (url, body) => page.evaluate(([u, b]) => fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(b) }).then(async (r) => [r.status, await r.json().catch(() => ({}))]), [url, body]);
  const events = () => page.evaluate(() => fetch('/evenements/liste').then((r) => r.json()).then((j) => j.events));
  await post('/cameras/1/enregistrement', { mode: 'continuous', audio: false });
  ok((await post('/cameras/1/detection', { enabled: true, sensitivity: 6, pre_s: 5, post_s: 6, zones: [], masks: [] }))[0] === 200, 'détection activée');
  let ev = null; for (let t = 0; t < 150000 && !ev; t += 1500) { ev = (await events()).find((e) => e.camera_id === 1 && e.has_thumb && e.bbox && e.has_boxed); if (!ev) await sleep(1500); }
  ok(!!ev, 'un vrai mouvement donne un événement AVEC cadre et image annotée : ' + JSON.stringify(ev && ev.bbox));
  if (ev) {
    // image annotée : du rouge, à l'endroit du cadre
    const buf = await page.evaluate((id) => fetch('/evenements/' + id + '/annotee').then((r) => r.arrayBuffer()).then((b) => Array.from(new Uint8Array(b))), ev.id); const f = W + '/boxed.jpg'; fs.writeFileSync(f, Buffer.from(buf));
    const dims = execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'csv=p=0', f]).toString().trim().split(',').map(Number);
    const raw = execFileSync('ffmpeg', ['-v', 'error', '-i', f, '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-'], { maxBuffer: 1 << 28 });
    let red = 0; const [x, y, w, h] = ev.bbox; const [W0, H0] = dims;
    for (let px = Math.floor(x * W0); px < Math.ceil((x + w) * W0); px++) for (const py of [Math.floor(y * H0) + 1, Math.ceil((y + h) * H0) - 2]) { const i = (py * W0 + px) * 3; if (raw[i] > 200 && raw[i + 1] < 90 && raw[i + 2] < 90) red++; }
    ok(red > 10, 'l\'image annotée contient un cadre rouge sur les bords du mouvement (' + red + ' pixels rouges relevés, ' + W0 + '×' + H0 + ')');
    // galerie
    await page.goto('https://127.0.0.1/evenements'); await page.waitForSelector('.evcard'); await sleep(1500);
    const card = await page.evaluate(() => { const r = document.querySelector('.evcard svg.bx rect'); if (!r) return null; const cs = getComputedStyle(r); const b = r.getBoundingClientRect(); return { stroke: cs.stroke, w: cs.strokeWidth, bw: Math.round(b.width), bh: Math.round(b.height) }; });
    ok(card && /255, 59, 59/.test(card.stroke) && parseFloat(card.w) >= 2 && card.bw > 8 && card.bh > 8, 'galerie : cadre rouge visible sur la vignette ' + JSON.stringify(card));
    await page.screenshot({ path: W + '/box_galerie.png' });
    // détail
    await page.locator('.evcard').first().click(); await page.waitForSelector('#evbox:not([hidden])', { timeout: 10000 }); await sleep(800);
    const det = await page.evaluate(() => { const r = document.getElementById('evrect'); const cs = getComputedStyle(r); const b = r.getBoundingClientRect(); const i = document.getElementById('evimg').getBoundingClientRect(); return { stroke: cs.stroke, w: cs.strokeWidth, bw: Math.round(b.width), bh: Math.round(b.height), iw: Math.round(i.width) }; });
    ok(/255, 59, 59/.test(det.stroke) && parseFloat(det.w) >= 2 && det.bw > 8 && det.bw < det.iw, 'détail : cadre rouge de ' + det.bw + '×' + det.bh + ' px sur une image de ' + det.iw + ' px de large, trait ' + det.w);
    await page.screenshot({ path: W + '/box_detail.png' });
    // relecture : événement sélectionné
    await page.goto('https://127.0.0.1/lecture?camera=1&t=' + encodeURIComponent(new Date(Date.parse(ev.start) - 5000).toISOString())); await page.waitForFunction(() => window.NvrPlayback && window.NvrPlayback.state.ready, null, { timeout: 20000 }).catch(() => {});
    const pb = await page.evaluate(() => !!(window.NvrBox && document.getElementById('evsel')));
    ok(pb, 'relecture : script du cadre chargé');
  }
  ok(errors.length === 0, 'aucune erreur JavaScript' + (errors.length ? ' : ' + errors.join(' | ') : ''));
  await browser.close(); console.log(failed ? `${failed} échec(s)` : 'Tout est vert'); process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
