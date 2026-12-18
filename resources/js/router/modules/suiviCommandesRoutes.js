// [SUIVI COMMANDES 2026-12-18] Espace du responsable : toutes les commandes (en cours, annulées, supprimées), lecture seule.
//
// `permissionUrl: "settings"` — même porte que l'API (`permission:settings`, SuiviCommandesController) : un écran ouvert
// qui répondrait 403 serait un piège. Permission EXISTANTE, portée par le rôle Admin ; un compte de caisse ne l'a pas.
const SuiviCommandesComponent = () => import(/* webpackChunkName: "admin-shell" */ "../../components/admin/suiviCommandes/SuiviCommandesComponent");

export default [
    {
        path: "/admin/suivi-commandes",
        component: SuiviCommandesComponent,
        name: "admin.suiviCommandes",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "settings",
            breadcrumb: "suivi_commandes",
        },
    },
];
