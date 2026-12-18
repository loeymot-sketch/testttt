import { createRouter, createWebHistory } from "vue-router";
import ENV from '../config/env';
import appService from "../services/appService";
import alertService from "../services/alertService";
import i18n, { ensureKioskLocale } from '../i18n';
import { hasPermissionAccess } from '../shared/permission-match';
import DashboardComponent from "../components/admin/dashboard/DashboardComponent";
import NotFoundComponent from "../components/frontend/otherPage/NotFoundComponent";
import ExceptionComponent from "../components/frontend/otherPage/ExceptionComponent";
import store from "../store";
import authRoutes from "./modules/authRoutes";
import settingRoutes from "./modules/settingRoutes";
import adminRoutes from "./modules/adminRoutes";
import offerRoutes from "./modules/offerRoutes";
import itemRoutes from "./modules/itemRoutes";
import stockRoutes from "./modules/stockRoutes";
import purchasingRoutes from "./modules/purchasingRoutes";
import observabilityRoutes from "./modules/observabilityRoutes";
import ingredientRoutes from "./modules/ingredientRoutes";
import couponRoutes from "./modules/couponRoutes";
import onlineOrderRoutes from "./modules/onlineOrderRoutes";
import pushNotificationRoutes from "./modules/pushNotificationRoutes";
import customerRoutes from "./modules/customerRoutes";
import administratorRoutes from "./modules/administratorRoutes";
import deliveryBoyRoutes from "./modules/deliveryBoyRoutes";
import deliveryBoyCashSessionRoutes from "./modules/deliveryBoyCashSessionRoutes";
import employeeRoutes from "./modules/employeeRoutes";
import frontendRoutes from "./modules/frontendRoutes";
import salesReportRoutes from "./modules/salesReportRoutes";
import itemsReportRoutes from "./modules/itemsReportRoutes";
import posRoutes from "./modules/posRoutes";
import messageRoutes from "./modules/messageRoutes";
import profileRoutes from "./modules/profileRoutes";
import promoFlyerRoutes from "./modules/promoFlyerRoutes";
import uberPhotoRoutes from "./modules/uberPhotoRoutes";
import storefrontRoutes from "./modules/storefrontRoutes";
import customerFeedbackRoutes from "./modules/customerFeedbackRoutes";
import suiviCommandesRoutes from "./modules/suiviCommandesRoutes";
import labelRoutes from "./modules/labelRoutes";
import hygieneRoutes from "./modules/hygieneRoutes";
import posOrderRoutes from "./modules/posOrderRoutes";
import historiqueRoutes from "./modules/historiqueRoutes";
import encaissementRoutes from "./modules/encaissementRoutes";
import transactionRoutes from "./modules/transactionRoutes";
import creditBalanceReportRoutes from "./modules/creditBalanceReportRoutes";
import cashSessionReportRoutes from "./modules/cashSessionReportRoutes";
import cashOverviewRoutes from "./modules/cashOverviewRoutes";
import tableOrderRoutes from "./modules/tableOrderRoutes";
import adminTableOrderRoutes from "./modules/adminTableOrderRoutes";
import diningTableRoutes from "./modules/diningTableRoutes";
import subscriberRoutes from "./modules/subscriberRoutes";
import kitchenDisplaySystemRoutes from "./modules/kitchenDisplaySystemRoutes";
import orderStatusScreenRoutes from "./modules/orderStatusScreenRoutes";
import waiterRoutes from "./modules/waiterRoutes";
import chefRoutes from "./modules/chefRoutes";
import kioskRoutes from "./modules/kioskRoutes";
import orderTrackingRoutes from "./modules/orderTrackingRoutes";



// [STAFF-ONLY-V1] Helper: lit le flag + état d'auth pour router la racine intelligemment.
const isStaffOnly = () => !!(window.foodkingConfig && window.foodkingConfig.staffOnlyMode);
const isAuthenticated = () => !!store.getters.authStatus;
const authenticatedStaffLanding = () => {
    const url = store.getters.authDefaultPermission?.url || store.getters.authDefaultMenu?.url || null;
    return url ? `/admin/${url}` : { name: "admin.dashboard" };
};

