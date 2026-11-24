/**
 * [CAISSE COMPACTE 2026-11-24 · propriétaire] « Tout ce qui est en haut ne doit pas prendre beaucoup d'espace —
 * deux lignes pour rien. Agrandir au maximum l'espace. »
 *
 * Mesuré avant (zoom caisse 0,9 compris), haut de la grille des produits : 987 px à 1280×720, 943 px à 1366×768,
 * 882 px à 1536×864, 709 px à 1920×1080 — soit HORS de l'écran sur trois tailles sur quatre. Après, sans commande
 * en attente : 220 px (1280 à 1536) et 186 px (1920).
 *
 * Ce banc garde les trois décisions qui font ce gain, et ce qu'elles ne doivent PAS coûter :
 *   1. le bandeau « Commande rapide » est un ruban d'une ligne — aucun bouton retiré ni caché ;
 *   2. une file vide est une pastille d'une ligne — elle reste affichée, et un relevé périmé se voit ;
 *   3. la recherche finit la ligne des pastilles, avec un vrai cadre.
 * La mesure à l'écran (une ligne, rien hors fenêtre, aucun chevauchement de 1280 à 1920 px) vit dans
 * `tests/e2e/_goal-remarques-r005-bande-blanche-et-entete.spec.js`.
 */
import { describe, it, expect } from 'vitest';
import { readFileSync } from 'fs';
import { resolve } from 'path';
import PosComponent from '../../resources/js/components/admin/pos/PosComponent.vue';
import PosLivraisonsPanel from '../../resources/js/components/admin/pos/PosLivraisonsPanel.vue';

const lire = (chemin) => readFileSync(resolve(process.cwd(), chemin), 'utf-8');
const caisse = lire('resources/js/components/admin/pos/PosComponent.vue');
const panneauLivraisons = lire('resources/js/components/admin/pos/PosLivraisonsPanel.vue');
const stylesCaisse = lire('resources/css/pos-v5.css');
const stylesApp = lire('resources/css/app.css');

/** Le bloc du ruban dans le gabarit : de son ouverture à la fermeture de l'en-tête. */
const ruban = (() => {
    const debut = caisse.indexOf('data-testid="pos-ruban"');
    const fin = caisse.indexOf('</header>', debut);
    return caisse.slice(debut, fin);
})();

/** La règle CSS d'un sélecteur exact (première occurrence), accolades comprises. */
const regle = (source, selecteur) => {
    const debut = source.indexOf(`${selecteur} {`);
    if (debut === -1) return '';
    return source.slice(debut, source.indexOf('}', debut) + 1);
};

