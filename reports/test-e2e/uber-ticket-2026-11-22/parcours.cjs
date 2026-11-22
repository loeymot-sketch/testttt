// Parcours E2E ticket Uber photographié — banc :8766, lecteur factice (la « photo » est un JSON).
const { chromium } = require(process.cwd() + '/node_modules/playwright');
const fs = require('fs');
const OUT = process.argv[2];
const BASE = 'http://127.0.0.1:8767';
fs.mkdirSync(OUT, { recursive: true });

function ticket(suffixe) {
  return {
    customer_name: 'Sully D.', display_id: '#E2E' + suffixe, order_type: 'delivery', total: 58.4,
    items: [
      { title: 'Terminator', quantity: 1, note: '', options: ['1x VIANDES : Viande hachée', '1x VIANDES : Cordon Bleu', '1x CRUDITES : Salade', '1x CRUDITES : Tomate', '1x SAUCE : Barbecue', '1x PAIN : Pain', '1x FORMULE : En menu (frites + boisson incluses)', '1x BOISSON : Oasis Tropical', '1x SAUCE GRATUITE FRITES : Ketchup'] },
      { title: 'Terminator', quantity: 1, note: 'Sans oignons', options: ['1x VIANDES : Viande hachée', '1x VIANDES : Cordon Bleu', '1x CRUDITES : Salade', '1x CRUDITES : Tomate', '1x SAUCE : Hannibal', '1x SAUCE : Samourai', '1x PAIN : Pain', '1x FORMULE : En menu (frites + boisson incluses)', '1x BOISSON : Oasis Tropical', '1x SAUCE GRATUITE FRITES : Hannibal'] },
      { title: 'Menu enfant nuggets', quantity: 1, note: '', options: ['1x SAUCE : Ketchup', '1x SAUCE GRATUITE FRITES : Ketchup'] },
      { title: 'Tacos M', quantity: 1, note: '', options: ['1x VIANDE : Poulet mariné', '1x SAUCE : Blanche', '1x SAUCE : Fromagère maison', 'FORMULE', '1x Frites seules', 'SAUCE SUPPLÉMENTAIRE FRITES', '1x Américaine'] },
      { title: 'Tiramisu maison, Ultra Gourmand !', quantity: 1, note: '', options: [] },
      { title: 'Oasis Tropical 33cl', quantity: 1, note: '', options: [] },
      { title: 'Cheese Burger', quantity: 2, note: '', options: ['1x SAUCE : Sauce Burger', 'SUPPLÉMENTS BURGERS', '1x Boursin', 'FORMULE', '1x Frites seules', 'SAUCE GRATUITE FRITES', '1x Sauce Burger'] },
      { title: 'Terminator', quantity: 1, note: '', options: ['1x VIANDES : Viande hachée', '1x VIANDES : Cordon Bleu', '1x SAUCE : Andalouse', '1x PAIN : Galette', 'FORMULE', '1x Seul'] },
      { title: 'Tacos M', quantity: 2, note: '', options: ['1x VIANDE : Tenders', '1x SAUCE : Algérienne', '1x FORMULE : En menu (frites + boisson incluses)', '1x BOISSON : Fanta Orange', '1x SAUCE GRATUITE FRITES : Mayonnaise'] },
      { title: 'Chicken Burger', quantity: 1, note: '', options: ['SAUCE', '1x Américaine', 'MENU', '1x En menu (frites + boisson incluses)', 'BOISSON', '1x Coca-Cola 33cl', 'SAUCE FRITES', '1x Ketchup'] },
    ],
  };
}

