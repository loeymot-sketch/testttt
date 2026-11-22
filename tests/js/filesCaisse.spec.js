// [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] « Les commandes à encaisser de la borne À PART, les commandes par téléphone à
// part » ; une livraison partie ne reste plus « prête ». Ces règles décident de ce qu'un employé SANS formation voit à l'accueil.
import { describe, it, expect } from 'vitest';
import {
    estBorne,
    partagerAEncaisser,
    etapesLivraison,
    commandesSuiviesEnLivraison,
    libelleEncaissement,
} from '../../resources/js/support/filesCaisse';

describe('estBorne — même règle que CounterCollectQueue', () => {
    it('source kiosk = borne', () => {
        expect(estBorne({ source_surface: 'kiosk', order_type: 25 })).toBe(true);
        expect(estBorne({ source_surface: 'KIOSK', order_type: 10 })).toBe(true);
    });
    it('téléphone, comptoir différé et site ne sont PAS la borne, quel que soit le type', () => {
        expect(estBorne({ source_surface: 'phone', order_type: 10 })).toBe(false);
        expect(estBorne({ source_surface: 'pos', order_type: 10 })).toBe(false);
        expect(estBorne({ source_surface: 'web', order_type: 10 })).toBe(false);
    });
    it('donnée héritée sans source : le type borne / à emporter fait foi', () => {
        expect(estBorne({ source_surface: null, order_type: 25 })).toBe(true);
        expect(estBorne({ order_type: 10 })).toBe(true);
        expect(estBorne({ source_surface: '', order_type: 5 })).toBe(false);
    });
});

describe('partagerAEncaisser', () => {
    it('coupe la file en deux sans perdre ni réordonner', () => {
        const file = [
            { id: 1, source_surface: 'kiosk' },
            { id: 2, source_surface: 'phone' },
            { id: 3, source_surface: 'kiosk' },
            { id: 4, source_surface: 'web' },
            null,
        ];
        const { borne, autres } = partagerAEncaisser(file);
        expect(borne.map((c) => c.id)).toEqual([1, 3]);
        expect(autres.map((c) => c.id)).toEqual([2, 4]);
    });
    it('supporte une entrée absente', () => {
        expect(partagerAEncaisser(undefined)).toEqual({ borne: [], autres: [] });
    });
});

const planche = [
    {
        wave_at: '2026-11-22 19:30:00', time: '19:30', is_today: true,
        stops: [
            { id: 11, order_id: 101, order_status: 7, left_at: null, delivered_at: null, cancelled: false, dispatch: 'own' },
            { id: 12, order_id: 102, order_status: 8, left_at: null, delivered_at: null, cancelled: false, dispatch: 'own' },
            { id: 13, order_id: 103, order_status: 10, left_at: '2026-11-22 19:31:00', delivered_at: null, cancelled: false, dispatch: 'own' },
            { id: 14, order_id: 104, order_status: 13, left_at: '2026-11-22 19:31:00', delivered_at: '2026-11-22 19:50:00', dispatch: 'own' },
            { id: 15, order_id: 105, order_status: 16, left_at: null, delivered_at: null, cancelled: true, dispatch: 'own' },
            { id: 16, order_id: 106, order_status: 8, left_at: null, delivered_at: null, cancelled: false, dispatch: 'uber' },
        ],
    },
    {
        wave_at: '2026-11-22 19:00:00', time: '19:00', is_today: true,
        stops: [{ id: 21, order_id: 201, order_status: 8, left_at: null, delivered_at: null, cancelled: false, dispatch: 'own' }],
    },
];

describe('etapesLivraison', () => {
    it('range chaque arrêt vivant dans son étape, plus ancienne tournée d\'abord', () => {
        const e = etapesLivraison(planche);
        expect(e.cuisine.map((s) => s.id)).toEqual([11]);
        expect(e.aPartir.map((s) => s.id)).toEqual([21, 12, 16]);
        expect(e.enRoute.map((s) => s.id)).toEqual([13]);
    });
    it('remise ou annulée : nulle part', () => {
        const ids = Object.values(etapesLivraison(planche)).flat().map((s) => s.id);
        expect(ids).not.toContain(14);
        expect(ids).not.toContain(15);
    });
    it('un arrêt Uber est marqué (la caisse n\'agit pas à la place du coursier)', () => {
        const uber = etapesLivraison(planche).aPartir.find((s) => s.id === 16);
        expect(uber.uber).toBe(true);
        expect(uber.time).toBe('19:30');
    });
    it('sans planche', () => {
        expect(etapesLivraison(null)).toEqual({ cuisine: [], aPartir: [], enRoute: [] });
    });
});

describe('commandesSuiviesEnLivraison', () => {
    it('nos livraisons non remises quittent « Prêt à livrer » ; Uber et remises y restent étrangères', () => {
        const ids = commandesSuiviesEnLivraison(planche);
        expect([...ids].sort()).toEqual([101, 102, 103, 105, 201]);
        expect(ids.has(106)).toBe(false);
        expect(ids.has(104)).toBe(false);
    });
});

describe('libelleEncaissement', () => {
    it('dit le montant et le moyen, ou que c\'est payé', () => {
        expect(libelleEncaissement({ amount_due: 27.5, collect_method: 'cash' })).toBe('27,50 € espèces à encaisser');
        expect(libelleEncaissement({ amount_due: 12, collect_method: 'meal_voucher' })).toBe('12,00 € titre-restaurant à encaisser');
        expect(libelleEncaissement({ amount_due: 0, collect_method: 'none' })).toBe('Déjà payée');
    });
});