describe('Ruban de la caisse — une ligne, rien de retiré', () => {
    it('le bandeau porte le repère du ruban et garde son titre pour les lecteurs d\'écran', () => {
        expect(caisse).toMatch(/<header class="[^"]*pos-ruban[^"]*"[^>]*data-testid="pos-ruban"/);
        expect(ruban).toMatch(/<h1 class="[^"]*pos-ruban__titre[^"]*">[^<]*Commande rapide<\/h1>/);
        // Le titre est masqué par découpe (toujours lu), jamais par `display: none`.
        const titre = regle(stylesCaisse, '.pos-ruban__titre');
        expect(titre).toContain('clip: rect(0, 0, 0, 0)');
        expect(titre).not.toContain('display: none');
    });

    it('la couronne, le sur-titre et la pastille « Filiale » ne sont plus dans le bandeau', () => {
        expect(ruban).not.toContain('pos-v5-operator-bar__crown');
        expect(ruban).not.toContain('pos-v5-operator-bar__eyebrow');
        expect(ruban).not.toContain("$t('label.branch')");
    });

    it('chaque bouton du ruban a un nom affiché en permanence (plus de « hidden lg:inline »)', () => {
        expect(ruban).not.toContain('hidden lg:inline');
        const boutons = ruban.match(/<PosV5Button[\s\S]*?<\/PosV5Button>/g) || [];
        expect(boutons.length).toBeGreaterThanOrEqual(14);
        for (const bouton of boutons) {
            expect(bouton, bouton.slice(0, 160)).toContain('class="pos-ruban__lib');
        }
    });

    it('les boutons et leurs repères sont tous là', () => {
        const reperes = [
            'kiosk-cash-open', 'pos-encaissement-open', 'pos-voice-assistant-open', 'pos-tracker-open',
            'pos-kitchen-open', 'pos-low-stock-open', 'pos-archives-open', 'pos-facture-pro-open',
            'pos-no-sale', 'pos-customer-display-connect', 'pos-cash-session-open',
            'pos-availability-panel-open', 'pos-loyalty-identify-cta-open',
        ];
        for (const repere of reperes) {
            expect(ruban, repere).toContain(`data-testid="${repere}"`);
        }
        // L'état du poste (articles du ticket, files hors ligne) reste visible au bout du ruban.
        expect(ruban).toContain('data-testid="pos-cart-stat-chip"');
        expect(ruban).toContain('data-testid="pos-queue-depth-badge"');
        expect(ruban).toContain('data-testid="pos-quarantine-depth-badge"');
    });

    it('un nom court n\'existe jamais sans son nom complet (affiché dès que le ruban a la place)', () => {
        const courts = (ruban.match(/pos-ruban__lib--court/g) || []).length;
        const longs = (ruban.match(/pos-ruban__lib--long/g) || []).length;
        expect(courts).toBeGreaterThan(0);
        expect(longs).toBe(courts);
        expect(stylesCaisse).toMatch(/@container ruban \(min-width: \d+px\) \{[\s\S]*?\.pos-ruban__lib--long \{\s*display: inline;/);
    });

    it('le bandeau est une rangée souple d\'une ligne, plus une grille titre + actions', () => {
        const barre = regle(stylesCaisse, '.pos-v5-operator-bar');
        expect(barre).toContain('display: flex');
        expect(barre).toContain('min-height: 0');
        expect(barre).not.toContain('grid-template-columns');
        // Filet : si la largeur manque, on passe à la ligne — un bouton ne disparaît jamais.
        expect(barre).toContain('flex-wrap: wrap');
        expect(regle(stylesCaisse, '.pos-ruban .pos-op-cluster__row .pos-v5-btn')).toContain('display: inline-grid');
    });

    it('les intertitres « Commandes » / « Caisse » ne coûtent plus une ligne', () => {
        expect(caisse).toMatch(/\.pos-op-cluster__label \{\s*display: none;/);
        // Le nom du groupe reste porté pour les lecteurs d'écran.
        expect(ruban).toMatch(/role="group"\s*:aria-label="\$t\('label\.orders'\)"/);
        expect(ruban).toMatch(/role="group"\s*:aria-label="\$t\('label\.caisse'\)"/);
    });

    it('la caisse démarre sous la barre du logo, sans les 25 px de vide', () => {
        expect(stylesApp).toMatch(/@media \(min-width: 1024px\) \{\s*body\[data-caisse-zoom\] \.db-main \{ padding-top: 64px \}/);
    });
});

describe('Files vides — une pastille d\'une ligne, jamais muette en cas de panne', () => {
    it('une file vide devient une pastille rangée en tête, pas un cadre', () => {
        const vide = regle(caisse, '.pos-shortcuts__panel--empty');
        expect(vide).toContain('order: -1');
        expect(vide).toContain('display: inline-flex');
        expect(vide).toContain('border-radius: 999px');
    });

    it('la phrase « Aucune commande… » reste dans la page (lecteurs d\'écran), masquée par découpe', () => {
        expect(caisse).toContain('data-testid="pos-shortcuts-ready-empty"');
        expect(caisse).toMatch(/\.pos-shortcuts__panel--empty \.pos-shortcuts__empty,[\s\S]{0,140}\{[\s\S]{0,200}clip: rect\(0, 0, 0, 0\)/);
    });

    it('les quatre files signalent un relevé périmé', () => {
        for (const horodatage of ['lastReadyRefresh', 'lastCashRefresh', 'lastWebRefresh', 'lastPaidWebRefresh']) {
            expect(caisse, horodatage).toContain(`'pos-shortcuts__refresh--perime': fraicheurPerimee(${horodatage})`);
        }
        // Périmé = visible : la règle de masquage épargne explicitement le relevé périmé.
        expect(caisse).toContain('.pos-shortcuts__refresh:not(.pos-shortcuts__refresh--perime)');
    });

    it('fraicheurPerimee : calme sous deux minutes, alerte au-delà, rien avant le premier relevé', () => {
        const appeler = (ts) => PosComponent.methods.fraicheurPerimee.call({ _lastRefreshTick: 0 }, ts);
        const maintenant = Date.now();
        expect(appeler(null)).toBe(false);
        expect(appeler(0)).toBe(false);
        expect(appeler(maintenant)).toBe(false);
        // Le sondage le plus lent tourne toutes les 60 s : une minute et demie sans relevé n'est pas une panne.
        expect(appeler(maintenant - 90_000)).toBe(false);
        expect(appeler(maintenant - 121_000)).toBe(true);
        expect(appeler(maintenant - 3_600_000)).toBe(true);
    });

    it('borne et téléphone restent deux files distinctes, chacune avec un nom court pour sa pastille', () => {
        const groupes = PosComponent.computed.groupesAEncaisser.call({ kioskCashOrders: [] });
        expect(groupes.map((g) => g.testid)).toEqual(['pos-shortcuts-cash', 'pos-shortcuts-phone']);
        for (const g of groupes) {
            expect(g.court).toBeTruthy();
            expect(g.titre.startsWith(g.court), `${g.titre} / ${g.court}`).toBe(true);
        }
    });

    it('le panneau Livraisons vide tient sur une ligne et garde ses deux réglages', () => {
        const vide = regle(panneauLivraisons, '.lv--vide');
        expect(vide).toContain('order: -1');
        expect(vide).toContain('display: inline-flex');
        expect(panneauLivraisons).toContain('data-testid="pos-delivery-toggle"');
        expect(panneauLivraisons).toContain('data-testid="pos-delivery-board-open"');
        expect(panneauLivraisons).toContain('data-testid="pos-livraisons-empty"');
    });

    it('panneau Livraisons : la fraîcheur ne parle que périmée (plus de deux minutes)', () => {
        const perimee = (age) => PosLivraisonsPanel.computed.fraicheurPerimee.call({ dernierChargement: age === null ? null : 1_000_000, maintenant: 1_000_000 + (age || 0) });
        expect(perimee(null)).toBe(false);
        expect(perimee(0)).toBe(false);
        expect(perimee(90_000)).toBe(false);
        expect(perimee(120_000)).toBe(true);
    });
});

describe('Recherche — au bout de la ligne des pastilles, avec un vrai cadre', () => {
    it('le champ de recherche est rendu DANS la ligne des files, avant le saut de ligne', () => {
        const debut = caisse.indexOf('data-testid="pos-shortcuts"');
        const saut = caisse.indexOf('class="pos-shortcuts__saut"');
        const recherche = caisse.indexOf('<PosV5SearchInput');
        expect(debut).toBeGreaterThan(-1);
        expect(recherche).toBeGreaterThan(debut);
        expect(recherche).toBeLessThan(saut);
        // Un seul champ de recherche dans la caisse.
        expect(caisse.match(/<PosV5SearchInput/g).length).toBe(1);
    });

    it('la « neutralisation » qui réduisait le champ à 15 px sans cadre a disparu', () => {
        expect(caisse).not.toMatch(/\.pos-v4-search input,\s*\.pos-v4-search button\[type="submit"\] \{ all: unset; \}/);
        const champ = regle(caisse, '.pos-shortcuts .pos-v4-search');
        expect(champ).toContain('height: 32px');
        expect(champ).toContain('order: -1');
    });
});
