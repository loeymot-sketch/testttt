// [REMARQUES CLIENTS 2026-11-22] Écran « Remarques des clients » : lecture seule de ce que les clients écrivent depuis le site.
//
// `permissionUrl: "settings"` — même porte que l'API (`permission:settings`, CustomerFeedbackController) : un écran ouvert
// qui répondrait 403 serait un piège. Permission EXISTANTE, déjà portée par le rôle Admin (aucun seeder à distribuer).
const CustomerFeedbackComponent = () => import(/* webpackChunkName: "admin-shell" */ "../../components/admin/feedback/CustomerFeedbackComponent");

export default [
    {
        path: "/admin/customer-feedback",
        component: CustomerFeedbackComponent,
        name: "admin.customerFeedback",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "settings",
            breadcrumb: "customer_feedback",
        },
    },
];
