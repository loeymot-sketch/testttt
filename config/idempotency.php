<?php

/**
 * F-VERIFY-09-02 — HTTP-level idempotency configuration.
 *
 * `enabled`             : master flag, default OFF for safe roll-out (per PLAN_P11 §2).
 * `ttl_seconds`         : how long a COMPLETED replay record is kept (24h default).
 * `pending_ttl_seconds` : how long a PENDING placeholder lives before self-
 *                         expiring (30s default). Decoupled from `ttl_seconds`
 *                         so SIGKILL/server-restart between Phase-2 acquire()
 *                         and Phase-3 release() does NOT trap the key for 24h.
 *                         Source: Phase F.6 audit finding F-6-6-FIND-04 P2.
 *                         Trade-off: with 30s, a >30s slow request can be
 *                         re-acquired during execution; DB UNIQUE backstop
 *                         (PLAN_P11 §1.2) remains the safety net, not this TTL.
 * `race_wait_ms`        : time to wait for an in-flight twin request to publish
 *                         its COMPLETED record before returning 425.
 * `fail_open`           : when true, missing/unhealthy storage falls back to the
 *                         app-layer UNIQUE backstop instead of returning 503.
 * `required_routes`     : opt-in list. Routes outside this list are *not*
 *                         rejected when the header is missing — backwards-compat
 *                         with existing kiosk/mobile clients.
 * `cache_store`         : null = `cache.default` (`array` in tests, `redis` in prod).
 *                         Override only in unusual deployments.
 */

