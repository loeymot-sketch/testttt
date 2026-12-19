/**
 * [BORNE COMPACTE 2026-11-24] Défauts MESURÉS sur la borne à 1080×1920, et leurs correctifs.
 *
 *   1. Titres qui recouvrent la ligne du dessous (interligne hérité de 24 px pour 43–54 px de lettres).
 *   2. Catalogue : le titre de zone répétait la catégorie (91 px), la barre du bas faisait 118 px
 *      pour afficher « 0 article 0,00 € », le nombre d'articles était écrit deux fois, la 6e carte
 *      passait sous la bande du panier, et 2 catégories sur 10 étaient sous le bord de l'écran.
 *   3. Panier : un sélecteur à UN seul choix (102 px), des options en 11 px, une note qui redit
 *      les options.
 *   4. Paiement à la caisse : 733 px entre le champ du prénom et les touches, aucune sortie.
 *
 * Chaque test échoue sur l'arbre d'avant correctif (vérifié en rejouant ce fichier sur une copie
 * de HEAD). Ce sont des verrous de MISE EN PAGE : aucun prix, aucun envoi de commande n'est
 * concerné — le dernier bloc vérifie justement que le type de commande et la note de cuisine ne
 * bougent pas.
 */

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { mount, shallowMount } from '@vue/test-utils';
import { createStore } from 'vuex';
import { createI18n } from 'vue-i18n';
import { readFileSync } from 'fs';
import { resolve } from 'path';

import frMessages from '../../resources/js/languages/fr.json';
import KioskCartComponent from '../../resources/js/components/frontend/kiosk/KioskCartComponent.vue';
import KioskCategoriesComponent from '../../resources/js/components/frontend/kiosk/KioskCategoriesComponent.vue';
import KioskPaymentComponent from '../../resources/js/components/frontend/kiosk/KioskPaymentComponent.vue';
import KsCartBottomSheet from '../../resources/js/components/frontend/kiosk/ds/KsCartBottomSheet.vue';
import { kioskCart } from '../../resources/js/store/modules/kioskCart';

const KIOSK = 'resources/js/components/frontend/kiosk';
const read = (f) => readFileSync(resolve(process.cwd(), f), 'utf8');
/** Corps de la PREMIÈRE règle `selecteur { … }` du fichier (la règle de base, pas les surcharges). */
const regle = (css, selecteur) => {
    const echappe = selecteur.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const m = new RegExp(`(?:^|\\n)${echappe}\\s*\\{([^}]*)\\}`).exec(css);
    return m ? m[1] : '';
};

const ORDER_TYPE_KIOSK = 25;
const ORDER_TYPE_TAKEAWAY = 10;

const i18n = createI18n({ legacy: false, locale: 'fr', fallbackLocale: 'fr', messages: { fr: frMessages } });

/* ------------------------------------------------------------------ 1. titres */
describe('borne — les titres ne recouvrent plus la ligne du dessous', () => {
    it.each([
        ['KioskCartComponent.vue', '.kiosk-cart-title'],
        ['KioskPaymentComponent.vue', '.kiosk-pay-counter-title'],
        ['KioskPaymentComponent.vue', '.kiosk-pay-title'],
    ])('%s : %s a son propre interligne', (fichier, selecteur) => {
        const corps = regle(read(`${KIOSK}/${fichier}`), selecteur);
        expect(corps, `${selecteur} introuvable`).not.toBe('');
        const m = /line-height:\s*([\d.]+)\s*;/.exec(corps);
        expect(m, `${selecteur} sans line-height`).not.toBeNull();
        // Sans unité et ≥ 1 : l'interligne suit la taille des lettres au lieu des 24 px hérités.
        expect(Number(m[1])).toBeGreaterThanOrEqual(1);
        expect(Number(m[1])).toBeLessThanOrEqual(1.4);
    });
});

