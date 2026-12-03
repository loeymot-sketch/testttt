/**
 * [2026-12-02 · propriétaire]
 *   1. Délai à la caisse : « si je clique dessus ça m'affiche chaque cinq minutes, au lieu de taper à la main ».
 *   2. Écran cuisine : boissons et desserts tout en bas, aussi pour le site et le téléphone ; « payé / non payé » ;
 *      numéro de ticket du client en ligne.
 */
import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import PosChoixDelai, { DELAIS_PROPOSES } from '../../resources/js/components/admin/pos/PosChoixDelai.vue';
import KdsOrderCard from '../../resources/js/components/admin/kitchenDisplaySystem/KdsOrderCard.vue';
import { organiserCuisine } from '../../resources/js/helpers/kdsSymbolic.js';
import paymentStatusEnum from '../../resources/js/enums/modules/paymentStatusEnum';

const t = (w, id) => w.find(`[data-testid="${id}"]`);

describe('Délai de préparation en un appui', () => {
    const monter = (v = 15) => mount(PosChoixDelai, { props: { modelValue: v, testid: 'delai' }, attachTo: document.body, global: { stubs: { teleport: true } } });

    it('la grille est fermée, puis propose un délai toutes les 5 minutes', async () => {
        const w = monter();
        expect(t(w, 'delai-grille').exists()).toBe(false);
        await t(w, 'delai').trigger('click');
        expect(t(w, 'delai-grille').exists()).toBe(true);
        for (const m of [5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55, 60]) expect(DELAIS_PROPOSES).toContain(m);
        expect(t(w, 'delai-20').text()).toMatch(/20 min\s*prête \d\d:\d\d/);
        w.unmount();
    });

    it('un appui choisit et referme', async () => {
        const w = monter();
        await t(w, 'delai-bascule').trigger('click');
        await t(w, 'delai-25').trigger('click');
        expect(w.emitted('update:modelValue')).toEqual([[25]]);
        expect(t(w, 'delai-grille').exists()).toBe(false);
        w.unmount();
    });

    it('on peut toujours saisir une valeur libre (« 17 minutes »)', async () => {
        const w = monter();
        await t(w, 'delai').setValue('17');
        expect(w.emitted('update:modelValue').at(-1)).toEqual([17]);
        w.unmount();
    });

    it('[relecture adverse] et aussi depuis la fenêtre, pour un écran tactile sans clavier', async () => {
        const w = monter();
        await t(w, 'delai-bascule').trigger('click');
        await t(w, 'delai-autre').setValue('17');
        await w.find('form').trigger('submit');
        expect(w.emitted('update:modelValue').at(-1)).toEqual([17]);
        w.unmount();
    });
});

const menu = (boisson) => ({ lines: [], extras: [], addons: [{ role: 'menu_boisson', quantity: 1, addon_name: boisson }] });
const items = [
    { id: 1, item_name: 'Sandwich Cayenne', quantity: 2, composition_snapshot: menu('Coca-Cola 33cl') },
    { id: 2, item_name: 'Tacos L', quantity: 1, composition_snapshot: menu('Coca-Cola 33cl'), instruction: 'BOISSON: Fanta 33cl' },
    { id: 3, item_name: 'Tiramisu', quantity: 1, composition_snapshot: { lines: [], extras: [], addons: [] } },
];

