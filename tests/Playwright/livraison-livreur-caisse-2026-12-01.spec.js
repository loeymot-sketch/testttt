// [LIVRAISON 2026-12-01 · propriétaire] TEST RÉEL de bout en bout, dans un navigateur, de ce qui bloquait la livraison :
//   1. SITE (API, comme le tunnel) : un client avec compte fidélité commande une livraison avec deux boissons, à payer à la porte ;
//   2. CAISSE : « Accès livreur » affiche un QR ; le livreur le scanne (page /livreur#acces=…) et arrive CONNECTÉ, sans mot de passe ;
//   3. LIVREUR : il voit les boissons en gros, ne peut pas partir tant qu'elles ne sont pas cochées, part, arrive (photo), coche
//      « boissons remises », remet et encaisse ; il déclare avoir rendu de l'argent ;
//   4. CAISSE : verse la paie, confirme l'argent rendu ; le livreur clôture (monnaie gardée) ; la caisse valide ;
//   5. LA BASE : commande livrée et payée, numéro fiscal, POINTS DE FIDÉLITÉ crédités, caisse du livreur juste, chaîne NF525 intacte.
//
// Pré-requis : serveur LOCAL, comptes de test locaux (admin@/pos@lecayenne.fr), caisse OUVERTE, réseau ouvert (Base Adresse Nationale).
// Laisse un client et un livreur « TEST-LIVRAISON … » dans la base LOCALE — ne jamais lancer contre la production.
//
//   export PATH="$HOME/.nvm/versions/node/v22.23.2/bin:$PATH"
//   PLAYWRIGHT_BASE_URL=http://127.0.0.1:8766 PLAYWRIGHT_NO_WEB_SERVER=1 \
//     npx playwright test tests/Playwright/livraison-livreur-caisse-2026-12-01.spec.js --workers=1 --retries=0
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { loginAsPosOperator } = require('../e2e/helpers/login');

const ROOT = path.resolve(__dirname, '../..');
const SHOTS = process.env.CAPTURE_OUT || path.join(ROOT, 'test-results');
const env = (k) => { const m = fs.readFileSync(path.join(ROOT, '.env'), 'utf8').match(new RegExp('^' + k + '=(.*)$', 'm')); return m ? m[1].trim().replace(/^"|"$/g, '') : ''; };
const API_KEY = env('MIX_API_KEY') || env('API_KEY');

function php(code) {
  const out = execFileSync('php', ['artisan', 'tinker', '--execute', code], { cwd: ROOT, encoding: 'utf8', timeout: 60_000 });
  return out.trim().split('\n').filter(Boolean).pop();
}
const uuid = () => require('crypto').randomUUID();
const json = (r) => r.json();
const shot = (page, name) => page.screenshot({ path: path.join(SHOTS, name) }).catch(() => {});

