/**
 * [CAISSE COMPACTE 2026-11-24 · propriétaire « agrandir au maximum l'espace »]
 *
 * Dans une catégorie de la caisse. Mesuré avant, à 1366×768 : bande des catégories de 106 px + barre « ← Toutes les
 * catégories » de 38 px, première rangée de produits à 297 px, tuiles de 280 px — une seule rangée entière à l'écran.
 * Après : une ligne de navigation de 43 px, première rangée à 182 px, tuiles de 237 px — deux rangées entières.
 * À 1920×1080 : 4 colonnes de 370 px avant, 6 colonnes après.
 *
 * Ce banc mesure au navigateur ce que la sentinelle `tests/js/caisseCompacte.spec.js` ne peut pas voir : la ligne
 * unique, la pastille active dans la vue, le format de la photo et le nombre de colonnes selon l'écran.
 */
const { test, expect } = require('@playwright/test');
const { loginAsPosOperator } = require('./helpers/login');

const TAILLES = [
    { nom: '1280x720', width: 1280, height: 720, colonnesMin: 4, photo: '16/9' },
    { nom: '1366x768', width: 1366, height: 768, colonnesMin: 4, photo: '16/9' },
    { nom: '1536x864', width: 1536, height: 864, colonnesMin: 5, photo: '16/9' },
    { nom: '1920x1080', width: 1920, height: 1080, colonnesMin: 6, photo: '4/3' },
];

test('Caisse, dans une catégorie — navigation sur une ligne, produits remontés', async ({ page }) => {
    await loginAsPosOperator(page);
    await page.waitForSelector('[data-testid="pos-category-tile"]', { timeout: 60_000 });
    // Dernière tuile de la grille : la plus à droite dans la bande — le cas où la pastille active sortait de la vue.
    await page.locator('[data-testid="pos-category-tile"]').last().click();
    await page.waitForSelector('[data-testid="pos-nav-produits"]', { timeout: 30_000 });
    await page.waitForSelector('.pos-item-tile', { timeout: 30_000 });

    for (const t of TAILLES) {
        await page.setViewportSize({ width: t.width, height: t.height });
        await page.waitForTimeout(1200);
        const m = await page.evaluate(() => {
            const rect = (e) => { const r = e.getBoundingClientRect(); return { x: r.left, y: r.top, r: r.right, b: r.bottom, w: r.width, h: r.height }; };
            const nav = document.querySelector('[data-testid="pos-nav-produits"]');
            const retour = document.querySelector('[data-testid="pos-browse-back"]');
            const bande = document.querySelector('.pos-v5-category-strip');
            const active = bande ? bande.querySelector('.pos-v5-category.is-active') : null;
            const toutes = bande ? bande.querySelector('.pos-v5-category--toutes') : null;
            const tuiles = [...document.querySelectorAll('.pos-item-tile')];
            const photo = tuiles[0] ? tuiles[0].querySelector('.pos-v5-tile__visual') : null;
            const rn = rect(nav); const rr = rect(retour); const rb = bande ? rect(bande) : null; const ra = active ? rect(active) : null;
            const premiereLigne = tuiles.length ? rect(tuiles[0]).y : null;
            return {
                hauteurNav: Math.round(rn.h),
                retourSurLaLigne: rr.y >= rn.y - 1 && rr.b <= rn.b + 1,
                hauteurRetour: Math.round(rr.h),
                bandeSurLaLigne: !!rb && rb.y >= rn.y - 1 && rb.b <= rn.b + 1,
                activeDansLaVue: !!ra && !!rb && ra.x >= rb.x - 1 && ra.r <= rb.r + 1,
                toutesAffichee: !!toutes && toutes.offsetParent !== null,
                colonnes: tuiles.filter((e) => Math.abs(rect(e).y - premiereLigne) < 2).length,
                nombreTuiles: tuiles.length,
                ecartNavProduits: premiereLigne === null ? null : Math.round(premiereLigne - rn.b),
                rapportPhoto: photo ? Math.round((rect(photo).w / rect(photo).h) * 100) / 100 : null,
                defilementHorizontal: document.documentElement.scrollWidth > window.innerWidth + 1,
            };
        });
        console.log('PRODUITS', t.nom, JSON.stringify(m));
        expect(m.hauteurNav, `${t.nom} : retour + catégories tiennent sur une ligne (≤ 50 px)`).toBeLessThanOrEqual(50);
        expect(m.retourSurLaLigne, `${t.nom} : le bouton retour est sur cette ligne`).toBe(true);
        expect(m.hauteurRetour, `${t.nom} : bouton retour assez haut pour le doigt`).toBeGreaterThanOrEqual(38);
        expect(m.bandeSurLaLigne, `${t.nom} : la bande des catégories est sur cette ligne`).toBe(true);
        expect(m.activeDansLaVue, `${t.nom} : la catégorie ouverte est visible dans la bande`).toBe(true);
        expect(m.toutesAffichee, `${t.nom} : la tuile « Toutes » (doublon du retour) n'est pas affichée`).toBe(false);
        expect(m.ecartNavProduits, `${t.nom} : les produits suivent la navigation sans vide`).toBeLessThanOrEqual(16);
        expect(m.defilementHorizontal, `${t.nom} : pas de défilement horizontal de la page`).toBe(false);
        // Le nombre de colonnes ne se mesure que si la catégorie a assez de produits pour remplir une rangée.
        if (m.nombreTuiles >= t.colonnesMin) {
            expect(m.colonnes, `${t.nom} : au moins ${t.colonnesMin} colonnes`).toBeGreaterThanOrEqual(t.colonnesMin);
        }
        if (m.rapportPhoto !== null) {
            const attendu = t.photo === '16/9' ? 16 / 9 : 4 / 3;
            expect(Math.abs(m.rapportPhoto - attendu), `${t.nom} : photo en ${t.photo} (mesuré ${m.rapportPhoto})`).toBeLessThan(0.06);
        }
    }

    // Le bouton retour ramène à la grille des catégories.
    await page.locator('[data-testid="pos-browse-back"]').click();
    await expect(page.locator('[data-testid="pos-category-grid"]')).toBeVisible({ timeout: 15_000 });
    await expect(page.locator('[data-testid="pos-nav-produits"]')).toHaveCount(0);
});
