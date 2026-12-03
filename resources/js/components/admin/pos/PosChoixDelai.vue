<template>
  <!-- [DÉLAI EN UN APPUI 2026-12-02 · propriétaire] « Si je clique dessus, ça m'affiche chaque cinq minutes, au lieu de taper à la main. »
       Le champ reste saisissable (« je mets 17 minutes », demande du 23/09) ; le toucher ouvre la grille de 5 en 5, avec l'heure
       à laquelle la commande serait prête. -->
  <span class="choix-delai" @click.stop>
    <input
      type="number"
      :class="classeChamp"
      :value="modelValue"
      :data-testid="testid"
      title="Temps de préparation annoncé au client (minutes)"
      aria-label="Temps de préparation en minutes"
      :aria-expanded="ouvert ? 'true' : 'false'"
      :min="min"
      :max="max"
      step="1"
      inputmode="none"
      @click="ouvrir"
      @keydown.down.prevent="ouvrir"
      @keydown.enter.prevent="ouvrir"
      @keydown.esc.stop="fermer"
      @input="saisir($event.target.value)"
    />
    <button
      type="button"
      class="choix-delai__bascule"
      :data-testid="`${testid}-bascule`"
      aria-label="Choisir un délai"
      @click="ouvrir"
    >min <span aria-hidden="true">▼</span></button>
    <!-- Fenêtre centrée à l'écran : lisible aussi dans les colonnes étroites du Suivi, sans déplacer la page sous le doigt. -->
    <Teleport to="body">
      <div v-if="ouvert" class="choix-delai__voile" :data-testid="`${testid}-voile`" @click.self="fermer">
        <div class="choix-delai__fenetre" role="dialog" aria-modal="true" aria-label="Délais de préparation" :data-testid="`${testid}-grille`" @keydown.esc.stop="fermer">
          <div class="choix-delai__tete">
            <strong>Prête dans combien de temps ?</strong>
            <button type="button" class="choix-delai__fermer" aria-label="Fermer" :data-testid="`${testid}-fermer`" @click="fermer">✕</button>
          </div>
          <div class="choix-delai__grille">
            <button
              v-for="m in delais"
              :key="m"
              type="button"
              class="choix-delai__option"
              :class="{ 'choix-delai__option--choisi': Number(modelValue) === m }"
              :data-testid="`${testid}-${m}`"
              :aria-pressed="Number(modelValue) === m ? 'true' : 'false'"
              @click="choisir(m)"
            >
              <b>{{ m }} min</b>
              <small>prête {{ heurePrete(m) }}</small>
            </button>
          </div>
          <!-- Valeur libre sur écran tactile (« je mets 17 minutes ») : le champ de la fiche n'ouvre pas le clavier. -->
          <form class="choix-delai__autre" @submit.prevent="validerAutre">
            <label :for="`${testid}-autre`">Autre durée</label>
            <input :id="`${testid}-autre`" v-model="autre" type="number" inputmode="numeric" :min="min" :max="max" :data-testid="`${testid}-autre`" />
            <span>min</span>
            <button type="submit" :data-testid="`${testid}-autre-ok`">Valider</button>
          </form>
          <p v-if="refus" class="choix-delai__refus" role="alert" :data-testid="`${testid}-refus`">Entre {{ min }} et {{ max }} minutes.</p>
        </div>
      </div>
    </Teleport>
  </span>
</template>

<script>
import { TEMPS_PREPARATION_MIN, TEMPS_PREPARATION_MAX } from '../../../helpers/posTempsPreparation';

export const DELAIS_PROPOSES = [5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55, 60, 75, 90, 120];

export default {
    name: 'PosChoixDelai',
    props: {
        modelValue: { type: Number, default: 15 },
        testid: { type: String, required: true },
        classeChamp: { type: String, default: '' },
    },
    emits: ['update:modelValue'],
    data() {
        return { ouvert: false, autre: '', refus: false, delais: DELAIS_PROPOSES, min: TEMPS_PREPARATION_MIN, max: TEMPS_PREPARATION_MAX, maintenant: Date.now() };
    },
    methods: {
        // Ouverture au CLIC, jamais à la prise de focus : constaté en navigateur réel, ce qui apparaît à l'appui peut déplacer la
        // page avant le relâchement, et le clic « tombe à côté ».
        ouvrir() {
            this.maintenant = Date.now();
            this.refus = false;
            this.ouvert = true;
        },
        fermer() {
            this.ouvert = false;
        },
        validerAutre() {
            const n = parseInt(this.autre, 10);
            this.refus = !Number.isFinite(n) || n < this.min || n > this.max;
            if (this.refus) return;
            this.autre = '';
            this.choisir(n);
        },
        saisir(brut) {
            this.$emit('update:modelValue', parseInt(brut, 10));
        },
        choisir(m) {
            this.$emit('update:modelValue', m);
            this.fermer();
        },
        heurePrete(m) {
            const d = new Date(this.maintenant + m * 60000);
            return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
        },
    },
};
</script>

<style scoped>
.choix-delai { display: inline-flex; align-items: center; gap: 4px; }
.choix-delai input { width: 66px; min-height: 44px; padding: 0 6px; border: 2px solid #d1d5db; border-radius: 8px; background: #fff; color: #111827; font-size: 17px; font-weight: 800; text-align: center; cursor: pointer; appearance: textfield; -moz-appearance: textfield; }
.choix-delai input::-webkit-outer-spin-button, .choix-delai input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
.choix-delai input:focus-visible { outline: 3px solid #F4501E; outline-offset: 1px; }
.choix-delai__bascule { min-height: 44px; padding: 0 10px; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; font-weight: 700; font-size: 13px; cursor: pointer; }
.choix-delai__voile { position: fixed; inset: 0; z-index: 10000; display: flex; align-items: center; justify-content: center; padding: 16px; background: rgba(17, 24, 39, .45); }
.choix-delai__fenetre { width: min(560px, 100%); max-height: 100%; overflow: auto; padding: 14px; border-radius: 16px; background: #fff; box-shadow: 0 20px 60px rgba(0, 0, 0, .3); }
.choix-delai__tete { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 10px; font-size: 18px; color: #111827; }
.choix-delai__fermer { width: 44px; height: 44px; border: 0; border-radius: 10px; background: #f3f4f6; font-size: 18px; cursor: pointer; }
.choix-delai__grille { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 8px; }
.choix-delai__option { display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 68px; padding: 4px; border: 2px solid #e5e7eb; border-radius: 12px; background: #fff; color: #111827; cursor: pointer; line-height: 1.2; }
.choix-delai__option b { font-size: 18px; }
.choix-delai__option small { font-size: 12px; color: #4b5563; }
.choix-delai__autre { display: flex; align-items: center; gap: 8px; margin-top: 12px; font-weight: 700; color: #111827; }
.choix-delai__autre input { width: 90px; min-height: 44px; padding: 0 8px; border: 2px solid #d1d5db; border-radius: 10px; font-size: 17px; font-weight: 800; text-align: center; }
.choix-delai__autre button { min-height: 44px; padding: 0 16px; border: 0; border-radius: 10px; background: #111827; color: #fff; font-weight: 800; cursor: pointer; }
.choix-delai__refus { margin: 8px 0 0; color: #B91C1C; font-weight: 700; }
.choix-delai__option--choisi { border-color: #F4501E; background: #FFF3EE; }
</style>
