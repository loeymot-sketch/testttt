/**
 * [GOAL REMARQUES 2026-10-03 · R-005] « 2 cm de blanc en bas de la caisse ».
 *
 * MESURE d'abord, correctif ensuite : combien de pixels séparent le bas du panneau ticket de la caisse
 * du bas de la fenêtre, à trois tailles d'écran réelles ? Quel élément porte un zoom ?
 *
 * Avant correctif : 72 px (1,9 cm) à 1280×720, 77 px à 1366×768, 108 px à 1920×1080, soit 10 % de la
 * hauteur. Cause : `zoom: 0.9` sur la page + hauteurs en `100vh`/`100dvh` (non zoomées) → 10 % d'écran
 * perdu. Après : 11 px aux trois tailles (la marge basse voulue, égale à la marge droite).
 *
 * TROUVAILLE DE LA MÊME MESURE : de 1440 à 1920 px de large, la colonne du titre de l'en-tête tombait à
 * 0 px et « Commande rapide » chevauchait les boutons. Depuis le 2026-11-24 le bandeau est un ruban d'une
 * ligne sans titre affiché : le premier test mesure désormais ce ruban (une ligne, rien de caché).
 *
 * Sentinelle : rejouer avec `R005_PHASE=avant` sur un arbre d'avant-correctif pour re-prouver qu'elle mord.
 */
const { test, expect } = require('@playwright/test');
const path = require('path');
const fs = require('fs');
const { loginAsPosOperator } = require('./helpers/login');

const OUT = path.resolve(__dirname, '../captures/goal-remarques-2026-10-03');
fs.mkdirSync(OUT, { recursive: true });
// Les assertions sont TOUJOURS actives (le défaut est corrigé). `R005_PHASE=avant` ne sert qu'à rejouer la
// mesure sur un arbre d'avant-correctif pour re-prouver que ce test mord : il écrit alors des captures
// « avant » et n'asserte pas.
const PHASE = process.env.R005_PHASE || 'apres';

const TAILLES = [
    { nom: '1280x720', width: 1280, height: 720 },
    { nom: '1366x768', width: 1366, height: 768 },
    { nom: '1920x1080', width: 1920, height: 1080 },
];

// Largeurs réelles d'écran de caisse auxquelles le ruban est mesuré.
const LARGEURS_ENTETE = [
    { nom: '1280x800', width: 1280, height: 800 },
    { nom: '1440x900', width: 1440, height: 900 },
    { nom: '1536x864', width: 1536, height: 864 },
    { nom: '1680x1050', width: 1680, height: 1050 },
    { nom: '1920x1080', width: 1920, height: 1080 },
];