(async () => {
  const browser = await chromium.launch();
  const rapport = {};
  for (const [w, h] of [[1280, 900], [390, 844]]) {
    const tag = String(w);
    const ctx = await browser.newContext({ viewport: { width: w, height: h } });
    // Le bundle appelle l'API sur :8766 (serveur d'une autre session, vraie lecture) : on la renvoie sur NOTRE :8767.
    await ctx.route('http://127.0.0.1:8766/**', (route) => route.continue({ url: route.request().url().replace('127.0.0.1:8766', '127.0.0.1:8767') }));
    const page = await ctx.newPage();
    page.setDefaultTimeout(60000);
    const consoleMsgs = [], reseau = [];
    let auth = null, entetes = {};
    page.on('requestfailed', (r) => consoleMsgs.push({ type: 'requestfailed', text: r.url().split('?')[0] + ' ' + ((r.failure() || {}).errorText || '') }));
    page.on('pageerror', (e) => consoleMsgs.push({ type: 'pageerror', text: String(e) }));
    page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) consoleMsgs.push({ type: m.type(), text: m.text().slice(0, 400) }); });
    page.on('request', (r) => { const a = r.headers()['authorization']; if (a && r.url().includes('/api/')) { auth = a; entetes = r.headers(); } });
    page.on('response', (r) => { if (r.url().includes('/api/')) reseau.push({ status: r.status(), method: r.request().method(), url: r.url().replace(BASE, '') }); });
    const snap = async (nom) => {
      const hauteur = await page.evaluate(() => Math.max(document.documentElement.scrollHeight,
        ...[...document.querySelectorAll('*')].filter((e) => /(auto|scroll)/.test(getComputedStyle(e).overflowY)).map((e) => e.scrollHeight + e.getBoundingClientRect().top)));
      await page.setViewportSize({ width: w, height: Math.min(6000, Math.max(h, Math.ceil(hauteur))) });
      await page.waitForTimeout(300);
      await page.screenshot({ path: `${OUT}/${tag}-${nom}.png`, fullPage: true });
      await page.setViewportSize({ width: w, height: h });
      fs.writeFileSync(`${OUT}/${tag}-${nom}.dom.txt`, await page.locator('body').innerText());
    };

    await page.goto(BASE + '/login');
    await page.fill('#formEmail', 'admin@lecayenne.fr');
    await page.fill('#formPassword', '123456');
    await page.keyboard.press('Enter');
    await page.waitForURL((u) => !String(u).includes('/login'), { timeout: 60000 });
    await page.goto(BASE + '/admin/uber-photo');
    await page.waitForLoadState('networkidle');
    await snap('01-ecran-vide');

    const fixture = `${OUT}/ticket-${tag}.json`;
    fs.writeFileSync(fixture, JSON.stringify(ticket(tag + Date.now().toString().slice(-5))));
    const scan = page.waitForResponse((r) => r.url().includes('/uber/photo/scan'));
    await page.locator('[data-testid="uber-photo-pick"] input[type=file]').setInputFiles(fixture);
    await page.waitForTimeout(800);
    await snap('02-photo-choisie');
    await page.locator('[data-testid="uber-photo-read"]').click();
    const rs = await scan;
    await page.waitForSelector('[data-testid="uber-photo-en-bas"]', { timeout: 20000 });
    await page.waitForTimeout(800);
    await snap('03-apercu');
    const doublons = await page.locator('[data-testid^="uber-photo-doublon-"]').allInnerTexts();
    const enBas = await page.locator('[data-testid="uber-photo-en-bas"]').innerText();

    const conf = page.waitForResponse((r) => r.url().includes('/confirm'));
    await page.locator('[data-testid="uber-photo-send"]').click();
    const rc = await conf;
    const corps = await rc.json().catch(() => ({}));
    await page.waitForTimeout(1200);
    await snap('04-envoye');
    const orderId = corps.order_id;

    // Le papier : MÊME adresse que le pont d'impression du restaurant.
    let papier = null;
    if (orderId) {
      const r = await ctx.request.get(`${BASE}/api/admin/pos/orders/${orderId}/escpos?ticket=kitchen`, { headers: Object.fromEntries(Object.entries(entetes).filter(([k]) => !k.startsWith(':') && !['content-length','content-type'].includes(k))) });
      const brut = await r.text();
      fs.writeFileSync(`${OUT}/${tag}-papier-reponse.txt`, r.status() + ' ' + brut.slice(0, 2000));
      let j = {}; try { j = JSON.parse(brut); } catch (e) {}
      papier = j.escpos_b64 || null;
      if (papier) fs.writeFileSync(`${OUT}/${tag}-papier.b64`, papier);
      reseau.push({ status: r.status(), method: 'GET', url: `/api/admin/pos/orders/${orderId}/escpos?ticket=kitchen` });
    }

    await page.goto(BASE + '/admin/kitchen-display-system');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(3000);
    // Carte cuisine de NOTRE commande : texte intégral + capture de la carte entière.
    const numero = (corps.capture && corps.capture.queue_number) || null;
    // L'écran cuisine servi (grille V2) n'expose pas de repère de carte : on découpe le texte de la page
    // entre les cartes (« CUISSON ») et le pied (« RÉCEMMENT SERVIES »).
    const corpsKds = await page.locator('body').innerText();
    const textes = corpsKds.split(/\n(?=\[[A-Z]\]\n)/).filter((t) => /CUISSON/.test(t)).map((t) => t.split('RÉCEMMENT SERVIES')[0]);
    fs.writeFileSync(`${OUT}/${tag}-kds-cartes.txt`, textes.join('\n=====\n'));
    const carte = textes.find((t) => t.includes('Sully D.')) || '';
    const kds = {
      cartes: textes.length,
      tous_les_produits: ['TER', 'NUGGETS', 'Tacos', 'TIR', 'Oasis Tropical 33cl', 'CHEESE BURGER', 'CHICKEN BURGER'].filter((m) => !carte.includes(m)),
      fanta_x2: /2× Fanta Orange|2 Fanta Orange/.test(carte),
      sans_titre_uber: !/FORMULE|SUPPLÉMENTS|SAUCE GRATUITE|SAUCE SUPPL/.test(carte),
    };
    await snap('05-kds');

    fs.writeFileSync(`${OUT}/${tag}-console.json`, JSON.stringify(consoleMsgs, null, 1));
    fs.writeFileSync(`${OUT}/${tag}-reseau.json`, JSON.stringify(reseau, null, 1));
    rapport[tag] = { kds, scan: rs.status(), confirm: rc.status(), orderId, doublons, enBas, papier: !!papier, erreursConsole: consoleMsgs.length, http4xx5xx: reseau.filter((x) => x.status >= 400) };
    await ctx.close();
  }
  rapport.commit = require('child_process').execSync('git rev-parse --short HEAD').toString().trim();
  rapport.arbre_modifie = require('child_process').execSync('git status --short -- app/Services resources/js/helpers/kdsSymbolic.js').toString().trim().split('\n');
  fs.writeFileSync(`${OUT}/rapport.json`, JSON.stringify(rapport, null, 1));
  console.log(JSON.stringify(rapport, null, 1));
  await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
