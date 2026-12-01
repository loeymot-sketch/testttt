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
import { EMPLACEMENT_RUBAN, ecranAccepteRubanEntete, rubanDeborde } from '../../resources/js/support/rubanCaisse';

const lire = (chemin) => readFileSync(resolve(process.cwd(), chemin), 'utf-8');
const caisse = lire('resources/js/components/admin/pos/PosComponent.vue');
const panneauLivraisons = lire('resources/js/components/admin/pos/PosLivraisonsPanel.vue');
const stylesCaisse = lire('resources/css/pos-v5.css');
const stylesApp = lire('resources/css/app.css');
const barreDuHaut = lire('resources/js/components/layouts/backend/BackendNavbarComponent.vue');
const tuilesProduits = lire('resources/js/components/admin/pos/ItemComponent.vue');

/** Le bloc du ruban dans le gabarit : de l'ouverture de son `Teleport` à sa fermeture. */
const ruban = (() => {
    const debut = caisse.indexOf('<Teleport :to="cibleRuban"');
    const fin = caisse.indexOf('</Teleport>', debut);
    return debut === -1 ? '' : caisse.slice(debut, fin);
})();

/** La règle CSS d'un sélecteur exact (première occurrence), accolades comprises. */
const regle = (source, selecteur) => {
    const debut = source.indexOf(`${selecteur} {`);
    if (debut === -1) return '';
    return source.slice(debut, source.indexOf('}', debut) + 1);
};