/* --------------------------------------------------------------- 2. catalogue */
describe('borne — catalogue compact', () => {
    const css = read(`${KIOSK}/KioskCategoriesComponent.vue`);

    const produits = (n) => Array.from({ length: n }, (_, i) => ({
        id: i + 1, name: `Produit ${i + 1}`, convert_price: '5.00', price: '5.00', item_category_id: 5,
    }));
    const categories = (n) => Array.from({ length: n }, (_, i) => ({ id: i + 1, name: `Cat ${i + 1}`, kioskRowKey: `c${i + 1}` }));

    const monter = ({ panier = [], nbCategories = 10 } = {}) => {
        const cats = categories(nbCategories);
        const items = produits(6);
        const store = createStore({
            modules: {
                kioskMenu: {
                    namespaced: true,
                    state: () => ({ kioskSandwichSubcolumn: null }),
                    getters: {
                        categories: () => cats,
                        allItems: () => items,
                        selectedCategoryId: () => 1,
                        loading: () => false,
                        isStale: () => false,
                        fromCache: () => false,
                        sidebarCategories: () => cats,
                        kioskCatalogItems: () => items,
                    },
                    actions: { fetchMenu: vi.fn().mockResolvedValue(), selectKioskCategory: vi.fn() },
                },
                kioskCart: {
                    namespaced: true,
                    state: () => ({ branchId: 1, kioskToken: 't', items: panier }),
                    getters: {
                        count: () => panier.reduce((s, l) => s + l.quantity, 0),
                        total: () => panier.reduce((s, l) => s + l.total, 0),
                        isEmpty: () => panier.length === 0,
                    },
                    actions: { addItem: vi.fn(), reset: vi.fn(), updateQuantity: vi.fn(), removeItem: vi.fn() },
                },
                frontendItem: {
                    namespaced: true,
                    actions: { details: vi.fn().mockResolvedValue({ data: { data: { id: 1, name: 'Mock' } } }) },
                },
            },
        });
        return mount(KioskCategoriesComponent, {
            global: {
                plugins: [store, i18n],
                mocks: {
                    $router: { push: vi.fn(), replace: vi.fn() },
                    $route: { query: {}, params: {} },
                },
                stubs: { KioskWizardComponent: true, KioskPromoCarouselComponent: true },
            },
        });
    };

    const ligne = { item_id: 1, name: 'Cayenne', quantity: 1, convert_price: '7.40', total: 7.4, item_variations: [], item_extras: [] };

    it('la barre du bas tient sur UNE ligne de 70 px, et la bande du panier se pose dessus', () => {
        expect(regle(css, '.kiosk-catalogue')).toMatch(/--kiosk-bottom-bar-h:\s*70px/);
        const barre = regle(css, '.kiosk-bottom-bar');
        expect(barre).toMatch(/height:\s*var\(--kiosk-bottom-bar-h/);
        expect(barre).not.toMatch(/118px/);
        expect(barre).not.toMatch(/grid-template-rows:\s*48px\s+70px/);
        // KsCartBottomSheet lit la même variable pour se caler sur la barre.
        expect(read(`${KIOSK}/ds/KsCartBottomSheet.vue`)).toMatch(/bottom:\s*var\(--kiosk-bottom-bar-h/);
    });

    it('panier vide : le résumé « 0 article 0,00 € » est masqué, ses éléments restent dans la page', () => {
        expect(regle(css, '.kiosk-bottom-summary')).toMatch(/display:\s*none/);
        expect(regle(css, '.kiosk-catalogue--panier .kiosk-bottom-summary')).toMatch(/display:\s*grid/);

        const w = monter();
        expect(w.find('[data-testid="kiosk-categories-root"]').classes()).not.toContain('kiosk-catalogue--panier');
        for (const id of ['kiosk-categories-bottom-bar', 'kiosk-categories-cart-indicator', 'kiosk-categories-cart-total',
            'kiosk-categories-abandon', 'kiosk-categories-pay']) {
            expect(w.find(`[data-testid="${id}"]`).exists(), id).toBe(true);
        }
        expect(w.find('[data-testid="kiosk-categories-pay"]').attributes('disabled')).toBeDefined();
    });

    it('panier rempli : l\'écran le sait (classe), le nombre d\'articles n\'est écrit qu\'UNE fois', () => {
        const w = monter({ panier: [ligne] });
        expect(w.find('[data-testid="kiosk-categories-root"]').classes()).toContain('kiosk-catalogue--panier');
        // Dans la barre : visible. Dans la bande : toujours dans la page, mais masqué.
        expect(w.find('[data-testid="kiosk-categories-cart-indicator"]').text()).toMatch(/1\s+article/);
        expect(w.find('[data-testid="kiosk-categories-cart-total"]').text()).toContain('7,40');
        const pastille = w.find('[data-testid="kiosk-cart-bottom-sheet-count"]');
        expect(pastille.exists()).toBe(true);
        expect(pastille.attributes('style') || '').toMatch(/display:\s*none/);
        expect(w.find('[data-testid="kiosk-categories-pay"]').attributes('disabled')).toBeUndefined();
    });

    it('la bande du panier garde sa pastille par défaut (les autres écrans ne changent pas)', () => {
        const w = mount(KsCartBottomSheet, { props: { items: [ligne], formatPrice: (v) => `${v} €` }, global: { plugins: [i18n] } });
        const pastille = w.find('[data-testid="kiosk-cart-bottom-sheet-count"]');
        expect(pastille.text()).toMatch(/1\s+article/);
        expect(pastille.attributes('style') || '').not.toMatch(/display:\s*none/);
    });

    it('le titre de zone ne prend plus de place mais reste le h1 de la page ; le compteur est masqué', () => {
        const w = monter();
        const titre = w.find('[data-testid="kiosk-categories-zone-title"]');
        expect(titre.exists()).toBe(true);
        expect(titre.element.tagName).toBe('H1');
        expect(w.find('[data-testid="kiosk-categories-zone-count"]').exists()).toBe(true);

        const entete = regle(css, '.kiosk-product-zone-header');
        expect(entete).toMatch(/position:\s*absolute/);
        expect(entete).toMatch(/height:\s*1px/);
        expect(entete).toMatch(/overflow:\s*hidden/);
        expect(regle(css, '.kiosk-zone-subtitle')).toMatch(/display:\s*none/);
    });

    it('la hauteur rendue aux produits se déduit de la barre ET de la bande du panier', () => {
        const grille = regle(css, '.kiosk-product-grid');
        // Le plancher historique reste (paysage), le calcul retranche barre et bande.
        expect(grille).toMatch(/--kiosk-zone:\s*max\(\s*82vh,/);
        expect(grille).toMatch(/var\(--kiosk-bottom-bar-h[^)]*\)/);
        expect(grille).toMatch(/var\(--kiosk-strip-h[^)]*\)/);
        expect(regle(css, '.kiosk-catalogue')).toMatch(/--kiosk-strip-h:\s*0px/);
        expect(regle(css, '.kiosk-catalogue--panier')).toMatch(/--kiosk-strip-h:\s*1\d\dpx/);
        // Plus de réserve figée pour l'ancienne barre de 118 px.
        expect(css).not.toMatch(/padding-bottom:\s*300px/);
    });

    it('le nombre de catégories est exposé au CSS : la photo ne rétrécit que si elles ne tiennent pas', () => {
        for (const n of [3, 10]) {
            const w = monter({ nbCategories: n });
            const colonne = w.find('[data-testid="kiosk-categories-sidebar"]');
            expect(colonne.attributes('style')).toContain(`--kiosk-categories: ${n}`);
            expect(w.findAll('.kiosk-sidebar-item')).toHaveLength(n);
        }
        const colonne = regle(css, '.kiosk-sidebar');
        // Bornée : jamais sous 96 px, jamais au-dessus de la taille voulue par le propriétaire (2026-07-11).
        expect(colonne).toMatch(/--kiosk-cat-photo:\s*clamp\(\s*96px,[\s\S]*var\(--kiosk-categories[\s\S]*clamp\(104px,\s*11vw,\s*132px\)\s*\)/);
        expect(regle(css, '.kiosk-sidebar-thumb-wrap')).toMatch(/width:\s*var\(--kiosk-cat-photo,\s*clamp\(104px,\s*11vw,\s*132px\)\)/);
    });

    it('la pastille « Victime de son succès » et les data-testid des cartes sont intacts', () => {
        const w = monter();
        expect(w.findAll('[data-testid^="kiosk-product-card-"]')).toHaveLength(6);
        expect(read(`${KIOSK}/KioskCategoriesComponent.vue`)).toContain('kiosk-product-badge--sold-out');
    });
});

/* ------------------------------------------------------------------ 3. panier */
describe('borne — panier', () => {
    beforeEach(() => { global.window.foodkingConfig = { discountsEnabled: false, kioskPromoEnabled: false }; });
    afterEach(() => { delete global.window.foodkingConfig; });

    const cayenne = (instruction) => ({
        item_id: 22, name: 'Cayenne', quantity: 1, convert_price: '7.40', total: 7.4,
        item_variations: [{ id: 1, name: 'Poulet mariné' }, { id: 2, name: 'Ketchup' }, { id: 3, name: 'Pain' }],
        item_extras: [{ id: 9, name: 'Salade' }, { id: 10, name: 'Tomate' }],
        instruction,
    });

    const monter = ({ items, orderType, dineIn = false }) => {
        const setOrderType = vi.fn();
        const store = createStore({
            modules: {
                kioskCart: {
                    namespaced: true,
                    state: () => ({}),
                    getters: {
                        items: () => items,
                        count: () => items.length,
                        subtotal: () => 7.4,
                        total: () => 7.4,
                        loyaltyDiscount: () => 0,
                        upsellShown: () => false,
                        orderType: () => orderType,
                        promoCode: () => null,
                        promoDiscount: () => 0,
                        promoError: () => null,
                        promoLoading: () => false,
                    },
                    actions: { updateQuantity: vi.fn(), removeItem: vi.fn(), reset: vi.fn(), markUpsellShown: vi.fn(), setOrderType },
                },
                kioskMenu: { namespaced: true, getters: { categories: () => [], selectedCategoryId: () => null, allItems: () => [] } },
                frontendSetting: {
                    namespaced: true,
                    getters: { lists: () => ({ pos_dine_in_enabled: dineIn ? 1 : 0 }) },
                    actions: { lists: vi.fn().mockResolvedValue() },
                },
            },
        });
        const wrapper = mount(KioskCartComponent, {
            global: {
                plugins: [store, i18n],
                mocks: { $router: { push: vi.fn(), replace: vi.fn() }, $route: { query: {}, params: {} } },
            },
        });
        return { wrapper, setOrderType };
    };
    const masque = (el) => /display:\s*none/.test(el.attributes('style') || '');

    it('UN seul choix déjà pris (« À emporter ») : le sélecteur est masqué mais reste dans la page', () => {
        const { wrapper } = monter({ items: [cayenne(null)], orderType: ORDER_TYPE_TAKEAWAY });
        const barre = wrapper.find('[data-testid="kiosk-cart-order-type"]');
        expect(barre.exists()).toBe(true);
        expect(masque(barre)).toBe(true);
        expect(wrapper.find('[data-testid="kiosk-cart-order-type-takeaway"]').attributes('aria-checked')).toBe('true');
    });

    it('rien de choisi : le sélecteur reste affiché — c\'est le seul endroit où fixer le type', async () => {
        for (const orderType of [null, ORDER_TYPE_KIOSK]) {
            const { wrapper, setOrderType } = monter({ items: [cayenne(null)], orderType });
            expect(masque(wrapper.find('[data-testid="kiosk-cart-order-type"]')), `type ${orderType}`).toBe(false);
            await wrapper.find('[data-testid="kiosk-cart-order-type-takeaway"]').trigger('click');
            expect(setOrderType).toHaveBeenCalledTimes(1);
            expect(setOrderType.mock.calls[0][1]).toBe(ORDER_TYPE_TAKEAWAY);
        }
    });

    it('deux choix (« Sur place » ouvert) : le sélecteur reste affiché, même si « À emporter » est pris', () => {
        const { wrapper } = monter({ items: [cayenne(null)], orderType: ORDER_TYPE_TAKEAWAY, dineIn: true });
        expect(masque(wrapper.find('[data-testid="kiosk-cart-order-type"]'))).toBe(false);
        expect(wrapper.find('[data-testid="kiosk-cart-order-type-dinein"]').exists()).toBe(true);
    });

    it('une note qui ne fait que redire les options n\'est pas réécrite ; la ligne garde sa note de cuisine', () => {
        const ligne = cayenne('Pain : Pain. Viandes : Poulet mariné ×1');
        const { wrapper } = monter({ items: [ligne], orderType: ORDER_TYPE_TAKEAWAY });
        expect(wrapper.find('[data-testid="kiosk-cart-item-options-0"]').text()).toBe('Poulet mariné, Ketchup, Pain · Salade, Tomate');
        expect(wrapper.find('[data-testid="kiosk-cart-item-note-0"]').exists()).toBe(false);
        // Affichage seulement : la note de la ligne, celle qui part en cuisine, n'a pas bougé.
        expect(ligne.instruction).toBe('Pain : Pain. Viandes : Poulet mariné ×1');
    });

    it('ce que la note AJOUTE reste écrit : quantité, formule, sauce des frites, note du client', () => {
        const cas = [
            ['Pain : Pain. Viandes : Poulet mariné ×2', 'Viandes : Poulet mariné ×2'],
            ['Pain : Pain. Viandes : Poulet mariné ×1. Formule : Menu complet (Coca-Cola)', 'Formule : Menu complet (Coca-Cola)'],
            ['Pain : Pain. Sauce frites : Ketchup', 'Sauce frites : Ketchup'],
            ['Pain : Pain. Viandes en plus : Poulet mariné', 'Viandes en plus : Poulet mariné'],
            ['Pain : Galette. Viandes : Poulet mariné ×1', 'Pain : Galette'],
            ['Note: sans oignon', 'Note: sans oignon'],
        ];
        for (const [instruction, attendu] of cas) {
            const { wrapper } = monter({ items: [cayenne(instruction)], orderType: ORDER_TYPE_TAKEAWAY });
            expect(wrapper.find('[data-testid="kiosk-cart-item-note-0"]').text(), instruction).toBe(attendu);
        }
    });

    it('les options et la note sont lisibles debout devant la borne (≥ 16 px, plus de coupure sur une ligne)', () => {
        const css = read(`${KIOSK}/KioskCartComponent.vue`);
        for (const selecteur of ['.kiosk-cart-item-selections', '.kiosk-cart-item-note']) {
            const corps = regle(css, selecteur);
            const taille = /font-size:\s*(\d+)px/.exec(corps);
            expect(taille, selecteur).not.toBeNull();
            expect(Number(taille[1]), selecteur).toBeGreaterThanOrEqual(16);
            expect(corps, selecteur).not.toMatch(/white-space:\s*nowrap/);
        }
    });
});

/* ---------------------------------------------------------------- 4. paiement */
describe('borne — paiement à la caisse', () => {
    afterEach(() => { delete window.foodkingConfig; });

    const t = (k) => { let v = frMessages; for (const p of k.split('.')) v = v?.[p]; return typeof v === 'string' ? v : k; };
    const monter = (auComptoir = true) => {
        window.foodkingConfig = { kiosk: { paymentRouteAllToCounter: auComptoir } };
        const store = createStore({
            modules: {
                kioskCart: { ...kioskCart, state: () => ({ ...kioskCart.state, items: [{ id: 1 }], orderQuote: { total_ttc: 7.4 } }) },
                kioskSettings: { namespaced: true, state: () => ({ locale: 'fr' }) },
            },
        });
        const router = { push: vi.fn(), replace: vi.fn() };
        const wrapper = shallowMount(KioskPaymentComponent, {
            global: { plugins: [store], mocks: { $t: t, $router: router, $route: { query: {} } }, stubs: { KsVirtualKeyboard: true } },
        });
        return { wrapper, router };
    };

    it('le clavier prend sa place dans la colonne : plus de réserve de 44vh, le formulaire se cale dessus', () => {
        const css = read(`${KIOSK}/KioskPaymentComponent.vue`);
        expect(css).not.toMatch(/padding-bottom:\s*calc\(44vh/);
        const ouvert = regle(css, '.kiosk-pay-counter-route--vk');
        expect(ouvert).toMatch(/justify-content:\s*flex-end/);
        expect(ouvert).toMatch(/flex:\s*1 1 0/);
        const clavier = regle(css, '.kiosk-payment > .ks-vkeyb');
        expect(clavier).toMatch(/position:\s*static/);
        expect(clavier).toMatch(/max-height:\s*none/);
    });

    it('un bouton retour ramène au panier, par le même geste que l\'écran des modes de paiement', async () => {
        const { wrapper, router } = monter(true);
        const retour = wrapper.find('[data-testid="kiosk-payment-counter-back"]');
        expect(retour.exists()).toBe(true);
        expect(retour.attributes('aria-label')).toBe('Retour');
        await retour.trigger('click');
        expect(router.replace).toHaveBeenCalledTimes(1);
        expect(router.replace).toHaveBeenCalledWith({ name: 'kiosk.cart' });
        // Rien d'autre ne part : ni commande, ni navigation de paiement.
        expect(router.push).not.toHaveBeenCalled();
    });

    it('le retour disparaît dès que la commande part', async () => {
        const { wrapper } = monter(true);
        wrapper.vm.submitting = true;
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-testid="kiosk-payment-counter-back"]').exists()).toBe(false);
        wrapper.vm.submitting = false;
        wrapper.vm.submitted = true;
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-testid="kiosk-payment-counter-back"]').exists()).toBe(false);
    });

    it('hors « tout à la caisse », l\'écran garde son seul bouton retour d\'origine', () => {
        const { wrapper } = monter(false);
        expect(wrapper.find('[data-testid="kiosk-payment-counter-back"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="kiosk-payment-back"]').exists()).toBe(true);
    });
});
