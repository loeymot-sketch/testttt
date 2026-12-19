/**
 * [2026-11-22 propriétaire] Banc borne (1080×1920) : un produit en rupture porte la pastille
 * « Victime de son succès » (plus « Épuisé ») et, sous son nom, « De retour très vite » — ou la raison
 * saisie par l'équipe. La pastille (texte long) ne dépasse jamais la carte ; le « + » reste inactif.
 *
 * Le banc met de VRAIS produits en rupture par la route d'administration, capture, puis les REMET en vente
 * (même en cas d'échec). Aucun parcours de paiement.
 *
 *   PLAYWRIGHT_BASE_URL=http://127.0.0.1:8766 PLAYWRIGHT_NO_WEB_SERVER=1 CAPTURES=/chemin/captures \
 *     npx playwright test tests/Playwright/kiosk-victime-de-son-succes-2026-11-22.spec.js --workers=1
 */
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'http://127.0.0.1:8766').replace(/\/$/, '');
const API_KEY = 'b6d68vy2-m7g5-20r0-5275-h103w73453q120';
const CAPTURES = process.env.CAPTURES || path.join(__dirname, '..', 'captures', 'kiosk-victime-de-son-succes-2026-11-22');
const TYPED = 'Retour vendredi soir';
// Noms réels du catalogue (SELECT name FROM items WHERE deleted_at IS NULL AND status = 5).
const CIBLES = [
  { nom: 'Fish Burger', raison: null },        // grille de 6 : carte couchée, ligne par défaut
  { nom: 'Big Burger', raison: TYPED },        // raison saisie par l'équipe
  { nom: 'Galette Classique', raison: null },  // grille de 2 : carte verticale
  { nom: 'Perrier 33cl', raison: null },       // grille de 15 : carte minimale (pastille seule)
];

test.use({ viewport: { width: 1080, height: 1920 } });

async function admin(request) {
  const r = await request.post(`${BASE}/api/auth/login`, {
    headers: { 'x-api-key': API_KEY, Accept: 'application/json' },
    data: { email: 'admin@lecayenne.fr', password: '123456' },
  });
  expect(r.status(), 'connexion admin').toBe(201);
  return { 'x-api-key': API_KEY, Accept: 'application/json', Authorization: `Bearer ${(await r.json()).token}` };
}

async function basculer(request, headers, itemId, disponible, raison) {
  const r = await request.post(`${BASE}/api/admin/menu/availability/toggle`, {
    headers,
    data: { item_id: itemId, branch_id: 1, is_available: disponible, unavailable_reason: disponible ? null : raison },
  });
  expect(r.ok(), `bascule ${itemId} → ${disponible} (${r.status()})`).toBeTruthy();
}

async function borne(page, request) {
  const j = await (await request.post(`${BASE}/api/auth/kiosk-login`, {
    headers: { 'x-api-key': API_KEY, Accept: 'application/json' },
    data: { username: 'kiosk-lecayenne', password: 'kiosk123' },
  })).json();
  expect(j.token).toBeTruthy();
  await page.addInitScript(({ token, machineId, branchId }) => {
    localStorage.setItem('vuex', JSON.stringify({ kioskCart: { kioskToken: token, kioskMachineId: machineId, branchId } }));
  }, { token: j.token, machineId: j.kiosk?.machine_id, branchId: j.kiosk?.branch_id || 1 });
  await page.goto(`${BASE}/kiosk/idle`, { waitUntil: 'domcontentloaded' });
  await page.locator('[data-testid="kiosk-order-type-takeaway"]').waitFor({ timeout: 20_000 });
  await page.waitForTimeout(1500);
  await page.locator('[data-testid="kiosk-idle-touch-btn"]').click({ timeout: 8000, force: true }).catch(() => {});
  await page.waitForTimeout(1000);
  await page.locator('[data-testid="kiosk-order-type-takeaway"]').click({ timeout: 8000, force: true }).catch(() => {});
  await page.locator('.kiosk-product-card').first().waitFor({ timeout: 20_000 });
}

