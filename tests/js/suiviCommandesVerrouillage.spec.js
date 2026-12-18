import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import axios from 'axios';
import { mount, flushPromises } from '@vue/test-utils';
import SuiviCommandesComponent from '../../resources/js/components/admin/suiviCommandes/SuiviCommandesComponent.vue';

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

const DONNEES = {
    resume: { valides: { nombre: 2, total: 41.5 }, annulees: { nombre: 1, total: 7.77 }, en_cours: { nombre: 0, total: 0 } },
    periodes: { jour: { libelle: 'Jour', du: '2026-12-10', au: '2026-12-10', nb_valides: 2, ca: 41.5, nb_annulees: 1, annule: 7.77, total: 49.27 } },
    jours: [], commandes: [], meta: { current_page: 1, last_page: 1, per_page: 40, total: 0 },
};

async function toucher(w, chiffres) {
    for (const c of chiffres) await w.find(`[data-testid="sc-key-${c}"]`).trigger('click');
}

describe('Suivi des commandes : verrouillage par code', () => {
    beforeEach(() => {
        vi.mocked(axios.get).mockReset();
        vi.mocked(axios.post).mockReset();
    });
    afterEach(() => vi.useRealTimers());

    it('verrouillé : aucune donnée dans la page, aucun appel de lecture', async () => {
        const w = mount(SuiviCommandesComponent);
        await flushPromises();
        expect(w.find('[data-testid="sc-lock"]').exists()).toBe(true);
        expect(w.find('[data-testid="sc-kpi-valides"]').exists()).toBe(false);
        expect(w.find('[data-testid="sc-periodes"]').exists()).toBe(false);
        expect(axios.get).not.toHaveBeenCalled();
        w.unmount();
    });

    it('un mauvais code affiche le message du serveur et reste verrouillé', async () => {
        vi.mocked(axios.post).mockRejectedValue({ response: { status: 422, data: { message: 'Code incorrect. Il reste 4 essais.' } } });
        const w = mount(SuiviCommandesComponent);
        await toucher(w, ['0', '0', '0', '0']);
        await w.find('[data-testid="sc-key-ok"]').trigger('click');
        await flushPromises();
        expect(w.find('[data-testid="sc-pin-error"]').text()).toContain('Il reste 4 essais');
        expect(w.find('[data-testid="sc-lock"]').exists()).toBe(true);
        expect(axios.get).not.toHaveBeenCalled();
        w.unmount();
    });

    it('le bon code ouvre l espace ; le jeton part dans l en-tête et jamais dans le stockage', async () => {
        vi.mocked(axios.post).mockResolvedValue({ data: { jeton: 'J'.repeat(48) } });
        vi.mocked(axios.get).mockResolvedValue({ data: DONNEES });
        const setItem = vi.spyOn(Storage.prototype, 'setItem');
        const w = mount(SuiviCommandesComponent);
        await toucher(w, ['6', '0', '4', '8']);
        await w.find('[data-testid="sc-key-ok"]').trigger('click');
        await flushPromises();

        expect(axios.post).toHaveBeenCalledWith('admin/suivi-commandes/deverrouiller', { pin: '6048' });
        expect(w.find('[data-testid="sc-lock"]').exists()).toBe(false);
        expect(w.find('[data-testid="sc-kpi-valides"]').text()).toContain('41,50');
        expect(axios.get.mock.calls[0][1].headers['X-Suivi-Token']).toBe('J'.repeat(48));
        expect(setItem).not.toHaveBeenCalled();
        w.unmount();
    });

    it('Verrouiller vide la page : plus aucun chiffre dans le DOM', async () => {
        vi.mocked(axios.post).mockResolvedValue({ data: { jeton: 'J'.repeat(48) } });
        vi.mocked(axios.get).mockResolvedValue({ data: DONNEES });
        const w = mount(SuiviCommandesComponent);
        await toucher(w, ['1', '2', '3', '4']);
        await w.find('[data-testid="sc-key-ok"]').trigger('click');
        await flushPromises();
        expect(w.html()).toContain('41,50');

        await w.find('[data-testid="sc-lock-btn"]').trigger('click');
        await flushPromises();
        expect(w.find('[data-testid="sc-lock"]').exists()).toBe(true);
        expect(w.html()).not.toContain('41,50');
        expect(w.html()).not.toContain('7,77');
        w.unmount();
    });

    it('une réponse 423 (session expirée) reverrouille et vide la page', async () => {
        vi.mocked(axios.post).mockResolvedValue({ data: { jeton: 'J'.repeat(48) } });
        vi.mocked(axios.get).mockResolvedValueOnce({ data: DONNEES }).mockRejectedValueOnce({ response: { status: 423 } });
        const w = mount(SuiviCommandesComponent);
        await toucher(w, ['1', '2', '3', '4']);
        await w.find('[data-testid="sc-key-ok"]').trigger('click');
        await flushPromises();
        await w.find('[data-testid="sc-refresh"]').trigger('click');
        await flushPromises();
        expect(w.find('[data-testid="sc-lock"]').exists()).toBe(true);
        expect(w.html()).not.toContain('41,50');
        expect(w.find('[data-testid="sc-pin-error"]').text()).toContain('Session expirée');
        w.unmount();
    });

    it('trop d essais : les touches sont désactivées', async () => {
        vi.mocked(axios.post).mockRejectedValue({ response: { status: 429, data: { message: "Trop d'essais. Réessayez dans 10 min." } } });
        const w = mount(SuiviCommandesComponent);
        await toucher(w, ['9', '9', '9', '9']);
        await w.find('[data-testid="sc-key-ok"]').trigger('click');
        await flushPromises();
        expect(w.find('[data-testid="sc-pin-error"]').text()).toContain('Trop d');
        expect(w.find('[data-testid="sc-key-5"]').attributes('disabled')).toBeDefined();
        w.unmount();
    });
});