describe('Ruban de la caisse — une ligne, rien de retiré', () => {
    it('le bandeau porte le repère du ruban et garde son titre pour les lecteurs d\'écran', () => {
        expect(ruban).toMatch(/class="[^"]*pos-ruban[^"]*"\s+data-testid="pos-ruban"/);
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

describe('Ruban dans la barre du haut — il y monte seulement s\'il tient en entier', () => {
    it('la barre du haut réserve UN emplacement, que la caisse vise par le même identifiant', () => {
        expect(EMPLACEMENT_RUBAN).toBe('caisse-ruban-entete');
        expect(barreDuHaut.match(/<div id="caisse-ruban-entete"/g).length).toBe(1);
        // La cible est l'élément trouvé, jamais un sélecteur ; sans cible, le déplacement reste désactivé (activer un
        // déplacement vers une cible introuvable cassait le rendu de toute la caisse au premier chargement).
        expect(caisse).toContain('<Teleport :to="cibleRuban" :disabled="!rubanDansEntete || !cibleRuban">');
        // Par défaut le ruban est rendu DANS LA PAGE : il ne monte qu'après mesure.
        const etat = PosComponent.data.call({});
        expect(etat.rubanDansEntete).toBe(false);
        expect(etat.cibleRuban).toBeNull();
    });

    it('rubanDeborde : absent, sans largeur ou plus large que sa place ⇒ il redescend', () => {
        expect(rubanDeborde(null)).toBe(true);
        expect(rubanDeborde(undefined)).toBe(true);
        expect(rubanDeborde({ scrollWidth: 900, clientWidth: 0 })).toBe(true);
        expect(rubanDeborde({ scrollWidth: 901, clientWidth: 880 })).toBe(true);
        expect(rubanDeborde({ scrollWidth: 882, clientWidth: 880 })).toBe(true);
        // Tolérance d'un pixel (arrondis du zoom 0,9), et place suffisante.
        expect(rubanDeborde({ scrollWidth: 881, clientWidth: 880 })).toBe(false);
        expect(rubanDeborde({ scrollWidth: 700, clientWidth: 880 })).toBe(false);
    });

    it('ecranAccepteRubanEntete : seulement à partir de 1024 px, jamais d\'exception', () => {
        const fenetre = (large) => ({ matchMedia: (q) => ({ matches: q === '(min-width: 1024px)' && large }) });
        expect(ecranAccepteRubanEntete(fenetre(true))).toBe(true);
        expect(ecranAccepteRubanEntete(fenetre(false))).toBe(false);
        expect(ecranAccepteRubanEntete(null)).toBe(false);
        expect(ecranAccepteRubanEntete({})).toBe(false);
        expect(ecranAccepteRubanEntete({ matchMedia: () => { throw new Error('refusé'); } })).toBe(false);
    });

    const doubleCaisse = (emplacement, large = true) => {
        const corps = { attributs: {}, setAttribute(n, v) { this.attributs[n] = v; }, removeAttribute(n) { delete this.attributs[n]; } };
        const ticks = [];
        const vm = {
            rubanDansEntete: false,
            cibleRuban: null,
            _destroyed: false,
            $nextTick: (fn) => ticks.push(fn),
        };
        for (const nom of ['evaluerRuban', 'verifierRubanEntete', 'poserRuban']) {
            vm[nom] = PosComponent.methods[nom].bind(vm);
        }
        const avant = { document: globalThis.document, window: globalThis.window };
        globalThis.document = { body: corps, getElementById: (id) => (id === EMPLACEMENT_RUBAN ? emplacement : null) };
        globalThis.window = { matchMedia: () => ({ matches: large }) };
        return { vm, corps, vider: () => { while (ticks.length) ticks.shift()(); }, rendre: () => { globalThis.document = avant.document; globalThis.window = avant.window; } };
    };

    it('il tient ⇒ il monte, et la barre lui laisse la place (repère sur <body>)', () => {
        const d = doubleCaisse({ scrollWidth: 800, clientWidth: 900 });
        try {
            d.vm.evaluerRuban();
            d.vider();
            expect(d.vm.rubanDansEntete).toBe(true);
            expect(d.vm.cibleRuban).not.toBeNull();
            expect(d.corps.attributs['data-caisse-ruban']).toBe('entete');
        } finally { d.rendre(); }
    });

    it('il déborde ⇒ il redescend dans la page, et le repère est retiré', () => {
        const d = doubleCaisse({ scrollWidth: 1000, clientWidth: 900 });
        try {
            d.vm.evaluerRuban();
            // Entre les deux temps il est monté (c'est ce qui permet de le mesurer)…
            expect(d.vm.rubanDansEntete).toBe(true);
            d.vider();
            // … et la mesure le fait redescendre.
            expect(d.vm.rubanDansEntete).toBe(false);
            expect(d.corps.attributs['data-caisse-ruban']).toBeUndefined();
        } finally { d.rendre(); }
    });

    it('pas d\'emplacement, ou écran étroit ⇒ il reste dans la page sans rien tenter', () => {
        for (const d of [doubleCaisse(null), doubleCaisse({ scrollWidth: 100, clientWidth: 900 }, false)]) {
            try {
                d.vm.evaluerRuban();
                d.vider();
                expect(d.vm.rubanDansEntete).toBe(false);
                expect(d.vm.cibleRuban).toBeNull();
                expect(d.corps.attributs['data-caisse-ruban']).toBeUndefined();
            } finally { d.rendre(); }
        }
    });

    it('un bouton qui apparaît après coup fait redescendre le ruban (vérification seule, sans nouvel essai)', () => {
        const emplacement = { scrollWidth: 800, clientWidth: 900 };
        const d = doubleCaisse(emplacement);
        try {
            d.vm.evaluerRuban();
            d.vider();
            expect(d.vm.rubanDansEntete).toBe(true);
            emplacement.scrollWidth = 960;
            d.vm.verifierRubanEntete();
            expect(d.vm.rubanDansEntete).toBe(false);
            // Une fois dans la page, la vérification ne le remonte pas : pas de va-et-vient.
            emplacement.scrollWidth = 800;
            d.vm.verifierRubanEntete();
            expect(d.vm.rubanDansEntete).toBe(false);
        } finally { d.rendre(); }
    });

    it('dans la barre, le ruban ne passe jamais à la ligne et la langue lui laisse la place', () => {
        expect(stylesCaisse).toMatch(/\.caisse-ruban-entete \.pos-v5-operator-bar \{[\s\S]*?container-type: normal;[\s\S]*?flex-wrap: nowrap;/);
        expect(stylesApp).toMatch(/\.caisse-ruban-entete \{ display: flex; align-items: center; flex: 1 1 0%; min-width: 0; overflow: hidden \}/);
        expect(stylesApp).toMatch(/body\[data-caisse-ruban="entete"\] \.db-header-langue,\s*body\[data-caisse-ruban="entete"\] \.db-header-lien-caisse \{ display: none \}/);
        expect(barreDuHaut).toContain('db-header-langue');
        expect(barreDuHaut.match(/db-header-lien-caisse w-9/g).length).toBe(2);
    });

    it('la caisse qui se ferme rend la barre du haut aux autres pages', () => {
        const fermeture = caisse.slice(caisse.indexOf('beforeUnmount() {'), caisse.indexOf('beforeUnmount() {') + 900);
        expect(fermeture).toContain("document.body.removeAttribute('data-caisse-ruban')");
        expect(fermeture).toContain('this._rubanObservateur.disconnect()');
    });
});

describe('Dans une catégorie — retour et catégories sur une ligne, produits plus haut', () => {
    const nav = (() => {
        const debut = caisse.indexOf('data-testid="pos-nav-produits"');
        const fin = caisse.indexOf('data-testid="pos-category-grid"', debut);
        return debut === -1 ? '' : caisse.slice(debut, fin);
    })();

    it('le bouton retour et la bande des catégories partagent la même ligne', () => {
        expect(caisse).toContain('<div v-if="!showCategoryGrid" class="pos-v5-nav-produits" data-testid="pos-nav-produits">');
        // Le bouton retour (demande du propriétaire) est toujours là, avec ses repères, AVANT la bande.
        const retour = nav.indexOf('data-testid="pos-browse-back"');
        const bande = nav.indexOf('ref="categoryScrollStrip"');
        expect(retour).toBeGreaterThan(-1);
        expect(bande).toBeGreaterThan(retour);
        expect(nav).toContain('data-testid="pos-browse-back-bar"');
        expect(nav).toContain('@click="allCategory"');
        // Un seul bouton retour dans toute la caisse (il a été déplacé, pas dupliqué).
        expect(caisse.match(/data-testid="pos-browse-back"/g).length).toBe(1);
        expect(regle(stylesCaisse, '.pos-v5-nav-produits')).toContain('display: flex');
    });

    it('la tuile « Toutes », doublon du bouton retour, n\'est plus affichée dans la bande', () => {
        expect(nav).toContain("'pos-v5-category--toutes': index === 0");
        expect(stylesCaisse).toMatch(/\.pos-v5-nav-produits \.pos-v5-category--toutes \{\s*display: none;/);
    });

    it('les catégories sont des pastilles d\'une ligne (photo à gauche du nom), assez hautes pour le doigt', () => {
        const pastille = regle(stylesCaisse, '.pos-v5-category');
        expect(pastille).toContain('flex-direction: row');
        expect(pastille).toContain('min-height: 44px');
        expect(pastille).not.toContain('flex-direction: column');
        const photo = regle(stylesCaisse, '.pos-v5-category__visual');
        expect(photo).toContain('width: 34px');
    });

    it('montrerCategorieActive : centre la pastille ouverte en réglant le défilement de la bande, pas celui de la page', () => {
        const bande = (active) => ({
            clientWidth: 600,
            scrollLeft: 0,
            querySelector: (sel) => (sel === '.pos-v5-category.is-active' ? active : null),
        });
        const appeler = (b) => PosComponent.methods.montrerCategorieActive.call({ $refs: { categoryScrollStrip: b } });

        const loin = bande({ offsetLeft: 1400, offsetWidth: 120 });
        appeler(loin);
        expect(loin.scrollLeft).toBe(1160); // 1400 - (600 - 120) / 2

        const debut = bande({ offsetLeft: 40, offsetWidth: 120 });
        appeler(debut);
        expect(debut.scrollLeft).toBe(0); // jamais négatif

        const sansActive = bande(null);
        sansActive.scrollLeft = 77;
        appeler(sansActive);
        expect(sansActive.scrollLeft).toBe(77);

        // Bande absente (grille des catégories affichée) : aucune exception.
        expect(() => PosComponent.methods.montrerCategorieActive.call({ $refs: {} })).not.toThrow();
        // Et la catégorie qui change déclenche bien le recentrage.
        expect(typeof PosComponent.watch.currentCategoryId).toBe('function');
    });

    it('écran bas : la photo des produits passe en 16/9 ; grand écran : les colonnes suivent la largeur', () => {
        expect(tuilesProduits).toMatch(/@media \(max-height: 900px\) \{\s*\.pos-v5-tile__visual \{\s*aspect-ratio: 16 \/ 9;/);
        expect(tuilesProduits).toMatch(/@media \(min-width: 1280px\) \{\s*\.pos-v5-grid \{\s*grid-template-columns: repeat\(auto-fill, minmax\(230px, 1fr\)\);/);
    });
});

describe('Relecture adverse 2026-12-01 — ce que la première version laissait passer', () => {
    it('la pastille « Articles N » a une largeur fixe : le ruban ne change pas de taille avec le panier', () => {
        expect(ruban).toContain(":class=\"['pos-ruban__articles', { 'is-bumping': cartBumping }]\"");
        const pastille = regle(stylesCaisse, '.pos-ruban .pos-ruban__articles');
        expect(pastille).toContain('min-width: 84px');
        expect(pastille).toContain('font-variant-numeric: tabular-nums');
        // Dans la barre du haut : 🛒 + nombre, le mot reste lu (masqué par découpe, jamais retiré).
        expect(ruban).toMatch(/<PosV5StatChip\s+icon="🛒"/);
        expect(stylesCaisse).toMatch(/\.caisse-ruban-entete \.pos-ruban \.pos-ruban__articles \.pos-v5-stat__label \{[\s\S]*?clip: rect\(0, 0, 0, 0\)/);
    });

    it('dans la barre, les boutons laissent de la marge et « Bonjour » s\'efface (le nom reste)', () => {
        const bouton = regle(stylesCaisse, '.caisse-ruban-entete .pos-ruban .pos-op-cluster__row .pos-v5-btn');
        expect(bouton).toContain('padding: 2px 4px');
        expect(bouton).toContain('min-height: 45px');
        expect(barreDuHaut).toContain('<span class="db-header-bonjour">');
        expect(stylesApp).toContain('body[data-caisse-ruban="entete"] .db-header-bonjour { display: none }');
        // Le nom de la personne connectée n'est jamais masqué.
        expect(stylesApp).not.toMatch(/data-caisse-ruban="entete"\][^{]*\.db-header[^{]* b \{/);
    });

    it('« Suivi » (nom court) garde son nom complet pour les lecteurs d\'écran', () => {
        const bloc = ruban.slice(ruban.indexOf('data-testid="pos-tracker-open"') - 400, ruban.indexOf('data-testid="pos-tracker-open"') + 300);
        expect(bloc).toContain(":aria-label=\"$t('pos.tracker.button_label')\"");
    });

    it('la bande des catégories montre qu\'elle défile, et la catégorie ouverte reste en vue au redimensionnement', () => {
        const bande = regle(stylesCaisse, '.pos-v5-category-strip');
        expect(bande).toContain('scrollbar-width: thin');
        expect(bande).not.toContain('scrollbar-width: none');
        const redim = caisse.slice(caisse.indexOf('this._rubanSurRedimension = () => {'), caisse.indexOf('this._rubanSurRedimension = () => {') + 400);
        expect(redim).toContain('this.montrerCategorieActive()');
    });
});
