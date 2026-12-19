/**
 * [CAISSE LIVREUR 2026-12-01 · propriétaire] La caisse voit l'argent de chaque livreur (paie, argent rendu, monnaie gardée) et le valide ;
 * elle affiche un QR d'accès que le livreur scanne.
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import axios from 'axios';
import PosCaisseLivreursModal from '../../resources/js/components/admin/pos/PosCaisseLivreursModal.vue';
import PosAccesLivreurModal from '../../resources/js/components/admin/pos/PosAccesLivreurModal.vue';

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

const service = (extra = {}) => ({
    session_id: 5, name: 'Sam', status: 'open', opening_amount: 0, expected_cash: 25, pay_total: 15, handed_over_total: 0,
    by_mode: { cash: { amount: 40, count: 1 }, card: { amount: 20, count: 1 }, meal_voucher: { amount: 0, count: 0 } },
    handover_pending: { count: 0, amount: 0 }, settlement: [], counted_cash: null, variance: null, kept_amount: null,
    pending_to_collect: { count: 0, amount: 0, orders: [] }, ...extra,
});
const monter = async (services) => {
    axios.get.mockResolvedValue({ data: { data: services } });
    const w = mount(PosCaisseLivreursModal, { global: { stubs: { Teleport: true } } });
    await flushPromises();
    return w;
};
const t = (w, id) => w.find(`[data-testid="${id}"]`);

beforeEach(() => { axios.get.mockReset(); axios.post.mockReset(); axios.post.mockResolvedValue({ data: { data: service() } }); });

describe('Caisse des livreurs', () => {
    it('montre ce que le livreur a encaissé par moyen et les espèces attendues sur lui', async () => {
        const w = await monter([service()]);
        expect(w.text()).toContain('40,00 €');
        expect(w.text()).toContain('20,00 €');
        expect(t(w, 'pos-cl-attendu-5').text()).toContain('25,00 €');
        expect(t(w, 'pos-cl-attendu-5').text()).toContain('paie 15,00 €');
    });

    it('verse la paie : le montant saisi part au serveur, avec sa note', async () => {
        const w = await monter([service()]);
        await t(w, 'pos-cl-paie-5').setValue('15,50');
        await w.find('.cl__note').setValue('soirée');
        await t(w, 'pos-cl-payer-5').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith('admin/pos-delivery/cash/5/pay', { amount: 15.5, note: 'soirée' }, expect.anything());
    });

    it.each(['', '0', 'abc', '1,234'])('la paie « %s » ne peut pas être envoyée', async (saisie) => {
        const w = await monter([service()]);
        await t(w, 'pos-cl-paie-5').setValue(saisie);
        expect(t(w, 'pos-cl-payer-5').attributes('disabled')).toBeDefined();
    });

    it('confirme l\'argent que le livreur dit avoir rendu', async () => {
        const w = await monter([service({ handover_pending: { count: 1, amount: 20 }, settlement: [{ id: 9, type: 'handover', label: 'Rendu au restaurant', amount: 20, at: '2026-12-01 20:00:00', confirmed: false }] })]);
        await t(w, 'pos-cl-confirmer-9').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith('admin/pos-delivery/cash/movements/9/confirm', {}, expect.anything());
    });

    it('clôture à sa place avec les espèces comptées et la monnaie gardée', async () => {
        const w = await monter([service()]);
        await t(w, 'pos-cl-comptees-5').setValue('5');
        await t(w, 'pos-cl-gardees-5').setValue('5');
        await t(w, 'pos-cl-cloturer-5').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith('admin/pos-delivery/cash/5/close', { counted_cash: 5, kept_cash: 5 }, expect.anything());
    });

    it('un service clôturé se valide, sauf tant qu\'un rendu reste à confirmer', async () => {
        const w = await monter([service({ status: 'closed', counted_cash: 5, variance: 0, handover_pending: { count: 1, amount: 20 }, settlement: [] })]);
        expect(t(w, 'pos-cl-valider-5').attributes('disabled')).toBeDefined();
        const w2 = await monter([service({ status: 'closed', counted_cash: 5, variance: 0 })]);
        await t(w2, 'pos-cl-valider-5').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith('admin/pos-delivery/cash/5/validate', { variance_reason: '' }, expect.anything());
    });

    it('affiche l\'erreur du serveur au lieu de l\'avaler', async () => {
        axios.post.mockRejectedValue({ response: { data: { message: 'Le livreur ne détient que 25,00 €.' } } });
        const w = await monter([service()]);
        await t(w, 'pos-cl-paie-5').setValue('99');
        await t(w, 'pos-cl-payer-5').trigger('click');
        await flushPromises();
        expect(t(w, 'pos-cl-erreur').text()).toContain('ne détient que 25,00 €');
    });
});

describe('Accès livreur par QR', () => {
    it('demande le QR du livreur choisi et l\'affiche', async () => {
        axios.post.mockResolvedValue({ data: { data: { name: 'Sam', qr_svg: '<svg data-x="1"></svg>', ttl_minutes: 15, url: 'https://x/livreur#acces=a' } } });
        const w = mount(PosAccesLivreurModal, { props: { couriers: [{ id: 7, name: 'Sam' }, { id: 9, name: 'Léa' }] }, global: { stubs: { Teleport: true } } });
        await t(w, 'pos-acces-livreur-choix').setValue('9');
        await t(w, 'pos-acces-generer').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith('admin/pos-delivery/couriers/9/access');
        expect(t(w, 'pos-acces-qr').attributes('src')).toMatch(/^data:image\/svg\+xml;utf8,%3Csvg/);
        expect(w.html()).not.toContain('v-html');
    });

    it('sans livreur, dit comment en créer un', () => {
        const w = mount(PosAccesLivreurModal, { props: { couriers: [] }, global: { stubs: { Teleport: true } } });
        expect(t(w, 'pos-acces-aucun').find('a').attributes('href')).toBe('/admin/delivery-boys');
    });

    it('un refus du serveur s\'affiche', async () => {
        axios.post.mockRejectedValue({ response: { data: { message: 'Ce livreur est désactivé.' } } });
        const w = mount(PosAccesLivreurModal, { props: { couriers: [{ id: 7, name: 'Sam' }] }, global: { stubs: { Teleport: true } } });
        await t(w, 'pos-acces-generer').trigger('click');
        await flushPromises();
        expect(t(w, 'pos-acces-erreur').text()).toContain('désactivé');
    });
});
