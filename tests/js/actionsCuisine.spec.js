// [CAISSE GÈRE TOUT 2026-11-22] « Ils ont oublié de la mettre prête » : la caisse marque prête par la route de l'écran cuisine.
import { describe, it, expect } from 'vitest';
import { marquerPreteEnCuisine } from '../../resources/js/support/actionsCuisine';

function fauxHttp() {
    const appels = [];
    return { appels, post: async (url, payload, opts) => { appels.push({ url, payload, cle: opts?.headers?.['X-Idempotency-Key'] }); return { status: 202 }; } };
}

describe('marquerPreteEnCuisine', () => {
    it('en préparation → prête, un seul appel, statut attendu transmis', async () => {
        const http = fauxHttp();
        await expect(marquerPreteEnCuisine(http, { id: 9, status: 7 })).resolves.toBe(8);
        expect(http.appels).toHaveLength(1);
        expect(http.appels[0].url).toBe('admin/kds-order/change-status/9');
        expect(http.appels[0].payload).toEqual({ id: 9, status: 8, expected_status: 7 });
        expect(http.appels[0].cle).toBeTruthy();
    });
    it('acceptée → en préparation → prête (la machine à états interdit le saut)', async () => {
        const http = fauxHttp();
        await marquerPreteEnCuisine(http, { id: 3, status: '4' });
        expect(http.appels.map((a) => [a.payload.expected_status, a.payload.status])).toEqual([[4, 7], [7, 8]]);
    });
    it('déjà prête : aucun appel', async () => {
        const http = fauxHttp();
        await marquerPreteEnCuisine(http, { id: 3, status: 8 });
        expect(http.appels).toHaveLength(0);
    });
    it('livrée ou annulée : refus, aucun appel', async () => {
        const http = fauxHttp();
        await expect(marquerPreteEnCuisine(http, { id: 3, status: 13 })).rejects.toThrow();
        await expect(marquerPreteEnCuisine(http, { id: 3, status: 16 })).rejects.toThrow();
        expect(http.appels).toHaveLength(0);
    });
    it('une erreur serveur remonte telle quelle (409 « modifiée ailleurs »)', async () => {
        const http = { post: async () => { const e = new Error('409'); e.response = { status: 409 }; throw e; } };
        await expect(marquerPreteEnCuisine(http, { id: 3, status: 7 })).rejects.toMatchObject({ response: { status: 409 } });
    });
});
