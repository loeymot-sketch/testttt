<template>
    <!-- [ÉCRANS CAISSE COMPACTS 2026-11-24 · propriétaire « récupérer un maximum de place »] Le fil d'Ariane
         « Tableau de bord / Historique » (62 px) n'est plus rendu ICI : le nom de la page est déjà porté par
         l'accès actif de la navigation caisse et par le titre de la carte, juste dessous. -->
    <div class="row hist-page">
        <router-view></router-view>
    </div>
</template>

<script>
export default {
    name: "HistoriqueComponent",
};
</script>

<style scoped>
/* La page démarre 16 px plus haut : `.db-main` réserve 84 px pour une barre du haut qui en mesure 59 (même
   constat que la caisse et l'écran cuisine). Posé ICI, sur la page, pas dans la feuille commune ; écrans
   larges seulement. `-0.75rem` est la marge d'origine de `.row`. */
@media (min-width: 1024px) {
    .hist-page { margin-top: calc(-0.75rem - 16px); }
}
</style>
