/**
 * [LECTEUR EN PANNE 2026-12-06 · propriétaire « toujours erreur ticket illisible alors que c'est bien lisible »]
 * Quand le LECTEUR ne répond pas (modèle retiré, réseau), l'écran ne doit pas accuser la photo.
 */
import { describe, it, expect, vi } from "vitest";
import { mount } from "@vue/test-utils";

vi.mock("axios", () => ({ default: { post: vi.fn(), get: vi.fn() } }));
vi.mock("../../resources/js/services/alertService", () => ({ default: { error: vi.fn(), info: vi.fn(), success: vi.fn() } }));

import UberPhotoCaptureComponent from "../../resources/js/components/admin/uber/UberPhotoCaptureComponent.vue";

async function monter(capture) {
    const w = mount(UberPhotoCaptureComponent, { global: { stubs: { RouterLink: true } } });
    await w.setData({ capture });
    return w;
}

describe("Scan Uber — lecteur en panne ≠ ticket illisible", () => {
    it("une panne du lecteur dit que la photo n'est pas en cause, jamais « illisible »", async () => {
        const w = await monter({ status: "failed", panne_lecteur: true, erreur: "Le lecteur automatique ne répond pas — modele : erreur 404", lecteur: "openai" });
        const bloc = w.find('[data-testid="uber-photo-panne-lecteur"]');
        expect(bloc.exists()).toBe(true);
        expect(bloc.text()).toContain("votre photo n'est pas en cause");
        expect(w.find('[data-testid="uber-photo-failed"]').exists()).toBe(false);
        expect(w.text()).not.toContain("Ticket illisible");
    });

    it("un ticket vraiment vide reste « Ticket illisible »", async () => {
        const w = await monter({ status: "failed", panne_lecteur: false, erreur: "Aucune ligne lisible sur la photo.", lecteur: "openai" });
        expect(w.find('[data-testid="uber-photo-failed"]').text()).toContain("Ticket illisible");
        expect(w.find('[data-testid="uber-photo-panne-lecteur"]').exists()).toBe(false);
    });
});
