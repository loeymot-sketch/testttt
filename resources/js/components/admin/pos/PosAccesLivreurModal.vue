<template>
    <Teleport to="body">
        <div class="al" role="dialog" aria-modal="true" aria-labelledby="al-titre" data-testid="pos-acces-livreur" @click.self="$emit('close')">
            <div class="al__carte">
                <h2 id="al-titre" class="al__titre">📱 Accès livreur</h2>
                <p class="al__aide">Le livreur scanne ce QR avec l'appareil photo de son téléphone : il arrive connecté sur son espace, sans mot de passe.</p>

                <p v-if="!couriers.length" class="al__vide" data-testid="pos-acces-aucun">
                    Aucun livreur enregistré. Depuis le compte administrateur : <a href="/admin/delivery-boys">Ajouter un livreur</a>.
                </p>
                <template v-else>
                    <label class="al__champ">Livreur
                        <select v-model.number="choisi" class="al__select" data-testid="pos-acces-livreur-choix" @change="lien = null">
                            <option v-for="c in couriers" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                    </label>
                    <button type="button" class="al__bouton" :disabled="enCours" data-testid="pos-acces-generer" @click="generer">
                        {{ enCours ? '…' : (lien ? 'Nouveau QR' : 'Afficher le QR') }}
                    </button>
                    <p v-if="erreur" class="al__erreur" role="alert" data-testid="pos-acces-erreur">{{ erreur }}</p>
                    <div v-if="lien" class="al__qr">
                        <!-- Image (data URL), jamais du HTML injecté : un SVG chargé par <img> n'exécute aucun script. -->
                        <img class="al__svg" data-testid="pos-acces-qr" :src="qrSrc" alt="QR d'accès du livreur" width="280" height="280" />
                        <p class="al__note">Pour <b>{{ lien.name }}</b> · valable {{ lien.ttl_minutes }} min, une seule fois.</p>
                    </div>
                </template>
                <button type="button" class="al__fermer" data-testid="pos-acces-fermer" @click="$emit('close')">Fermer</button>
            </div>
        </div>
    </Teleport>
</template>

<script>
import axios from 'axios';

export default {
    name: 'PosAccesLivreurModal',
    props: { couriers: { type: Array, default: () => [] } },
    emits: ['close'],
    data() {
        return { choisi: this.couriers[0]?.id ?? null, lien: null, enCours: false, erreur: '' };
    },
    computed: {
        qrSrc() {
            return this.lien?.qr_svg ? `data:image/svg+xml;utf8,${encodeURIComponent(this.lien.qr_svg)}` : '';
        },
    },
    methods: {
        async generer() {
            if (!this.choisi) return;
            this.enCours = true;
            this.erreur = '';
            try {
                const res = await axios.post(`admin/pos-delivery/couriers/${this.choisi}/access`);
                this.lien = res?.data?.data ?? null;
            } catch (e) {
                this.lien = null;
                this.erreur = e?.response?.data?.message || 'Impossible de créer le QR.';
            } finally {
                this.enCours = false;
            }
        },
    },
};
</script>

<style scoped>
.al { position: fixed; inset: 0; z-index: 70; background: rgba(0, 0, 0, 0.55); display: flex; align-items: center; justify-content: center; padding: 12px; }
.al__carte { background: #fff; border-radius: 14px; padding: 16px; width: min(420px, 100%); max-height: 94vh; overflow-y: auto; display: flex; flex-direction: column; gap: 10px; }
.al__titre { margin: 0; font-size: 18px; font-weight: 800; }
.al__aide, .al__note { margin: 0; font-size: 13px; color: #4B5563; }
.al__vide { margin: 0; padding: 8px 10px; border-radius: 8px; background: #FEF2F2; color: #991B1B; font-size: 13px; font-weight: 700; }
.al__vide a { text-decoration: underline; }
.al__champ { display: flex; flex-direction: column; gap: 4px; font-size: 13px; font-weight: 700; }
.al__select { height: 44px; border: 1px solid #D1D5DB; border-radius: 8px; padding: 0 8px; font-size: 15px; font-weight: 700; background: #fff; }
.al__bouton { min-height: 44px; border: 0; border-radius: 8px; background: #1A1A1A; color: #fff; font-size: 15px; font-weight: 800; cursor: pointer; font-family: inherit; }
.al__bouton:disabled { opacity: 0.55; }
.al__erreur { margin: 0; color: #B91C1C; font-size: 13px; font-weight: 700; }
.al__qr { display: flex; flex-direction: column; align-items: center; gap: 6px; }
.al__svg { width: 280px; max-width: 100%; height: auto; display: block; }
.al__fermer { min-height: 40px; border: 1px solid #D1D5DB; border-radius: 8px; background: #fff; font-size: 14px; font-weight: 700; cursor: pointer; font-family: inherit; }
</style>
