/**
 * Kiosk rupture UX (P2-B) :
 * - stock-unavailable card keeps product visible
 * - rupture badge is visible
 * - add button / card click are blocked (openProduct not called)
 */

import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { createStore } from 'vuex';
import { createI18n } from 'vue-i18n';

import KioskCategoriesComponent from '../../resources/js/components/frontend/kiosk/KioskCategoriesComponent.vue';
import frMessages from '../../resources/js/languages/fr.json';

function makeStore(overrides = {}) {
  return createStore({
    modules: {
      kioskMenu: {
        namespaced: true,
        state: () => ({ kioskSandwichSubcolumn: null }),
        getters: {
          categories: () => overrides.categories || [],
          allItems: () => overrides.allItems || [],
          selectedCategoryId: () => overrides.selectedCategoryId || null,
          loading: () => overrides.loading || false,
          isStale: () => false,
          fromCache: () => overrides.fromCache || false,
          sidebarCategories: () => overrides.sidebarCategories || overrides.categories || [],
          kioskCatalogItems: () => overrides.kioskCatalogItems || [],
        },
        actions: {
          fetchMenu: vi.fn().mockResolvedValue(),
          selectKioskCategory: vi.fn(),
        },
      },
      kioskCart: {
        namespaced: true,
        state: () => ({ branchId: 1, kioskToken: 'test-token' }),
        getters: {
          count: () => overrides.cartCount || 0,
          total: () => overrides.cartTotal || 0,
          isEmpty: () => (overrides.cartCount || 0) === 0,
        },
        actions: {
          addItem: vi.fn(),
          reset: vi.fn(),
        },
      },
      kioskFilter: {
        namespaced: true,
        getters: {
          hydrated: () => false,
          activeFilters: () => [],
        },
        actions: {
          init: vi.fn(),
          toggle: vi.fn(),
        },
      },
      frontendItem: {
        namespaced: true,
        actions: {
          details: vi.fn().mockResolvedValue({ data: { data: { id: 1, name: 'Mock' } } }),
        },
      },
    },
  });
}

function makeI18n() {
  return createI18n({
    legacy: false,
    locale: 'fr',
    fallbackLocale: 'fr',
    messages: { fr: frMessages },
  });
}

describe('kioskRuptureUx', () => {
  it('unavailable tile stays visible, displays rupture badge, and does not open wizard', async () => {
    const categories = [{ id: 1, name: 'Tacos', kioskRowKey: 'tacos' }];
    const items = [
      {
        id: 42,
        name: 'Tacos Classique',
        convert_price: 8.5,
        is_available: false,
        unavailable_reason: 'stock_rupture',
      },
    ];

    const store = makeStore({
      categories,
      sidebarCategories: categories,
      selectedCategoryId: 1,
      kioskCatalogItems: items,
      allItems: items,
    });

    const wrapper = mount(KioskCategoriesComponent, {
      global: {
        plugins: [store, makeI18n()],
        mocks: {
          $router: { push: vi.fn(), replace: vi.fn() },
          $route: { query: {}, params: {} },
          showToast: vi.fn(),
        },
        stubs: {
          KioskWizardComponent: true,
          transition: false,
        },
      },
    });

    const card = wrapper.find('[data-testid="kiosk-product-card-42"]');
    const addBtn = wrapper.find('[data-testid="kiosk-product-add-42"]');
    const badge = wrapper.find('[data-testid="kiosk-product-badge-42"]');
    const openProduct = vi.spyOn(wrapper.vm, 'openProduct');

    expect(card.exists()).toBe(true);
    expect(card.attributes('role')).toBe('listitem');
    expect(card.attributes('aria-disabled')).toBe('true');
    expect(card.attributes('tabindex')).toBeUndefined();
    expect(addBtn.attributes('disabled')).toBeDefined();
    expect(badge.exists()).toBe(true);
    // [2026-11-22 propriétaire] « Victime de son succès » à la place d'« Épuisé » (clé propre à la borne).
    expect(badge.text()).toBe('Victime de son succès');
    expect(badge.classes()).toContain('kiosk-product-badge--sold-out');
    // Un code technique du serveur n'est pas un texte pour le client : « De retour très vite ».
    const note = wrapper.find('[data-testid="kiosk-product-soldout-note-42"]');
    expect(note.text()).toBe('De retour très vite');
    expect(card.attributes('title')).toBe('Victime de son succès — De retour très vite');
    expect(wrapper.text()).not.toContain('stock_rupture');

    await card.trigger('click');
    await addBtn.trigger('click');
    await wrapper.vm.$nextTick();

    expect(openProduct).not.toHaveBeenCalled();
  });

  // [2026-11-22] L'API envoie `availability_reason` (SimpleItemResource) ; l'écran lisait
  // `unavailable_reason`, jamais servi : la raison tapée par l'équipe ne s'affichait jamais.
  it('shows the reason typed by staff (availability_reason) instead of the default line', async () => {
    const categories = [{ id: 1, name: 'Tacos', kioskRowKey: 'tacos' }];
    const items = [
      { id: 7, name: 'Tacos Classique', convert_price: 8.5, is_available: false, availability_reason: 'Retour vendredi soir' },
      { id: 8, name: 'Tacos Poulet', convert_price: 8.5, is_available: false, availability_reason: 'catalog_inactive' },
      { id: 9, name: 'Tacos Boeuf', convert_price: 8.5, is_available: true, availability_reason: null },
    ];
    const store = makeStore({ categories, sidebarCategories: categories, selectedCategoryId: 1, kioskCatalogItems: items, allItems: items });
    const wrapper = mount(KioskCategoriesComponent, {
      global: {
        plugins: [store, makeI18n()],
        mocks: { $router: { push: vi.fn(), replace: vi.fn() }, $route: { query: {}, params: {} }, showToast: vi.fn() },
        stubs: { KioskWizardComponent: true, transition: false },
      },
    });

    expect(wrapper.find('[data-testid="kiosk-product-badge-7"]').text()).toBe('Victime de son succès');
    expect(wrapper.find('[data-testid="kiosk-product-soldout-note-7"]').text()).toBe('Retour vendredi soir');
    expect(wrapper.find('[data-testid="kiosk-product-card-7"]').attributes('title')).toBe('Victime de son succès — Retour vendredi soir');
    // Code technique : jamais montré au client.
    expect(wrapper.find('[data-testid="kiosk-product-soldout-note-8"]').text()).toBe('De retour très vite');
    // Produit disponible : ni ligne de rupture, ni pastille de rupture, bouton actif.
    expect(wrapper.find('[data-testid="kiosk-product-soldout-note-9"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="kiosk-product-add-9"]').attributes('disabled')).toBeUndefined();
    expect(wrapper.find('[data-testid="kiosk-product-add-7"]').attributes('disabled')).toBeDefined();
  });
});
