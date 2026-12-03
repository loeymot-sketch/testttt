/**
 * [LIVRAISONS CAISSE 2026-12-01 · propriétaire] Trois demandes, après 43 livraisons restées bloquées :
 *   1. « il n'y a pas de livreur » : la caisse doit le DIRE (bouton « Parti » grisé, aucune explication) ;
 *   2. « ceux qui sont partis ne doivent plus charger mon écran » : « En route » repliée, à ouvrir pour le suivi ;
 *   3. « s'il y a les deux (espèces et carte), il faut déclarer les deux ».
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { mount, flushPromises } from '@vue/test-utils';
import axios from 'axios';
import PosLivraisonsPanel from '../../resources/js/components/admin/pos/PosLivraisonsPanel.vue';

vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../resources/js/services/alertService', () => ({ default: { success: vi.fn(), error: vi.fn() } }));

const arret = (id, extra = {}) => ({
    id, order_id: 100 + id, order_number: `A${id}`, queue_number: id, order_status: 8, delivered_at: null, cancelled: false,
    left_at: null, amount_due: 27.5, collect_method: 'cash', delivery_boy_id: 7, courier: 'Sam', dispatch: 'own', ...extra,
});

async function monter({ stops, couriers = [{ id: 7, name: 'Sam' }] }) {
    axios.get.mockResolvedValue({ data: { couriers, data: [{ wave_at: '2026-12-01 19:30:00', time: '19:30', stops }] } });
    const w = mount(PosLivraisonsPanel, { props: { deliveryEnabled: true } });
    await flushPromises();
    return w;
}

const t = (w, id) => w.find(`[data-testid="${id}"]`);

beforeEach(() => {
    axios.get.mockReset();
    axios.post.mockReset();
    axios.post.mockResolvedValue({ data: { collected: 27.5 } });
});

describe('Aucun livreur enregistré — la caisse le dit', () => {
    it('affiche une alerte avec le lien pour en créer un', async () => {
        const w = await monter({ stops: [arret(1, { delivery_boy_id: null, courier: null })], couriers: [] });
        const alerte = t(w, 'pos-livraisons-sans-livreur');
        expect(alerte.exists()).toBe(true);
        expect(alerte.find('a').attributes('href')).toBe('/admin/delivery-boys');
    });

    it('pas d\'alerte quand un livreur existe', async () => {
        const w = await monter({ stops: [arret(1)] });
        expect(t(w, 'pos-livraisons-sans-livreur').exists()).toBe(false);
    });
});

describe('Commandes parties — repliées pour ne pas charger la caisse', () => {
    it('« En route » est fermée par défaut et s\'ouvre pour le suivi', async () => {
        const w = await monter({ stops: [arret(1), arret(2, { left_at: '2026-12-01 19:31:00', order_status: 10 })] });
        expect(t(w, 'pos-livraison-1').exists()).toBe(true);
        expect(t(w, 'pos-livraison-2').exists()).toBe(false);
        const entete = t(w, 'pos-livraisons-suivi');
        expect(entete.text()).toContain('En route (1)');
        await entete.trigger('click');
        expect(t(w, 'pos-livraison-2').exists()).toBe(true);
    });

    it('repliée, elle dit encore combien d\'argent est dehors', async () => {
        const w = await monter({ stops: [arret(2, { left_at: '2026-12-01 19:31:00', order_status: 10 })] });
        expect(t(w, 'pos-livraisons-suivi').text()).toContain('27,50 €');
    });
});

describe('Remise réglée avec les deux moyens', () => {
    async function ouvrirLesDeux() {
        const w = await monter({ stops: [arret(2, { left_at: '2026-12-01 19:31:00', order_status: 10 })] });
        await t(w, 'pos-livraisons-suivi').trigger('click');
        await t(w, 'pos-livraison-livree-2').trigger('click');
        await t(w, 'pos-livraison-moyen-deux-2').trigger('click');
        return w;
    }

    it('on saisit les espèces, la carte reçoit le reste, et les DEUX sont envoyés', async () => {
        const w = await ouvrirLesDeux();
        await t(w, 'pos-livraison-especes-2').setValue('10,00');
        expect(t(w, 'pos-livraison-carte-2').text()).toContain('17,50 €');
        await t(w, 'pos-livraison-deux-valider-2').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith(
            'admin/pos-delivery/stops/deliver',
            { stop_id: 2, payments: [{ mode: 'cash', amount: 10 }, { mode: 'card', amount: 17.5 }] },
            expect.anything(),
        );
    });

    it.each(['', '0', '27,50', '30', 'abc', '10,005'])('la saisie « %s » ne peut pas être validée', async (saisie) => {
        const w = await ouvrirLesDeux();
        await t(w, 'pos-livraison-especes-2').setValue(saisie);
        expect(t(w, 'pos-livraison-deux-valider-2').attributes('disabled')).toBeDefined();
    });
});

describe('Boissons et changement de livreur', () => {
    it('la ligne affiche les boissons de la commande, pour les remettre avec le sac', async () => {
        const w = await monter({ stops: [arret(1, { drinks: [{ qty: 2, name: 'Coca-Cola 33cl' }, { qty: 1, name: 'Fanta' }] })] });
        expect(t(w, 'pos-livraison-boissons-1').text()).toContain('2× Coca-Cola 33cl · 1× Fanta');
    });

    it('pas de ligne boissons quand la commande n\'en a pas', async () => {
        const w = await monter({ stops: [arret(1, { drinks: [] })] });
        expect(t(w, 'pos-livraison-boissons-1').exists()).toBe(false);
    });

    it('« Livrée par » envoie le livreur choisi, qui peut être un autre que celui désigné', async () => {
        const w = await monter({
            stops: [arret(2, { left_at: '2026-12-01 19:31:00', order_status: 10, amount_due: 0, collect_method: 'paid_online' })],
            couriers: [{ id: 7, name: 'Sam' }, { id: 9, name: 'Sous-traitant' }],
        });
        await t(w, 'pos-livraisons-suivi').trigger('click');
        await t(w, 'pos-livraison-livre-par-2').setValue('9');
        await t(w, 'pos-livraison-livree-2').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith('admin/pos-delivery/stops/deliver', { stop_id: 2, delivery_boy_id: 9 }, expect.anything());
    });

    it('sans choix, aucun livreur n\'est réattribué', async () => {
        const w = await monter({
            stops: [arret(2, { left_at: '2026-12-01 19:31:00', order_status: 10, amount_due: 0, collect_method: 'paid_online' })],
            couriers: [{ id: 7, name: 'Sam' }, { id: 9, name: 'Autre' }],
        });
        await t(w, 'pos-livraisons-suivi').trigger('click');
        await t(w, 'pos-livraison-livree-2').trigger('click');
        await flushPromises();
        expect(axios.post).toHaveBeenCalledWith('admin/pos-delivery/stops/deliver', { stop_id: 2 }, expect.anything());
    });
});
