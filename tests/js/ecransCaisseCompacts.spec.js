/**
 * [ÉCRANS CAISSE COMPACTS 2026-11-24 · propriétaire « récupérer un maximum de place sur chaque écran »]
 *
 * Trois écrans du personnel perdaient plus de la moitié de la hauteur avant leur premier contenu utile.
 * Mesuré au navigateur à 1366×768, avant → après :
 *   · Encaissement : premier ticket à y=495 → 215 ; la croix d'annulation sortait de 9 px de la carte ;
 *   · Suivi des commandes : barre de 267 px → 132 (104 hors alerte système), voies à y=435 → 218,
 *     page qui défilait de 104 px en permanence → 0 ;
 *   · Historique : première ligne à y=440 → 208, 5 lignes entières visibles → 10 ;
 *   · navigation caisse partagée : 3 rangées (117 px) → 1 (42 px).
 *
 * Ce banc verrouille la STRUCTURE qui produit ces mesures (un banc sans navigateur ne mesure pas des
 * pixels : il vérifie ce qui les cause) et, surtout, que rien n'a été retiré au passage — chaque accès,
 * chaque bouton, chaque compteur et chaque repère de test est toujours là.
 *
 * PREUVE QU'IL MORD : `ECRANS_COMPACTS_RACINE=<copie des fichiers d'avant> npx vitest run <ce fichier>`
 * relit les MÊMES assertions sur l'arbre d'avant le correctif (fichiers sortis par `git show HEAD:…`).
 * Sans la variable, le banc lit le dépôt.
 */
import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { parse } from '@vue/compiler-dom';
import fs from 'node:fs';
import path from 'node:path';

const racine = process.env.ECRANS_COMPACTS_RACINE
    ? path.resolve(process.env.ECRANS_COMPACTS_RACINE)
    : path.resolve(__dirname, '../..');

const CHEMINS = {
    nav: 'resources/js/components/admin/pos/CaisseSecondaryNav.vue',
    encaissement: 'resources/js/components/admin/encaissement/EncaissementComponent.vue',
    suivi: 'resources/js/components/admin/pos/PosOrdersTrackerComponent.vue',
    historique: 'resources/js/components/admin/orderHistory/HistoriqueComponent.vue',
    historiqueListe: 'resources/js/components/admin/orderHistory/HistoriqueListComponent.vue',
};
const lire = (cle) => fs.readFileSync(path.join(racine, CHEMINS[cle]), 'utf8');

/* ───────────────────────────── outils : gabarit ───────────────────────────── */

const gabaritDe = (source) => source.slice(source.indexOf('<template>') + '<template>'.length, source.lastIndexOf('</template>'));

/** Arbre du gabarit, chaque élément connaissant son parent. */
const arbreDe = (source) => {
    const racineAst = parse(gabaritDe(source), { comments: false });
    const elements = [];
    const marcher = (noeud, parent) => {
        if (noeud.type === 1) { // ELEMENT
            noeud.parentElement = parent;
            elements.push(noeud);
        }
        (noeud.children || []).forEach((enfant) => marcher(enfant, noeud.type === 1 ? noeud : parent));
    };
    marcher(racineAst, null);
    return elements;
};
const attribut = (el, nom) => {
    const p = el.props.find((x) => x.type === 6 && x.name === nom);
    return p && p.value ? p.value.content : null;
};
/** Expression d'une directive : `v-if`, ou `:to` / `:data-testid` (liaison). */
const directive = (el, nom, argument = null) => {
    const p = el.props.find((x) => x.type === 7 && x.name === nom && (argument === null || (x.arg && x.arg.content === argument)));
    return p && p.exp ? p.exp.content : null;
};
const aClasse = (el, classe) => (attribut(el, 'class') || '').split(/\s+/).includes(classe);
const parTestId = (elements, id) => elements.filter((el) => attribut(el, 'data-testid') === id);
const parClasse = (elements, classe) => elements.filter((el) => aClasse(el, classe));
const ancetres = (el) => {
    const liste = [];
    for (let p = el.parentElement; p; p = p.parentElement) liste.push(p);
    return liste;
};
const estDans = (el, predicat) => ancetres(el).some(predicat);

