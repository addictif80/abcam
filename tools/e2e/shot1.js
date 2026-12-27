// Capture rapide de quelques pages sur un serveur d'essai déjà lancé (E2E_SCRIPT=idle.js) : node shot1.js <W> <pc|mobile> <sortie.png> <chemin>[,chemin…]
const { chromium, devices } = require('playwright');
const { execFileSync } = require('child_process');
const [W, kind, out, paths, wait] = process.argv.slice(2);
const totp = () => execFileSync('php', ['-r', 'require "/home/user/abcam/app/vendor/autoload.php"; echo App\\Support\\Totp::code(trim(file_get_contents($argv[1])));', `${W}/sec_adm`]).toString();
(async () => {
  const b = await chromium.launch({ channel: 'chromium', args: ['--ignore-certificate-errors', '--use-gl=angle', '--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist'] });
  const ctx = await b.newContext({ ignoreHTTPSErrors: true, ...(kind === 'mobile' ? devices['Pixel 7'] : { viewport: { width: 1440, height: 900 } }) });
  const p = await ctx.newPage(); const errs = []; p.on('pageerror', (e) => errs.push(String(e))); p.on('console', (m) => { if (m.type() === 'error') errs.push(m.text()); });
  await p.goto('https://127.0.0.1/connexion'); await p.fill('#login', 'adm'); await p.fill('#password', 'un-mot-de-passe-long'); await p.click('button'); await p.waitForURL('**/connexion/code');
  await p.fill('#code', totp()); await p.click('button'); await p.waitForURL('https://127.0.0.1/');
  let i = 0; for (const path of paths.split(',')) { await p.goto('https://127.0.0.1' + path); await new Promise((r) => setTimeout(r, +(wait || 3500))); await p.screenshot({ path: out.replace('.png', paths.includes(',') ? `_${i++}.png` : '.png'), fullPage: process.env.FULL === '1' }); }
  console.log('erreurs :', errs.length ? errs.join(' | ') : 'aucune'); await b.close();
})();