// [STAFF-ONLY-V1] Liste blanche des frontend routes accessibles même en staff-only mode.
// Tout ce qui n'est pas ici est redirigé vers /login quand staffOnlyMode=true.
// [D-PWD-RESET 2026-08-15 · GOAL_CONFORT_MAX] "auth.signup" et "auth.guest" NE
// CORRESPONDAIENT À AUCUNE ROUTE DÉCLARÉE (vrais noms : auth.signupPhone/
// signupVerify/signupRegister, auth.guestLogin/guestLoginVerify — voir
// router/modules/authRoutes.js). Les 3 liens de /login pointant dessus étaient donc
// morts. Pire : auth.verifyEmail (où ForgetPasswordComponent.vue pousse après
// saisie du téléphone) manquait aussi → le personnel qui demandait une
// réinitialisation de mot de passe était renvoyé en boucle sur /login, sans
// jamais pouvoir la terminer. Liste complétée aux 9 routes RÉELLES du module
// auth (chaînes login/reset/signup/guest au complet, pas seulement le symptôme
// signalé) — sentinelle : tests/js/staffOnlyAllowlistNamesExist.spec.js.
const STAFF_ONLY_FRONTEND_ALLOWLIST = new Set([
    "auth.login",
    "auth.forgetPassword",
    "auth.verifyEmail",
    "auth.resetPassword",
    "auth.signupPhone",
    "auth.signupVerify",
    "auth.signupRegister",
    "auth.guestLogin",
    "auth.guestLoginVerify",
    "route.notFound",
    "route.exception",
]);

// [CV1-WIZARD-COMPOSABLE-001 T-WC-PERM-01] Vérifie si l'utilisateur dispose d'une
// permission donnée (via son URL Spatie, ex: 'items').
// [GOAL-OPS-SWAP W1 2026-08-12] Résolution UNIQUE (permission-match.js),
// partagée avec la barre latérale. 2026-08-29 : table hydratée + clé
// inconnue = refus (plus de lien cockpit fantôme). Liste encore vide =
// démarrage à froid, on laisse passer.
const userHasPermission = (permissionUrl) =>
    hasPermissionAccess(store.getters.authPermission || [], permissionUrl);

// [CV1-WIZARD-COMPOSABLE-001 T-WC-PERM-01] Notifie l'utilisateur quand une route
// avec meta.permissionUrl lui est refusée (meta.access === false), et redirige
// vers la fiche produit si l'ID est connu, sinon vers le dashboard. Remplace
// l'ancien redirect aveugle vers `route.exception` qui n'expliquait rien.
const handlePermissionDenied = (to, next) => {
    const permissionUrl = (to.meta && to.meta.permissionUrl) || null;
    const message = permissionUrl
        ? i18n.global.t('message.permission_required', { permission: permissionUrl })
        : i18n.global.t('message.not_authorize');
    try {
        alertService.error(message);
    } catch (_e) {
        // Toast indisponible (ex: bootstrap très précoce avant montage de l'app).
    }
    if (
        to.params &&
        to.params.id &&
        to.name !== 'admin.item.show' &&
        userHasPermission('items')
    ) {
        return next({ name: 'admin.item.show', params: { id: to.params.id } });
    }

    /*
     * [ONB-06 2026-08-28] NE PAS REDIRIGER VERS UNE ROUTE QU'IL NE PEUT PAS OUVRIR.
     *
     * Ce repli était toujours `admin.dashboard`. Or cette route porte
     * `meta.permissionUrl = 'dashboard'` : un utilisateur qui ne l'a pas voyait la
     * garde se redéclencher sur sa PROPRE CIBLE, rappeler cette fonction, et repartir
     * vers le tableau de bord. Boucle infinie, avec un toast d'erreur à chaque tour.
     *
     * Ce n'est pas théorique : `RolePermissionTableSeeder` ne donne AUCUNE permission
     * au rôle Livreur, et `LeCayenneRoleLandingUrlSeeder:31` le fait atterrir sur
     * `delivery-boys`, qui exige la permission du même nom. Un livreur qui se
     * connectait tournait en rond.
     *
     * `route.exception` est dans la liste exemptée de garde et ne porte aucune
     * `permissionUrl` : c'est une destination TERMINALE. On y va quand le tableau de
     * bord est hors de portée.
     *
     * Correctif GÉNÉRAL, et c'est voulu : donner des droits au Livreur traiterait le
     * symptôme, mais la boucle reviendrait le jour où quelqu'un crée un rôle vide
     * depuis l'écran des rôles.
     */
    if (! userHasPermission('dashboard')) {
        return next({ name: 'route.exception' });
    }

    return next({ name: 'admin.dashboard' });
};