// [CAISSE COMPACTE 2026-11-24 · propriétaire « deux lignes pour rien : agrandir au maximum l'espace »]
// Le bandeau « Caisse Le Cayenne / Commande rapide » (couronne, titre, deux rangées de boutons : 252 px de haut à
// 1280×720, 126 px à 1920×1080) est devenu un RUBAN d'une ligne. L'ancienne mesure (« le titre ne chevauche pas
// les boutons ») n'a plus d'objet : le titre n'est plus affiché. La mesure qui la remplace : à chaque largeur
// réelle, tous les boutons du ruban sont sur UNE ligne, entièrement dans la fenêtre, et aucun n'en recouvre un autre.
test('Ruban de la caisse — tous les boutons sur une ligne, visibles, sans chevauchement', async ({ page }) => {
    await loginAsPosOperator(page);
    const rapport = [];
    for (const t of LARGEURS_ENTETE) {
        await page.setViewportSize({ width: t.width, height: t.height });
        await page.waitForTimeout(1200);
        const m = await page.evaluate(() => {
            const ruban = document.querySelector('[data-testid="pos-ruban"]');
            const boutons = [...ruban.querySelectorAll('.pos-op-cluster__row .pos-v5-btn')].map((e) => {
                const r = e.getBoundingClientRect();
                return { nom: (e.getAttribute('data-testid') || e.textContent.trim()).slice(0, 40), x: Math.round(r.left), y: Math.round(r.top), r: Math.round(r.right), b: Math.round(r.bottom), w: Math.round(r.width), h: Math.round(r.height) };
            });
            const lignes = [...new Set(boutons.map((b) => b.y))].length;
            const horsFenetre = boutons.filter((b) => b.x < 0 || b.r > window.innerWidth || b.y < 0 || b.b > window.innerHeight).map((b) => b.nom);
            const chevauchements = [];
            for (let i = 0; i < boutons.length; i++) {
                for (let j = i + 1; j < boutons.length; j++) {
                    const a = boutons[i]; const c = boutons[j];
                    if (a.x < c.r && a.r > c.x && a.y < c.b && a.b > c.y) chevauchements.push(`${a.nom} / ${c.nom}`);
                }
            }
            const titre = document.querySelector('.pos-ruban__titre');
            const rt = titre ? titre.getBoundingClientRect() : null;
            return {
                hauteurRuban: Math.round(ruban.getBoundingClientRect().height),
                nombreBoutons: boutons.length,
                lignes,
                horsFenetre,
                chevauchements,
                plusPetitBouton: boutons.reduce((min, b) => Math.min(min, b.h), Infinity),
                titrePresent: !!titre && /Commande rapide/.test(titre.textContent),
                titreSurface: rt ? Math.round(rt.width * rt.height) : null,
            };
        });
        rapport.push({ taille: t.nom, ...m });
        await page.screenshot({ path: path.join(OUT, `entete-${PHASE}-${t.nom}.png`) });
        console.log('RUBAN', PHASE, t.nom, 'hauteur', m.hauteurRuban, 'boutons', m.nombreBoutons, 'lignes', m.lignes, 'hors fenêtre', m.horsFenetre.length, 'chevauchements', m.chevauchements.length);
    }
    fs.writeFileSync(path.join(OUT, `entete-mesures-${PHASE}.json`), JSON.stringify(rapport, null, 2));
    if (PHASE === 'apres') {
        for (const m of rapport) {
            expect(m.nombreBoutons, `${m.taille} : aucun bouton retiré du ruban`).toBeGreaterThanOrEqual(10);
            expect(m.lignes, `${m.taille} : les boutons tiennent sur une seule ligne`).toBe(1);
            expect(m.horsFenetre, `${m.taille} : aucun bouton hors de la fenêtre`).toEqual([]);
            expect(m.chevauchements, `${m.taille} : aucun bouton n'en recouvre un autre`).toEqual([]);
            expect(m.hauteurRuban, `${m.taille} : le ruban ne dépasse pas une ligne (64 px)`).toBeLessThanOrEqual(64);
            // Cible tactile : au moins 40 px de haut à l'écran (zoom caisse 0,9 compris).
            expect(m.plusPetitBouton, `${m.taille} : boutons assez hauts pour le doigt`).toBeGreaterThanOrEqual(40);
            expect(m.titrePresent, `${m.taille} : le titre reste dans la page pour les lecteurs d'écran`).toBe(true);
            expect(m.titreSurface, `${m.taille} : le titre n'occupe plus de place à l'écran`).toBeLessThanOrEqual(4);
        }
    }
});

test('R-005 — bande blanche en bas du panneau ticket de la caisse', async ({ page }) => {
    await loginAsPosOperator(page);
    const rapport = [];
    for (const t of TAILLES) {
        await page.setViewportSize({ width: t.width, height: t.height });
        await page.waitForTimeout(1500);
        const m = await page.evaluate(() => {
            const H = window.innerHeight;
            const cart = document.getElementById('pos-cart');
            const r = cart.getBoundingClientRect();
            // Tout ancêtre (ou l'élément lui-même) qui porte un zoom différent de 1.
            const zooms = [];
            for (let e = cart; e; e = e.parentElement) {
                const z = getComputedStyle(e).zoom;
                if (z && z !== '1' && z !== 'normal') {
                    zooms.push({ tag: e.tagName.toLowerCase(), id: e.id || null, classe: String(e.className).slice(0, 70), zoom: z });
                }
            }
            return {
                hauteurFenetre: H,
                hautPanneau: Math.round(r.top),
                basPanneau: Math.round(r.bottom),
                hauteurPanneau: Math.round(r.height),
                zooms,
                defilementVertical: document.documentElement.scrollHeight > H + 1,
            };
        });
        m.bandeBlanchePx = m.hauteurFenetre - m.basPanneau;
        m.bandeBlancheCm = Math.round((m.bandeBlanchePx / 96) * 2.54 * 10) / 10;
        rapport.push({ taille: t.nom, ...m });
        await page.screenshot({ path: path.join(OUT, `r005-${PHASE}-${t.nom}.png`) });
        console.log('R005', PHASE, t.nom, 'fenetre', m.hauteurFenetre, 'bas panneau', m.basPanneau, 'bande', m.bandeBlanchePx + 'px', m.bandeBlancheCm + 'cm', 'zooms', JSON.stringify(m.zooms), 'defil', m.defilementVertical);
    }
    fs.writeFileSync(path.join(OUT, `r005-mesures-${PHASE}.json`), JSON.stringify(rapport, null, 2));

    if (PHASE === 'apres') {
        for (const m of rapport) {
            // Le panneau descend presque jusqu'au bas de la fenêtre : il garde 12 px CSS de marge basse (=
            // la marge droite `md:right-3`), soit ~11 px à l'écran. Avant correctif : 72 / 77 / 108 px.
            expect(m.bandeBlanchePx, `${m.taille} : le panneau ticket doit atteindre le bas de la fenêtre`).toBeLessThanOrEqual(14);
            expect(m.defilementVertical, `${m.taille} : pas de défilement de page créé par le correctif`).toBe(false);
        }
    }
});