/* ───────────────────────────── outils : styles ───────────────────────────── */

const stylesDe = (source) => source.slice(source.indexOf('<style')).replace(/\/\*[\s\S]*?\*\//g, '');
const echapper = (texte) => texte.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
/** Déclarations de TOUTES les règles portant exactement ce sélecteur, concaténées. */
const regle = (css, selecteur) => {
    const motif = new RegExp(`(?:^|[}\\s,])${echapper(selecteur)}\\s*\\{([^}]*)\\}`, 'g');
    let corps = '';
    let m;
    while ((m = motif.exec(css)) !== null) corps += m[1];
    return corps;
};
/** Contenu d'un bloc `@media …{ … }` (accolades équilibrées). */
const blocMedia = (css, entete) => {
    const debut = css.indexOf(entete);
    if (debut < 0) return '';
    let i = css.indexOf('{', debut);
    const depart = i + 1;
    let profondeur = 1;
    while (profondeur > 0 && ++i < css.length) {
        if (css[i] === '{') profondeur += 1;
        else if (css[i] === '}') profondeur -= 1;
    }
    return css.slice(depart, i);
};
const sansEspaces = (texte) => texte.replace(/\s+/g, ' ');

/* ══════════════════════ A. Navigation caisse partagée ══════════════════════ */

describe('navigation caisse : une seule ligne, rien de retiré', () => {
    const ACCES = [
        'csn-encaissement', 'csn-suivi', 'csn-livraisons', 'csn-livreur', 'csn-historique',
        'csn-facture-pro', 'csn-oss', 'csn-roue', 'csn-avis', 'csn-hygiene',
    ];
    /**
     * Dépôt : le vrai fichier, compilé par Vite comme en production.
     * Arbre d'avant (`ECRANS_COMPACTS_RACINE`) : Vite refuse de servir un fichier hors du dépôt, et un banc
     * qui échoue au CHARGEMENT ne prouve rien sur ses assertions. Le composant est alors reconstruit depuis
     * sa source (options + gabarit, sans import : ce composant n'en a aucun), pour que ce soient bien les
     * assertions qui tombent.
     */
    const charger = async () => {
        if (!process.env.ECRANS_COMPACTS_RACINE) {
            return (await import('../../resources/js/components/admin/pos/CaisseSecondaryNav.vue')).default;
        }
        const source = lire('nav');
        const script = source.slice(source.indexOf('<script>') + '<script>'.length, source.indexOf('</script>'));
        // eslint-disable-next-line no-new-func
        const options = new Function(script.replace('export default', 'return'))();
        return { ...options, template: gabaritDe(source) };
    };
    const monter = async (current = 'encaissement') => {
        const composant = await charger();
        return mount(composant, {
            props: { current },
            attachTo: document.body,
            global: {
                stubs: { 'router-link': { props: ['to'], template: '<a :data-to="to && to.name"><slot /></a>' } },
                mocks: { $t: (k) => k },
            },
        });
    };
    /** Donne à la ligne une largeur de contenu et une largeur visible (happy-dom ne met rien en page). */
    const imposerLargeurs = (groupe, contenu, visible) => {
        Object.defineProperty(groupe, 'scrollWidth', { configurable: true, value: contenu });
        Object.defineProperty(groupe, 'clientWidth', { configurable: true, value: visible });
    };

    it('ni la barre ni le groupe ne passent à la ligne ; le groupe défile sur le côté', () => {
        const css = stylesDe(lire('nav'));
        expect(regle(css, '.caisse-secondary-nav')).toMatch(/flex-wrap:\s*nowrap/);
        expect(regle(css, '.csn-group')).toMatch(/flex-wrap:\s*nowrap/);
        expect(regle(css, '.csn-group')).toMatch(/overflow-x:\s*auto/);
        // Le repli d'avant (trois rangées à 1366 px) ne doit revenir sous aucune forme.
        expect(css).not.toMatch(/flex-wrap:\s*wrap/);
        // Un accès ne se comprime jamais : c'est la ligne qui défile.
        expect(regle(css, '.csn-link')).toMatch(/flex:\s*0 0 auto/);
        expect(regle(css, '.csn-link')).toMatch(/white-space:\s*nowrap/);
    });

    it('les dix accès sont toujours là, dans la ligne qui défile ; « Retour caisse » est HORS de cette ligne', async () => {
        const w = await monter();
        const groupe = w.find('[data-testid="csn-group"]');
        expect(groupe.exists()).toBe(true);
        ACCES.forEach((id) => expect(groupe.find(`[data-testid="${id}"]`).exists(), id).toBe(true));
        expect(groupe.findAll('.csn-link')).toHaveLength(ACCES.length);

        const retour = w.find('[data-testid="csn-back-caisse"]');
        expect(retour.exists()).toBe(true);
        expect(retour.attributes('data-to')).toBe('admin.pos');
        // Épinglé : s'il était dans la ligne, il partirait hors champ avec elle.
        expect(groupe.find('[data-testid="csn-back-caisse"]').exists()).toBe(false);
        expect(w.find('[data-testid="caisse-secondary-nav"]').element.contains(retour.element)).toBe(true);
        w.unmount();
    });

    it('sans débordement : aucune flèche, aucun fondu', async () => {
        const w = await monter();
        imposerLargeurs(w.find('[data-testid="csn-group"]').element, 900, 900);
        w.vm.mesurerDebordement();
        await w.vm.$nextTick();
        expect(w.find('[data-testid="csn-fleche-fin"]').exists()).toBe(false);
        expect(w.find('[data-testid="csn-fleche-debut"]').exists()).toBe(false);
        expect(w.find('[data-testid="caisse-secondary-nav"]').classes()).not.toContain('csn-deborde-fin');
        w.unmount();
    });

    it('avec débordement : la flèche « suivants » apparaît, avance la ligne, puis cède la place à « précédents »', async () => {
        const w = await monter();
        const groupe = w.find('[data-testid="csn-group"]').element;
        imposerLargeurs(groupe, 1334, 927);
        groupe.scrollBy = undefined; // défilement direct : le banc lit `scrollLeft` sans animation
        w.vm.mesurerDebordement();
        await w.vm.$nextTick();

        expect(w.find('[data-testid="caisse-secondary-nav"]').classes()).toContain('csn-deborde-fin');
        expect(w.find('[data-testid="csn-fleche-debut"]').exists()).toBe(false);
        const suivants = w.find('[data-testid="csn-fleche-fin"]');
        expect(suivants.exists()).toBe(true);
        expect(suivants.attributes('aria-label')).toBe('Voir les accès suivants');

        await suivants.trigger('click');
        expect(groupe.scrollLeft).toBeGreaterThan(0);

        groupe.scrollLeft = 1334 - 927; // bout de la ligne
        w.vm.mesurerDebordement();
        await w.vm.$nextTick();
        expect(w.find('[data-testid="csn-fleche-fin"]').exists()).toBe(false);
        expect(w.find('[data-testid="csn-fleche-debut"]').exists()).toBe(true);
        w.unmount();
    });

    it('la molette fait défiler la ligne seulement si elle déborde — sinon la page garde son défilement', async () => {
        const w = await monter();
        const groupe = w.find('[data-testid="csn-group"]').element;

        imposerLargeurs(groupe, 900, 900);
        const libre = { deltaX: 0, deltaY: 120, preventDefault: vi.fn() };
        w.vm.defilerALaMolette(libre);
        expect(libre.preventDefault).not.toHaveBeenCalled();

        imposerLargeurs(groupe, 1334, 927);
        groupe.scrollLeft = 0;
        const prise = { deltaX: 0, deltaY: 120, preventDefault: vi.fn() };
        w.vm.defilerALaMolette(prise);
        expect(prise.preventDefault).toHaveBeenCalledTimes(1);
        expect(groupe.scrollLeft).toBe(120);

        // Déjà au début, molette vers le haut : rien à faire défiler ici, on rend la main à la page.
        groupe.scrollLeft = 0;
        const rendue = { deltaX: 0, deltaY: -120, preventDefault: vi.fn() };
        w.vm.defilerALaMolette(rendue);
        expect(rendue.preventDefault).not.toHaveBeenCalled();
        w.unmount();
    });
});

/* ═══════════════════════════ B. Encaissement ═══════════════════════════ */

describe('encaissement : en-tête sur une ligne, cartes à leur hauteur, croix dans la carte', () => {
    const source = lire('encaissement');
    const elements = arbreDe(source);
    const css = stylesDe(source);

    it('le fil d\u2019Ariane n\u2019est plus rendu sur cette page', () => {
        expect(elements.filter((el) => el.tag === 'BreadcrumbComponent')).toHaveLength(0);
        expect(source).not.toMatch(/import\s+BreadcrumbComponent/);
    });

    it('titre, compteur, trois onglets, purges et « Actualiser » partagent UNE barre', () => {
        const barres = parTestId(elements, 'enc-barre');
        expect(barres).toHaveLength(1);
        const dansLaBarre = (el) => estDans(el, (a) => a === barres[0]);

        const titre = elements.find((el) => el.tag === 'h3' && aClasse(el, 'db-card-title'));
        expect(titre && dansLaBarre(titre)).toBe(true);
        expect(dansLaBarre(parClasse(elements, 'enc-count-chip')[0])).toBe(true);
        ['enc-scope-today', 'enc-scope-previous', 'enc-scope-missed', 'enc-purge-all', 'enc-purge-phone', 'enc-previous-count'].forEach((id) => {
            const el = parTestId(elements, id)[0];
            expect(el, id).toBeTruthy();
            expect(dansLaBarre(el), id).toBe(true);
        });
        const actualiser = elements.filter((el) => el.tag === 'button' && dansLaBarre(el) && /fetchPending/.test(directive(el, 'on', 'click') || ''));
        expect(actualiser).toHaveLength(1);

        // Plus d'en-tête de carte séparé au-dessus des onglets.
        expect(parClasse(elements, 'db-card-header')).toHaveLength(0);
        // Les onglets restent un vrai groupe d'onglets : le titre et « Actualiser » n'y sont pas.
        const onglets = elements.filter((el) => attribut(el, 'role') === 'tablist');
        expect(onglets).toHaveLength(1);
        expect(estDans(titre, (a) => a === onglets[0])).toBe(false);
        expect(elements.filter((el) => attribut(el, 'role') === 'tab').every((el) => estDans(el, (a) => a === onglets[0]))).toBe(true);
    });

    it('la phrase d\u2019aide est une note courte, pas une rangée — et elle garde son texte et ses repères', () => {
        ['enc-previous-hint', 'enc-missed-hint'].forEach((id) => {
            const el = parTestId(elements, id)[0];
            expect(el, id).toBeTruthy();
            expect(aClasse(el, 'enc-scope-hint')).toBe(true);
        });
        const note = regle(css, '.enc-scope-hint');
        const taille = parseFloat((note.match(/font-size:\s*([\d.]+)rem/) || [])[1]);
        expect(taille).toBeLessThanOrEqual(0.8);
        const margeHaute = parseFloat((note.match(/padding:\s*([\d.]+)rem/) || [])[1]);
        expect(margeHaute).toBeLessThanOrEqual(0.35);
    });

    it('une carte ne s\u2019étire plus à la hauteur de sa voisine', () => {
        expect(regle(css, '.enc-grid')).toMatch(/align-items:\s*start/);
    });

    it('la croix d\u2019annulation reste DANS la carte : le groupe d\u2019identification se replie, pas elle', () => {
        const croix = parClasse(elements, 'enc-cancel-x')[0];
        const ident = parClasse(elements, 'enc-ticket-ident')[0];
        expect(ident).toBeTruthy();
        // La croix est un enfant direct de la ligne d'en-tête, voisine du groupe — jamais dedans.
        expect(aClasse(croix.parentElement, 'enc-ticket-top')).toBe(true);
        expect(ident.parentElement).toBe(croix.parentElement);
        // Origine, numéro, date et créneau sont dans le groupe souple.
        ['enc-origin-badge', 'enc-queue'].forEach((classe) => {
            expect(parClasse(elements, classe)[0].parentElement, classe).toBe(ident);
        });
        const badgesDate = parClasse(elements, 'enc-queue-date-badge');
        expect(badgesDate).toHaveLength(2);
        badgesDate.forEach((el) => expect(el.parentElement).toBe(ident));

        const souple = regle(css, '.enc-ticket-ident');
        expect(souple).toMatch(/flex-wrap:\s*wrap/);
        expect(souple).toMatch(/min-width:\s*0/);
        // La croix garde une largeur fixe et reste dans le flux (une croix en absolu recouvrait le numéro).
        const regleCroix = regle(css, '.enc-cancel-x');
        expect(regleCroix).toMatch(/flex:\s*0 0 auto/);
        expect(regleCroix).not.toMatch(/position:\s*absolute/);
    });

    it('aucune action ni repère de test n\u2019a disparu', () => {
        ['enc-scope-today', 'enc-scope-previous', 'enc-scope-missed', 'enc-purge-all', 'enc-purge-phone',
            'enc-missed-list', 'enc-purge-confirm', 'enc-purge-reason', 'enc-purge-cancel', 'enc-purge-ok'].forEach((id) => {
            expect(parTestId(elements, id), id).toHaveLength(1);
        });
        ['enc-collect-', 'enc-cancel-', 'enc-cancel-yes-', 'enc-cancel-no-', 'enc-purge-', 'enc-queue-date-', 'enc-scheduled-'].forEach((prefixe) => {
            expect(elements.some((el) => (directive(el, 'bind', 'data-testid') || '').includes(prefixe)), prefixe).toBe(true);
        });
        // « Tout purger » ouvre toujours la même confirmation.
        expect(directive(parTestId(elements, 'enc-purge-all')[0], 'on', 'click')).toBe('askPurge(null)');
    });
});

/* ═══════════════════════ C. Suivi des commandes ═══════════════════════ */

describe('suivi des commandes : barre compacte, une seule zone qui défile', () => {
    const source = lire('suivi');
    const elements = arbreDe(source);
    const css = stylesDe(source);
    const barre = parClasse(elements, 'pos-tracker-bar')[0];
    const dansLaBarre = (el) => estDans(el, (a) => a === barre);

    it('le surtitre décoratif n\u2019est plus rendu ; le titre reste dans la barre', () => {
        expect(parClasse(elements, 'pos-tracker-eyebrow')).toHaveLength(0);
        expect(css).not.toMatch(/\.pos-tracker-eyebrow/);
        const titre = parClasse(elements, 'pos-tracker-title')[0];
        expect(titre.tag).toBe('h1');
        expect(dansLaBarre(titre)).toBe(true);
    });

    it('compteurs, recherche, filtre de canal et les cinq actions sont tous dans la barre', () => {
        ['tracker-web-pill', 'tracker-troncature-pill', 'tracker-stale-pill',
            'pos-tracker-promo-flyer', 'pos-tracker-outflow', 'pos-tracker-history'].forEach((id) => {
            const el = parTestId(elements, id)[0];
            expect(el, id).toBeTruthy();
            expect(dansLaBarre(el), id).toBe(true);
        });
        ['pos-tracker-search', 'pos-tracker-source-tabs', 'pos-tracker-customer-link', 'pos-tracker-back-link'].forEach((classe) => {
            const el = parClasse(elements, classe)[0];
            expect(el, classe).toBeTruthy();
            expect(dansLaBarre(el), classe).toBe(true);
        });
        expect(elements.some((el) => el.tag === 'pos-system-health-pill' && dansLaBarre(el))).toBe(true);

        // Les cinq actions forment UN bloc : elles passent dessous ensemble, jamais « Retour caisse » seul.
        const actions = parClasse(elements, 'pos-tracker-bar-actions')[0];
        expect(actions).toBeTruthy();
        const dansActions = (el) => estDans(el, (a) => a === actions);
        expect(['pos-tracker-promo-flyer', 'pos-tracker-outflow', 'pos-tracker-history'].every((id) => dansActions(parTestId(elements, id)[0]))).toBe(true);
        expect(['pos-tracker-customer-link', 'pos-tracker-back-link'].every((classe) => dansActions(parClasse(elements, classe)[0]))).toBe(true);
        expect(dansActions(parClasse(elements, 'pos-tracker-search')[0])).toBe(false);
    });

    it('la barre range des BLOCS : titre et compteurs à plat, actions soudées à droite, alerte sur sa ligne', () => {
        // Les deux enveloppes d'origine ne sont plus des boîtes : leurs enfants se rangent dans la barre.
        ['.pos-tracker-bar-left', '.pos-tracker-bar-right', '.pos-tracker-status-row', '.pos-tracker-bar-filtres'].forEach((selecteur) => {
            expect(regle(css, selecteur), selecteur).toMatch(/display:\s*contents/);
        });
        const barreCss = regle(css, '.pos-tracker-bar');
        expect(barreCss).toMatch(/flex-wrap:\s*wrap/);
        expect(barreCss).toMatch(/align-items:\s*center/);
        expect(regle(css, '.pos-tracker-bar-actions')).toMatch(/margin-left:\s*auto/);
        // Un bouton d'action ne se coupe pas en deux lignes.
        expect(sansEspaces(css)).toMatch(/\.pos-tracker-history-link, \.pos-tracker-customer-link, \.pos-tracker-back-link \{[^}]*white-space:\s*nowrap/);
        // La pastille de santé garde sa place dans la barre ; seule une ALERTE prend une ligne entière.
        const sante = parTestId(elements, 'tracker-sante')[0];
        expect(sante && dansLaBarre(sante)).toBe(true);
        expect(elements.find((el) => el.tag === 'pos-system-health-pill').parentElement).toBe(sante);
        expect(regle(css, '.pos-tracker-sante:has(.pos-health-pill:not([data-tone="ok"]))')).toMatch(/flex:\s*0 0 100%/);
    });

    it('la coquille ne force plus 100dvh sous la marge de la page (défilement fantôme de 104 px)', () => {
        const base = regle(css.slice(0, css.indexOf('@media')), '.pos-tracker-shell');
        expect(base).not.toMatch(/100dvh/);
        expect(base).toMatch(/min-height:\s*100%/);
    });

    it('poste large : coquille en colonne, la grille prend le reste, la voie est bornée par la grille', () => {
        const poste = sansEspaces(blocMedia(css, '@media (min-width: 1024px) and (min-height: 600px)'));
        expect(poste).not.toBe('');
        const coquille = regle(poste, '.pos-tracker-shell');
        expect(coquille).toMatch(/display:\s*flex/);
        expect(coquille).toMatch(/flex-direction:\s*column/);
        expect(coquille).toMatch(/height:\s*calc\(100% \+ 16px\)/);
        expect(coquille).toMatch(/overflow-x:\s*hidden/);

        const grille = regle(poste, '.pos-tracker-shell > .pos-tracker-grid');
        expect(grille).toMatch(/flex:\s*1 1 0/);
        expect(grille).toMatch(/overflow-x:\s*hidden/);
        expect(regle(poste, '.pos-tracker-shell > .pos-tracker-grid > .pos-tracker-col')).toMatch(/max-height:\s*100%/);
        // La voie ne se mesure plus à l'écran entier (c'était la source du double défilement).
        expect(poste).not.toMatch(/100dvh/);
    });

    it('le rappel « à encaisser hors de ce tableau » vit dans la voie « À encaisser », avec le même lien', () => {
        const rappels = parTestId(elements, 'tracker-older-pending');
        expect(rappels).toHaveLength(1);
        const rappel = rappels[0];
        expect(rappel.tag).toBe('router-link');
        expect(directive(rappel, 'bind', 'to')).toMatch(/admin\.encaissement/);
        const condition = directive(rappel, 'if');
        expect(condition).toMatch(/col\.id === 'accept'/);
        expect(condition).toMatch(/olderPendingCount > 0/);

        const voie = rappel.parentElement;
        expect(voie.tag).toBe('article');
        expect(directive(voie, 'for')).toMatch(/col in columns/);
        expect(estDans(rappel, (a) => aClasse(a, 'pos-tracker-grid'))).toBe(true);
        // En tête de voie, HORS de la zone qui défile : il reste visible quand la voie est pleine.
        expect(estDans(rappel, (a) => aClasse(a, 'pos-tracker-col-body'))).toBe(false);
        expect(regle(css, '.pos-tracker-older-pending')).toMatch(/flex-shrink:\s*0/);
    });
});

/* ═══════════════════════════ D. Historique ═══════════════════════════ */

describe('historique : filtres rapides sur la ligne du titre, lignes resserrées', () => {
    it('la page n\u2019affiche plus le fil d\u2019Ariane et rend toujours sa liste', () => {
        const elements = arbreDe(lire('historique'));
        expect(elements.filter((el) => el.tag === 'BreadcrumbComponent')).toHaveLength(0);
        expect(elements.filter((el) => el.tag === 'router-view')).toHaveLength(1);
    });

    const source = lire('historiqueListe');
    const elements = arbreDe(source);
    const css = stylesDe(source);

    it('les filtres rapides sont dans l\u2019en-tête de la carte, entre le titre et « Filtrer »', () => {
        const entete = parClasse(elements, 'db-card-header')[0];
        const filtres = parClasse(elements, 'hist-quick-filters')[0];
        expect(filtres.parentElement).toBe(entete);
        const enfants = entete.children.filter((n) => n.type === 1);
        expect(enfants.map((n) => (n.tag === 'h3' ? 'titre' : attribut(n, 'class')))).toEqual(['titre', 'hist-quick-filters', 'db-card-filter']);
        // Les puces gardent leur repère, leur état pressé et leur geste.
        const puce = elements.find((el) => aClasse(el, 'hist-chip'));
        expect(directive(puce, 'bind', 'data-testid')).toMatch(/historique-chip-/);
        expect(directive(puce, 'bind', 'aria-pressed')).toBeTruthy();
        expect(directive(puce, 'on', 'click')).toBe('applyQuickFilter(chip.id)');
        expect(elements.some((el) => el.tag === 'TableLimitComponent')).toBe(true);
        expect(elements.some((el) => el.tag === 'FilterComponent')).toBe(true);
    });

    it('la rangée de puces ne réserve plus sa propre hauteur', () => {
        expect(regle(css, '.hist-quick-filters')).toMatch(/padding:\s*0;/);
    });

    it('les lignes du tableau perdent de la marge, pas du contenu (57 → 44 px)', () => {
        const cellule = regle(css, '.hist-table .db-table-body-td');
        const haut = parseFloat((cellule.match(/padding-top:\s*([\d.]+)px/) || [])[1]);
        const bas = parseFloat((cellule.match(/padding-bottom:\s*([\d.]+)px/) || [])[1]);
        expect(haut).toBeLessThanOrEqual(6);
        expect(bas).toBeLessThanOrEqual(6);
        // Les marges latérales mesurées au pixel par l'audit C-002 ne bougent pas.
        expect(regle(css, '.hist-table .db-table-head-th,\n.hist-table .db-table-body-td')).toMatch(/padding-left:\s*6px/);
        // La pastille « N° file » garde sa taille : c'est elle qui porte la hauteur de la ligne.
        expect(regle(css, '.pos-order-queue-chip')).toMatch(/min-height:\s*2rem/);
    });
});

describe('Suivi des commandes — relecture adverse 2026-12-01', () => {
    it('quand les voies passent sur deux rangées, les deux rangées se partagent la hauteur (aucune voie cachée)', () => {
        const suivi = fs.readFileSync(path.resolve(process.cwd(), 'resources/js/components/admin/pos/PosOrdersTrackerComponent.vue'), 'utf-8');
        expect(suivi).toContain('grid-auto-rows: minmax(150px, 1fr);');
        expect(suivi).not.toContain('grid-auto-rows: 100%;');
        expect(suivi).toContain('.pos-tracker-shell > .pos-tracker-grid > .pos-tracker-col { max-height: 100%; min-height: 0; }');
    });
});