test('livraison réelle : QR d\'accès → boissons → remise → paie, argent rendu, clôture, validation → points crédités', async ({ browser, request }) => {
  test.setTimeout(360_000);
  fs.mkdirSync(SHOTS, { recursive: true });
  const stamp = Date.now();
  const phone = '06' + String(stamp).slice(-8);
  const loyalty = 'TL' + String(stamp).slice(-8);

  // ── 0. Terrain : un client AVEC compte fidélité, un livreur neuf (aucun service ouvert), une caisse propre ───────────
  const customerToken = php(`
    $u = \\App\\Models\\User::create(['name' => 'TEST-LIVRAISON Site ${stamp}', 'email' => 'test-livraison-${stamp}@example.test', 'phone' => '${phone}', 'country_code' => '+33', 'username' => 'tl${stamp}', 'password' => bcrypt('Test-Livraison-2026'), 'branch_id' => 0, 'status' => 5, 'is_guest' => 10, 'email_verified_at' => now()]);
    $u->forceFill(['loyalty_code' => '${loyalty}'])->save(); // pas assignable en masse : posé explicitement
    $u->assignRole('Customer');
    echo $u->createToken('auth_token', ['*'])->plainTextToken;`);
  expect(customerToken).toMatch(/^\d+\|/);
  const courierId = Number(php(`
    \\Spatie\\Permission\\Models\\Role::firstOrCreate(['name' => 'Delivery Boy', 'guard_name' => 'sanctum']);
    $c = \\App\\Models\\User::create(['name' => 'TEST-LIVRAISON Kiki ${stamp}', 'email' => 'tl-livreur-${stamp}@example.test', 'phone' => '07' . substr('${stamp}', -8), 'country_code' => '+33', 'username' => 'tlk${stamp}', 'password' => bcrypt('Livreur-Test-2026'), 'branch_id' => 1, 'status' => 5, 'is_guest' => 10, 'email_verified_at' => now()]);
    $c->assignRole('Delivery Boy');
    echo $c->id;`));
  expect(courierId).toBeGreaterThan(0);
  php(`\\App\\Models\\DeliveryStop::withoutGlobalScopes()->whereNull('left_at')->whereIn('order_id', \\App\\Models\\Order::withoutGlobalScopes()->whereIn('user_id', \\App\\Models\\User::withoutGlobalScopes()->where('name', 'like', 'TEST-LIVRAISON%')->select('id'))->select('id'))->delete(); echo 'ok';`);

  const siteHeaders = { 'X-API-KEY': API_KEY, Authorization: `Bearer ${customerToken}`, Accept: 'application/json' };

  // ── 1. SITE : adresse puis commande avec deux boissons (écrites comme la caisse / le site les écrivent) ─────────────
  const devis = await json(await request.post('/api/frontend/delivery/quote', { headers: { 'X-API-KEY': API_KEY, Accept: 'application/json' }, data: { q: '437 rue elie gruyelle 62110 henin-beaumont' } }));
  expect(devis.allowed).toBe(true);
  const adresse = await json(await request.post('/api/frontend/address', { headers: siteHeaders, data: { label: 'Livraison ' + stamp.toString(36), address: devis.address.label, apartment: '2B' } }));
  const commande = await request.post('/api/frontend/order', {
    headers: { ...siteHeaders, 'X-Idempotency-Key': uuid() },
    data: {
      branch_id: 1, order_type: 5, source: 5, is_advance_order: 10, payment_method: 1,
      address_id: adresse.data.id, delivery_time: 'ASAP', delivery_distance_km: 0, delivery_charge: 0,
      // Deux produits BOISSON du vrai catalogue : 58 = Eau Plate 50cl (×2), 54 = Fanta Orange 33cl (×1). Les prix sont ceux du serveur.
      items: JSON.stringify([
        { item_id: 58, item_price: 1, quantity: 2, discount: 0, total_price: 2, item_variations: [], item_extras: [], instruction: '' },
        { item_id: 54, item_price: 1, quantity: 1, discount: 0, total_price: 1, item_variations: [], item_extras: [], instruction: '' },
      ]),
    },
  });
  expect(commande.status(), await commande.text()).toBeLessThan(300);
  const orderId = (await json(commande)).data.id;
  const o = JSON.parse(php(`$o = \\App\\Models\\Order::withoutGlobalScopes()->find(${orderId}); $s = \\App\\Models\\DeliveryStop::withoutGlobalScopes()->where('order_id', ${orderId})->first(); echo json_encode(['serial' => $o->order_serial_no, 'total' => (float) $o->total, 'stop' => $s?->id, 'loyalty' => $o->loyalty_customer_code]);`));
  expect(o.stop).toBeGreaterThan(0);
  const due = Math.round(o.total * 100) / 100;                       // ce que le livreur encaisse (espèces, à la porte)
  const fmt = (n) => (Math.round(n * 100) / 100).toFixed(2).replace('.', ',') + ' €';
  const rendu = 3, paie = 0.5, reste = Math.round((due - rendu - paie) * 100) / 100;
  expect(due).toBeGreaterThan(rendu + paie);

  // Cuisine : acceptée → en préparation → prête ; puis le livreur est désigné sur la tournée.
  const login = await json(await request.post('/api/auth/login', { headers: { 'X-API-KEY': API_KEY, Accept: 'application/json' }, data: { email: 'admin@lecayenne.fr', password: '123456' } }));
  const admin = { 'X-API-KEY': API_KEY, Authorization: `Bearer ${login.token}`, Accept: 'application/json' };
  for (const status of [4, 7, 8]) {
    const r = await request.post(`/api/admin/online-order/change-status/${orderId}`, { headers: { ...admin, 'X-Idempotency-Key': uuid() }, data: { status } });
    expect(r.status(), `statut ${status} : ${await r.text()}`).toBeLessThan(300);
  }
  php(`\\App\\Models\\DeliveryStop::withoutGlobalScopes()->whereKey(${o.stop})->update(['delivery_boy_id' => ${courierId}]); \\App\\Models\\Order::withoutGlobalScopes()->whereKey(${orderId})->update(['delivery_boy_id' => ${courierId}]); echo 'ok';`);

  // ── 2. CAISSE : « Accès livreur » → QR ; le livreur le scanne (contexte téléphone) et arrive connecté ───────────────
  const caisseCtx = await browser.newContext({ viewport: { width: 1366, height: 768 } });
  const caisse = await caisseCtx.newPage();
  caisse.setDefaultTimeout(30000);
  await loginAsPosOperator(caisse);
  await caisse.goto('/admin/pos');
  await caisse.getByTestId('pos-livraisons').waitFor();
  await caisse.getByTestId('pos-acces-livreur-open').click();
  await caisse.getByTestId('pos-acces-livreur-choix').selectOption({ value: String(courierId) });
  const [accesRes] = await Promise.all([
    caisse.waitForResponse((r) => r.url().includes(`/couriers/${courierId}/access`)),
    caisse.getByTestId('pos-acces-generer').click(),
  ]);
  expect(accesRes.status()).toBe(200);
  const accesUrl = (await accesRes.json()).data.url;
  expect(accesUrl).toMatch(/\/livreur#acces=[a-f0-9]{48}$/);
  const qr = caisse.getByTestId('pos-acces-qr');
  await expect(qr).toBeVisible();
  expect(await qr.evaluate((img) => img.complete && img.naturalWidth > 0), 'le QR est une vraie image chargée').toBe(true);
  await shot(caisse, '1-caisse-acces-livreur-qr.png');
  await caisse.getByTestId('pos-acces-fermer').click();

  const tel = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
  const livreur = await tel.newPage();
  livreur.setDefaultTimeout(30000);
  const erreurs = []; livreur.on('pageerror', (e) => erreurs.push(e.message));
  livreur.on('dialog', (d) => d.accept());
  const local = new URL(accesUrl);
  await livreur.goto(`/livreur${local.hash}`); // le QR pointe vers APP_URL : on le rejoue sur le serveur local, même fragment
  const arret = livreur.locator('.stop', { hasText: o.serial });
  await expect(arret).toBeVisible({ timeout: 20000 });
  expect(await livreur.evaluate(() => location.hash), 'le code est effacé de l\'adresse').toBe('');
  await expect(livreur.locator('#login')).toBeHidden();

  // Le même QR ne sert qu'une fois.
  const rejeu = await request.post('/api/frontend/delivery-access/redeem', { headers: { 'X-API-KEY': API_KEY, Accept: 'application/json' }, data: { code: local.hash.replace('#acces=', '') } });
  expect(rejeu.status()).toBe(404);

  // ── 3. LIVREUR : boissons en gros, départ bloqué tant qu'elles ne sont pas cochées ──────────────────────────────────
  await expect(arret.getByTestId('boissons')).toContainText('Boissons à prendre');
  await expect(arret.getByTestId('boissons')).toContainText('2× Eau Plate 50cl');
  await expect(arret.getByTestId('boissons')).toContainText('1× Fanta Orange 33cl');
  const partir = livreur.locator('button[data-depart]').first();
  await expect(partir).toBeDisabled();
  await expect(livreur.getByTestId('boissons-a-cocher')).toContainText('Cochez les boissons');
  await shot(livreur, '2-livreur-boissons-depart-bloque.png');
  await arret.locator('input[data-drinkchk^="p:"]').check();
  await expect(partir).toBeEnabled();
  await partir.click();
  await expect(arret).toContainText('En route', { timeout: 15000 });

  // À la porte : photo d'arrivée, puis « Remis » reste bloqué jusqu'à « boissons remises ».
  const jpeg = await livreur.evaluate(async () => {
    const c = document.createElement('canvas'); c.width = 640; c.height = 480;
    const g = c.getContext('2d'); g.fillStyle = '#F4501E'; g.fillRect(0, 0, 640, 480); g.fillStyle = '#fff'; g.font = '48px sans-serif'; g.fillText('Porte 2B', 200, 250);
    const blob = await new Promise((r) => c.toBlob(r, 'image/jpeg', 0.9));
    return Array.from(new Uint8Array(await blob.arrayBuffer()));
  });
  await arret.locator('input[data-arrive]').setInputFiles({ name: 'porte.jpg', mimeType: 'image/jpeg', buffer: Buffer.from(jpeg) });
  await expect(arret).toContainText('Photo prise', { timeout: 20000 });
  await expect(arret.getByTestId('boissons')).toContainText('Boissons à remettre');
  await expect(arret.locator('button[data-deliver]')).toBeDisabled();
  await arret.locator('input[data-drinkchk^="r:"]').check();
  await expect(arret.locator('button[data-deliver]')).toBeEnabled();
  await shot(livreur, '3-livreur-remise.png');
  await arret.locator('button[data-deliver]').click();
  await expect(arret).toContainText('Remise', { timeout: 20000 });

  // ── 4. Sa caisse : 4,90 € encaissés ; il déclare avoir rendu 3 € ───────────────────────────────────────────────────
  await livreur.locator('#tab-cash').click();
  await expect(livreur.getByTestId('caisse-attendu')).toContainText(fmt(due), { timeout: 15000 });
  await livreur.getByTestId('handover-open').click();
  await livreur.getByTestId('handover-amount').fill(String(Math.ceil(due) + 1)); // trop : refusé
  await expect(livreur.getByTestId('handover-ok')).toBeDisabled();
  await livreur.getByTestId('handover-amount').fill(String(rendu));
  await livreur.getByTestId('handover-ok').click();
  await expect(livreur.getByTestId('caisse-reglements')).toContainText('à confirmer par la caisse', { timeout: 15000 });
  await expect(livreur.getByTestId('caisse-attendu')).toContainText(fmt(due - rendu));
  await shot(livreur, '4-livreur-ma-caisse-rendu.png');

  // ── 5. CAISSE : paie 0,50 €, confirmation du rendu ───────────────────────────────────────────────────────────────
  const sessionId = Number(php(`echo \\App\\Models\\DeliveryBoyCashSession::withoutGlobalScopes()->where('delivery_boy_id', ${courierId})->orderByDesc('id')->value('id');`));
  await caisse.reload();
  await caisse.getByTestId('pos-livraisons').waitFor();
  await caisse.getByTestId('pos-caisse-livreurs-open').click();
  const carte = caisse.getByTestId(`pos-cl-${sessionId}`);
  await expect(carte).toBeVisible({ timeout: 15000 });
  await expect(caisse.getByTestId(`pos-cl-attendu-${sessionId}`)).toContainText(fmt(due - rendu));
  await caisse.getByTestId(`pos-cl-paie-${sessionId}`).fill('0,50');
  await caisse.getByTestId(`pos-cl-payer-${sessionId}`).click();
  await expect(caisse.getByTestId(`pos-cl-attendu-${sessionId}`)).toContainText(fmt(reste), { timeout: 15000 });
  await carte.locator('[data-testid^="pos-cl-confirmer-"]').click();
  await expect(carte.locator('[data-testid^="pos-cl-confirmer-"]')).toHaveCount(0, { timeout: 15000 });
  await shot(caisse, '5-caisse-livreurs.png');

  // ── 6. LIVREUR : clôture, 1,40 € comptés, 1,40 € gardés (monnaie) ────────────────────────────────────────────────
  await livreur.reload();
  await livreur.locator('#tab-cash').click();
  await livreur.getByTestId('cash-counted').fill(String(reste).replace('.', ','));
  await livreur.getByTestId('cash-close-open').click();
  await livreur.getByTestId('close-kept').fill(String(reste).replace('.', ','));
  await expect(livreur.getByTestId('close-ecart')).toContainText('0,00 €');
  await livreur.getByTestId('close-ok').click();
  await expect(livreur.getByTestId('caisse-cloture')).toBeVisible({ timeout: 15000 });
  await expect(livreur.getByTestId('caisse-gardee')).toContainText(fmt(reste));
  await shot(livreur, '6-livreur-cloture.png');

  // ── 7. CAISSE : valide ──────────────────────────────────────────────────────────────────────────────────────────────
  await caisse.getByTestId('pos-cl-fermer').click();
  await caisse.getByTestId('pos-caisse-livreurs-open').click();
  await expect(caisse.getByTestId(`pos-cl-ecart-${sessionId}`)).toContainText('+0,00 €', { timeout: 15000 }).catch(async () => {
    await expect(caisse.getByTestId(`pos-cl-ecart-${sessionId}`)).toContainText('0,00 €');
  });
  await caisse.getByTestId(`pos-cl-valider-${sessionId}`).click();
  await expect(caisse.getByTestId(`pos-cl-${sessionId}`)).toHaveCount(0, { timeout: 15000 }); // validé : il quitte la liste « à valider »
  await shot(caisse, '7-caisse-apres-validation.png');

  // ── 8. LA BASE : ce qui s'est réellement passé ────────────────────────────────────────────────────────────────────
  const fin = JSON.parse(php(`
    $o = \\App\\Models\\Order::withoutGlobalScopes()->find(${orderId});
    $s = \\App\\Models\\DeliveryStop::withoutGlobalScopes()->where('order_id', ${orderId})->first();
    $c = \\App\\Models\\DeliveryBoyCashSession::withoutGlobalScopes()->find(${sessionId});
    $lt = \\Illuminate\\Support\\Facades\\DB::table('loyalty_transactions')->where('order_id', ${orderId})->where('type', 'earn')->get();
    echo json_encode(['status' => (int) $o->status, 'paid' => (int) $o->payment_status, 'fiscal' => $o->fiscal_sequence_no, 'delivered' => (bool) $s->delivered_at, 'collected' => (int) $s->amount_collected_cents,
      'session' => $c->status, 'expected' => (float) $c->expected_closing_amount, 'variance' => (float) $c->variance, 'kept' => (float) $c->kept_amount,
      'points' => (int) $lt->sum('points'), 'pointsRows' => $lt->count(), 'balance' => (int) \\App\\Models\\User::withoutGlobalScopes()->where('loyalty_code', '${loyalty}')->value('loyalty_points'),
      'movements' => \\App\\Models\\DeliveryBoyCashMovement::withoutGlobalScopes()->where('delivery_boy_cash_session_id', ${sessionId})->orderBy('id')->get(['type', 'amount', 'direction'])->map(fn ($m) => $m->type . ':' . $m->direction . ':' . $m->amount)->all()]);`));
  expect(fin).toMatchObject({ status: 13, paid: 5, delivered: true, collected: Math.round(due * 100), session: 'reconciled', expected: reste, variance: 0, kept: reste });
  expect(fin.fiscal, 'la remise espèces reçoit son numéro fiscal').not.toBeNull();
  expect(fin.movements).toEqual([`order_collect:in:${due.toFixed(2)}`, 'handover:out:3.00', 'driver_pay:out:0.50']);
  // Les points sont crédités UNE fois, au taux de la fidélité (par défaut 10 points par euro dépensé).
  expect(fin.pointsRows).toBe(1);
  expect(fin.points).toBeGreaterThan(0);
  expect(fin.balance).toBe(fin.points);
  expect(erreurs, 'aucune erreur JavaScript sur l\'écran du livreur').toEqual([]);

  const chaine = execFileSync('php', ['artisan', 'fiscal:verify-chain', '--all'], { cwd: ROOT, encoding: 'utf8', timeout: 120_000 });
  expect(chaine).toContain('CHAIN OK on every active branch');
  await caisseCtx.close(); await tel.close();
});
