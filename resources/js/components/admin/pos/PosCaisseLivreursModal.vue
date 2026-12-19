<template>
    <Teleport to="body">
        <div class="cl" role="dialog" aria-modal="true" aria-labelledby="cl-titre" data-testid="pos-caisse-livreurs" @click.self="$emit('close')">
            <div class="cl__carte">
                <header class="cl__tete">
                    <h2 id="cl-titre" class="cl__titre">💶 Caisse des livreurs</h2>
                    <button type="button" class="cl__fermer" data-testid="pos-cl-fermer" @click="$emit('close')">Fermer</button>
                </header>

                <p v-if="erreur" class="cl__erreur" role="alert" data-testid="pos-cl-erreur">{{ erreur }}</p>
                <p v-if="!charge" class="cl__vide">Chargement…</p>
                <p v-else-if="!services.length" class="cl__vide" data-testid="pos-cl-vide">Aucun service livreur ouvert ni à valider.</p>

                <section v-for="s in services" :key="s.session_id" class="cl__service" :data-testid="`pos-cl-${s.session_id}`">
                    <div class="cl__nom">
                        <b>{{ s.name || 'Livreur' }}</b>
                        <span class="cl__etat" :class="`cl__etat--${s.status}`">{{ libelleEtat(s.status) }}</span>
                        <span v-if="s.pending_to_collect && s.pending_to_collect.count" class="cl__alerte">
                            {{ s.pending_to_collect.count }} en route à encaisser ({{ prix(s.pending_to_collect.amount) }})
                        </span>
                    </div>

                    <div class="cl__tuiles">
                        <div class="cl__tuile"><span>Espèces</span><b>{{ prix(s.by_mode.cash.amount) }}</b></div>
                        <div class="cl__tuile"><span>Carte</span><b>{{ prix(s.by_mode.card.amount) }}</b></div>
                        <div class="cl__tuile"><span>Titres</span><b>{{ prix(s.by_mode.meal_voucher.amount) }}</b></div>
                    </div>

                    <p class="cl__calcul" :data-testid="`pos-cl-attendu-${s.session_id}`">
                        Espèces attendues sur lui : <b>{{ prix(s.expected_cash) }}</b>
                        <span class="cl__detail">(fond {{ prix(s.opening_amount) }} + espèces {{ prix(s.by_mode.cash.amount) }} − paie {{ prix(s.pay_total) }} − rendu {{ prix(s.handed_over_total) }})</span>
                    </p>

                    <ul v-if="s.settlement.length" class="cl__lignes">
                        <li v-for="m in s.settlement" :key="m.id" class="cl__ligne">
                            <span>{{ m.label }} · {{ heure(m.at) }}<template v-if="m.type === 'driver_pay' && nettoye(m.notes)"> · {{ nettoye(m.notes) }}</template></span>
                            <b>− {{ prix(m.amount) }}</b>
                            <button
                                v-if="!m.confirmed"
                                type="button"
                                class="cl__petit"
                                :disabled="enCours"
                                :data-testid="`pos-cl-confirmer-${m.id}`"
                                @click="agir(`admin/pos-delivery/cash/movements/${m.id}/confirm`, {})"
                            >✔ Confirmer reçu</button>
                        </li>
                    </ul>

                    <!-- Service ouvert : payer, recevoir, clôturer à sa place -->
                    <div v-if="s.status === 'open'" class="cl__actions">
                        <div class="cl__saisie">
                            <input v-model="saisie[s.session_id + ':pay']" class="cl__montant" inputmode="decimal" placeholder="Paie €" :data-testid="`pos-cl-paie-${s.session_id}`" />
                            <input v-model="notes[s.session_id]" class="cl__note" maxlength="120" placeholder="Note (facultatif)" />
                            <button type="button" class="cl__bouton" :disabled="enCours || !valide(saisie[s.session_id + ':pay'])" :data-testid="`pos-cl-payer-${s.session_id}`" @click="agir(`admin/pos-delivery/cash/${s.session_id}/pay`, { amount: nombre(saisie[s.session_id + ':pay']), note: notes[s.session_id] || '' }, s.session_id + ':pay')">Payer le livreur</button>
                        </div>
                        <div class="cl__saisie">
                            <input v-model="saisie[s.session_id + ':rec']" class="cl__montant" inputmode="decimal" placeholder="Reçu €" :data-testid="`pos-cl-recu-${s.session_id}`" />
                            <button type="button" class="cl__bouton" :disabled="enCours || !valide(saisie[s.session_id + ':rec'])" :data-testid="`pos-cl-recevoir-${s.session_id}`" @click="agir(`admin/pos-delivery/cash/${s.session_id}/receive`, { amount: nombre(saisie[s.session_id + ':rec']) }, s.session_id + ':rec')">Argent reçu du livreur</button>
                        </div>
                        <div class="cl__saisie">
                            <input v-model="saisie[s.session_id + ':cpt']" class="cl__montant" inputmode="decimal" placeholder="Comptées €" :data-testid="`pos-cl-comptees-${s.session_id}`" />
                            <input v-model="saisie[s.session_id + ':gar']" class="cl__montant" inputmode="decimal" placeholder="Gardées €" :data-testid="`pos-cl-gardees-${s.session_id}`" />
                            <button type="button" class="cl__bouton cl__bouton--sombre" :disabled="enCours || !valide(saisie[s.session_id + ':cpt'], true)" :data-testid="`pos-cl-cloturer-${s.session_id}`" @click="cloturer(s)">Clôturer à sa place</button>
                        </div>
                    </div>

                    <!-- Service clôturé : écart, puis validation -->
                    <div v-else-if="s.status === 'closed'" class="cl__actions">
                        <p class="cl__calcul" :data-testid="`pos-cl-ecart-${s.session_id}`">
                            Comptées {{ prix(s.counted_cash) }} · écart <b :class="classeEcart(s.variance)">{{ signe(s.variance) }}</b>
                            <template v-if="s.kept_amount"> · monnaie gardée {{ prix(s.kept_amount) }} (reportée)</template>
                        </p>
                        <div class="cl__saisie">
                            <input v-if="Math.abs(Number(s.variance)) >= 0.01" v-model="notes[s.session_id]" class="cl__note" maxlength="255" placeholder="Motif de l'écart" :data-testid="`pos-cl-motif-${s.session_id}`" />
                            <button type="button" class="cl__bouton cl__bouton--ok" :disabled="enCours || s.handover_pending.count > 0" :data-testid="`pos-cl-valider-${s.session_id}`" @click="agir(`admin/pos-delivery/cash/${s.session_id}/validate`, { variance_reason: notes[s.session_id] || '' })">
                                ✅ Valider la caisse
                            </button>
                        </div>
                        <p v-if="s.handover_pending.count > 0" class="cl__detail">Confirmez d'abord l'argent rendu ({{ prix(s.handover_pending.amount) }}).</p>
                    </div>
                </section>
            </div>
        </div>
    </Teleport>