return [
    'enabled'             => env('IDEMPOTENCY_MIDDLEWARE_ENABLED', false),
    'ttl_seconds'         => (int) env('IDEMPOTENCY_TTL_SECONDS', 86400),
    'pending_ttl_seconds' => (int) env('IDEMPOTENCY_PENDING_TTL_SECONDS', 30),
    'race_wait_ms'        => (int) env('IDEMPOTENCY_RACE_WAIT_MS', 1500),
    'fail_open'           => (bool) env('IDEMPOTENCY_FAIL_OPEN', false),

    'required_routes' => [
        // [IDEMPOTENCE 2026-11-04] Vitrine de l'application (admin) : création de bandeau, publication, retour
        // arrière portaient l'intergiciel sans figurer ici — la clé restait facultative, l'écran n'en envoyait
        // aucune, et la protection annoncée (« double envoi rejoué, pas recréé ») était inerte. L'écran
        // (StorefrontComponent) envoie désormais une clé stable par geste ; la sentinelle
        // IdempotencyRequiredRoutesCoverageTest a attrapé l'écart.
        'api/admin/storefront/banners',
        'api/admin/storefront/publish',
        'api/admin/storefront/rollback',
        // [FIDÉLITÉ COMPTOIR 2026-08-12] Les deux écritures de fidélité au comptoir. Elles portaient
        // déjà l'intergiciel `idempotency`, mais SANS figurer ici la clé restait FACULTATIVE : un
        // client qui l'oublie passait quand même, et un double appui créait un second compte ou
        // relançait le crédit. Le crochet et l'exigence sont deux choses distinctes — la sentinelle
        // `IdempotencyRequiredRoutesCoverageTest` existe précisément pour attraper cet écart, et
        // c'est elle qui l'a attrapé.
        // [GOAL CAISSE/CUISINE #3 2026-10-02] Purge des anciennes commandes jamais payées : écriture
        // destructive-logique (annulation + audit). EncaissementComponent envoie déjà la clé ; un
        // double appui ne doit pas relancer la purge.
        'api/admin/pos/counter-collect/purge-previous',
        // [LIVRAISON 2026-10-20] Les trois gestes du livreur (départ, arrivée + photo, remise) : la remise
        // déclenche l'encaissement à la porte et la séquence fiscale ; un double appui réseau ne doit jamais
        // les rejouer. L'écran /livreur envoie déjà la clé sur chaque écriture.
        'api/admin/pos-delivery/stops/depart',
        'api/admin/pos-delivery/stops/deliver',
        'api/frontend/delivery-run/depart',
        'api/frontend/delivery-run/stops/*/arrive',
        'api/frontend/delivery-run/stops/*/deliver',
        // [LIVREUR CAISSE 2026-11-02] Clôture du service du livreur (espèces comptées) : un double appui ne doit rien rejouer.
        'api/frontend/delivery-run/cash/close',
        // [CAISSE LIVREUR 2026-12-01] Argent rendu par le livreur, et gestes de la caisse sur sa caisse (paie, reçu, confirmation,
        // clôture à sa place, validation) : chacun écrit un mouvement ou fige un service — un double appui ne doit rien rejouer.
        'api/frontend/delivery-run/cash/handover',
        'api/admin/pos-delivery/cash/*/pay',
        'api/admin/pos-delivery/cash/*/receive',
        'api/admin/pos-delivery/cash/*/close',
        'api/admin/pos-delivery/cash/*/validate',
        'api/admin/pos-delivery/cash/movements/*/confirm',
        // [LIVRAISON QR 2026-11-01] Validation de la remise par QR : encaissement à la porte + numéro fiscal, comme /deliver.
        'api/frontend/delivery-handover/confirm',
        // [GOAL REMARQUES 2026-10-03 · R-060] Même famille : suppression d'un geste des commandes
        // téléphone du jour. Un double appui ne doit pas relancer la purge (revue adverse vague 2).
        'api/admin/pos/counter-collect/purge-phone-today',
        'api/admin/pos-loyalty/customers',
        'api/admin/pos-order/*/attach-loyalty',
        // [ONB-13 T-3.1.1 2026-08-27] Les DEUX routes qui ecrivent reellement les points
        // manquaient a l'appel du 12/08 : celui-ci a ajoute `customers` et `attach-loyalty`
        // et oublie `credit-manual` et `deduct-manual`. Meme famille, meme risque, oubliees.
        // Elles portaient bien l'intergiciel, mais sans figurer ici la cle restait
        // FACULTATIVE : un double appui creditait ou debitait deux fois. La sentinelle
        // IdempotencyRequiredRoutesCoverageTest etait ROUGE — verifie en la lancant, pas
        // en la supposant. La modale POS envoie deja X-Idempotency-Key sur les deux :
        // rendre l'exigence obligatoire ne casse aucun appelant existant.
        'api/admin/pos-loyalty/credit-manual',
        'api/admin/pos-loyalty/deduct-manual',
        // Meme situation pour l'ajustement de matiere premiere : un rejeu doublait
        // l'ajustement de stock. RawMaterialAdjustComponent envoie deja l'en-tete.
        'api/admin/raw-materials/*/adjust',
        'api/admin/pos',
        'api/admin/pos-order/change-payment-status/*',
        'api/admin/pos-order/select-delivery-boy/*',
        'api/admin/online-order/change-payment-status/*',
        'api/admin/online-order/select-delivery-boy/*',
        'api/admin/table-order/change-payment-status/*',
        'api/frontend/order',
        'api/frontend/order/*/payment-confirm',
        // [P1-4 SÉCU 2026-08-04] mollie-checkout portait le middleware `idempotency` (routes/api.php)
        // mais était ABSENT d'ici → un appelant OMETTANT X-Idempotency-Key traversait SANS dédup →
        // avec cardToken la création DU paiement EST l'encaissement → retry sur timeout = 2ᵉ débit
        // réel. Requis ici = la clé devient OBLIGATOIRE (422 si absente), plus de bypass silencieux.
        // Sentinelle IdempotencyRequiredRoutesCoverageTest rouge depuis le 08-03 → verte.
        'api/frontend/order/*/mollie-checkout',

        // [FIX 2026-08-25] Trois routes portaient l'intergiciel `idempotency` sans figurer ici :
        // la clé restait donc FACULTATIVE, et un appelant qui l'omet traversait sans dédup.
        //   · pos-loyalty/credit-manual  → crédite des points au comptoir (de la valeur)
        //   · pos-loyalty/deduct-manual  → en déduit
        //   · raw-materials/{id}/adjust  → corrige un stock matière, avec raison obligatoire
        // Un double appui sur l'un des deux premiers crédite ou débite deux fois un client ;
        // sur le troisième, il fausse un inventaire.
        //
        // Vérifié avant d'exiger la clé, pour ne casser aucune interface : les trois appelants
        // l'envoient DÉJÀ — `PosLoyaltyIdentifyModal.vue:722,756` (`cleIdempotence`) et
        // `RawMaterialAdjustComponent.vue:290` (`buildIdempotencyHeaders`). Les inscrire ici ne
        // change donc rien au parcours réel : ça supprime seulement le bypass silencieux.
        //
        // C'est la sentinelle `IdempotencyRequiredRoutesCoverageTest` qui les a signalées — elle
        // était rouge et personne n'avait donné suite.
        'api/admin/pos-loyalty/credit-manual',
        'api/admin/pos-loyalty/deduct-manual',
        'api/admin/raw-materials/*/adjust',
        // [GOAL-CMS-2026-05-18 C-P0-H heal] — close header-omission bypass on
        // every route declared with `idempotency` middleware. Source: R3
        // T-1.4.2 Sec S-1 + sentinel `IdempotencyRequiredRoutesCoverageTest`
        // which surfaced 10 more URIs the R3 finding's literal list missed
        // (different `/pos/` prefix on cash-drawer + 6 change-status flows).
        // Without these entries the middleware silent-passes on missing
        // X-Idempotency-Key → double-execute on retry (double charge,
        // double cash-drawer-open, double order-status-change).
        'api/admin/pos/counter-collect/*/confirm',
        'api/admin/pos/counter-collect/*/cancel',
        // [CAISSE 2026-09-29] Annulation GROUPÉE des commandes des journées passées.
        // C'est l'écriture la plus lourde de cet écran : un rejeu réseau sur un
        // second lot annulerait des commandes d'une AUTRE journée que celle que le
        // caissier avait sous les yeux quand il a confirmé. La clé rend le rejeu
        // inoffensif. (Le COMPTAGE est une route GET distincte, sans clé : une
        // lecture n'a pas à en porter.)
        'api/admin/pos/counter-collect/cancel-stale',
        'api/admin/pos/collect-kiosk-cash/*',
        // [SEC MISSION-12 2026-07-31] Sortie de stock (repas perso / perte) : décrémente le stock →
        // un rejeu réseau doit être idempotent (sinon double-décrément + double trace). La modale envoie
        // déjà X-Idempotency-Key ; l'ajout ici active l'enforcement + rend verte la sentinelle CI
        // IdempotencyRequiredRoutesCoverageTest (la route portait le middleware sans être couverte).
        'api/admin/pos/stock-outflow',
        // [FACTURE PRO 2026-11-14] Création et annulation d'une facture pro : un rejeu réseau ne doit
        // pas émettre deux factures (deux numéros) ni rejouer une annulation. La page envoie la clé.
        'api/admin/pos/pro-invoices',
        'api/admin/pos/pro-invoices/*/cancel',
        'api/admin/pos/orders/*/print-receipt',
        // [ULTRA-AUDIT 2026-07-02] Route print-kitchen porte le middleware `idempotency`
        // (routes/api.php) mais manquait dans required_routes → IdempotencyRequiredRoutesCoverageTest
        // rouge. Même défense-en-profondeur que print-receipt (pas de double impression cuisine au retry).
        'api/admin/pos/orders/*/print-kitchen',
        'api/admin/pos/cash-drawer/open',
        'api/admin/pos/cash-drawer/sessions/open',
        'api/admin/pos/cash-drawer/sessions/*/close',
        'api/admin/pos/cash-drawer/sessions/*/reconcile',
        'api/admin/pos-order/*/refund-with-counter-entry',
        'api/admin/pos-order/change-status/*',
        // [QA 2026-09-28 · addendum triage C] Suppression d'une commande (DELETE
        // api/admin/pos-order/{order}) : route DESTRUCTIVE laissée nue, alors que
        // toutes ses voisines mutantes portaient déjà le middleware et que le
        // client envoyait déjà l'en-tête — la protection anti-rejeu était inerte.
        // Le motif ne comporte qu'un segment, il ne peut donc pas viser
        // change-status/* ni */refund-with-counter-entry (deux segments).
        'api/admin/pos-order/*',
        'api/admin/online-order/change-status/*',
        'api/admin/table-order/change-status/*',
        'api/admin/kds-order/change-status/*',
        // [Audit 2026-05-29 SUP-2 — IdempotencyRequiredRoutesCoverageTest fix]
        // KDS chef "Annuler bump" / recall route (heal-5 / Wave Polish Final
        // 2026-05-21) ships `idempotency` middleware at routes/api.php:1159
        // but was missing from required_routes — sentinel rouge en CI.
        // Identique au pattern change-status/* ci-dessus + même defense-in-depth
        // (idempotency + throttle:kds-bump) au router.
        'api/admin/kds-order/recall/*',
        // Item-level bump/recall mutate the same order state and therefore
        // require the idempotency key just like the order-level KDS routes.
        'api/admin/kds-order/items/*/bump',
        'api/admin/kds-order/items/*/recall',
        // [REMETTRE-EN-PRÉPARATION 2026-08-13] Même oubli que `recall/*` juste au-dessus, à cinq
        // ans d'écart : la route est câblée avec l'intergiciel d'idempotence dans routes/api.php
        // mais je ne l'avais pas déclarée ici. La sentinelle l'a attrapée — c'est précisément son
        // travail, et elle avait déjà servi pour `recall`. Sans cette ligne, l'en-tête
        // d'idempotence n'est pas EXIGÉ : un double appui du cuisinier sur « remettre en
        // préparation » passerait deux fois, écrivant deux transitions au registre pour un seul
        // geste.
        'api/admin/kds-order/reopen/*',
        'api/frontend/order/change-status/*',
        'api/frontend/delivery-boy-order/change-status/*',
        // Livreur cash-session routes (new V1.0.2-sub6-3 NF525 cash session
        // foundation, commit 3d5ca01f6 — parallel mission)
        'api/admin/delivery-boy/cash-sessions/open',
        'api/admin/delivery-boy/cash-sessions/*/close',
        'api/admin/delivery-boy/cash-sessions/*/reconcile',
        // [LCS-S-002 / 2026-05-19] Loyalty redeem — mobile sends Idempotency-Key
        // per B-02 spec but server ignored before this commit. Network retry
        // would double-debit loyalty points balance.
        'api/frontend/loyalty/redeem',
        // [ULTRA-AUDIT Wave 2 2026-07-04] Miroir du crédit : /add-points (staff auth:sanctum)
        // doit être idempotent comme /redeem — retry réseau = double-crédit de points sinon.
        'api/frontend/loyalty/add-points',
        // [Wave E-1 / 2026-05-19] POS cashier loyalty redeem at-payment.
        // Route declared `idempotency` middleware in routes/api.php but was
        // missing from required_routes — WE-4 final convergence sentinel
        // IdempotencyRequiredRoutesCoverageTest correctly flagged the gap.
        'api/admin/pos-order/*/redeem-loyalty',
    ],

    'cache_store' => env('IDEMPOTENCY_CACHE_STORE'),
];
