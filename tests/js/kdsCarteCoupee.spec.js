import { describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';

import KdsOrderCard from '../../resources/js/components/admin/kitchenDisplaySystem/KdsOrderCard.vue';

// [CARTES COUPÉES 2026-11-22 · owner « corrige les cartes coupées sur l'écran cuisine »]
// Une longue commande dépasse la hauteur de la carte : le reste défile DANS la carte, et rien de
// visible à 2 m ne le disait (barre grise de 8 px). Un vrai ticket Uber du 21/11 cachait ainsi un
// Chicken Burger à cuire. La carte affiche maintenant « ▼ N produits de plus » tant qu'il reste
// des produits sous le pli, et fait défiler au toucher.
//
// jsdom ne calcule aucune mise en page : on pose nous-mêmes les hauteurs et les positions, comme
// le navigateur les rendrait. La vérification visuelle réelle est faite au banc Playwright.

const $t = (k) => k;
const article = (id, nom) => ({ id, item_name: nom, quantity: 1, instruction: '', composition_snapshot: { lines: [], addons: [] } });
const ORDRE = {
    id: 777,
    queue_number: 'U7696',
    status: 4,
    source_surface: 'uber_eats',
    created_at_iso: new Date(Date.now() - 60_000).toISOString(),
    order_items: [article(1, 'Terminator'), article(2, 'Tacos M'), article(3, 'Terminator'), article(4, 'Chicken Burger')],
};

const carte = () => mount(KdsOrderCard, {
    props: { order: ORDRE, now: Date.now() },
    global: { stubs: { KdsOrderLine: true }, mocks: { $t, $store: { getters: {} } } },
    attachTo: document.body,
});

/**
 * Pose une mise en page : corps visible de `visible` px (haut en 0), blocs de 100 px empilés,
 * défilé de `defile` px.
 */
function mettreEnPage(w, { visible, defile = 0 }) {
    const corps = w.find('.kds-card__body').element;
    const blocs = corps.querySelectorAll('.kds-card__item-block');
    Object.defineProperty(corps, 'clientHeight', { configurable: true, value: visible });
    Object.defineProperty(corps, 'scrollHeight', { configurable: true, value: blocs.length * 100 });
    corps.scrollTop = defile;
    corps.getBoundingClientRect = () => ({ top: 0, bottom: visible, height: visible });
    blocs.forEach((b, i) => {
        b.getBoundingClientRect = () => ({ top: i * 100 - defile, bottom: (i + 1) * 100 - defile, height: 100 });
    });
    return corps;
}

describe('carte cuisine coupée : « ▼ N produits de plus »', () => {
    it('signale les produits cachés sous le pli, au singulier comme au pluriel', async () => {
        const w = carte();
        mettreEnPage(w, { visible: 250 });
        w.vm.mesurerProduitsCaches();
        await nextTick();

        const suite = w.find('[data-testid="kds-card-suite-777"]');
        expect(suite.exists()).toBe(true);
        // Blocs 3 (200-300, coupé) et 4 (300-400, caché) : le bloc coupé compte aussi.
        expect(suite.text()).toContain('2 produits de plus');

        mettreEnPage(w, { visible: 350 });
        w.vm.mesurerProduitsCaches();
        await nextTick();
        expect(w.find('[data-testid="kds-card-suite-777"]').text()).toContain('1 produit de plus');
        w.unmount();
    });

    it('rien n\'est signalé quand toute la commande tient dans la carte', async () => {
        const w = carte();
        mettreEnPage(w, { visible: 400 });
        w.vm.mesurerProduitsCaches();
        await nextTick();
        expect(w.find('.kds-card__suite').exists()).toBe(false);
        w.unmount();
    });

    it('le bandeau disparaît une fois arrivé en bas de la carte', async () => {
        const w = carte();
        mettreEnPage(w, { visible: 250 });
        w.vm.mesurerProduitsCaches();
        await nextTick();
        expect(w.find('.kds-card__suite').exists()).toBe(true);

        mettreEnPage(w, { visible: 250, defile: 150 });
        w.vm.mesurerProduitsCaches();
        await nextTick();
        expect(w.find('.kds-card__suite').exists()).toBe(false);
        w.unmount();
    });

    it('toucher le bandeau fait défiler la carte, sans valider la commande', async () => {
        const w = carte();
        const corps = mettreEnPage(w, { visible: 250 });
        corps.scrollBy = vi.fn();
        w.vm.mesurerProduitsCaches();
        await nextTick();

        await w.find('.kds-card__suite').trigger('click');
        expect(corps.scrollBy).toHaveBeenCalledTimes(1);
        expect(corps.scrollBy.mock.calls[0][0].top).toBeGreaterThan(0);
        expect(w.emitted('ready')).toBeUndefined();
        w.unmount();
    });
});