</template>

<script>
import axios from 'axios';
import { buildIdempotencyHeaders } from '../../../helpers/idempotencyHeaders';

export default {
    name: 'PosCaisseLivreursModal',
    emits: ['close'],
    data() {
        return { services: [], charge: false, enCours: false, erreur: '', saisie: {}, notes: {} };
    },
    mounted() {
        this.charger();
    },
    methods: {
        prix(n) { return `${Number(n || 0).toFixed(2).replace('.', ',')} €`; },
        signe(n) { const v = Number(n || 0); return `${v > 0 ? '+' : v < 0 ? '−' : ''}${this.prix(Math.abs(v))}`; },
        classeEcart(n) { const v = Number(n || 0); return v > 0.004 ? 'cl__pos' : v < -0.004 ? 'cl__neg' : ''; },
        heure(at) { return at ? String(at).slice(11, 16) : ''; },
        nettoye(note) { return String(note ?? '').replace(/^(Paie du livreur|Reçu du livreur)( — )?/, ''); },
        libelleEtat(e) { return e === 'open' ? 'Service ouvert' : e === 'closed' ? 'Clôturé — à valider' : 'Validé'; },
        /** « 12,5 » / « 12.50 » → nombre ; null si illisible. `zeroOk` : 0 accepté (espèces comptées = 0). */
        nombre(v) {
            const t = String(v ?? '').trim().replace(',', '.');
            return /^\d+(\.\d{1,2})?$/.test(t) ? Number(t) : null;
        },
        valide(v, zeroOk = false) {
            const n = this.nombre(v);
            return n !== null && (zeroOk ? n >= 0 : n >= 0.01);
        },
        async charger() {
            try {
                const res = await axios.get('admin/pos-delivery/cash');
                this.services = Array.isArray(res?.data?.data) ? res.data.data : [];
                this.erreur = '';
            } catch (e) {
                this.erreur = e?.response?.data?.message || 'Impossible de charger les caisses des livreurs.';
            } finally {
                this.charge = true;
            }
        },
        /** Une écriture : la réponse porte l'état à jour du service concerné. */
        async agir(url, payload, viderCle = null) {
            this.enCours = true;
            this.erreur = '';
            try {
                const res = await axios.post(url, payload, { headers: buildIdempotencyHeaders(payload) });
                const maj = res?.data?.data;
                if (maj?.session_id) {
                    this.services = this.services.map((s) => (s.session_id === maj.session_id ? maj : s));
                }
                if (viderCle) this.saisie = { ...this.saisie, [viderCle]: '' };
                await this.charger();
            } catch (e) {
                this.erreur = e?.response?.data?.message || 'Opération refusée.';
            } finally {
                this.enCours = false;
            }
        },
        cloturer(s) {
            const compte = this.nombre(this.saisie[`${s.session_id}:cpt`]);
            const gardee = this.nombre(this.saisie[`${s.session_id}:gar`]);
            const payload = { counted_cash: compte };
            if (gardee) payload.kept_cash = gardee;
            return this.agir(`admin/pos-delivery/cash/${s.session_id}/close`, payload);
        },
    },
};
</script>