const baseRoutes = [
    {
        path: "/",
        name: "root",
        redirect: () => {
            if (isStaffOnly()) {
                return isAuthenticated() ? authenticatedStaffLanding() : { name: "auth.login" };
            }
            return { name: "frontend.home" };
        },
    },
    {
        path: "/kds",
        redirect: { name: "admin.kitchen-display-system" },
    },
    {
        // [KDS-TABLETTE 2026-10-19] Adresse courte du poste « tablette » (pain / sauces / crudités) :
        // même écran cuisine, réduit aux seules commandes. Le `?tablette=1` active ET mémorise le
        // mode sur l'appareil (helpers/kdsTablette.js) — l'adresse ne se saisit qu'une fois.
        path: "/kds-tablette",
        redirect: { name: "admin.kitchen-display-system", query: { tablette: "1" } },
    },
    {
        // Wave Y C-002 — /admin root URL was rendering Vue SPA 404 even when
        // authenticated. Redirect to admin.dashboard mirrors the /kds pattern.
        path: "/admin",
        redirect: { name: "admin.dashboard" },
    },
    {
        path: "/delivery",
        redirect: { name: "admin.delivery-boys" },
    },
    {
        path: "/order-status",
        redirect: { name: "admin.order-status-screen" },
    },
    {
        path: "/:pathMatch(.*)*",
        name: "route.notFound",
        component: NotFoundComponent,
        meta: {
            isFrontend: true,
        },
    },
    {
        path: "/exception",
        name: "route.exception",
        component: ExceptionComponent,
    },
    {
        // [GOAL LIVRAISON-TICKETS 2026-11-10 · T-1.4.2] L'écran du livreur est la page autonome `/livreur`
        // (hors SPA : connexion propre, API delivery-run). Le rôle Livreur atterrit sur `livreur`
        // (LeCayenneRoleLandingUrlSeeder) → LoginComponent pousse `/admin/livreur` → sortie dure vers `/livreur`.
        // Avant : `delivery-boys`, une liste admin qu'il n'a pas le droit d'ouvrir → page « exception ».
        path: "/admin/livreur",
        name: "admin.livreur",
        component: ExceptionComponent, // jamais rendu : la garde interrompt la navigation
        beforeEnter: () => {
            // [SUPERVISION 2026-11-10] La page /livreur garde SON jeton sous `lc_livreur_token` : sans passage de relais, le
            // livreur qui vient de se connecter retombait sur un second formulaire e-mail + mot de passe. On lui tend le jeton
            // Sanctum de cette connexion (même compte, même API) ; la page le vérifie en chargeant la tournée (401 → elle redemande).
            try {
                const jeton = store.getters.authToken;
                if (jeton) window.localStorage.setItem("lc_livreur_token", jeton);
            } catch (e) { /* stockage indisponible : la page redemande simplement les identifiants */ }
            window.location.assign("/livreur");
            return false;
        },
    },
    {
        path: "/admin/dashboard",
        component: DashboardComponent,
        name: "admin.dashboard",
        meta: {
            isFrontend: false,
            auth: true,
            permissionUrl: "dashboard",
            breadcrumb: "dashboard",
        },
    },
];

