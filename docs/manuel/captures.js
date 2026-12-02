// Captures d'écran du manuel utilisateur (Edge sans interface, via playwright-core).
// Usage : node captures.js <chemin playwright-core>  — l'application doit tourner sur http://127.0.0.1:4200
const { chromium } = require(process.argv[2]);
const path = require('path');
const OUT = path.join(__dirname, 'img');
const BASE = 'http://127.0.0.1:4200';
const PWD = process.env.DEMO_PASSWORD || 'Demo@2026';

(async () => {
  const browser = await chromium.launch({ executablePath: 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', headless: true });

  async function session(login, { mobile = false, theme = 'light' } = {}) {
    const ctx = await browser.newContext(mobile
      ? { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true }
      : { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1.5 });
    const page = await ctx.newPage();
    await page.goto(BASE + '/connexion');
    if (login) {
      const r = await page.evaluate(async ([l, p]) => (await fetch('/api/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ login: l, password: p }) })).json(), [login, PWD]);
      await page.evaluate(([t, th]) => { localStorage.setItem('syshelpdesk.token', t); localStorage.setItem('syshelpdesk.theme', th); }, [r.token, theme]);
    } else {
      await page.evaluate((th) => localStorage.setItem('syshelpdesk.theme', th), theme);
    }
    return { ctx, page };
  }

  async function shot(page, url, name, { wait = 1800, before, full = false } = {}) {
    await page.goto(BASE + url);
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.waitForTimeout(wait);
    if (before) { await before(page); await page.waitForTimeout(900); }
    await page.screenshot({ path: path.join(OUT, name + '.png'), fullPage: full });
    console.log('ok', name);
  }

  // Connexion
  let s = await session(null);
  await shot(s.page, '/connexion', '01-connexion');
  await s.ctx.close();

  // Demandeur
  s = await session('agent.konan');
  await shot(s.page, '/', '02-accueil-demandeur');
  await shot(s.page, '/tickets/nouveau?type=demande', '03-saisie-demande', {
    before: async (p) => { await p.getByText('Droits d\'accès', { exact: true }).first().click(); await p.mouse.wheel(0, 380); },
  });
  await shot(s.page, '/tickets/nouveau?type=incident', '04-saisie-incident');
  await shot(s.page, '/mes-tickets', '05-mes-demandes');
  const mine = await s.page.evaluate(async () => (await (await fetch('/api/tickets?scope=mine&per_page=50', { headers: { Authorization: 'Bearer ' + localStorage.getItem('syshelpdesk.token'), Accept: 'application/json' } })).json()).data);
  const open = mine.find((t) => t.status === 'en_cours') ?? mine[0];
  await shot(s.page, '/tickets/' + open.id, '06-ticket-demandeur');
  await s.ctx.close();

  // Agent N2
  s = await session('n2.bamba');
  await shot(s.page, '/tickets?scope=', '07-liste-tickets');
  await shot(s.page, '/tickets?vue=kanban', '08-kanban');
  await s.page.evaluate(() => localStorage.setItem('syshelpdesk.vue', 'list'));
  const p1 = await s.page.evaluate(async () => (await (await fetch('/api/tickets?scope=p1', { headers: { Authorization: 'Bearer ' + localStorage.getItem('syshelpdesk.token'), Accept: 'application/json' } })).json()).data[0]);
  if (p1) {
    await shot(s.page, '/tickets/' + p1.id, '09-ticket-agent');
    await shot(s.page, '/tickets/' + p1.id, '10-reponses-types', { before: async (p) => { await p.getByText('Réponses types', { exact: true }).first().click(); } });
  }
  await shot(s.page, '/', '11-palette', { before: async (p) => { await p.keyboard.press('Control+k'); await p.keyboard.type('serveur'); await p.waitForTimeout(800); } });
  await s.ctx.close();

  // Agent N1 : qualification
  s = await session('n1.kouassi');
  const nouveau = await s.page.evaluate(async () => (await (await fetch('/api/tickets?scope=to_qualify', { headers: { Authorization: 'Bearer ' + localStorage.getItem('syshelpdesk.token'), Accept: 'application/json' } })).json()).data[0]);
  if (nouveau) {
    await shot(s.page, '/tickets/' + nouveau.id, '12-qualification', {
      before: async (p) => {
        await p.getByRole('button', { name: 'Qualifier' }).first().click();
        await p.waitForTimeout(500);
        await p.getByText('C · Modéré').click();
        await p.getByText('2 · Élevé').click();
      },
    });
  }
  await s.ctx.close();

  // Responsable Système
  s = await session('resp.systeme');
  await shot(s.page, '/', '13-tableau-de-bord');
  await shot(s.page, '/indicateurs', '14-indicateurs');
  await shot(s.page, '/astreinte', '15-astreinte');
  await shot(s.page, '/admin', '16-admin-delais');
  await s.ctx.close();

  // Valideur
  for (const v of ['chef.tresor', 'chef.compta']) {
    s = await session(v);
    const n = await s.page.evaluate(async () => (await (await fetch('/api/approvals', { headers: { Authorization: 'Bearer ' + localStorage.getItem('syshelpdesk.token'), Accept: 'application/json' } })).json()).length);
    if (n) { await shot(s.page, '/validations', '17-validations'); await s.ctx.close(); break; }
    await s.ctx.close();
  }

  // Administrateur
  s = await session('admin');
  await shot(s.page, '/admin', '18-admin-utilisateurs');
  await s.ctx.close();

  // Thème sombre et mobile
  s = await session('n2.bamba', { theme: 'dark' });
  if (p1) await shot(s.page, '/tickets/' + p1.id, '19-theme-sombre');
  await s.ctx.close();
  s = await session('agent.konan', { mobile: true });
  await shot(s.page, '/', '20-mobile-accueil');
  await s.ctx.close();
  s = await session(null, { mobile: true });
  await shot(s.page, '/connexion', '21-mobile-connexion');
  await s.ctx.close();

  await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