test('borne : « Victime de son succès », la raison de l\'équipe, pastille dans la carte', async ({ page, request }) => {
  test.setTimeout(180_000);
  fs.mkdirSync(CAPTURES, { recursive: true });
  const headers = await admin(request);
  const catalogue = await (await request.get(`${BASE}/api/admin/item?paginate=0&per_page=500`, { headers })).json();
  const produits = catalogue.data || [];
  const cibles = CIBLES.map((c) => {
    const p = produits.find((x) => x.name === c.nom);
    expect(p, `produit réel « ${c.nom} » introuvable au catalogue`).toBeTruthy();
    return { ...c, id: p.id };
  });

  try {
    for (const c of cibles) await basculer(request, headers, c.id, false, c.raison);
    await borne(page, request);

    const vus = new Set();
    const rayons = page.locator('[data-testid^="kiosk-categories-sidebar-item-"]');
    const n = await rayons.count();
    for (let i = 0; i < n && vus.size < cibles.length; i++) {
      await rayons.nth(i).click({ timeout: 8000 });
      await page.waitForTimeout(900);
      for (const c of cibles) {
        const carte = page.locator(`[data-testid="kiosk-product-card-${c.id}"]`);
        if (vus.has(c.id) || !(await carte.count())) continue;
        vus.add(c.id);
        const pastille = page.locator(`[data-testid="kiosk-product-badge-${c.id}"]`);
        await expect(pastille).toHaveText('Victime de son succès');
        await expect(page.locator(`[data-testid="kiosk-product-add-${c.id}"]`)).toBeDisabled();
        await expect(carte).toHaveAttribute('aria-disabled', 'true');
        // La pastille tient DANS la carte (au pixel près), et tout son texte est visible.
        const g = await page.evaluate((id) => {
          const r = (e) => { const b = e.getBoundingClientRect(); return { l: b.left, t: b.top, r: b.right, b: b.bottom }; };
          const carteEl = document.querySelector(`[data-testid="kiosk-product-card-${id}"]`);
          const p = document.querySelector(`[data-testid="kiosk-product-badge-${id}"]`);
          const note = document.querySelector(`[data-testid="kiosk-product-soldout-note-${id}"]`);
          const prix = document.querySelector(`[data-testid="kiosk-product-price-${id}"]`);
          return {
            carte: r(carteEl), pastille: r(p), deborde: p.scrollWidth > p.clientWidth + 1,
            note: note && getComputedStyle(note).display !== 'none' ? { ...r(note), texte: note.textContent.trim() } : null,
            prix: prix ? r(prix) : null,
            grille: carteEl.parentElement.className,
          };
        }, c.id);
        console.log(c.nom, JSON.stringify(g));
        expect(g.pastille.l, `${c.nom} : pastille à gauche`).toBeGreaterThanOrEqual(g.carte.l - 0.5);
        expect(g.pastille.r, `${c.nom} : pastille à droite`).toBeLessThanOrEqual(g.carte.r + 0.5);
        expect(g.pastille.t, `${c.nom} : pastille en haut`).toBeGreaterThanOrEqual(g.carte.t - 0.5);
        expect(g.pastille.b, `${c.nom} : pastille en bas`).toBeLessThanOrEqual(g.carte.b + 0.5);
        expect(g.deborde, `${c.nom} : texte de pastille coupé`).toBe(false);
        if (g.prix) expect(g.prix.b, `${c.nom} : le prix reste dans la carte`).toBeLessThanOrEqual(g.carte.b + 0.5);
        if (g.grille.includes('--minimal')) {
          expect(g.note, `${c.nom} : pas de ligne en carte minimale`).toBeNull();
        } else {
          expect(g.note, `${c.nom} : ligne sous le nom`).not.toBeNull();
          expect(g.note.texte).toBe(c.raison || 'De retour très vite');
          expect(g.note.b, `${c.nom} : la ligne reste dans la carte`).toBeLessThanOrEqual(g.carte.b + 0.5);
        }
        await page.screenshot({ path: path.join(CAPTURES, `borne-${c.nom.replace(/[^A-Za-z0-9]+/g, '-').toLowerCase()}.png`) });
      }
    }
    expect([...vus].sort(), 'tous les produits mis en rupture ont été vus').toEqual(cibles.map((c) => c.id).sort());
    expect(await page.locator('body').innerText()).not.toMatch(/Épuisé|stock_rupture|kiosk\.catalog\./);
  } finally {
    for (const c of cibles) await basculer(request, headers, c.id, true, null).catch((e) => console.log('RESTAURATION ÉCHOUÉE', c.nom, String(e)));
  }
});