describe('Écran cuisine — boissons et desserts en bas', () => {
    it('les boissons quittent les produits et sont cumulées', () => {
        const { produits, totaux, seuls } = organiserCuisine(items);
        expect(totaux).toEqual(['3× Coca-Cola 33cl', '1× Fanta 33cl']);
        expect(produits).toHaveLength(2);
        expect(JSON.stringify(produits.map((p) => p.lines))).not.toMatch(/Coca|Fanta/);
        expect(seuls.map((s) => s.item.id)).toEqual([3]);
    });

    it('la boisson d’un menu commandé sur le SITE (« Boisson menu: X ») descend aussi, la note reste', () => {
        const { produits, totaux } = organiserCuisine([{
            id: 7, item_name: 'Sandwich Cayenne', quantity: 2, instruction: 'Boisson menu: Fanta Orange 33cl\n[Note : Sans oignon]',
            composition_snapshot: { lines: [], extras: [], addons: [{ role: 'menu_full', quantity: 1, addon_name: 'Menu (Frites + Boisson)' }] },
        }]);
        expect(totaux).toEqual(['2× Fanta Orange 33cl']);
        const lignes = JSON.stringify(produits[0].lines);
        expect(lignes).not.toContain('Fanta');
        expect(lignes).toContain('Sans oignon');
    });

    it('[relecture adverse] une consigne d’allergie reste sous le produit ; deux canettes identiques font 2', () => {
        const coca = { role: 'drink', quantity: 1, addon_name: 'Coca-Cola 33cl' };
        const { produits, totaux } = organiserCuisine([{ id: 8, item_name: 'Sandwich Cayenne', quantity: 1, instruction: 'Boisson : pas de glaçons, allergie arachide', composition_snapshot: { lines: [], extras: [], addons: [coca, { ...coca }] } }]);
        expect(totaux).toEqual(['2× Coca-Cola 33cl']);
        expect(JSON.stringify(produits[0].lines)).toContain('allergie arachide');
    });

    it('[relecture adverse] une commande avec supplément payant garde son cadre sur la fiche', () => {
        const avec = [{ id: 1, item_name: 'Tacos L', quantity: 1, composition_snapshot: { lines: [], addons: [], extras: [{ extra_name: 'Cheddar', quantity: 1, unit_price: 1, line_total: 1 }] } }];
        expect(carte({ order_items: avec }).classes()).toContain('kds-card--has-supplements');
        expect(carte().classes()).not.toContain('kds-card--has-supplements');
    });

    it('[relecture adverse] remboursée : ni « payé » ni « non payé »', () => {
        expect(t(carte({ payment_status: paymentStatusEnum.REFUNDED }), 'kds-card-reglement-9').exists()).toBe(false);
    });

    const carte = (extra = {}) => mount(KdsOrderCard, {
        props: { order: { id: 9, queue_number: 'A0063', status: 4, source_surface: 'phone', payment_status: paymentStatusEnum.PENDING_COUNTER, order_items: items, ...extra }, now: Date.now() },
        global: { mocks: { $t: (k) => k, $store: { getters: {} } } },
    });

    it('la fiche montre le bloc « BOISSONS / DESSERTS » après les produits', () => {
        const w = carte();
        const bas = t(w, 'kds-card-enbas-9');
        expect(bas.exists()).toBe(true);
        expect(bas.text()).toContain('BOISSONS / DESSERTS');
        expect(bas.text()).toContain('3× Coca-Cola 33cl');
        expect(bas.text()).toContain('Tiramisu');
    });

    it('payé / non payé est écrit ; rien pour Uber', () => {
        expect(t(carte(), 'kds-card-reglement-9').text()).toBe('NON PAYÉ');
        expect(t(carte({ payment_status: paymentStatusEnum.PAID }), 'kds-card-reglement-9').text()).toBe('PAYÉ');
        expect(t(carte({ source_surface: 'uber_eats' }), 'kds-card-reglement-9').exists()).toBe(false);
    });

    it('une commande en ligne affiche le ticket que le client annoncera', () => {
        expect(t(carte({ ticket_code: 'T-48213' }), 'kds-card-ticket-9').text()).toContain('T-48213');
        expect(t(carte(), 'kds-card-ticket-9').exists()).toBe(false);
    });
});

describe('Délai — ouverture au clic seulement', () => {
    it('prendre le focus n’ouvre pas la grille (elle déplaçait la page sous le doigt avant la fin du clic)', async () => {
        const w = mount(PosChoixDelai, { props: { modelValue: 15, testid: 'delai' }, attachTo: document.body, global: { stubs: { teleport: true } } });
        await t(w, 'delai').trigger('focus');
        expect(t(w, 'delai-grille').exists()).toBe(false);
        await t(w, 'delai').trigger('keydown.down');
        expect(t(w, 'delai-grille').exists()).toBe(true);
        w.unmount();
    });
});

import PosOrdersTrackerComponent from '../../resources/js/components/admin/pos/PosOrdersTrackerComponent.vue';

describe('Suivi caisse — payé / non payé en toutes lettres', () => {
    const etat = (o) => PosOrdersTrackerComponent.methods.etatReglement(o);
    it('commande par téléphone à encaisser : NON PAYÉ ; réglée : PAYÉ ; Uber : rien', () => {
        expect(etat({ source_surface: 'phone', payment_status: paymentStatusEnum.PENDING_COUNTER }).texte).toBe('NON PAYÉ');
        expect(etat({ source_surface: 'phone', payment_status: paymentStatusEnum.UNPAID }).texte).toBe('NON PAYÉ');
        expect(etat({ source_surface: 'phone', payment_status: paymentStatusEnum.PAID }).texte).toBe('PAYÉ');
        expect(etat({ source_surface: 'uber_eats', payment_status: paymentStatusEnum.PAID })).toBeNull();
    });
});

describe('Restes mineurs — consignes de santé et durée hors bornes', () => {
    it('« intolérance » / « cœliaque » ne descendent jamais avec les boissons', async () => {
        const { boissonEcriteSeule } = await import('../../resources/js/helpers/kdsSymbolic.js');
        for (const l of ['Boisson: Eau - intolérance gluten', 'Boisson: café, céliaque']) expect(boissonEcriteSeule(l)).toBeNull();
        expect(boissonEcriteSeule('Boisson menu: Coca-Cola 33cl')).toBe('Coca-Cola 33cl');
    });

    it('une durée hors 5-120 est refusée avec un message', async () => {
        const w = mount(PosChoixDelai, { props: { modelValue: 15, testid: 'delai' }, attachTo: document.body, global: { stubs: { teleport: true } } });
        await t(w, 'delai-bascule').trigger('click');
        await t(w, 'delai-autre').setValue('300');
        await w.find('form').trigger('submit');
        expect(t(w, 'delai-refus').text()).toContain('Entre 5 et 120');
        expect(w.emitted('update:modelValue')).toBeUndefined();
        w.unmount();
    });
});