export const routes = baseRoutes.concat(
    frontendRoutes,
    authRoutes,
    settingRoutes,
    adminRoutes,
    offerRoutes,
    itemRoutes,
    stockRoutes,
    purchasingRoutes,
    observabilityRoutes,
    ingredientRoutes,
    pushNotificationRoutes,
    couponRoutes,
    onlineOrderRoutes,
    customerRoutes,
    waiterRoutes,
    chefRoutes,
    deliveryBoyRoutes,
    deliveryBoyCashSessionRoutes,
    administratorRoutes,
    employeeRoutes,
    salesReportRoutes,
    itemsReportRoutes,
    messageRoutes,
    profileRoutes,
    promoFlyerRoutes,
    uberPhotoRoutes,
    storefrontRoutes,
    customerFeedbackRoutes,
    suiviCommandesRoutes,
    labelRoutes,
    hygieneRoutes,
    posRoutes,
    posOrderRoutes,
    historiqueRoutes,
    encaissementRoutes,
    transactionRoutes,
    creditBalanceReportRoutes,
    cashSessionReportRoutes,
    cashOverviewRoutes,
    tableOrderRoutes,
    adminTableOrderRoutes,
    diningTableRoutes,
    subscriberRoutes,
    kitchenDisplaySystemRoutes,
    orderStatusScreenRoutes,
    kioskRoutes,
    orderTrackingRoutes
);

const permission = store.getters.authPermission;
appService.recursiveRouter(routes, permission);

const API_URL = ENV.API_URL;
const router = createRouter({
    linkActiveClass: "active",
    mode: 'history',
    history: createWebHistory(),
    routes,
    scrollBehavior() {
        return { left: 0, top: 0 }
    }
});

// [iter15-mega-fix C-003 2026-05-10] Public-friendly surfaces: routes that
// MUST render even when the user is not authenticated, instead of bouncing
// to /login. The OSS (customer order-status screen) is mounted on a public
// wall display — landing on a login form is a P0 UX defect.
const PUBLIC_FRIENDLY_AUTH_ROUTES = new Set([
    "admin.order-status-screen",
]);
const isPublicFriendlyAuthRoute = (to) => {
    if (to && to.name && PUBLIC_FRIENDLY_AUTH_ROUTES.has(to.name)) return true;
    const path = (to && to.path) || "";
    return path === "/admin/order-status-screen" || path === "/order-status-screen" || path === "/order-status";
};

router.beforeEach((to, from, next) => {
    const isKioskRoute =
        (to.path || '').startsWith('/kiosk') ||
        to.matched.some((record) => record.meta && record.meta.isKiosk);
    if (isKioskRoute) {
        ensureKioskLocale();
    }

    // [STAFF-ONLY-V1] Bloque toutes les routes "vitrine client" (Home/Menu/Offers/etc.)
    // et redirige vers /login quand STAFF_ONLY_MODE=true. Kiosk reste public autonome.
    if (isStaffOnly() && !isKioskRoute && to.meta && to.meta.isFrontend === true) {
        if (!STAFF_ONLY_FRONTEND_ALLOWLIST.has(to.name)) {
            return next({ name: isAuthenticated() ? "admin.dashboard" : "auth.login" });
        }
    }

    if (to.meta.auth === true) {
        if (!store.getters.authStatus) {
            // [iter15-mega-fix C-003 2026-05-10] OSS / customer screens render
            // even unauthenticated — backend still 401s on /admin/oss-order
            // and the screen shows an empty list, but at least no login form
            // ever leaks to the customer wall display.
            if (isPublicFriendlyAuthRoute(to)) {
                return next();
            }
            next({ name: "auth.login" });
        } else {
            if (to.meta.isFrontend === false) {
                if (to.meta.access === false) {
                    // [CV1-WIZARD-COMPOSABLE-001 T-WC-PERM-01] Toast clair + redirect
                    // contextuel au lieu du redirect aveugle vers route.exception.
                    return handlePermissionDenied(to, next);
                } else {
                    next();
                }
            } else {
                next();
            }
        }
    } else if (to.name === "auth.login" && store.getters.authStatus) {
        // [STAFF-ONLY-V1] En staff-only, respecter la landing du rôle (POS => /admin/pos).
        next(isStaffOnly() ? authenticatedStaffLanding() : { name: "frontend.home" });
    } else {
        next();
    }
});
export default router;