<style scoped>
.cl { position: fixed; inset: 0; z-index: 70; background: rgba(0, 0, 0, 0.55); display: flex; align-items: center; justify-content: center; padding: 10px; }
.cl__carte { background: #fff; border-radius: 14px; padding: 14px; width: min(760px, 100%); max-height: 94vh; overflow-y: auto; display: flex; flex-direction: column; gap: 10px; }
.cl__tete { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.cl__titre { margin: 0; font-size: 18px; font-weight: 800; }
.cl__fermer { min-height: 36px; padding: 0 14px; border: 1px solid #D1D5DB; border-radius: 8px; background: #fff; font-weight: 700; cursor: pointer; font-family: inherit; }
.cl__vide { margin: 0; color: #6B7280; font-style: italic; }
.cl__erreur { margin: 0; padding: 8px 10px; border-radius: 8px; background: #FEF2F2; color: #991B1B; font-weight: 700; font-size: 13px; }
.cl__service { border: 1px solid #E5E7EB; border-radius: 10px; padding: 10px; display: flex; flex-direction: column; gap: 8px; background: #FAFAFA; }
.cl__nom { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 15px; }
.cl__etat { font-size: 12px; font-weight: 800; border-radius: 999px; padding: 2px 8px; background: #E5E7EB; }
.cl__etat--open { background: #DCFCE7; color: #166534; }
.cl__etat--closed { background: #FEF3C7; color: #92400E; }
.cl__alerte { font-size: 12px; font-weight: 800; color: #B91C1C; }
.cl__tuiles { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; }
.cl__tuile { background: #fff; border: 1px solid #E5E7EB; border-radius: 8px; padding: 6px; text-align: center; display: flex; flex-direction: column; font-size: 12px; color: #6B7280; }
.cl__tuile b { font-size: 16px; color: #111827; }
.cl__calcul { margin: 0; font-size: 14px; }
.cl__detail { font-size: 12px; color: #6B7280; }
.cl__lignes { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 4px; }
.cl__ligne { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; font-size: 13px; background: #fff; border: 1px solid #E5E7EB; border-radius: 8px; padding: 4px 8px; }
.cl__petit { min-height: 32px; padding: 0 10px; border: 2px solid #16A34A; border-radius: 8px; background: #fff; color: #166534; font-weight: 800; font-size: 12px; cursor: pointer; font-family: inherit; }
.cl__actions { display: flex; flex-direction: column; gap: 6px; }
.cl__saisie { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.cl__montant { width: 100px; height: 40px; border: 2px solid #D1D5DB; border-radius: 8px; padding: 0 8px; font-size: 14px; font-weight: 700; text-align: right; }
.cl__note { flex: 1 1 140px; height: 40px; border: 1px solid #D1D5DB; border-radius: 8px; padding: 0 8px; font-size: 13px; }
.cl__bouton { min-height: 40px; padding: 0 12px; border: 2px solid #D1D5DB; border-radius: 8px; background: #fff; font-weight: 800; font-size: 13px; cursor: pointer; font-family: inherit; }
.cl__bouton--sombre { background: #1A1A1A; color: #fff; border-color: #1A1A1A; }
.cl__bouton--ok { background: #15803D; color: #fff; border-color: #15803D; }
.cl__bouton:disabled, .cl__petit:disabled { opacity: 0.5; cursor: not-allowed; }
.cl__pos { color: #1D4ED8; }
.cl__neg { color: #B91C1C; }
</style>
