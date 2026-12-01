<template>
    <!--
      [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] Les livraisons, vues et pilotées DEPUIS LA CAISSE.

      « Il y avait une commande en livraison et ils ne savaient pas qu'elle attendait là depuis dix heures. Le livreur est parti
      avec : je veux confirmer à la caisse avec quel livreur, parce que le livreur ne se connecte pas sur son interface. »

      Trois étapes, dans l'ordre où la commande les traverse : 🍳 en cuisine → 🛎️ prête à partir → 🛵 en route. Une seule
      action par ligne, celle de l'étape : « Prête », « Parti avec … », « Livrée ». Le départ et la remise passent par
      `pos-delivery/stops/*` : la voie OFFICIELLE du livreur (NF525, argent rangé à son nom), avec une trace de qui l'a fait.
    -->
    <section
        class="lv"
        :class="{ 'lv--vide': total === 0, 'lv--retard': enRetard > 0 }"
        data-testid="pos-livraisons"
        :aria-label="`Livraisons (${total})`"
    >
        <header class="lv__tete">
            <h2 class="lv__titre">
                <span aria-hidden="true">🛵</span> Livraisons ({{ total }})
                <span v-if="enRetard > 0" class="lv__alerte" data-testid="pos-livraisons-retard">⚠ {{ enRetard }} en attente depuis plus d'1 h</span>
            </h2>
            <div class="lv__reglages">
                <button
                    type="button"
                    class="lv__pilule"
                    :class="deliveryEnabled ? 'lv__pilule--on' : 'lv__pilule--off'"
                    :disabled="toggleBusy"
                    data-testid="pos-delivery-toggle"
                    :aria-label="deliveryEnabled ? 'Suspendre la livraison' : 'Remettre la livraison'"
                    @click="$emit('toggle-delivery')"
                >
                    <template v-if="toggleArmed">{{ deliveryEnabled ? 'Confirmer : suspendre ?' : 'Confirmer : remettre ?' }}</template>
                    <template v-else>{{ deliveryEnabled ? 'Active — suspendre' : 'Suspendue — remettre' }}</template>
                </button>
                <button
                    type="button"
                    class="lv__pilule"
                    data-testid="pos-delivery-board-open"
                    @click="$emit('open-board')"
                >Tournées</button>
                <!-- Sans livraison, le panneau tient sur une ligne : ces deux boutons ne gardent alors que leur icône (le nom reste lu). -->
                <button type="button" class="lv__pilule" aria-label="Accès livreur" title="Accès livreur (QR)" data-testid="pos-acces-livreur-open" @click="modale = 'acces'">📱<span class="lv__lib"> Accès livreur</span></button>
                <button type="button" class="lv__pilule" aria-label="Caisse livreurs" title="Caisse livreurs" data-testid="pos-caisse-livreurs-open" @click="modale = 'caisse'">💶<span class="lv__lib"> Caisse livreurs</span></button>
            </div>
        </header>

        <!-- [LIVRAISONS CAISSE 2026-12-01] Sans compte livreur, « Parti » reste grisé et rien ne se solde : le dire, avec la
             marche à suivre. 43 livraisons sont restées bloquées cinq semaines faute de ce message. -->
        <p v-if="dernierChargement && couriers.length === 0 && total > 0" class="lv__sans-livreur" role="alert" data-testid="pos-livraisons-sans-livreur">
            Aucun livreur n'est enregistré : les livraisons ne peuvent ni partir ni être encaissées. Depuis le compte administrateur :
            <a href="/admin/delivery-boys">Ajouter un livreur</a>
        </p>

        <!-- [CAISSE COMPACTE 2026-11-24] Sans livraison, le panneau tient sur UNE ligne (titre + les deux réglages) :
             la phrase reste lue par les lecteurs d'écran, et la fraîcheur ne s'affiche que périmée (relevé de plus de
             deux minutes = panne, pas un moment calme). -->
        <p v-if="total === 0" class="lv__vide" data-testid="pos-livraisons-empty">
            <span class="lv__sr">Aucune livraison en cours.</span><span
                v-if="dernierChargement"
                class="lv__fraicheur"
                :class="{ 'lv__fraicheur--perimee': fraicheurPerimee }"
                data-testid="pos-livraisons-fraicheur"
            > {{ libelleFraicheur }}</span>
        </p>

        <template v-for="etape in etapesAffichees" :key="etape.id">
            <h3 class="lv__etape" :data-testid="`pos-livraisons-etape-${etape.id}`">
                <!-- [LIVRAISONS CAISSE 2026-12-01 · « ceux qui sont partis me chargent l'écran »] Repliée : une ligne, le suivi à la demande. -->
                <button
                    v-if="etape.id === 'enRoute'"
                    type="button"
                    class="lv__repli"
                    :aria-expanded="suiviOuvert ? 'true' : 'false'"
                    data-testid="pos-livraisons-suivi"
                    @click="suiviOuvert = !suiviOuvert"
                >
                    <span aria-hidden="true">{{ etape.icone }}</span> {{ etape.libelle }} ({{ etape.arrets.length }})
                    <span v-if="duEnRoute > 0" class="lv__repli-du">· {{ prix(duEnRoute) }} à encaisser</span>
                    <span class="lv__repli-action">{{ suiviOuvert ? 'Masquer' : 'Voir le suivi' }}</span>
                </button>
                <template v-else><span aria-hidden="true">{{ etape.icone }}</span> {{ etape.libelle }} ({{ etape.arrets.length }})</template>
            </h3>
            <ul v-if="etape.id !== 'enRoute' || suiviOuvert" class="lv__liste" role="list">
                <li
                    v-for="a in etape.arrets"
                    :key="a.id"
                    class="lv__ligne"
                    :class="{ 'lv__ligne--retard': attendDepuisLongtemps(a) }"
                    :data-testid="`pos-livraison-${a.id}`"
                >
                    <div class="lv__infos">
                        <span class="lv__num">N°{{ a.queue_number || a.order_number || a.order_id }}</span>
                        <span class="lv__heure" :title="'Tournée de ' + a.time">{{ a.is_today === false && a.day_label ? a.day_label + ' ' : '' }}{{ a.time }}</span>
                        <span v-if="a.customer" class="lv__client">👤 {{ a.customer }}</span>
                        <span class="lv__argent" :class="{ 'lv__argent--du': Number(a.amount_due) > 0 }">{{ encaissement(a) }}</span>
                        <span v-if="a.drinks && a.drinks.length" class="lv__boissons" :data-testid="`pos-livraison-boissons-${a.id}`">🥤 {{ boissons(a) }}</span>
                        <span v-if="a.address" class="lv__adresse">📍 {{ a.address }}</span>
                        <a v-if="a.phone" :href="'tel:' + a.phone" class="lv__tel">📞 {{ a.phone }}</a>
                        <span v-if="a.uber" class="lv__uber">🚗 Uber</span>
                        <span v-else-if="a.courier" class="lv__livreur">🛵 {{ a.courier }}</span>
                    </div>

                    <div v-if="!a.uber" class="lv__actions">
                        <!-- 🍳 Cuisine : la caisse peut la marquer prête (même route que l'écran cuisine). -->
                        <button
                            v-if="etape.id === 'cuisine'"
                            type="button"
                            class="lv__cta lv__cta--prete"
                            :disabled="enCours === a.id"
                            :data-testid="`pos-livraison-prete-${a.id}`"
                            @click="marquerPrete(a)"
                        >{{ enCours === a.id ? '…' : '✅ Prête' }}</button>

                        <!-- 🛎️ Prête : choisir le livreur (s'il y a le choix), puis « Parti ». -->
                        <template v-if="etape.id === 'aPartir'">
                            <label v-if="couriers.length > 1 || !a.delivery_boy_id" class="lv__choix">
                                <span class="lv__sr">Livreur</span>
                                <select
                                    v-model="choixLivreur[a.id]"
                                    :data-testid="`pos-livraison-livreur-${a.id}`"
                                    class="lv__select"
                                >
                                    <option :value="null" disabled>Quel livreur ?</option>
                                    <option v-for="c in couriers" :key="c.id" :value="c.id">{{ c.name }}</option>
                                </select>
                            </label>
                            <button
                                type="button"
                                class="lv__cta lv__cta--parti"
                                :disabled="enCours === a.id || !livreurDe(a)"
                                :data-testid="`pos-livraison-parti-${a.id}`"
                                @click="parti(a)"
                            >{{ enCours === a.id ? '…' : (livreurDe(a) ? `🛵 Parti avec ${nomLivreur(livreurDe(a))}` : '🛵 Parti') }}</button>
                        </template>

                        <!-- 🛵 En route (ou prête, livreur revenu) : « Livrée », encaissement compris. -->
                        <template v-if="etape.id === 'enRoute'">
                            <!-- [LIVRAISONS CAISSE 2026-12-01] Livrée par un AUTRE livreur (remplaçant, sous-traitant) : on le choisit ici. -->
                            <label v-if="couriers.length > 1" class="lv__choix">
                                <span class="lv__sr">Livrée par</span>
                                <select :value="livreurDe(a)" class="lv__select" :data-testid="`pos-livraison-livre-par-${a.id}`" @change="choixLivreur[a.id] = Number($event.target.value)">
                                    <option v-for="c in couriers" :key="c.id" :value="c.id">🛵 {{ c.name }}</option>
                                </select>
                            </label>
                            <template v-if="confirmation === a.id && Number(a.amount_due) > 0 && deux === a.id">
                                <label class="lv__deux">Espèces
                                    <input
                                        v-model="especes"
                                        type="text"
                                        inputmode="decimal"
                                        class="lv__montant"
                                        :data-testid="`pos-livraison-especes-${a.id}`"
                                        placeholder="0,00"
                                    /> €
                                </label>
                                <span class="lv__question" :data-testid="`pos-livraison-carte-${a.id}`">Carte : {{ especesCents(a) === null ? '—' : prix((duCents(a) - especesCents(a)) / 100) }}</span>
                                <button
                                    type="button"
                                    class="lv__cta lv__cta--livree"
                                    :disabled="enCours === a.id || especesCents(a) === null"
                                    :data-testid="`pos-livraison-deux-valider-${a.id}`"
                                    @click="livreeEnDeux(a)"
                                >{{ enCours === a.id ? '…' : '✅ Valider' }}</button>
                                <button type="button" class="lv__lien" @click="deux = null">Retour</button>
                            </template>
                            <template v-else-if="confirmation === a.id && Number(a.amount_due) > 0">
                                <span class="lv__question">Encaissé en :</span>
                                <button
                                    v-for="m in moyens"
                                    :key="m.mode"
                                    type="button"
                                    class="lv__cta lv__cta--moyen"
                                    :class="{ 'lv__cta--moyen-client': m.mode === a.collect_method }"
                                    :disabled="enCours === a.id"
                                    :data-testid="`pos-livraison-moyen-${m.mode}-${a.id}`"
                                    @click="livree(a, [{ mode: m.mode, amount: Number(a.amount_due) }])"
                                >{{ m.libelle }}</button>
                                <button
                                    type="button"
                                    class="lv__cta lv__cta--moyen"
                                    :disabled="enCours === a.id"
                                    :data-testid="`pos-livraison-moyen-deux-${a.id}`"
                                    @click="deux = a.id; especes = ''"
                                >➗ Espèces + carte</button>
                                <button type="button" class="lv__lien" @click="confirmation = null">Annuler</button>
                            </template>
                            <button
                                v-else
                                type="button"
                                class="lv__cta lv__cta--livree"
                                :disabled="enCours === a.id"
                                :data-testid="`pos-livraison-livree-${a.id}`"
                                @click="Number(a.amount_due) > 0 ? (deux = null, confirmation = a.id) : livree(a, null)"
                            >{{ enCours === a.id ? '…' : '✅ Livrée' }}</button>
                        </template>
                    </div>
                    <p v-if="erreurs[a.id]" class="lv__erreur" role="alert" :data-testid="`pos-livraison-erreur-${a.id}`">{{ erreurs[a.id] }}</p>
                </li>
            </ul>
        </template>

        <PosAccesLivreurModal v-if="modale === 'acces'" :couriers="couriers" @close="modale = null" />
        <PosCaisseLivreursModal v-if="modale === 'caisse'" @close="modale = null; charger()" />
    </section>
</template>

<script>
import axios from 'axios';
import alertService from '../../../services/alertService';
import { buildIdempotencyHeaders } from '../../../helpers/idempotencyHeaders';
import { etapesLivraison, commandesSuiviesEnLivraison, libelleEncaissement } from '../../../support/filesCaisse';
import { marquerPreteEnCuisine } from '../../../support/actionsCuisine';
import PosAccesLivreurModal from './PosAccesLivreurModal.vue';
import PosCaisseLivreursModal from './PosCaisseLivreursModal.vue';

// Poll : la planche relit aussi les courses Uber (≤ 1 fois / 15 s côté serveur). 20 s quand la livraison est active ou qu'un arrêt
// est en cours, 60 s sinon — le budget réseau de la caisse reste celui d'un écran calme.
const POLL_ACTIF_MS = 20000;
const POLL_CALME_MS = 60000;
// Au-delà, la ligne passe en alerte : c'est l'heure d'appeler le livreur (l'incident d'origine : ~10 h sans que personne ne le voie).
const RETARD_MS = 60 * 60 * 1000;

export default {
    name: 'PosLivraisonsPanel',
    components: { PosAccesLivreurModal, PosCaisseLivreursModal },
    props: {
        deliveryEnabled: { type: Boolean, default: false },
        toggleArmed: { type: Boolean, default: false },
        toggleBusy: { type: Boolean, default: false },
        /** Incrémenté par la caisse quand une commande change (Echo / poll) : relecture immédiate. */
        refreshKey: { type: Number, default: 0 },
    },
    emits: ['toggle-delivery', 'open-board', 'changed', 'suivies'],
    data() {
        return {
            tournees: [],
            couriers: [],
            choixLivreur: {},
            enCours: null,
            confirmation: null,
            // Règlement espèces + carte : l'arrêt en cours de saisie et la part en espèces (la carte reçoit le reste).
            deux: null,
            especes: '',
            modale: null,
            suiviOuvert: false,
            erreurs: {},
            dernierChargement: null,
            maintenant: Date.now(),
            moyens: [
                { mode: 'cash', libelle: '💶 Espèces' },
                { mode: 'card', libelle: '💳 Carte' },
                { mode: 'meal_voucher', libelle: '🎫 Titre-resto' },
            ],
        };
    },
    computed: {
        etapes() { return etapesLivraison(this.tournees); },
        total() { return this.etapes.cuisine.length + this.etapes.aPartir.length + this.etapes.enRoute.length; },
        etapesAffichees() {
            return [
                { id: 'aPartir', icone: '🛎️', libelle: 'Prêtes à partir', arrets: this.etapes.aPartir },
                { id: 'cuisine', icone: '🍳', libelle: 'En cuisine', arrets: this.etapes.cuisine },
                { id: 'enRoute', icone: '🛵', libelle: 'En route', arrets: this.etapes.enRoute },
            ].filter((e) => e.arrets.length > 0);
        },
        duEnRoute() {
            return this.etapes.enRoute.reduce((somme, a) => somme + Math.round(Number(a.amount_due || 0) * 100), 0) / 100;
        },
        enRetard() {
            return [...this.etapes.aPartir, ...this.etapes.enRoute].filter((a) => this.attendDepuisLongtemps(a)).length;
        },
        libelleFraicheur() {
            if (!this.dernierChargement) return '';
            const s = Math.max(0, Math.round((this.maintenant - this.dernierChargement) / 1000));
            return s < 10 ? '· à jour' : `· mis à jour il y a ${s < 60 ? s + ' s' : Math.round(s / 60) + ' min'}`;
        },
        /** Relevé de plus de deux minutes : seul cas où la fraîcheur s'affiche sur le panneau vide. */
        fraicheurPerimee() {
            return !!this.dernierChargement && this.maintenant - this.dernierChargement >= 120000;
        },
    },
    watch: {
        refreshKey() { this.charger(); },
        deliveryEnabled() { this.planifier(); },
    },
    mounted() {
        this.charger();
        this._horloge = setInterval(() => { this.maintenant = Date.now(); }, 10000);
    },
    beforeUnmount() {
        clearTimeout(this._poll);
        clearInterval(this._horloge);
    },
    methods: {
        planifier() {
            clearTimeout(this._poll);
            const actif = this.deliveryEnabled || this.total > 0;
            this._poll = setTimeout(() => this.charger(), actif ? POLL_ACTIF_MS : POLL_CALME_MS);
        },
        async charger() {
            if (this._enVol) return;
            this._enVol = true;
            try {
                const res = await axios.get('admin/pos-delivery/board');
                this.tournees = Array.isArray(res?.data?.data) ? res.data.data : [];
                this.couriers = Array.isArray(res?.data?.couriers) ? res.data.couriers : [];
                this.dernierChargement = Date.now();
                this.$emit('suivies', commandesSuiviesEnLivraison(this.tournees));
            } catch (_) {
                // Garder le dernier état connu : la fraîcheur qui vieillit est le vrai signal d'une panne.
            } finally {
                this._enVol = false;
                this.planifier();
            }
        },
        encaissement(a) { return libelleEncaissement(a); },
        boissons(a) { return (a.drinks || []).map((d) => `${d.qty}× ${d.name}`).join(' · '); },
        prix(n) { return `${Number(n).toFixed(2).replace('.', ',')} €`; },
        duCents(a) { return Math.round(Number(a.amount_due || 0) * 100); },
        /** Part en espèces saisie, en centimes ; null tant qu'elle ne laisse pas un vrai montant AUX DEUX moyens. */
        especesCents(a) {
            const saisie = String(this.especes).trim();
            if (!/^\d+([.,]\d{1,2})?$/.test(saisie)) return null;
            const cents = Math.round(Number(saisie.replace(',', '.')) * 100);
            return cents > 0 && cents < this.duCents(a) ? cents : null;
        },
        livreeEnDeux(a) {
            const cents = this.especesCents(a);
            if (cents === null) return Promise.resolve();
            return this.livree(a, [
                { mode: 'cash', amount: cents / 100 },
                { mode: 'card', amount: (this.duCents(a) - cents) / 100 },
            ]);
        },
        attendDepuisLongtemps(a) {
            const depuis = Date.parse(String(a.left_at || a.wave_at || '').replace(' ', 'T'));
            return Number.isFinite(depuis) && this.maintenant - depuis > RETARD_MS;
        },
        livreurDe(a) {
            return this.choixLivreur[a.id] ?? a.delivery_boy_id ?? (this.couriers.length === 1 ? this.couriers[0].id : null);
        },
        nomLivreur(id) {
            const c = this.couriers.find((x) => Number(x.id) === Number(id));
            return c ? c.name : 'le livreur';
        },
        erreur(a, e, defaut) {
            const msg = e?.response?.data?.message || defaut;
            this.erreurs = { ...this.erreurs, [a.id]: msg };
            try { alertService.error(msg); } catch (_) { /* toast best-effort */ }
        },
        effacerErreur(a) {
            const { [a.id]: _retire, ...reste } = this.erreurs;
            this.erreurs = reste;
        },
        async marquerPrete(a) {
            this.enCours = a.id;
            this.effacerErreur(a);
            try {
                await marquerPreteEnCuisine(axios, { id: a.order_id, status: a.order_status });
                try { alertService.success(`Commande N°${a.queue_number || a.order_number || a.order_id} prête`); } catch (_) { /* */ }
                this.$emit('changed');
                await this.charger();
            } catch (e) {
                this.erreur(a, e, 'Impossible de la marquer prête.');
            } finally {
                this.enCours = null;
            }
        },
        async parti(a) {
            const livreur = this.livreurDe(a);
            if (!livreur) return;
            this.enCours = a.id;
            this.effacerErreur(a);
            try {
                const payload = { stop_id: a.id, delivery_boy_id: livreur };
                await axios.post('admin/pos-delivery/stops/depart', payload, { headers: buildIdempotencyHeaders(payload) });
                try { alertService.success(`Partie avec ${this.nomLivreur(livreur)}`); } catch (_) { /* */ }
                this.$emit('changed');
                await this.charger();
            } catch (e) {
                this.erreur(a, e, 'Départ non enregistré.');
            } finally {
                this.enCours = null;
            }
        },
        async livree(a, payments) {
            this.enCours = a.id;
            this.effacerErreur(a);
            try {
                const payload = { stop_id: a.id };
                // Livrée par un autre livreur que celui désigné : le serveur le réattribue (arrêt + commande) avant de remettre.
                if (this.choixLivreur[a.id]) payload.delivery_boy_id = this.choixLivreur[a.id];
                // Les moyens choisis soldent EXACTEMENT le dû (le serveur le recompte sous verrou) ; aucun choix = mode du client.
                if (payments) payload.payments = payments;
                const res = await axios.post('admin/pos-delivery/stops/deliver', payload, { headers: buildIdempotencyHeaders(payload) });
                const encaisse = Number(res?.data?.collected || 0);
                try {
                    alertService.success(encaisse > 0
                        ? `Livrée · ${encaisse.toFixed(2).replace('.', ',')} € encaissés — à récupérer auprès du livreur`
                        : 'Livrée');
                } catch (_) { /* */ }
                this.confirmation = null;
                this.deux = null;
                this.$emit('changed');
                await this.charger();
            } catch (e) {
                this.erreur(a, e, 'Remise non enregistrée.');
            } finally {
                this.enCours = null;
            }
        },
    },
};
</script>

<style scoped>
.lv {
    flex: 1 1 360px;
    min-width: 300px;
    background: var(--pos-v5-surface, #fff);
    border: 1px solid var(--pos-v5-border, #eadfd2);
    border-left: 4px solid #1A1A1A;
    border-radius: 10px;
    padding: 8px 10px;
    box-shadow: 0 1px 3px rgba(26, 26, 26, 0.05);
}
/* [CAISSE COMPACTE 2026-11-24] Vide : une pastille d'une ligne, en tête avec les autres files vides. */
.lv--vide {
    order: -1;
    flex: 0 1 auto;
    min-width: 0;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 32px;
    padding: 1px 4px 1px 12px;
    border-left: 1px solid var(--pos-v5-border, #eadfd2);
    border-radius: 999px;
    box-shadow: none;
}
.lv--vide .lv__tete { margin: 0; flex-wrap: nowrap; }
.lv--vide .lv__titre { font-size: 12px; font-weight: 700; text-transform: none; letter-spacing: 0; color: #5A5A5A; white-space: nowrap; }
.lv--vide .lv__vide { margin: 0; font-style: normal; }
.lv--vide .lv__lib { display: none; }
.lv--vide .lv__fraicheur:not(.lv__fraicheur--perimee) { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; }
.lv__fraicheur--perimee { color: #92400E; font-weight: 700; white-space: nowrap; }
.lv--retard { border: 2px solid #B91C1C; border-left-width: 6px; background: #FEF2F2; }
.lv__tete { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; margin-bottom: 4px; }
.lv__titre { margin: 0; font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.02em; color: #1A1A1A; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.lv__alerte { text-transform: none; font-size: 12px; color: #fff; background: #B91C1C; border-radius: 999px; padding: 2px 8px; }
.lv__reglages { display: flex; flex-wrap: wrap; gap: 6px; }
.lv__pilule { height: 28px; padding: 0 10px; white-space: nowrap; border-radius: 999px; border: 1px solid #D9DBE9; background: #fff; font-size: 11px; font-weight: 700; color: #1A1A1A; cursor: pointer; font-family: inherit; }
.lv__pilule--on { border-color: #86EFAC; background: #F0FDF4; color: #166534; }
.lv__pilule--off { border-color: #FCA5A5; background: #FEF2F2; color: #B91C1C; }
.lv__pilule:disabled { opacity: 0.6; cursor: default; }
.lv__vide { margin: 6px 0 2px; font-size: 13px; font-style: italic; color: #6B7280; }
.lv__fraicheur { font-style: normal; font-size: 11px; color: #9CA3AF; }
.lv__etape { margin: 8px 0 4px; font-size: 12px; font-weight: 800; color: #374151; }
.lv__liste { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 4px; }
.lv__ligne { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 10px; padding: 6px 8px; border-radius: 8px; background: var(--pos-v5-surface-2, #faf6f1); font-size: 13px; }
.lv__ligne--retard { background: #FEE2E2; outline: 2px solid #DC2626; }
.lv__infos { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; min-width: 0; flex: 1 1 240px; }
.lv__num { font-weight: 800; color: #1A1A1A; }
.lv__heure { font-weight: 700; color: #6B7280; font-variant-numeric: tabular-nums; }
.lv__client { font-weight: 700; color: #1F2937; }
.lv__argent { font-weight: 700; color: #166534; }
.lv__argent--du { color: #B91C1C; }
.lv__adresse { flex-basis: 100%; font-size: 12px; color: #4B5563; }
.lv__tel { font-size: 12px; font-weight: 700; color: #374151; text-decoration: underline; }
.lv__livreur, .lv__uber { font-size: 12px; font-weight: 800; color: #1A1A1A; background: #FFF4D6; border-radius: 999px; padding: 1px 8px; }
.lv__uber { background: #1A1A1A; color: #fff; }
.lv__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
.lv__cta { min-height: 40px; padding: 0 12px; border: 0; border-radius: 8px; font-size: 13px; font-weight: 800; cursor: pointer; font-family: inherit; white-space: nowrap; }
.lv__cta:disabled { opacity: 0.55; cursor: not-allowed; }
.lv__cta--prete { background: #fff; color: #166534; border: 2px solid #16A34A; }
.lv__cta--parti { background: #1A1A1A; color: #fff; }
.lv__cta--livree { background: #15803D; color: #fff; }
.lv__cta--moyen { background: #fff; color: #1A1A1A; border: 2px solid #D1D5DB; }
.lv__cta--moyen-client { border-color: #15803D; background: #F0FDF4; }
.lv__question { font-size: 12px; font-weight: 800; color: #1A1A1A; }
.lv__lien { background: none; border: 0; text-decoration: underline; font-size: 12px; color: #4B5563; cursor: pointer; font-family: inherit; }
.lv__choix { display: inline-flex; }
.lv__boissons { flex-basis: 100%; font-size: 13px; font-weight: 800; color: #0B3F77; background: #E8F4FF; border-radius: 6px; padding: 2px 8px; }
.lv__sans-livreur { margin: 4px 0; padding: 8px 10px; border-radius: 8px; background: #FEF2F2; border: 1px solid #FCA5A5; color: #991B1B; font-size: 13px; font-weight: 700; }
.lv__sans-livreur a { color: #991B1B; text-decoration: underline; font-weight: 800; }
.lv__repli { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; width: 100%; min-height: 36px; padding: 0 8px; border: 1px solid #D1D5DB; border-radius: 8px; background: #fff; font: inherit; color: #374151; cursor: pointer; text-align: left; }
.lv__repli-du { color: #B91C1C; }
.lv__repli-action { margin-left: auto; text-decoration: underline; }
.lv__deux { display: inline-flex; align-items: center; gap: 4px; font-size: 13px; font-weight: 800; margin: 0; }
.lv__montant { width: 80px; height: 40px; border: 2px solid #D1D5DB; border-radius: 8px; padding: 0 8px; font-size: 14px; font-weight: 700; text-align: right; }
.lv__select { height: 40px; border: 1px solid #D1D5DB; border-radius: 8px; padding: 0 8px; font-size: 13px; font-weight: 700; background: #fff; }
.lv__erreur { flex-basis: 100%; margin: 2px 0 0; font-size: 12px; font-weight: 700; color: #B91C1C; }
.lv__sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
</style>
