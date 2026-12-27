// Captures d'écran de toutes les pages (PC et téléphone) pour la revue visuelle. Lancer : E2E_SCRIPT=shots.js bash tools/e2e/run.sh
const { chromium, devices } = require('playwright');
const { execFileSync } = require('child_process');
const fs = require('fs');
const W = process.env.W; const OUT = process.env.SHOTS || (W + '/shots'); fs.mkdirSync(OUT, { recursive: true });
const totp = (login) => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_${login}`]).toString();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const GL = ['--ignore-certificate-errors', '--use-gl=angle', '--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist', '--enable-webgl'];
const PAGES = (process.env.PAGES || '/,/vue,/lecture,/evenements,/statistiques,/cameras,/modes,/utilisateurs,/admin/ia,/admin/acces,/notifications,/compte').split(',');
(async () => {
  const browser = await chromium.launch({ channel: 'chromium', args: GL });
  const errors = [];
  for (const [name, opts] of [['pc', { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 }], ['mobile', { ...devices['Pixel 7'] }]]) {
    const ctx = await browser.newContext({ ignoreHTTPSErrors: true, ...opts });
    const page = await ctx.newPage(); page.on('pageerror', (e) => errors.push(name + ' ' + e)); page.on('console', (m) => { if (m.type() === 'error') errors.push(name + ' console: ' + m.text()); });
    await page.goto('https://127.0.0.1/connexion'); await sleep(2500);
    await page.screenshot({ path: `${OUT}/${name}_connexion.png` });
    await page.fill('#login', 'adm'); await page.fill('#password', 'un-mot-de-passe-long'); await page.click('button'); await page.waitForURL('**/connexion/code');
    await sleep(800); await page.screenshot({ path: `${OUT}/${name}_code.png` });
    await page.fill('#code', totp('adm')); await page.click('button'); await page.waitForURL('https://127.0.0.1/');
    for (const p of PAGES) {
      await page.goto('https://127.0.0.1' + p, { waitUntil: 'load' }).catch(() => {}); await sleep(p === '/' ? 5000 : 3500);
      await page.screenshot({ path: `${OUT}/${name}_${p === '/' ? 'direct' : p.replace(/^\//, '').replace(/\//g, '_')}.png` });
    }
    await ctx.close();
  }
  console.log('erreurs JS :', errors.length ? '\n' + errors.join('\n') : 'aucune');
  console.log('captures :', OUT); await browser.close();
})().catch((e) => { console.error(e); process.exit(2); });
