<template>
    <!--
      [POS-V5-DESIGN-CONVERGENCE 2026-05-02] Refonte design POS V5 "warm premium".
      - Conserve la classe `fk-pos-v4` pour rollback éventuel via [data-pos-v4-disabled].
      - Ajoute la classe `pos-v5-shell` qui active la typo Inter, le bg crème warm
        et le système de tokens unifié défini dans foundations/pos-v5-tokens.css.
      - Le wizard kiosk reste FROZEN (KioskWizardComponent + kiosk-wizard.css).
      - Aucune logique métier touchée : pricing, OrderStatus, branch_id, dispatch
        intacts. Cf. plans/PLAN_POS_V5_DESIGN_CONVERGENCE_2026-05-02.md.
    -->
    <section class="pos-v5-shell fk-pos-v4 pos-v4-shell" data-pos-v4-shell data-pos-v5-shell>
    <!--
      [POS-OFFLINE-WIRE 2026-05-17] Visible degraded-mode banner driven by the
      `usePosOfflineState` composable (helper landed in V1.0.2, wired here).
      Renders ABOVE the operator header so the cashier cannot miss the state.
      role="alert" + aria-live="polite" → screen-reader announce on transition.
      data-testid stable hooks for Playwright/Vitest. Does not touch frozen-zone
      (PaymentComponent / pos-wizard.js / admin-pos-v4.blade.php untouched).
    -->
    <div
      v-if="!isOnline || queueDepth > 0 || quarantineDepth > 0"
      class="pos-offline-banner"
      :class="{ 'pos-offline-banner--quarantine': isOnline && quarantineDepth > 0 }"
      role="alert"
      aria-live="polite"
      data-testid="pos-offline-banner"
    >
      <strong class="pos-offline-banner__label">
        <!-- Hors connexion est l'état le plus urgent pour le caissier : il prime sur la
             quarantaine, qui est un contrôle différé. -->
        {{ !isOnline ? '⚠ HORS CONNEXION' : (quarantineDepth > 0 ? '⛔ CONTRÔLE REQUIS' : '⚠ MODE DÉGRADÉ') }}
      </strong>
      <!--
        [REPLAN_8 2026-08-24] Les trois messages COEXISTENT au lieu de s'écraser.
        Avant, `quarantineDepth > 0` mettait le message hors-ligne en `v-else-if` : or une entrée
        en quarantaine n'est JAMAIS retirée (aucun chemin ne la supprime), donc dès qu'un poste en
        avait une, l'avertissement « Hors connexion : aucune commande n'est enregistrée
        localement » devenait définitivement invisible — exactement quand il compte le plus.
      -->
      <span
        v-if="!isOnline"
        class="pos-offline-banner__detail pos-offline-banner__detail--offline"
        data-testid="pos-offline-detail"
      >
        Hors connexion : aucune commande n’est enregistrée localement. Vérifiez l’enregistrement serveur avant tout encaissement.
      </span>
      <span v-if="quarantineDepth > 0" class="pos-offline-banner__detail" data-testid="pos-offline-quarantine-detail">
        {{ quarantineDepth }} ancienne(s) commande(s) locale(s) non rejouée(s). Vérifiez avec un responsable avant de servir ou d’encaisser.
      </span>
      <span v-if="isOnline && quarantineDepth === 0 && queueDepth > 0" class="pos-offline-banner__detail">
        Commandes signées en attente (<span data-testid="pos-offline-queue-depth">{{ queueDepth }}</span>)
      </span>
      <button
        v-if="queueDepth > 0"
        type="button"
        class="pos-offline-banner__sync"
        :disabled="isFlushing"
        data-testid="pos-offline-sync"
        @click="tryManualFlush"
      >{{ isFlushing ? 'Synchronisation…' : 'Synchroniser' }}</button>
      <button
        v-if="quarantineDepth > 0"
        type="button"
        class="pos-offline-banner__sync pos-offline-banner__sync--secondary"
        data-testid="pos-offline-copy-diagnostic"
        @click="copyOfflineQuarantineDiagnostic"
      >Copier le diagnostic</button>
    </div>
    <a href="#pos-cart" class="pos-v5-skip-link sr-only focus:not-sr-only">{{ $t('a11y.skip_to_cart') }}</a>
    <!-- [iter15-mega-fix D-003 2026-05-10] aria-live region now reflects the
         latest availability change so screen readers announce rupture broadcasts
         without depending on the item being in cart. data-testid lets E2E specs
         identify it unambiguously in dom.html. -->
    <div
      id="pos-a11y-live"
      class="sr-only pos-v5-sr-only"
      aria-live="polite"
      aria-atomic="true"
      data-testid="pos-availability-live"
    >{{ availabilityAnnouncement }}</div>
    <ConnectionStatusBanner suppress-transient suppress-session-invalid />
    <LoadingComponent :props="loading" />

    <VoiceOrderAssistantPanel
        v-if="voiceAssistantMode"
        :branch-id="cashSessionBranchId"
        :user-id="voiceOrderUserId"
        :link-state="voiceOrderLinkState"
        @select-call="onVoiceOrderCallSelected"
        @apply-caller="applyVoiceOrderCaller"
        @review-item="reviewVoiceOrderItem"
        @retry-link="retryPendingVoiceOrderLink"
    />

    <div class="pos-v4-main md:w-[calc(100%-316px)] lg:w-[calc(100%-302px)] xl:w-[calc(100%-376px)]">
        <!-- [CAISSE COMPACTE 2026-11-24] Ce bandeau vit désormais DANS la colonne de la caisse : hors d'elle il passait
             sous le ticket, et sa croix de fermeture (poussée à droite) était recouverte — impossible à toucher. -->
        <!-- [iter15-mega-fix D-003 2026-05-10] Persistent visible chip listing
             currently ruptured items in the active branch. Driven by itemsRaw so
             it survives a page reload (the broadcast-only toast does not). -->
        <div
          v-if="availabilityBannerVisible"
          role="alert"
          aria-live="polite"
          class="pos-availability-banner"
          data-testid="pos-availability-banner"
          style="margin: 0 2px 6px; padding: 5px 12px; border-radius: 10px; background: #FFF4F4; border: 1px solid #F5BFBF; color: #991B1B; font-size: 13px; font-weight: 600; display: flex; align-items: center; gap: 8px; line-height: 1.3;"
        >
          <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
          <span class="pos-availability-banner__label">{{ availabilityBannerLabel }}</span>
          <button
            type="button"
            class="pos-availability-banner__dismiss"
            :aria-label="$t('button.close') || 'Fermer'"
            @click="dismissAvailabilityBanner"
            style="margin-left: auto; background: transparent; border: 0; color: #991B1B; font-size: 16px; line-height: 1; cursor: pointer;"
          >&times;</button>
        </div>
        <!--
          [CAISSE COMPACTE 2026-11-24 · propriétaire] « Tout ce qui est en haut ne doit pas prendre beaucoup d'espace —
          deux lignes pour rien. Agrandir au maximum l'espace. »
          Mesuré avant (zoom caisse 0,9 compris) : ce bandeau faisait 252 px à 1280×720, 209 px à 1366×768, 126 px à
          1920×1080 — couronne, « Caisse Le Cayenne », « Commande rapide », « Filiale #1 », puis deux rangées de boutons
          sous deux intertitres. La grille des produits commençait à 987 px sur un écran de 720 : hors de l'écran.
          Le bandeau devient UN RUBAN d'une ligne : chaque bouton porte son icône au-dessus de son nom, rien n'est
          retiré, rien n'est caché dans un menu. Le titre reste dans la page pour les lecteurs d'écran ; « Filiale #1 »
          (un seul restaurant) et les intertitres ne sont plus affichés. Mêmes boutons, mêmes @click, mêmes data-testid.

          DEUX PLACES POSSIBLES, UNE SEULE RÈGLE (`support/rubanCaisse.js`) : quand le ruban tient en entier sur une
          ligne dans la barre du haut (entre le logo et le compte), il y MONTE et ne coûte plus aucune ligne à la
          caisse ; sinon il reste ici, dans la page, où il peut se replier. `Teleport` déplace le même bloc : mêmes
          boutons, mêmes écouteurs, aucun doublon. Le bloc n'est plus un `<header role="banner">` : monté dans la
          barre, il serait une bannière dans une bannière.

          La cible est L'ÉLÉMENT lui-même (`cibleRuban`), jamais un sélecteur : au premier chargement, Vue construit
          la caisse AVANT que la barre du haut soit attachée au document — un sélecteur ne trouvait rien, et activer
          le déplacement vers une cible introuvable cassait le rendu de toute la caisse (grille figée sur ses
          cadres gris, constaté au navigateur). Tant que l'élément n'est pas trouvé, le ruban reste dans la page.
        -->
        <Teleport :to="cibleRuban" :disabled="!rubanDansEntete || !cibleRuban">
        <div
            ref="ruban"
            class="pos-v5-operator-bar pos-v4-operator-bar pos-ruban"
            data-testid="pos-ruban"
            :data-ruban-place="rubanDansEntete ? 'entete' : 'page'"
        >
            <h1 class="pos-v5-operator-bar__title pos-v4-title pos-ruban__titre">Caisse Le Cayenne — Commande rapide</h1>
            <!--
              [POS-V5 HEADER-REORG 2026-07-21] Barre d'actions regroupée en 2
              clusters lisibles : « Commandes » (À encaisser borne · Encaissement ·
              Suivi · Archives · Écran client) et « Caisse » (Tiroir · Session ·
              Rupture · Fidélité). Réorganisation VISUELLE + a11y (role=group)
              UNIQUEMENT : chaque bouton conserve son variant, son @click, son
              :to et son data-testid à l'identique. 2 accès manquants ajoutés :
              Encaissement (admin.encaissement) + Archives (admin.historique.list),
              calqués sur le bouton Suivi. Aucune logique métier touchée.
            -->
            <nav class="pos-v5-operator-bar__actions pos-v4-operator-actions" aria-label="Actions caisse">
                <!-- Cluster 1 — Commandes : voir / encaisser / suivre / archiver -->
                <div
                    class="pos-op-cluster"
                    role="group"
                    :aria-label="$t('label.orders')"
                    data-testid="pos-op-cluster-orders"
                >
                    <span class="pos-op-cluster__label" aria-hidden="true">{{ $t('label.orders') }}</span>
                    <div class="pos-op-cluster__row">
                        <PosV5Button
                            v-if="kioskCashOrders.length > 0"
                            variant="kiosk-cash"
                            size="md"
                            data-testid="kiosk-cash-open"
                            :badge="kioskCashOrders.length"
                            :title="$t('pos.kiosk_counter_collect_hint')"
                            @click="showKioskCashPanel = true"
                        >
                            <template #icon>🖥️</template>
                            <span class="pos-ruban__lib">{{ $t('pos.kiosk_counter_collect_short') }}</span>
                        </PosV5Button>
                        <!--
                          [POS-V5 HEADER-REORG 2026-07-21] Accès « Encaissement » —
                          router-link vers la vraie page d'encaissement par origine
                          (admin.encaissement / EncaissementComponent). Calqué sur le
                          bouton Suivi ci-dessous ; nom de route stubé dans pos-app.js.
                        -->
                        <PosV5Button
                            variant="ghost"
                            size="md"
                            as="router-link"
                            :to="{ name: 'admin.encaissement' }"
                            data-testid="pos-encaissement-open"
                            :title="$t('menu.encaissement')"
                            :aria-label="$t('menu.encaissement')"
                        >
                            <template #icon>💶</template>
                            <span class="pos-ruban__lib">{{ $t('menu.encaissement') }}</span>
                        </PosV5Button>
                        <PosV5Button
                            variant="ghost"
                            size="md"
                            as="router-link"
                            :to="{ name: voiceAssistantRouteName }"
                            data-testid="pos-voice-assistant-open"
                            title="Assistant commandes téléphone"
                            aria-label="Assistant commandes téléphone"
                        >
                            <template #icon>🎧</template>
                            <span class="pos-ruban__lib">Assistant</span>
                        </PosV5Button>
                        <!--
                          [POS-V5] Bouton suivi commandes — variant tracker.
                          Tone "ready" = halo vert pulsant dès qu'une commande passe à PREPARED.
                          Aucun popup, aucun son — juste un signal visuel pour le caissier.
                          [POS-V5 R2] Label visible dès lg (1024px) au lieu de xl (1280px) pour
                          réduire le risque d'icônes orphelines sur écrans tablet/laptop courants.
                        -->
                        <!--
                          [GOAL CAISSE CONTRÔLE 2026-09-02] « Suivi commandes » EST le tiroir.

                          UN SEUL BOUTON, délibérément. La première version en ajoutait un seul
                          second, « Commandes » ; la capture a montré le résultat : deux boutons
                          voisins disant tous deux « les commandes », avec DEUX NOMBRES DIFFÉRENTS
                          (« 6 » d'un côté, « 3 💶 2 🛎️ » de l'autre), qu'aucun caissier ne peut
                          réconcilier. C'est très exactement le défaut que ce chantier corrige —
                          « je me perds ». Le libellé conservé est celui que le propriétaire
                          connaît déjà.

                          Le bouton reste un `router-link`, même `:to`, même `data-testid` : les
                          bancs qui vérifient sa présence restent verts, son `href` est réel depuis
                          le correctif de `PosV5Button`, et Ctrl-clic / clic du milieu ouvrent
                          toujours la page complète dans un onglet. Ce qui change : le clic SIMPLE
                          ouvre le tiroir au lieu de remplacer le document — 15,6 s mesurées avant
                          correctif depuis /admin/pos-v4, 95 ms après.

                          L'écouteur est en phase de CAPTURE sur l'enveloppe : celui de
                          `router-link` est posé sur l'ancre elle-même et gagnerait sinon la course.
                        -->
                        <span
                            class="pos-op-suivi-intercept"
                            @click.capture="interceptSuivi"
                        >
                            <PosV5Button
                                variant="tracker"
                                size="md"
                                as="router-link"
                                :to="{ name: 'admin.pos-orders.tracker' }"
                                :tone="filesControle.pretes.length > 0 ? 'ready' : 'neutral'"
                                data-testid="pos-tracker-open"
                                :title="$t('pos.controle.bouton_hint')"
                                :aria-label="$t('pos.tracker.button_label')"
                            >
                                <template #icon>📋</template>
                                <span class="pos-ruban__lib pos-ruban__lib--court">Suivi</span>
                                <span class="pos-ruban__lib pos-ruban__lib--long">{{ $t('pos.tracker.button_label') }}</span>
                                <!--
                                  DEUX pastilles, jamais un total.
                                  Elles remplacent l'ancien compteur unique `activeOrdersStats.active`
                                  (ACCEPT + PREPARING + PREPARED confondus). Ce nombre-là ne
                                  correspondait à AUCUNE action : « 6 » ne dit ni combien d'argent
                                  attend, ni combien de clients attendent leur sac. Les deux
                                  nombres qui suivent ne sont pas de même nature et ne doivent
                                  jamais être additionnés — « 3 💶 » c'est de la recette non
                                  encaissée, « 2 🛎️ » c'est quelqu'un debout au comptoir.
                                  Le compteur cuisine n'est pas ici mais sur le ticket, là où le
                                  regard est déjà posé pendant la saisie : une troisième pastille
                                  ferait ~130 px dans une pilule de 22 px, sur une barre qui
                                  s'empile déjà en deux rangs sous 1439 px.
                                -->
                                <template
                                    v-if="filesControle.encaisser.length > 0 || filesControle.pretes.length > 0"
                                    #badge
                                >
                                    <span
                                        v-if="filesControle.encaisser.length > 0"
                                        class="pos-ctrl-pastille pos-ctrl-pastille--argent pos-v5-tabular"
                                        data-testid="pos-control-badge-cash"
                                    >{{ filesControle.encaisser.length }} 💶</span>
                                    <span
                                        v-if="filesControle.pretes.length > 0"
                                        class="pos-ctrl-pastille pos-ctrl-pastille--pretes pos-v5-tabular"
                                        data-testid="pos-control-badge-ready"
                                    >{{ filesControle.pretes.length }} 🛎️</span>
                                </template>
                            </PosV5Button>
                        </span>
                        <!--
                          [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] « Accéder aux écrans de la cuisine depuis la caisse : voir ce
                          qu'il y a ; une commande que j'ai sortie moi-même, ils ont oublié de la mettre prête — la valider. »
                          Ouvre le tiroir sur l'onglet Cuisine (Prête / Remise sur chaque commande, et « Écran cuisine complet »).
                          Le nombre = commandes en cuisine, même prédicat que le ticket en cours (`filesControle`).
                        -->
                        <PosV5Button
                            variant="ghost"
                            size="md"
                            data-testid="pos-kitchen-open"
                            :badge="filesControle.cuisine.length || null"
                            title="Cuisine : voir les commandes en préparation, les marquer prêtes ou remises"
                            aria-label="Cuisine : voir les commandes en préparation"
                            @click="ouvrirTiroirControle('cuisine')"
                        >
                            <template #icon>🍳</template>
                            <span class="pos-ruban__lib">Cuisine</span>
                        </PosV5Button>
                        <!--
                          [T-D STOCK-IA 2026-08-16 · GOAL owner] "sur la caisse voir le nombre
                          de stock faible... pour préparer la liste à acheter demain" — même
                          tick de polling que le tracker ci-dessus (loadLowStockCount), même
                          endpoint que le widget dashboard (admin/stock/low-alerts). Masqué à
                          zéro alerte (pas de bruit visuel permanent).
                        -->
                        <PosV5Button
                            v-if="lowStockCount > 0"
                            variant="ghost"
                            size="md"
                            as="router-link"
                            :to="{ name: 'admin.stock.rupture' }"
                            :badge="lowStockCount"
                            data-testid="pos-low-stock-open"
                            :title="$t('pos.low_stock.button_hint')"
                        >
                            <template #icon>📦</template>
                            <span class="pos-ruban__lib">{{ $t('pos.low_stock.button_label') }}</span>
                        </PosV5Button>
                        <!--
                          [POS-V5 HEADER-REORG 2026-07-21] Accès « Archives » —
                          router-link vers l'historique unifié de toutes les commandes
                          (admin.historique.list / HistoriqueListComponent). Calqué sur
                          le bouton Suivi ; nom de route stubé dans pos-app.js.
                        -->
                        <PosV5Button
                            variant="ghost"
                            size="md"
                            as="router-link"
                            :to="{ name: 'admin.historique.list' }"
                            data-testid="pos-archives-open"
                            :title="$t('menu.historique')"
                            :aria-label="$t('menu.historique')"
                        >
                            <template #icon>🗂️</template>
                            <span class="pos-ruban__lib">{{ $t('menu.historique') }}</span>
                        </PosV5Button>
                        <!-- [FACTURE PRO 2026-11-14 · propriétaire] Facture à montant libre pour un client
                             professionnel, hors ticket de caisse (page admin.facture-pro, stub dans pos-app.js). -->
                        <PosV5Button
                            variant="ghost"
                            size="md"
                            as="router-link"
                            :to="{ name: 'admin.facture-pro' }"
                            data-testid="pos-facture-pro-open"
                            :title="$t('menu.facture_pro')"
                            :aria-label="$t('menu.facture_pro')"
                        >
                            <template #icon>🧾</template>
                            <span class="pos-ruban__lib pos-ruban__lib--court">Facture</span>
                            <span class="pos-ruban__lib pos-ruban__lib--long">{{ $t('menu.facture_pro') }}</span>
                        </PosV5Button>
                        <PosV5Button
                            variant="ghost"
                            size="md"
                            as="router-link"
                            :to="{ name: 'admin.order-status-screen' }"
                            target="_blank"
                            rel="noopener"
                            :title="$t('pos.tracker.customer_screen_hint')"
                            :aria-label="$t('pos.tracker.customer_screen')"
                        >
                            <template #icon>🖥️</template>
                            <span class="pos-ruban__lib pos-ruban__lib--court">Écran</span>
                            <span class="pos-ruban__lib pos-ruban__lib--long">{{ $t('pos.tracker.customer_screen') }}</span>
                        </PosV5Button>
                    </div>
                </div>
                <span class="pos-op-cluster__divider" aria-hidden="true"></span>
                <!-- Cluster 2 — Caisse : tiroir / session / rupture / fidélité -->
                <div
                    class="pos-op-cluster"
                    role="group"
                    :aria-label="$t('label.caisse')"
                    data-testid="pos-op-cluster-caisse"
                >
                    <span class="pos-op-cluster__label" aria-hidden="true">{{ $t('label.caisse') }}</span>
                    <div class="pos-op-cluster__row">
                        <!--
                          [POS-V5] No-sale / open drawer — variant ghost neutral (pas de halo).
                          Discoverable mais ne compete jamais avec paiement / tracker.
                          Backend bridge kioskHardware.openDrawer() inchangé.
                        -->
                        <PosV5Button
                            variant="ghost"
                            size="md"
                            class="pos-v4-no-sale-btn"
                            data-testid="pos-no-sale"
                            :title="$t('pos.no_sale_hint')"
                            :aria-label="$t('pos.no_sale')"
                            :disabled="noSaleBusy"
                            :loading="noSaleBusy"
                            @click="triggerNoSaleOpenDrawer"
                        >
                            <template #icon>💵</template>
                            <span class="pos-ruban__lib pos-ruban__lib--court">Tiroir</span>
                            <span class="pos-ruban__lib pos-ruban__lib--long">{{ $t('pos.no_sale') }}</span>
                        </PosV5Button>
                        <!--
                          [AFFICHEUR-CLIENT 2026-09-30] Afficheur client SAGA (2×20) : le total
                          du panier s'y affiche à chaque ajout. Un clic l'appaire une fois ;
                          Chrome s'en souvient, la caisse se reconnecte seule ensuite.
                          Masqué si le navigateur n'a pas Web Serial.
                        -->
                        <PosV5Button
                            v-if="customerDisplayState.status !== 'unsupported'"
                            variant="ghost"
                            size="md"
                            data-testid="pos-customer-display-connect"
                            :tone="customerDisplayState.status === 'connected' ? 'ready' : 'neutral'"
                            :loading="customerDisplayState.status === 'connecting'"
                            :title="customerDisplayState.status === 'connected'
                                ? 'Afficheur client branché : le total du panier s\'y affiche. Cliquer pour changer de port.'
                                : (customerDisplayState.error || 'Brancher l\'afficheur client (total du panier face au client)')"
                            :aria-label="customerDisplayState.status === 'connected' ? 'Afficheur client branché' : 'Brancher l\'afficheur client'"
                            @click="connectCustomerDisplay"
                        >
                            <template #icon>📟</template>
                            <span class="pos-ruban__lib">Afficheur</span>
                            <span
                                v-if="customerDisplayState.status === 'error'"
                                class="pos-v4-cash-stale"
                                aria-hidden="true"
                            >!</span>
                        </PosV5Button>
                        <!--
                          [Sprint 1A 2026-05-16] Bouton "Caisse" — ouvre le dialog de
                          gestion de session caisse (fond de caisse, mouvements, clôture).
                          Variant ghost + tone "ready" quand session active = halo subtil
                          pour signaler au caissier qu'une session est ouverte.
                        -->
                        <PosV5Button
                            variant="ghost"
                            size="md"
                            class="pos-v4-cash-session-btn"
                            data-testid="pos-cash-session-open"
                            :tone="cashSessionActive ? 'ready' : 'neutral'"
                            :title="cashSessionStale
                                ? 'Cette caisse est ouverte depuis ' + cashSessionDays + ' jours — elle n\'a jamais été comptée. Clôturez-la pour connaître votre écart.'
                                : $t('label.cash_session_dialog_title')"
                            @click="openCashSessionDialog"
                        >
                            <template #icon>🏦</template>
                            <span class="pos-ruban__lib">{{ $t('label.cash_session_header_btn') }}</span>
                            <!--
                              [CAISSE 2026-08-13] LE REPÈRE QUI MANQUAIT — et qui a bien failli
                              manquer une seconde fois. J'ai d'abord ajouté `stale` à la réponse du
                              serveur, vu mes tests verts, et écrit « rendu visible ». C'était FAUX :
                              le champ n'était affiché NULLE PART. Exactement le défaut que je
                              venais de diagnostiquer sur ce projet — une fonction livrée, testée,
                              et que personne ne voit — reproduit dans l'heure.

                              Mesuré en production : deux sessions ouvertes depuis 49 et 36 jours,
                              3 818,30 € de mouvements dessous, aucun écart jamais calculé. Une
                              pastille sur le bouton que le caissier a déjà sous les yeux vaut mieux
                              qu'un écran de plus qu'il n'ouvrira pas.
                            -->
                            <span v-if="cashSessionStale" class="pos-v4-cash-stale" aria-hidden="true">!</span>
                        </PosV5Button>
                        <!--
                          [GOAL RUPTURE-CARNET 2026-07-15 / W2] Bouton « Rupture » — ouvre le
                          panel 86 partagé caisse+cuisine. Gate serveur authoritaire :
                          permission `items_edit|availability_toggle` (AvailabilityController).
                          UI masquée tant que la permission n'est pas chargée/accordée.
                        -->
                        <PosV5Button
                            v-if="canToggleAvailability"
                            variant="ghost"
                            size="md"
                            data-testid="pos-availability-panel-open"
                            :title="$t('availability.panel_title')"
                            @click="showAvailabilityPanel = true"
                        >
                            <template #icon>🚫</template>
                            <span class="pos-ruban__lib">{{ $t('availability.button_label') }}</span>
                        </PosV5Button>
                        <!-- [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] When V2
                             dine-in is enabled, render the floorplan link (legacy
                             V2 upgrade path). When V1 default (`pos.dine_in_enabled=
                             false`) — the only V1 production mode — render the
                             loyalty redeem CTA in the same slot. Mutually exclusive
                             so the operator-bar layout stays stable (one button
                             wide). -->
                        <PosV5Button
                            v-if="dineInEnabled"
                            variant="ghost"
                            size="md"
                            as="router-link"
                            :to="{ name: 'admin.pos.floorplan' }"
                            class="pos-v4-floorplan-link"
                            :title="$t('label.floorplan')"
                        >
                            <template #icon>🪑</template>
                            <span class="pos-ruban__lib">{{ $t('label.floorplan') }}</span>
                        </PosV5Button>
                        <!-- [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Main-page
                             loyalty redeem CTA — V1 only (dine-in disabled). Visible
                             when a non-terminal, non-PAID order is in flight; tone
                             shifts to "ready" so the cashier sees the affordance
                             light up the moment an order is created (server-side
                             `pos.redeem-loyalty` permission gate remains the
                             authoritative authz check; this UI gating only hides
                             the visual entry point when redeem would always 422/409).
                             The canonical CTA on PosOrderShowComponent stays in
                             place — defense in depth, both paths reachable. -->
                        <!--
                          [Wave Q-5 2026-05-20] Disabled-state tooltip improvement.
                          Owner reported "Appliquer une réduction fidélité greyed
                          out / inaccessible" — the LOCK_POS_LOYALTY_REDEEM_UI gate
                          is intentional (CTA only after an order is in flight), so
                          the heal is a clearer hint, not a logic change.
                        -->
                        <!--
                          [FIDÉLITÉ COMPTOIR 2026-08-10 · propriétaire] Ce bouton ouvre désormais
                          l'IDENTIFICATION du client, et il n'est plus jamais grisé.

                          Avant : il n'ouvrait que la remise, et restait donc inaccessible tant
                          qu'aucune commande n'était en cours — ce que le propriétaire avait signalé
                          (« réduction fidélité grisée / inaccessible », vague Q-5). Le correctif de
                          l'époque avait été une infobulle plus claire, pas un accès.

                          Or l'essentiel du travail de comptoir se fait AVANT la remise : retrouver
                          un client par son numéro, l'inscrire, le rattacher pour qu'il CUMULE.
                          Mesuré en base : 1411 ventes de caisse servies, UNE SEULE au nom d'un
                          client. La remise reste accessible depuis cette fenêtre, mais seulement
                          quand elle a un sens (commande en cours ET points réellement utilisables).
                        -->
                        <PosV5Button
                            v-else
                            variant="ghost"
                            size="md"
                            class="pos-v4-loyalty-main-cta"
                            data-testid="pos-loyalty-identify-cta-open"
                            tone="ready"
                            title="Fidélité client — retrouver, inscrire, cumuler ou utiliser des points"
                            aria-label="Fidélité client — retrouver, inscrire, cumuler ou utiliser des points"
                            @click="openLoyaltyIdentifyModal"
                        >
                            <template #icon>🎁</template>
                            <span class="pos-ruban__lib pos-ruban__lib--court">Fidélité</span>
                            <span class="pos-ruban__lib pos-ruban__lib--long">Fidélité client</span>
                        </PosV5Button>
                    </div>
                </div>
            </nav>
            <!-- État du poste, au bout du ruban : nombre d'articles du ticket et files hors ligne (mêmes repères qu'avant). -->
            <div class="pos-v5-operator-bar__live pos-v4-status-row pos-ruban__etat">
                <PosV5StatChip
                    icon="🛒"
                    :label="$t('label.items')"
                    :value="totalItems()"
                    :tone="totalItems() > 0 ? 'brand' : 'neutral'"
                    :class="['pos-ruban__articles', { 'is-bumping': cartBumping }]"
                    data-testid="pos-cart-stat-chip"
                />
                <!--
                  [POS-OFFLINE-WIRE 2026-05-17] Discreet queue-depth chip
                  shown even when online if there are pending replays
                  (e.g. after a brief disconnect during cash close).
                -->
                <span
                  v-if="queueDepth > 0"
                  class="pos-queue-depth-badge"
                  :title="`${queueDepth} commande(s) en attente de synchronisation`"
                  data-testid="pos-queue-depth-badge"
                >&#128230; {{ queueDepth }}</span>
                <span
                  v-if="quarantineDepth > 0"
                  class="pos-queue-depth-badge pos-queue-depth-badge--quarantine"
                  :title="`${quarantineDepth} ancienne(s) commande(s) locale(s) à vérifier`"
                  data-testid="pos-quarantine-depth-badge"
                >⛔ {{ quarantineDepth }}</span>
            </div>
        </div>
        </Teleport>

        <!--
          [Wave X X2 P-OWNER 2026-05-21] POS main-page shortcut notifications.
          Owner verbatim: "Caissier ne doit PAS naviguer vers /admin/pos-orders-
          tracker pour valider commandes prêtes ou encaisser borne. Sur page
          principale POS, 2 zones notifications compactes."
          ──────────────────────────────────────────────────────────────────
          - Left panel  : "Prêt à livrer" (status=PREPARED) ⇒ 1-click Livré
          - Right panel : "À encaisser borne" (cash-pending kiosk) ⇒ 1-click Encaisser
          Max 4 rows each + "Voir plus" link to tracker / panel for overflow.

          [Q10 P-OWNER 2026-05-21] Always-render variant: previously the root
          v-if hid both panels when both lists were empty. Cashier could not
          distinguish a calm period from a WebSocket / polling outage. The
          panels now always render. When their list is empty, a subtle copy
          + "Mis à jour il y a Xs" timestamp signals "polling is alive but
          nothing pending" — visible health beacon for the cashier.
        -->
        <div
          class="pos-shortcuts"
          data-testid="pos-shortcuts"
        >
          <!-- Prêt à livrer (PREPARED kiosk / takeaway orders) -->
          <!-- [CAISSE GÈRE TOUT 2026-11-22] Nos LIVRAISONS n'y figurent plus : elles ont leur panneau (départ avec le livreur,
               remise, encaissement à la porte). Une seule place à l'écran par commande. -->
          <section
            class="pos-shortcuts__panel pos-shortcuts__panel--ready"
            :class="{ 'pos-shortcuts__panel--empty': readyOrdersComptoir.length === 0 }"
            data-testid="pos-shortcuts-ready"
            :aria-label="$t('label.pos_shortcut_ready_title', { count: readyOrdersComptoir.length })"
          >
            <header class="pos-shortcuts__head">
              <h2 class="pos-shortcuts__title">
                <span aria-hidden="true">🛎️</span>
                {{ $t('label.pos_shortcut_ready_title', { count: readyOrdersComptoir.length }) }}
              </h2>
            </header>
            <ul
              v-if="readyOrdersComptoir.length > 0"
              class="pos-shortcuts__list"
              role="list"
            >
              <li
                v-for="o in readyOrdersComptoir.slice(0, 4)"
                :key="o.id"
                class="pos-shortcuts__item"
                :data-testid="`pos-shortcut-ready-${o.id}`"
              >
                <span class="pos-shortcuts__num">N°{{ o.queue_number || o.order_serial_no || o.id }}</span><span v-if="o.ticket_code" class="pos-shortcuts__ticket keep-latin">🎫 {{ o.ticket_code }}</span>
                <!-- [ULTRA-AUDIT 2026-09-26 · P0-18/A2] N° seul est ambigu entre jours (compteur
                     quotidien) — lève l'ambiguïté dès qu'une commande n'est pas du jour. -->
                <span v-if="shortcutDateBadge(o)" class="pos-shortcuts__date-badge" :data-testid="`pos-shortcut-date-${o.id}`">{{ shortcutDateBadge(o) }}</span>
                <span class="pos-shortcuts__price">{{ formatKioskPrice(o.total ?? o.order_amount) }}</span>
                <!-- [VG-2026-10-21 M4-106] Livraison non encaissée : « Livré » la sortirait du Z — remise par le livreur. -->
                <span
                  v-if="livraisonNonEncaissee(o)"
                  class="pos-shortcuts__date-badge"
                  :data-testid="`pos-shortcut-door-${o.id}`"
                  title="Livraison à encaisser à la porte : utilisez le panneau Livraisons (« Parti avec… », puis « Livrée »)."
                >Livraison · à encaisser</span>
                <button
                  v-else
                  type="button"
                  class="pos-shortcuts__cta pos-shortcuts__cta--ready"
                  :disabled="o._delivering"
                  :data-testid="`pos-shortcut-deliver-${o.id}`"
                  @click="markDelivered(o)"
                >
                  {{ o._delivering ? '…' : $t('label.pos_shortcut_delivered_cta') }}
                </button>
              </li>
            </ul>
            <!-- [Q10] Subtle empty-state copy when no PREPARED kiosk/takeaway. -->
            <p
              v-else
              class="pos-shortcuts__empty"
              data-testid="pos-shortcuts-ready-empty"
            >
              {{ $t('label.pos_shortcut_ready_empty') }}
            </p>
            <!-- [GOAL CAISSE CONTRÔLE 2026-09-02] Ouvre le tiroir sur l'onglet « Prêtes »
                 au lieu de quitter la caisse. Même testid, même libellé. -->
            <button
              v-if="readyOrdersComptoir.length > 4"
              type="button"
              class="pos-shortcuts__more"
              data-testid="pos-shortcut-ready-more"
              @click="ouvrirTiroirControle('pretes')"
            >
              {{ $t('label.pos_shortcut_view_more', { count: readyOrdersComptoir.length - 4 }) }}
            </button>
            <!-- [Q10] Last-refresh timestamp — visible health signal. -->
            <p
              v-if="readyLastRefreshLabel"
              class="pos-shortcuts__refresh"
              :class="{ 'pos-shortcuts__refresh--perime': fraicheurPerimee(lastReadyRefresh) }"
              data-testid="pos-shortcuts-ready-refresh"
              aria-live="off"
            >
              {{ readyLastRefreshLabel }}
            </p>
          </section>

          <!-- À encaisser — [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] COUPÉ EN DEUX : « les commandes à encaisser de la
               borne séparément, et les autres commandes par téléphone ». Même file serveur (counter-collect), même ligne,
               mêmes boutons ; seul le rangement change (`support/filesCaisse.js`, même règle « borne » que le serveur).
               Un employé qui remplace le caissier voit d'un coup d'œil « le client de la borne qui attend au comptoir ». -->
          <section
            v-for="g in groupesAEncaisser"
            :key="g.id"
            class="pos-shortcuts__panel pos-shortcuts__panel--cash"
            :class="{ 'pos-shortcuts__panel--empty': g.liste.length === 0 }"
            :data-testid="g.testid"
            :aria-label="`${g.titre} (${g.liste.length})`"
          >
            <header class="pos-shortcuts__head">
              <h2 class="pos-shortcuts__title">
                <span aria-hidden="true">{{ g.icone }}</span>
                <!-- Pastille (file vide) : nom court ; panneau rempli : nom complet « … — à encaisser ». -->
                <span><span class="pos-shortcuts__titre-long">{{ g.titre }}</span><span class="pos-shortcuts__titre-court">{{ g.court }}</span> ({{ g.liste.length }})</span>
              </h2>
            </header>
            <ul
              v-if="g.liste.length > 0"
              class="pos-shortcuts__list"
              role="list"
            >
              <li
                v-for="o in g.liste.slice(0, 4)"
                :key="o.id"
                class="pos-shortcuts__item"
                :data-testid="`pos-shortcut-cash-${o.id}`"
              >
                <span class="pos-shortcuts__num">N°{{ o.queue_number || o.order_serial_no || o.id }}</span><span v-if="o.ticket_code" class="pos-shortcuts__ticket keep-latin">🎫 {{ o.ticket_code }}</span>
                <!-- [ULTRA-AUDIT 2026-09-26 · P0-18/A2] N° seul est ambigu entre jours (compteur
                     quotidien) — lève l'ambiguïté dès qu'une commande n'est pas du jour. -->
                <span v-if="shortcutDateBadge(o)" class="pos-shortcuts__date-badge" :data-testid="`pos-shortcut-date-${o.id}`">{{ shortcutDateBadge(o) }}</span>
                <!-- [GOAL REMARQUES 2026-10-03 · R-009] « pas juste voir le total […] les noms de produits
                     avec les mots techniques » : aperçu de la commande en symboles cuisine. -->
                <!-- [revue vague 3 · P3] « avec l'heure de commande » (propriétaire, 02/09). -->
                <span
                  v-if="o.order_datetime || o.created_at"
                  class="pos-shortcuts__heure"
                  :data-testid="`pos-shortcut-heure-${o.id}`"
                >{{ formatKioskTime(o.order_datetime || o.created_at) }}</span>
                <!-- [VG-2026-10-21 M4-002] Livraison : heure de départ RÉELLE de la tournée (date si pas aujourd'hui). -->
                <span
                  v-if="departLivraison(o)"
                  class="pos-shortcuts__heure"
                  :data-testid="`pos-shortcut-depart-${o.id}`"
                >🛵 {{ departLivraison(o) }}</span>
                <span
                  v-if="apercuCommande(o).texte"
                  class="pos-shortcuts__apercu"
                  :data-testid="`pos-shortcut-apercu-${o.id}`"
                >{{ apercuCommande(o).texte }}<span v-if="apercuCommande(o).restants" class="pos-shortcuts__apercu-plus"> · +{{ apercuCommande(o).restants }}</span></span>
                <!-- [C4-CAISSE-TELEPHONE 2026-07-07] Libellé « Tél » distinct pour une commande
                     téléphone (source_surface='phone') dans la file « à encaisser ». -->
                <span
                  v-if="o.source_surface === 'phone'"
                  class="pos-shortcuts__badge-phone"
                  :data-testid="`pos-shortcut-phone-badge-${o.id}`"
                  :title="o.pos_customer_phone || ''"
                >📞 {{ $t('label.pos_phone_order_badge') }}</span>
                <!-- [OWNER 2026-07-31] Commande WEB (distante) : NOM + TÉLÉPHONE du client VISIBLES pour
                     que le caissier CONFIRME (appeler = vérifier une vraie commande d'une vraie personne,
                     anti « commande nulle »). Le backend retombe sur le compte web (email vérifié + tel). -->
                <span
                  v-if="o.source_surface === 'web' && (o.pos_customer_name || o.pos_customer_phone)"
                  class="pos-shortcuts__badge-phone"
                  :data-testid="`pos-shortcut-web-contact-${o.id}`"
                  :title="[o.pos_customer_name, o.pos_customer_phone].filter(Boolean).join(' · ')"
                >🌐 {{ [o.pos_customer_name, o.pos_customer_phone].filter(Boolean).join(' · ') }}</span>
                <span class="pos-shortcuts__price">{{ formatKioskPrice(o.total ?? o.order_amount) }}</span>
                <!-- [owner 2026-07-08 #2b] Imprimer AVANT encaissement : le caissier
                     choisit le ticket CUISINE (lancer la prépa) OU CLIENT, sans avoir
                     à encaisser. Réutilise le même endpoint /escpos + pont caisse. -->
                <span class="pos-shortcuts__print-group" role="group" :aria-label="$t('pos.print_ticket_kitchen') + ' / ' + $t('pos.print_ticket_client')">
                  <button
                    type="button"
                    class="pos-shortcuts__print-btn"
                    :disabled="!!o._printing || o._collecting"
                    :data-testid="`pos-shortcut-print-kitchen-${o.id}`"
                    :title="$t('pos.print_ticket_kitchen')"
                    @click="printAEncaisserTicket(o, 'kitchen')"
                  >{{ o._printing === 'kitchen' ? '…' : '🖨️ Cuisine' }}</button>
                  <button
                    type="button"
                    class="pos-shortcuts__print-btn"
                    :disabled="!!o._printing || o._collecting"
                    :data-testid="`pos-shortcut-print-client-${o.id}`"
                    :title="$t('pos.print_ticket_client')"
                    @click="printAEncaisserTicket(o, 'client')"
                  >{{ o._printing === 'client' ? '…' : '🖨️ Client' }}</button>
                </span>
                <button
                  type="button"
                  class="pos-shortcuts__cta pos-shortcuts__cta--cash"
                  :disabled="o._collecting || o._canceling"
                  :data-testid="`pos-shortcut-encaisser-${o.id}`"
                  @click="openCounterCollect(o)"
                >
                  {{ o._collecting ? '…' : $t('label.pos_shortcut_cash_cta') }}
                </button>
              </li>
            </ul>
            <!-- [Q10] Subtle empty-state copy when no cash-pending kiosk. -->
            <p
              v-else
              class="pos-shortcuts__empty"
              :data-testid="`${g.testid}-empty`"
            >
              {{ g.vide }}
            </p>
            <button
              v-if="g.liste.length > 4"
              type="button"
              class="pos-shortcuts__more"
              :data-testid="g.id === 'borne' ? 'pos-shortcut-cash-more' : 'pos-shortcut-phone-more'"
              @click="ouvrirTiroirControle('encaisser')"
            >
              {{ $t('label.pos_shortcut_view_more', { count: g.liste.length - 4 }) }}
            </button>
            <!-- [Q10] Last-refresh timestamp — visible health signal. -->
            <p
              v-if="cashLastRefreshLabel"
              class="pos-shortcuts__refresh"
              :class="{ 'pos-shortcuts__refresh--perime': fraicheurPerimee(lastCashRefresh) }"
              :data-testid="`${g.testid}-refresh`"
              aria-live="off"
            >
              {{ cashLastRefreshLabel }}
            </p>
          </section>
          <!-- [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] Livraisons : en cuisine → prêtes à partir → en route, avec
               « Prête », « Parti avec … » et « Livrée » (encaissement compris). Le réglage « Livraison active » et
               « Tournées » y vivent désormais (ils encombraient le ticket en cours). -->
          <PosLivraisonsPanel
            :delivery-enabled="deliveryEnabled"
            :toggle-armed="deliveryToggleArmed"
            :toggle-busy="deliveryToggleBusy"
            :refresh-key="livraisonsRefreshKey"
            @toggle-delivery="onToggleDelivery"
            @open-board="showDeliveryBoard = true"
            @suivies="(ids) => { livraisonsSuivies = ids; }"
            @changed="onLivraisonChanged"
          />
          <!-- [WEB-CAISSE-SYNC 2026-07-13] Panneau « Commandes web à traiter » — rend les
               commandes du site visibles en temps réel sur l'écran caisse (le paiement en ligne
               est OFF → elles arrivent PENDING et n'entrent pas dans la file borne « à encaisser »).
               Le CTA « Traiter » ouvre la commande dans Commandes en ligne (accept → cuisine →
               encaissement au retrait), sans dupliquer la logique paiement dans le POS. -->
          <section
            v-if="canProcessWebOrders"
            class="pos-shortcuts__panel pos-shortcuts__panel--web"
            :class="{ 'pos-shortcuts__panel--empty': webOrders.length === 0 }"
            data-testid="pos-shortcuts-web"
            :aria-label="`Commandes web à traiter (${webOrders.length})`"
          >
            <header class="pos-shortcuts__head">
              <h2 class="pos-shortcuts__title">
                <span aria-hidden="true">🌐</span>
                Commandes web · {{ webOrders.length }}
              </h2>
            </header>
            <ul
              v-if="webOrders.length > 0"
              class="pos-shortcuts__list"
              role="list"
            >
              <li
                v-for="o in webOrders.slice(0, 4)"
                :key="o.id"
                class="pos-shortcuts__item"
                :data-testid="`pos-shortcut-web-${o.id}`"
              >
                <span class="pos-shortcuts__num">N°{{ o.queue_number || o.order_serial_no || o.id }}</span><span v-if="o.ticket_code" class="pos-shortcuts__ticket keep-latin">🎫 {{ o.ticket_code }}</span>
                <!-- [ULTRA-AUDIT 2026-09-26 · P0-18/A2] N° seul est ambigu entre jours (compteur
                     quotidien) — lève l'ambiguïté dès qu'une commande n'est pas du jour. -->
                <span v-if="shortcutDateBadge(o)" class="pos-shortcuts__date-badge" :data-testid="`pos-shortcut-date-${o.id}`">{{ shortcutDateBadge(o) }}</span>
                <!-- [VG-2026-10-21 M4-002] Livraison web : heure de départ réelle de la tournée. -->
                <span
                  v-if="departLivraison(o)"
                  class="pos-shortcuts__heure"
                  :data-testid="`pos-shortcut-web-depart-${o.id}`"
                >🛵 {{ departLivraison(o) }}</span>
                <span class="pos-shortcuts__price">{{ formatKioskPrice(o.total ?? o.order_amount) }}</span>
                <!-- [C1 2026-07-18] Accept INLINE (chemin principal) + Détails (gestion complète). -->
                <span class="pos-shortcuts__actions">
                  <!-- [GOAL REMARQUES 2026-10-03 · R-017] « je mets par exemple 17 minutes » : temps de
                       préparation annoncé au client, choisi ICI aussi (le Suivi le permettait déjà). -->
                  <PosChoixDelai
                    :model-value="webPrepChoice[o.id] ?? 15"
                    :testid="`pos-shortcut-web-prep-${o.id}`"
                    @update:model-value="webPrepChoice = { ...webPrepChoice, [o.id]: $event }"
                  />
                  <button
                    type="button"
                    class="pos-shortcuts__cta pos-shortcuts__cta--web"
                    :data-testid="`pos-shortcut-web-accept-${o.id}`"
                    :disabled="!!webAccepting[o.id]"
                    @click="acceptWebOrder(o)"
                  >{{ webAccepting[o.id] ? '…' : 'Accepter' }}</button>
                  <button
                    type="button"
                    class="pos-shortcuts__cta pos-shortcuts__cta--web-details"
                    :data-testid="`pos-shortcut-web-open-${o.id}`"
                    @click="openWebOrder(o)"
                  >Détails</button>
                </span>
                <!-- [CONTENU AVANT ACCEPTATION 2026-11-15] Le caissier acceptait sans voir QUI commande ni QUOI :
                     client, nombre d'articles, liste courte (3 lignes puis « + N autres ») et note du client. -->
                <div class="pos-shortcuts__web-detail" :data-testid="`pos-shortcut-web-detail-${o.id}`">
                  <span
                    v-if="webClient(o)"
                    class="pos-shortcuts__web-client"
                    :data-testid="`pos-shortcut-web-client-${o.id}`"
                  ><span aria-hidden="true">👤</span> {{ webClient(o) }}</span>
                  <span
                    v-if="webArticles(o).nombre > 0"
                    class="pos-shortcuts__web-articles"
                    :data-testid="`pos-shortcut-web-articles-${o.id}`"
                  ><strong>{{ webArticles(o).nombre }} {{ webArticles(o).nombre > 1 ? 'articles' : 'article' }}</strong> : {{ webArticles(o).lignes.join(', ') }}<span v-if="webArticles(o).autres > 0" class="pos-shortcuts__apercu-plus"> + {{ webArticles(o).autres }} {{ webArticles(o).autres > 1 ? 'autres' : 'autre' }}</span></span>
                  <span
                    v-if="webNote(o)"
                    class="pos-shortcuts__web-note"
                    role="note"
                    :data-testid="`pos-shortcut-web-note-${o.id}`"
                  ><span aria-hidden="true">📝</span> {{ webNote(o) }}</span>
                </div>
              </li>
            </ul>
            <p
              v-else
              class="pos-shortcuts__empty"
              data-testid="pos-shortcuts-web-empty"
            >
              Aucune commande web en attente.
            </p>
            <!-- [VG-2026-10-21 M9-103] Le serveur n'envoie que les 200 plus récentes : la file DIT ce qu'elle ne montre pas. -->
            <p
              v-if="webOrdersHidden > 0"
              class="pos-shortcuts__empty"
              role="status"
              data-testid="pos-shortcuts-web-truncated"
            >
              ⚠️ {{ webOrdersHidden }} {{ webOrdersHidden > 1 ? 'commandes plus anciennes non affichées' : 'commande plus ancienne non affichée' }} — voir Commandes en ligne.
            </p>
            <button
              v-if="webOrders.length > 4"
              type="button"
              class="pos-shortcuts__more"
              data-testid="pos-shortcut-web-more"
              @click="$router.push({ name: 'admin.order.list' })"
            >
              Voir les {{ webOrders.length }} commandes web
            </button>
            <p
              v-if="lastWebRefresh"
              class="pos-shortcuts__refresh"
              :class="{ 'pos-shortcuts__refresh--perime': fraicheurPerimee(lastWebRefresh) }"
              data-testid="pos-shortcuts-web-refresh"
              aria-live="off"
            >
              {{ _formatLastRefresh(lastWebRefresh) }}
            </p>
          </section>
          <!-- [WEB-PAYEE-MUETTE 2026-08-10 · P0 owner] Panneau « Web payées — en cuisine ».
               Le panneau du dessus ne montre QUE les commandes à accepter. Une commande du site
               réglée par carte n'y entre à AUCUN instant : carte+non-payée pendant sa fenêtre
               PENDING (exclue, à raison), puis promue en cuisine dès le paiement (exclue, plus
               PENDING). Le 2026-08-10, une commande de 31,40 € est ainsi passée sans un bruit —
               ni ligne, ni bip, ni papier. Ce panneau est ce signal manquant.
               LECTURE SEULE : pas de bouton « Accepter » ici, la commande est déjà payée ET déjà
               acceptée par le flux paiement ; le proposer ferait rejouer une transition faite. -->
          <section
            v-if="canProcessWebOrders"
            class="pos-shortcuts__panel pos-shortcuts__panel--web"
            :class="{ 'pos-shortcuts__panel--empty': paidWebOrders.length === 0 }"
            data-testid="pos-shortcuts-web-paid"
            :aria-label="`Commandes web payées en cuisine (${paidWebOrders.length})`"
          >
            <header class="pos-shortcuts__head">
              <h2 class="pos-shortcuts__title">
                <span aria-hidden="true">💳</span>
                Web payées · {{ paidWebOrders.length }}
              </h2>
            </header>
            <ul
              v-if="paidWebOrders.length > 0"
              class="pos-shortcuts__list"
              role="list"
            >
              <li
                v-for="o in paidWebOrders.slice(0, 4)"
                :key="o.id"
                class="pos-shortcuts__item"
                :data-testid="`pos-shortcut-web-paid-${o.id}`"
              >
                <span class="pos-shortcuts__num">N°{{ o.queue_number || o.order_serial_no || o.id }}</span><span v-if="o.ticket_code" class="pos-shortcuts__ticket keep-latin">🎫 {{ o.ticket_code }}</span>
                <!-- [ULTRA-AUDIT 2026-09-26 · P0-18/A2] N° seul est ambigu entre jours (compteur
                     quotidien) — lève l'ambiguïté dès qu'une commande n'est pas du jour. -->
                <span v-if="shortcutDateBadge(o)" class="pos-shortcuts__date-badge" :data-testid="`pos-shortcut-date-${o.id}`">{{ shortcutDateBadge(o) }}</span>
                <span class="pos-shortcuts__price">{{ formatKioskPrice(o.total ?? o.order_amount) }}</span>
                <span class="pos-shortcuts__actions">
                  <!-- [GOAL REMARQUES 2026-10-03 · R-016] Commande du site PRÊTE : le caissier valide le
                       retrait (→ livrée ; les points d'une commande à emporter sont crédités dès « prête »).
                       En cuisine : pas de bouton (transition illégale tant que la cuisine n'a pas fini). -->
                  <button
                    v-if="estPrete(o)"
                    type="button"
                    class="pos-shortcuts__cta pos-shortcuts__cta--pickup"
                    :data-testid="`pos-shortcut-web-paid-pickup-${o.id}`"
                    :disabled="!!o._delivering"
                    @click="validerRetraitWeb(o)"
                  >{{ o._delivering ? '…' : 'Valider le retrait' }}</button>
                  <button
                    type="button"
                    class="pos-shortcuts__cta pos-shortcuts__cta--web-details"
                    :data-testid="`pos-shortcut-web-paid-open-${o.id}`"
                    @click="openWebOrder(o)"
                  >Détails</button>
                </span>
              </li>
            </ul>
            <p
              v-else
              class="pos-shortcuts__empty"
              data-testid="pos-shortcuts-web-paid-empty"
            >
              Aucune commande web payée en cuisine.
            </p>
            <button
              v-if="paidWebOrders.length > 4"
              type="button"
              class="pos-shortcuts__more"
              data-testid="pos-shortcut-web-paid-more"
              @click="$router.push({ name: 'admin.order.list' })"
            >
              Voir les {{ paidWebOrders.length }} commandes web payées
            </button>
            <p
              v-if="lastPaidWebRefresh"
              class="pos-shortcuts__refresh"
              :class="{ 'pos-shortcuts__refresh--perime': fraicheurPerimee(lastPaidWebRefresh) }"
              data-testid="pos-shortcuts-web-paid-refresh"
              aria-live="off"
            >
              {{ _formatLastRefresh(lastPaidWebRefresh) }}
            </p>
          </section>
          <!--
            [CAISSE COMPACTE 2026-11-24] La recherche finit la ligne des pastilles au lieu d'occuper sa propre rangée.
            Mesuré avant : un champ sans cadre de 15 px de haut (une « neutralisation » d'anciens styles l'avait
            vidé de sa forme) — introuvable et impossible à viser au doigt. Elle retrouve un cadre de 32 px et
            prend la place qui reste sur la ligne : aucune hauteur ajoutée.
          -->
          <PosV5SearchInput
            class="pos-v4-search"
            :model-value="props.search.name"
            :placeholder="$t('label.search_by_menu_item')"
            :aria-label="$t('label.search_by_menu_item')"
            :clear-aria-label="$t('button.close')"
            @input="onSearchInput"
            @submit="search"
            @clear="resetName"
          />
          <!-- Fin de la ligne des files vides (pastilles) : les panneaux qui ont quelque chose à traiter commencent
               sur leur propre rangée, en dessous. -->
          <span class="pos-shortcuts__saut" aria-hidden="true"></span>
        </div>

        <!--
          [POS-V5] Categories strip warm — pills avec photos rondes 56px
          (mirror direct du stepper visual du wizard kiosk). L'active est marquée
          par un anneau rouge brand 2px + ring soft 4px (mirror exact wizard).
          [2026-05-18 F-4] First-page filter: by default, only featured
          categories render. The trailing "Toutes les catégories" pill
          toggles the strip to full view. Backend signals featured via
          `category.featured === true` on the /admin/pos-category response.
        -->
        <!--
          [CAISSE COMPACTE 2026-11-24 · propriétaire « agrandir au maximum l'espace »]
          Dans une catégorie, la navigation tenait sur DEUX étages : la bande des catégories (106 px, photos rondes de
          56 px) puis la barre « ← Toutes les catégories » (38 px) — 144 px au-dessus des produits, et à 1366×768 une
          seule rangée de produits entière. Les deux tiennent maintenant sur UNE ligne de 44 px : le bouton retour
          (demande du propriétaire, « retourner en arrière »), puis les catégories en pastilles (photo de 34 px + nom).
          Même bouton, mêmes repères ; la tuile « Toutes » de la bande, doublon exact du bouton retour, n'est plus
          affichée ici, et la pastille active est ramenée dans la vue.
        -->
        <div v-if="!showCategoryGrid" class="pos-v5-nav-produits" data-testid="pos-nav-produits">
        <div
            v-if="activeBrowseCategory || props.search.name"
            class="pos-v5-browse-back"
            data-testid="pos-browse-back-bar"
        >
            <button
                type="button"
                class="pos-v5-browse-back__btn"
                data-testid="pos-browse-back"
                @click="allCategory"
            >
                <span aria-hidden="true">←</span>
                <span>Toutes les catégories</span>
            </button>
            <span v-if="activeBrowseCategory" class="pos-v5-browse-back__current">{{ activeBrowseCategory.name }}</span>
        </div>
        <nav
            v-if="displayedCategories.length > 1"
            class="pos-v5-category-strip pos-menu-category-scroll pos-v4-category-strip"
            ref="categoryScrollStrip"
            role="tablist"
            aria-label="Catégories"
        >
            <template v-for="(category, index) in displayedCategories" :key="category.id || index">
                <button
                    type="button"
                    role="tab"
                    :aria-selected="(index === 0 && currentCategoryId === 0) || (Number(category.id) === currentCategoryId) ? 'true' : 'false'"
                    :aria-label="category.name || ''"
                    :title="category.name || ''"
                    :class="['pos-v5-category', 'pos-v4-category-pill', {
                        'is-active': (index === 0 && currentCategoryId === 0) || (Number(category.id) === currentCategoryId),
                        'pos-v5-category--toutes': index === 0
                    }]"
                    @click="index === 0 ? allCategory() : setCategory(category.id)"
                >
                    <span class="pos-v5-category__visual">
                        <img v-if="category.thumb" :src="category.thumb" :alt="category.name || ''" loading="lazy" />
                        <span v-else class="pos-v5-category__visual-fallback" aria-hidden="true">{{ (category.name || '?').charAt(0).toUpperCase() }}</span>
                    </span>
                    <!-- [rush-100 WB-R1-02 heal 2026-05-13] aria-label + title above
                         so "Sandwich Cayenne" vs "Sandwich Classique" stay distinguishable
                         when the visible label truncates to "Sandwich..." in the pill. -->
                    <span class="pos-v5-category__label">{{ category.name }}</span>
                </button>
            </template>
            <!-- [2026-05-18 F-4] Escape hatch: reveal all categories. Only
                 shown when the backend marked some as non-featured (i.e.
                 the allowlist is active). -->
            <button
                v-if="hasNonFeaturedCategories"
                type="button"
                class="pos-v5-category pos-v4-category-pill pos-v5-category--toggle"
                :class="{ 'is-active': showAllCategories }"
                :aria-pressed="showAllCategories ? 'true' : 'false'"
                :title="showAllCategories ? 'Masquer les catégories non-essentielles' : 'Voir toutes les catégories'"
                data-testid="pos-category-toggle-all"
                @click="toggleShowAllCategories"
            >
                <span class="pos-v5-category__visual">
                    <span class="pos-v5-category__visual-fallback" aria-hidden="true">{{ showAllCategories ? '➖' : '➕' }}</span>
                </span>
                <span class="pos-v5-category__label">{{ showAllCategories ? 'Réduire' : 'Toutes' }}</span>
            </button>
        </nav>
        </div>

        <!--
          [POS-CATEGORY-FIRST 2026-06-23 /goal] Landing = category grid hub.
          Owner direction: the first POS screen shows the categories (big tiles),
          NOT the full product dump — the cashier picks a category, then drills
          into its products. Rendered only when no category/search is active.
        -->
        <section
            v-if="showCategoryGrid"
            class="pos-v5-cat-grid-region"
            aria-label="Catégories"
            data-testid="pos-category-grid"
        >
            <div v-if="categoryTiles.length > 0" class="pos-v5-cat-grid" role="list">
                <button
                    v-for="category in categoryTiles"
                    :key="category.id"
                    type="button"
                    role="listitem"
                    class="pos-v5-cat-tile"
                    :aria-label="category.name || ''"
                    :title="category.name || ''"
                    data-testid="pos-category-tile"
                    @click="setCategory(category.id)"
                >
                    <span class="pos-v5-cat-tile__visual">
                        <img v-if="category.thumb" :src="category.thumb" :alt="category.name || ''" loading="lazy" />
                        <span v-else class="pos-v5-cat-tile__visual-fallback" aria-hidden="true">{{ (category.name || '?').charAt(0).toUpperCase() }}</span>
                    </span>
                    <span class="pos-v5-cat-tile__label">{{ category.name }}</span>
                </button>
            </div>
            <SkeletonGrid v-else-if="loadingItems || posItemsFetchPending" :count="8" />
            <div class="my-12" v-else>
                <div class="max-w-[350px] mx-auto">
                    <img loading="lazy" decoding="async" class="w-full mb-8" :src="setting.image_order_not_found" alt="image_order_not_found">
                </div>
                <span class="w-full mb-4 text-center text-black">{{ $t('message.no_data_available') }}</span>
            </div>
        </section>

        <div v-else aria-live="polite" aria-relevant="additions"
            :aria-busy="loadingItems ? 'true' : 'false'"
            class="pos-menu-products-region">
            <SkeletonGrid v-if="loadingItems" :count="12" />
            <template v-else>
                <ItemComponent ref="posItemComponent" :items="displayedItems" :drinks-catalog="drinksCatalog" @item:added="onProductAddedReturnToCategories" />

                <div class="my-12" v-if="items.length === 0 && !props.search.name">
                    <div class="max-w-[350px] mx-auto">
                        <img loading="lazy" decoding="async" class="w-full mb-8" :src="setting.image_order_not_found" alt="image_order_not_found">
                    </div>
                    <span class="w-full mb-4 text-center text-black">{{ $t('message.no_data_available') }}</span>
                </div>
                <div class="my-12" v-else-if="items.length === 0 && props.search.name">
                    <div class="max-w-[250px] mx-auto">
                        <img loading="lazy" decoding="async" class="w-full mb-8" :src="setting.item_not_found" alt="item_not_found">
                    </div>
                    <span class="w-full mb-4 text-center text-black">{{ $t('message.no_items_found') }}</span>
                </div>
            </template>
        </div>
    </div>


    <!--
      [POS-V5] Cart panel "ticket vivant" — segments verticaux clairs, header
      avec eyebrow rouge brand + titre Inter Black, customer select + add CTA,
      shortcuts park/parked, loyalty badge optionnel, type de commande en
      segmented control, items list en cards verticales, footer avec totals
      + CTA principal "Encaisser X €" (montant intégré au bouton, Q3 plan).
    -->
    <aside id="pos-cart"
        role="region"
        :aria-label="$t('a11y.cart_region')"
        class="db-pos-cartDiv pos-v4-cart-panel pos-v5-cart fixed top-0 ltr:right-0 rtl:left-0 w-full h-screen rounded-none z-50 md:z-10 md:top-[64px] ltr:md:right-3 rtl:md:left-3 md:w-[340px] lg:w-[360px] xl:w-[400px] md:h-[calc(100dvh-64px)] md:rounded-lg flex flex-col overflow-hidden bg-white">
        <!-- Mobile-only close button -->
        <div class="md:hidden text-right p-3 pb-0">
            <button type="button" class="db-pos-cartCls pos-v5-modal__close" @click="closeCanvas('pos-cart')"
                :aria-label="$t('button.close')">
                <span aria-hidden="true">✕</span>
            </button>
        </div>

        <!-- Cart header -->
        <header class="pos-v5-cart__head pos-v4-cart-head flex-shrink-0">
            <!--
              [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] « Quand il y a des produits, je défile entre eux, mais la partie du haut —
              le nom, le prénom, à emporter ou livraison — doit rester FIXE : tout s'affiche, tout reste. »
              Mesuré avant : en-tête de 494 px de contenu, rétréci à 446 et DÉFILANT dès qu'un article entrait (1366×768 comme
              1920×1080) : le nom du client et le type de commande sortaient de l'écran pendant la saisie. L'en-tête est
              resserré (titre + cuisine sur une ligne, réglages livraison partis au panneau Livraisons, « Programmer » sur une
              ligne) et le compte d'articles + « annuler la dernière ligne » descendent sur la liste, épinglés en haut de ce
              qui défile. Seuls les PRODUITS défilent.
            -->
            <div class="pos-v5-cart__head-row">
                <div class="pos-v5-cart__head-titles">
                    <p class="pos-v5-cart__eyebrow">Ticket caisse</p>
                    <h2 class="pos-v5-cart__title">Commande en cours</h2>
                </div>
                <!--
                  [GOAL CAISSE CONTRÔLE 2026-09-02] « Il y a combien d'attente ? », posée par le client
                  AU MOMENT où on prend sa commande. La ligne est donc ici, sur le ticket, là où le
                  regard du caissier est déjà posé — et elle est rendue même à panier vide, parce que
                  c'est à panier vide qu'on prend une commande.

                  TROIS FAITS MESURÉS, ZÉRO PRÉVISION. Une « attente ≈ 14 min » calculée sur l'âge de
                  la plus ancienne serait un mensonge commercial : c'est le temps déjà écoulé pour
                  QUELQU'UN D'AUTRE, et la commande de 14 min sort peut-être dans trente secondes. Ce
                  dépôt n'a aucun modèle de débit cuisine — la seule sonde temporelle existante mesure
                  du retard CONSTATÉ. Le caissier compose lui-même la phrase orale : il connaît son
                  coup de feu, l'application ne le connaît pas.
                -->
                <button
                    type="button"
                    class="pos-v5-cart__cuisine"
                    :class="{ 'pos-v5-cart__cuisine--libre': attenteCuisineTicket.total === 0 }"
                    data-testid="pos-cart-kitchen-depth"
                    :title="$t('pos.controle.bouton_hint')"
                    @click="ouvrirTiroirControle('cuisine')"
                >
                    <span aria-hidden="true">🍳</span>
                    <span v-if="attenteCuisineTicket.total === 0">{{ $t('pos.controle.cuisine_libre') }}</span>
                    <span v-else class="pos-v5-tabular">{{ phraseAttenteCuisine }}</span>
                </button>
            </div>
            <!--
              [POS-V5] Order type — segmented control V5 (mirror du wizard
              "Sur place / À emporter" pattern). Le delivery inline form reste
              identique pour ne pas casser la logique d'autocomplete d'adresse.
            -->
            <fieldset class="mt-2">
                <legend class="sr-only">{{ $t('label.select_order_type') }}</legend>

                <!-- [CAISSE GÈRE TOUT 2026-11-22] « Livraison active — suspendre » et « Tournées » ont quitté le ticket : ils
                     vivent dans le panneau Livraisons de l'accueil (PosLivraisonsPanel). Ce n'est pas un réglage de la VENTE
                     en cours, et ils coûtaient une ligne au-dessus du nom du client. -->
                <div class="pos-v5-segmented" role="radiogroup">
                    <!-- [POS-9.1.6] Dine-In gated by feature flag `pos.dine_in_enabled` (default false). -->
                    <label
                        v-if="dineInEnabled"
                        ref="dineIn"
                        for="dinein"
                        data-dine="#dine"
                        :class="['pos-v5-segmented__item', { 'is-active': checkoutProps.form.order_type === orderTypeEnums.dineIn }]"
                        @click="dineInOrder"
                    >
                        <input ref="dineInInput" type="radio" id="dinein" name="orderType"
                            :value="orderTypeEnums.dineIn" v-model="checkoutProps.form.order_type" />
                        <span aria-hidden="true">🍽️</span>
                        <span>{{ $t('label.dine_in') }}</span>
                    </label>

                    <label
                        ref="takeAway"
                        for="takeway"
                        :class="['pos-v5-segmented__item', { 'is-active': checkoutProps.form.order_type === orderTypeEnums.takeAway }]"
                        @click="takeAwayOrder"
                    >
                        <input ref="takeAwayInput" type="radio" id="takeway" name="orderType"
                            :value="orderTypeEnums.takeAway" v-model="checkoutProps.form.order_type" />
                        <span aria-hidden="true">🥡</span>
                        <span>{{ $t('label.takeaway') }}</span>
                    </label>

                    <!-- [ULTRA-AUDIT 2026-09-26 · A18] Gardé par `order_setup_delivery`
                         (Réglages > Configuration des commandes), même pattern que Dine-In
                         juste au-dessus — jamais sélectionnable si Livraison est désactivée. -->
                    <label
                        v-if="deliveryEnabled"
                        ref="deliveryOrderLabel"
                        for="delivery"
                        data-orderdelivery="#orderdelivery"
                        :class="['pos-v5-segmented__item', { 'is-active': checkoutProps.form.order_type === orderTypeEnums.delivery }]"
                        @click="deliveryOrder"
                    >
                        <input ref="deliveryOrderInput" type="radio" id="delivery" name="orderType"
                            :value="orderTypeEnums.delivery" v-model="checkoutProps.form.order_type" />
                        <span aria-hidden="true">🛵</span>
                        <span>{{ $t('label.delivery') }}</span>
                    </label>
                </div>
                <!-- [C2-CAISSE 2026-07-05] Nom du client (optionnel) pour emporter / sur place.
                     Masqué en livraison (la livraison a déjà son propre champ Nom). Imprimé sur le ticket.
                     [C4-CAISSE-TELEPHONE 2026-07-07] Téléphone client ajouté à côté du nom — utile
                     surtout pour la « commande téléphone » (rappeler le client). -->
                <!-- [GOAL-8AXES V6 T-2.2.1 2026-08-05] Étiquette VISIBLE (pas seulement un
                     placeholder gris) : la repro Vague 2 a prouvé que le champ existait mais
                     restait indécouvrable — l'owner écrivait le nom au stylo sur le ticket. -->
                <div v-if="checkoutProps.form.order_type !== orderTypeEnums.delivery" class="mt-2">
                    <div class="pos-v5-cart__eyebrow mb-1">
                        👤 {{ $t('label.pos_customer_identity_label') || 'Nom du client (imprimé sur le ticket cuisine)' }}
                    </div>
                    <div class="flex gap-2">
                        <label for="pos-customer-name" class="sr-only">{{ $t('label.name') }}</label>
                        <input
                            id="pos-customer-name"
                            type="text"
                            v-model="checkoutProps.form.pos_customer_name"
                            maxlength="60"
                            autocomplete="name"
                            :placeholder="$t('label.pos_customer_name_placeholder')"
                            data-testid="pos-customer-name"
                            class="flex-1 h-10 text-sm rounded-lg border px-3 text-heading border-[#D9DBE9] focus:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                        />
                        <label for="pos-customer-phone" class="sr-only">{{ $t('label.phone') }}</label>
                        <input
                            id="pos-customer-phone"
                            type="tel"
                            v-model="checkoutProps.form.pos_customer_phone"
                            maxlength="30"
                            autocomplete="tel"
                            inputmode="tel"
                            :placeholder="$t('label.pos_customer_phone_placeholder')"
                            data-testid="pos-customer-phone"
                            class="w-40 h-10 text-sm rounded-lg border px-3 text-heading border-[#D9DBE9] focus:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                        />
                    </div>
                </div>

                <!-- [W4-E5 SCHEDULED 2026-07-20] Programmer la commande (optionnel) : datetime
                     cible envoyée comme scheduled_at (Y-m-d H:i:s). Vide = ASAP. La cuisine ne
                     la verra qu'à T-lead (KitchenReleaseRule). FR hardcodé — précédent assumé
                     dans ce fichier (champs livraison inline l.874/882/901), V1 FR-only ADR-007.

                     [GOAL WIZARD-CAISSE 2026-08-28 · owner] L'HEURE D'ABORD, la date seulement
                     si on la demande. Un `datetime-local` unique obligeait le caissier à
                     traverser jour/mois/année pour saisir « 19:30 » alors que, mot du
                     propriétaire, « 99,9 % ça va être toujours aujourd'hui ». On expose donc
                     un champ heure seul + des raccourcis (+15/+30/+1 h), et la date reste
                     repliée derrière un bouton. Le jour retenu est TOUJOURS affiché en clair
                     (« aujourd'hui »/« demain »/date) : rien n'est deviné en silence. -->
                <div class="mt-2 flex flex-wrap items-center gap-1.5">
                    <label
                        for="pos-scheduled-time"
                        class="text-sm text-heading whitespace-nowrap"
                        title="Commande programmée : heure de retrait souhaitée (vide = tout de suite)"
                    >⏰ <span class="pos-v5-cart__sched-mot">Programmer</span></label>
                    <input
                        id="pos-scheduled-time"
                        type="time"
                        v-model="scheduledTimeLocal"
                        step="300"
                        data-testid="pos-scheduled-time"
                        class="w-[6.5rem] h-9 text-sm font-semibold tracking-wide rounded-lg border px-2 text-heading border-[#D9DBE9] focus:border-primary focus:outline-none"
                    />

                    <!-- Raccourcis : le cas courant en caisse est « dans 20 minutes », pas une
                         heure absolue. Chaque bouton part de MAINTENANT, arrondi aux 5 min. -->
                    <button
                        v-for="mins in scheduledQuickOffsets"
                        :key="'sched-' + mins"
                        type="button"
                        :data-testid="'pos-scheduled-plus-' + mins"
                        class="h-9 px-2 text-xs font-semibold rounded-lg border border-[#D9DBE9] text-heading hover:border-primary hover:text-primary"
                        :aria-label="'Programmer dans ' + mins + ' minutes'"
                        @click="scheduleIn(mins)"
                    >+{{ mins >= 60 ? (mins / 60) + ' h' : mins + ' min' }}</button>

                    <!-- Jour retenu, toujours visible dès qu'une heure est posée. -->
                    <button
                        v-if="scheduledTimeLocal"
                        type="button"
                        data-testid="pos-scheduled-date-toggle"
                        class="h-10 px-3 text-xs font-semibold rounded-lg border border-[#D9DBE9] text-heading hover:border-primary hover:text-primary"
                        :aria-expanded="scheduledDatePickerOpen ? 'true' : 'false'"
                        aria-controls="pos-scheduled-date"
                        :title="'Commande prévue le ' + scheduledDateLocal + '. Cliquez pour changer de jour.'"
                        @click="scheduledDatePickerOpen = !scheduledDatePickerOpen"
                    >📅 {{ scheduledDayLabel }} {{ scheduledDatePickerOpen ? '▲' : '▾' }}</button>

                    <button
                        v-if="scheduledTimeLocal"
                        type="button"
                        data-testid="pos-scheduled-at-clear"
                        aria-label="Annuler la programmation (repasser en tout de suite)"
                        class="h-10 px-3 text-xs rounded-lg border border-[#D9DBE9] text-heading hover:bg-gray-50"
                        @click="clearScheduled()"
                    >✕</button>
                </div>

                <!-- Date : repliée par défaut, jamais sur le chemin critique. -->
                <div v-if="scheduledDatePickerOpen" class="mt-2 flex items-center gap-2">
                    <label for="pos-scheduled-date" class="text-xs text-heading whitespace-nowrap">Jour</label>
                    <input
                        id="pos-scheduled-date"
                        type="date"
                        v-model="scheduledDateLocal"
                        :min="scheduledDateMinLocal"
                        data-testid="pos-scheduled-date"
                        class="h-10 text-sm rounded-lg border px-3 text-heading border-[#D9DBE9] focus:border-primary focus:outline-none"
                    />
                    <button
                        type="button"
                        data-testid="pos-scheduled-date-today"
                        class="h-10 px-3 text-xs rounded-lg border border-[#D9DBE9] text-heading hover:bg-gray-50"
                        @click="scheduledDateLocal = scheduledDateMinLocal"
                    >Aujourd'hui</button>
                </div>

                <!-- [P4] Inline delivery form — no separate modal, no map tab -->
                <div ref="deliveryOrderDiv" id="orderdelivery" class="h-auto hidden transition">
                    <div class="mt-3 flex flex-col gap-2">
                        <!-- Row 1: Nom + Téléphone -->
                        <div class="flex gap-2">
                            <div class="flex-1">
                                <label for="pos-delivery-name" class="sr-only">Nom du client livré</label>
                                <input
                                    id="pos-delivery-name"
                                    type="text"
                                    v-model="deliveryInline.name"
                                    placeholder="Nom du client"
                                    autocomplete="name"
                                    class="w-full h-10 text-sm rounded-lg border px-3 text-heading border-[#D9DBE9] focus:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                                />
                            </div>
                            <div class="flex-1">
                                <label for="pos-delivery-phone" class="sr-only">Téléphone du client livré</label>
                                <input
                                    id="pos-delivery-phone"
                                    type="tel"
                                    v-model="deliveryInline.phone"
                                    @input="onDeliveryPhoneInput"
                                    placeholder="Téléphone"
                                    autocomplete="tel"
                                    inputmode="tel"
                                    class="w-full h-10 text-sm rounded-lg border px-3 text-heading border-[#D9DBE9] focus:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                                />
                            </div>
                        </div>
                        <!-- [LIVRAISON 2026-10-20] Client retrouvé par son téléphone : ses adresses déjà
                             enregistrées sont proposées d'un appui (adresse saisie UNE seule fois). -->
                        <div
                            v-if="deliveryInline.customerId"
                            class="rounded-lg border border-[#D9DBE9] bg-[#FAFAFB] px-3 py-2"
                            data-testid="pos-delivery-known-customer"
                        >
                            <div class="flex items-center justify-between gap-2 text-xs font-semibold text-heading">
                                <span>Client connu : {{ deliveryInline.customerName || 'sans nom' }}</span>
                                <span v-if="deliveryInline.emailVerified === false" class="text-[#9A3412]">E-mail non vérifié</span>
                                <span v-else-if="deliveryInline.emailVerified === true" class="text-green-700">E-mail vérifié ✓</span>
                            </div>
                            <div v-if="deliveryInline.savedAddresses.length" class="mt-1.5 flex flex-wrap gap-1.5">
                                <button
                                    v-for="a in deliveryInline.savedAddresses"
                                    :key="a.id"
                                    type="button"
                                    class="max-w-full truncate rounded-full border px-3 py-1 text-xs font-semibold transition"
                                    :class="[a.allowed ? 'border-primary text-primary hover:bg-[#FFE8DD]' : 'border-red-200 text-red-500', checkoutProps.form.address_id === a.id ? 'bg-[#FFE8DD]' : '']"
                                    :data-testid="'pos-delivery-saved-address-' + a.id"
                                    @click.prevent="pickSavedDeliveryAddress(a)"
                                >
                                    {{ a.address }} · {{ a.allowed ? (Number(a.fee).toFixed(2).replace('.', ',') + ' €') : (a.tier === 'unverified' ? 'à ressaisir' : 'hors zone') }}
                                </button>
                            </div>
                            <p v-else class="mt-1 text-[11px] text-gray-500">Aucune adresse enregistrée : saisissez-la ci-dessous, elle sera gardée pour la prochaine fois.</p>
                        </div>
                        <!-- Row 2: Adresse autocomplete -->
                        <div class="relative">
                            <div class="flex items-center gap-2">
                                <div class="relative flex-1">
                                    <i class="fa-solid fa-location-dot absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs pointer-events-none"></i>
                                    <label for="pos-delivery-address" class="sr-only">Adresse de livraison</label>
                                    <input
                                        id="pos-delivery-address"
                                        ref="deliveryAddressInput"
                                        type="text"
                                        v-model="deliveryInline.addressText"
                                        @input="onDeliveryAddressInput"
                                        @keydown.down.prevent="deliveryNavDown"
                                        @keydown.up.prevent="deliveryNavUp"
                                        @keydown.enter.prevent="deliveryNavSelect"
                                        @keydown.esc="deliveryInline.suggestions = []"
                                        placeholder="Adresse de livraison..."
                                        autocomplete="street-address"
                                        role="combobox"
                                        aria-autocomplete="list"
                                        :aria-expanded="deliveryInline.suggestions.length > 0 ? 'true' : 'false'"
                                        class="w-full h-10 text-sm rounded-lg border pl-8 pr-3 text-heading border-[#D9DBE9] focus:border-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                                        :class="deliveryInline.confirmed ? 'border-green-400 bg-green-50' : ''"
                                    />
                                    <i v-if="deliveryInline.confirmed" class="fa-solid fa-circle-check absolute right-3 top-1/2 -translate-y-1/2 text-green-500 text-sm"></i>
                                    <i v-else-if="deliveryInline.loading" class="fa-solid fa-spinner fa-spin absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                                </div>
                                <button
                                    v-if="deliveryInline.confirmed"
                                    @click.prevent="resetDeliveryInline"
                                    type="button"
                                    aria-label="Effacer l’adresse de livraison"
                                    class="h-10 w-10 flex items-center justify-center rounded-lg border border-red-200 text-red-400 hover:bg-red-50 transition flex-shrink-0"
                                    title="Effacer"
                                >
                                    <i class="fa-solid fa-xmark text-sm"></i>
                                </button>
                            </div>
                            <!-- Suggestions dropdown -->
                            <!-- [LIVRAISON 2026-10-20] Liste DANS LE FLUX (plus `absolute`) : elle pousse le contenu au lieu de
                                 flotter, donc l'en-tête du ticket peut défiler sans que le formulaire se peigne sur le total. -->
                            <ul
                                v-if="deliveryInline.suggestions.length > 0"
                                ref="deliverySuggestionList"
                                class="w-full mt-1 bg-white border border-[#D9DBE9] rounded-lg shadow-lg max-h-48 overflow-y-auto"
                            >
                                <li
                                    v-for="(s, idx) in deliveryInline.suggestions"
                                    :key="s.place_id"
                                    @mousedown.prevent="selectDeliverySuggestion(s)"
                                    class="flex items-start gap-2 px-3 py-2 cursor-pointer hover:bg-[#FFE8DD] text-sm text-heading transition"
                                    :class="idx === deliveryInline.activeIdx ? 'bg-[#FFE8DD]' : ''"
                                >
                                    <i class="fa-solid fa-location-dot text-primary mt-0.5 flex-shrink-0 text-xs"></i>
                                    <span class="leading-tight">{{ s.description }}</span>
                                </li>
                            </ul>
                            <!-- [LIVRAISON 2026-10-20] Résultat du devis SERVEUR (commune, palier, distance, trajet estimé).
                                 Plus de saisie manuelle des kilomètres : le serveur ignore toute distance venue de l'écran. -->
                            <div
                                v-if="deliveryInline.quote"
                                class="mt-2 rounded-lg border px-3 py-2 text-xs font-semibold"
                                :class="deliveryInline.quote.allowed ? 'border-green-300 bg-green-50 text-green-800' : 'border-red-200 bg-red-50 text-red-700'"
                                data-testid="pos-delivery-quote"
                                ref="deliveryQuoteBox"
                                role="status"
                            >
                                {{ deliveryQuoteText }}
                                <!-- [VG-2026-10-21 M4-002] Heure de départ réelle de la tournée, avec la date si ce n'est pas aujourd'hui. -->
                                <span
                                    v-if="deliveryDepartureText"
                                    class="mt-1 block text-sm font-extrabold"
                                    data-testid="pos-delivery-departure"
                                >{{ deliveryDepartureText }}</span>
                            </div>
                            <div v-if="deliveryInline.quote && deliveryInline.quote.allowed" class="mt-2">
                                <label for="pos-delivery-apartment" class="sr-only">Complément d'adresse</label>
                                <input
                                    id="pos-delivery-apartment"
                                    v-model="deliveryInline.apartment"
                                    type="text"
                                    placeholder="Étage, interphone, code… (facultatif)"
                                    class="w-full h-9 text-sm rounded-lg border px-3 text-heading border-[#D9DBE9] focus:border-primary focus:outline-none"
                                />
                            </div>
                            <div
                                v-if="deliveryGeocodeError"
                                ref="deliveryErrorBox"
                                class="mt-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700"
                                role="alert"
                            >
                                {{ deliveryGeocodeError }}
                            </div>
                        </div>
                    </div>
                </div>
                <!-- [POS-9.1.6] Table selector gated by the same `pos.dine_in_enabled` flag -->
                <div v-if="dineInEnabled" ref="dineInDiv" id="dine" class="h-auto hidden transition">
                    <div class="mt-3">
                        <div class="db-field flex-grow">
                            <vue-select
                                class="db-field-control text-sm rounded-lg appearance-none text-heading border-[#D9DBE9]"
                                id="diningtables" :options="diningtables" v-model="checkoutProps.form.dining_table_id"
                                value-by="id" label-by="name" :closeOnSelect="true" :searchable="true"
                                :clearOnClose="true" :placeholder="$t('label.select_table')"
                                :search-placeholder="$t('label.search_table')" />
                        </div>
                    </div>
                </div>
            </fieldset>
            <!-- [CAISSE GÈRE TOUT 2026-11-22] Client fidélité, mise en attente et commandes en attente sur UNE ligne, SOUS le
                 nom et le type de commande : si un écran très bas doit encore rogner l'en-tête, c'est cette ligne secondaire
                 qui passe sous le pli, jamais le nom du client ni « à emporter / livraison ». -->
            <div class="mt-2 flex items-center w-full gap-2" data-testid="pos-cart-client-row">
                    <div class="db-field flex-grow">
                        <vue-select
                            class="db-field-control text-sm rounded-lg appearance-none text-heading border-[#D9DBE9]"
                            id="customer" v-model="checkoutProps.form.customer_id" :options="customers"
                            @update:modelValue="changingUser" label-by="name" value-by="id" :closeOnSelect="true"
                            :searchable="true" :clearOnClose="true" :placeholder="$t('label.select_customer')"
                            :search-placeholder="$t('label.search_customer')" />
                    </div>
                    <PosV5Button
                        variant="primary"
                        size="sm"
                        :aria-label="$t('button.add_customer')"
                        data-modal="#addCustomer"
                        @click.prevent="addCustomers"
                    >
                        <template #icon>+</template>
                    </PosV5Button>
                    <!-- [QA 2026-09-28 · P1-18] Le bouton était actionnable sur un panier
                         VIDE. `promptParkOrder` refusait déjà (depuis le 2026-04-21) en
                         affichant `pos.park_requires_items`, donc rien n'était créé — mais
                         un contrôle activé qui refuse est une mauvaise affordance, et
                         l'audit externe en a justement tiré la fausse conclusion qu'un
                         brouillon vide était créé. Le garde du gestionnaire est conservé
                         en défense en profondeur. -->
                    <PosV5Button
                        variant="secondary"
                        size="sm"
                        :disabled="parkingInFlight || carts.length === 0"
                        :loading="parkingInFlight"
                        data-testid="pos-park-order"
                        :title="$t('pos.park')"
                        :aria-label="$t('pos.park')"
                        @click="promptParkOrder"
                    >
                        <template #icon>⏸</template>
                        <span class="sr-only">{{ $t('pos.park') }}</span>
                    </PosV5Button>
                    <!--
                      [Wave Q-5 2026-05-20] Short label "En attente" inside
                      the 2-col grid pill (icon 📦 + badge + label all in a
                      40px-high button). Full string "Commandes en attente"
                      moves to the title/aria-label so the canonical label
                      stays discoverable (assistive tech + tooltip).
                    -->
                    <PosV5Button
                        variant="ghost-counter"
                        size="sm"
                        class="pos-v5-btn--park-toggle"
                        :badge="parkedOrdersCount"
                        :title="$t('pos.parked_orders')"
                        :aria-label="$t('pos.parked_orders')"
                        @click="openParkedOrders"
                    >
                        <template #icon>📦</template>
                        <span class="hidden xl:inline">{{ $t('pos.parked_orders_short') }}</span>
                    </PosV5Button>
            </div>
            <!-- [POS-V5] Loyalty badge — warm gold/amber chaleureux. -->
            <div v-if="selectedCustomerLoyalty.code" class="pos-v5-loyalty mt-3" role="status">
                <span class="pos-v5-loyalty__icon" aria-hidden="true">⭐</span>
                <span>
                    <span v-if="selectedCustomerLoyalty.loading">...</span>
                    <template v-else>
                        <span class="pos-v5-loyalty__points">{{ selectedCustomerLoyalty.points ?? 0 }}</span> pts fidélité
                        <span class="opacity-80 ml-1">({{ selectedCustomerLoyalty.code }})</span>
                        <!--
                          [FIDÉLITÉ CAISSE 2026-08-19] Une réduction en attente DOIT se voir avant
                          d'encaisser : le caissier annonce un montant au client, il faut qu'il
                          puisse vérifier d'un coup d'œil que la déduction est bien armée.
                        -->
                        <span
                            v-if="checkoutProps.form.loyalty_redeem_points > 0"
                            class="pos-v5-loyalty__points ml-2"
                            data-testid="pos-loyalty-pending-redeem"
                        >— {{ checkoutProps.form.loyalty_redeem_points }} pts déduits sur cette vente</span>
                    </template>
                </span>
                <!-- [GOAL REMARQUES 2026-10-03 · R-015] « je veux annuler […] ça reste pour toute la
                     commande » : retirer le client de CETTE vente, sans vider le panier. -->
                <button
                    type="button"
                    class="pos-v5-loyalty__retirer"
                    data-testid="pos-loyalty-detach"
                    :aria-label="$t('pos.loyalty_detach_aria')"
                    :title="$t('pos.loyalty_detach_aria')"
                    @click="retirerClientFidelite"
                >✕</button>
            </div>

        </header>

        <!--
          [POS-V5] Cart body — cart lines as vertical cards.
          Avoid role="list" here: axe flags aria-required-children when the cart
          is empty or mid-hydrate (list with no listitem). Region + item names
          keep screen-reader context via headings / buttons.
        -->
        <div ref="ticketCorps" class="pos-v5-cart__body flex-1 min-h-0 overflow-y-auto thin-scrolling" role="region" :aria-label="$t('a11y.cart_region')" @scroll.passive="mesurerLignesCachees">
            <!-- [CAISSE GÈRE TOUT 2026-11-22] Compte d'articles, « ↓ N lignes en dessous » et « annuler la dernière ligne » :
                 épinglés en haut de la liste qui défile (ils parlent des produits, pas du client). -->
            <div v-if="carts.length > 0" class="pos-v5-cart__barre" data-testid="pos-cart-sticky-bar">
            <!--
              [FINITION 2026-11-04] Sur un écran bas, le ticket montre 2 lignes entières : avec « 4 Articles »,
              deux lignes étaient cachées SANS AUCUN signe (mesuré à 1024×768 : le bas du corps tombait pile
              entre deux lignes). « ↓ N lignes en dessous » se lit à côté du compte d'articles, là où l'œil
              cherche déjà « combien » ; placée sur le corps, elle masquait une corbeille. Disparaît dès
              que tout est à l'écran (mesure : mesurerLignesCachees).
            -->
            <div class="pos-v5-cart__compte">
                <PosV5Pill
                    variant="brand"
                    size="md"
                >
                    {{ totalItems() }} {{ totalItems() > 1 ? $t('label.items') : $t('label.item') }}
                </PosV5Pill>
                <span
                    v-if="lignesCacheesBas > 0"
                    class="pos-v5-cart__plus-bas"
                    data-testid="pos-cart-hidden-below"
                    role="status"
                >↓ {{ lignesCacheesBas }} {{ lignesCacheesBas > 1 ? 'lignes' : 'ligne' }} en dessous</span>
            </div>
            <PosV5Button
                variant="ghost"
                size="sm"
                class="pos-v5-cart__annuler"
                data-testid="pos-cancel-last-line"
                @click="cancelLastCartLine"
            >
                <template #icon>↻</template>
                {{ $t('pos.cancel_last_line') }}
            </PosV5Button>
            </div>
            <article
                v-for="(cart, index) in carts"
                :key="`cart-${index}`"
                class="pos-v5-cart-item"
            >
                <button
                    type="button"
                    class="pos-v5-cart-item__visual"
                    @click.prevent="editCartLine(index)"
                    :title="$t('button.edit') || 'Modifier'"
                    :aria-label="$t('button.edit')"
                >
                    <img loading="lazy" decoding="async" v-if="cart.image" :src="cart.image" :alt="cart.name" />
                    <span v-else class="pos-v5-cart-item__visual-fallback" aria-hidden="true">🍴</span>
                </button>
                <div class="pos-v5-cart-item__body">
                    <h3 class="pos-v5-cart-item__name">
                        <span class="pos-v5-cart-item__name-text">{{ cart.name }}</span>
                        <button
                            type="button"
                            class="pos-v5-cart-item__edit"
                            data-testid="pos-cart-edit"
                            @click.prevent="editCartLine(index)"
                            :title="$t('button.edit') || 'Modifier'"
                            :aria-label="$t('button.edit')"
                        >
                            <span aria-hidden="true">✎</span>
                        </button>
                        <!--
                          [GOAL WIZARD-CAISSE 2026-08-28 · owner] « Dupliquer » : rouvre
                          le wizard pré-rempli avec CETTE composition, en mode ajout. Le
                          « + » d'à côté augmente la quantité d'une même ligne — les deux
                          exemplaires y sont forcément identiques. Ici on veut « le même,
                          mais avec une autre sauce » sans tout ressaisir.
                        -->
                        <button
                            type="button"
                            class="pos-v5-cart-item__edit pos-v5-cart-item__duplicate"
                            data-testid="pos-cart-duplicate"
                            @click.prevent="duplicateCartLine(index)"
                            title="Dupliquer cet article (même personnalisation, à ajuster)"
                            :aria-label="'Dupliquer ' + cart.name"
                        >
                            <span aria-hidden="true">⧉</span>
                        </button>
                    </h3>

                    <!--
                      [T-PANIER-COMPACT 2026-08-19 · GOAL owner] `cart_display`
                      arrive en « Groupe: valeurs », une paire par ligne, rendu en
                      `pre-line` — soit jusqu'à 6 lignes d'écran par article. On le
                      replie en une seule ligne de segments (« Poulet mariné · STO ·
                      Algérienne »). Cliquer dessus rouvre le wizard sur CET article.
                      Un retrait (« SANS OIGNON ») est mis en évidence, jamais masqué.
                    -->
                    <p
                        v-if="cartCompactSegments(cart).length > 0"
                        class="pos-v5-cart-item__detail pos-v5-cart-item__detail--compact"
                        :title="cart.cart_display"
                        data-testid="pos-cart-compact-detail"
                        @click.prevent="editCartLine(index)"
                    ><template v-for="(seg, si) in cartCompactSegments(cart)" :key="'seg-' + index + '-' + si"><span
                            v-if="si > 0"
                            class="pos-v5-cart-item__sep"
                            aria-hidden="true"
                        > · </span><span :class="seg.startsWith('SANS ') ? 'pos-v5-cart-item__removal' : ''">{{ seg }}</span></template></p>

                    <!--
                      Fallback for non-wizard products: variations + extras.
                      [RED-TEAM 2026-08-19] Condition sur `cart_display`, PAS sur le nombre
                      de segments. Un `cart_display` qui se réduit à la seule tautologie
                      « Pain: Pain » produit zéro segment : avec un simple `v-else`, la
                      ligne basculait alors sur ce rendu de repli VERBEUX (« Type de Pain:
                      Pain »), c'est-à-dire exactement ce que la compaction vient
                      d'éliminer. Le repli ne doit servir qu'aux produits qui n'ont pas de
                      composition wizard du tout.
                    -->
                    <template v-else-if="!cart.cart_display || !cart.cart_display.trim()">
                        <p v-if="formatCartVariationSummary(cart)" class="pos-v5-cart-item__detail">
                            {{ formatCartVariationSummary(cart) }}
                        </p>
                        <p v-if="formatCartExtraSummary(cart)" class="pos-v5-cart-item__detail">
                            {{ $t('label.extras') }}: {{ formatCartExtraSummary(cart) }}
                        </p>
                    </template>

                    <!--
                      [GOAL CAISSE/CUISINE #5 2026-10-02] Bouton « Offert » : sur chaque supplément / sauce
                      payant de la ligne. Il met la ligne à 0 € POUR CE CLIENT ; le prix réel reste calculé
                      par le backend (le panier n'envoie que des identifiants). Rebasculer = « Annuler l'offert ».
                    -->
                    <div v-if="cartOfferableExtras(cart).length > 0" class="pos-v5-cart-item__offer" data-testid="pos-cart-offer-list">
                        <div v-for="extra in cartOfferableExtras(cart)" :key="'offer-' + index + '-' + extra.id" class="pos-v5-cart-item__offer-row">
                            <span class="pos-v5-cart-item__offer-name" :class="extra.offered ? 'is-offered' : ''">
                                {{ extra.name }}<template v-if="extra.quantity > 1"> ×{{ extra.quantity }}</template>
                                <strong v-if="extra.offered" class="pos-v5-cart-item__offer-badge">{{ $t('pos.offered_badge') }}</strong>
                            </span>
                            <button
                                type="button"
                                class="pos-v5-cart-item__offer-btn"
                                :class="extra.offered ? 'is-on' : ''"
                                :aria-pressed="extra.offered ? 'true' : 'false'"
                                :aria-label="$t('pos.offer_extra_aria', { name: extra.name })"
                                data-testid="pos-cart-offer-extra"
                                @click.stop.prevent="toggleExtraOffered(index, extra)"
                            >{{ extra.offered ? $t('pos.offer_extra_undo') : $t('pos.offer_extra') }}</button>
                        </div>
                    </div>

                    <!-- Menu bundled + extras menu (formules) -->
                    <div v-if="cart.pos_line_addons && cart.pos_line_addons.length > 0" class="pos-v5-cart-item__bundled">
                        <div v-for="(bundled, bi) in cart.pos_line_addons" :key="'b-' + index + '-' + bi" class="pos-v5-cart-item__bundled-line">
                            <span>+ {{ cartBundledName(bundled) }}</span>
                            <span v-if="bundledLineUnitTotal(bundled) > 0" class="pos-v5-tabular">
                                (+{{
                                    currencyFormat(bundledLineUnitTotal(bundled) * (parseInt(bundled.quantity, 10) || 1) * cart.quantity,
                                        setting.site_digit_after_decimal_point,
                                        setting.site_default_currency_symbol, setting.site_currency_position)
                                }})
                            </span>
                            <!--
                              [T-PANIER-COMPACT 2026-08-19 · GOAL owner] Une seule
                              ligne au lieu d'une puce par extra, ET la BOISSON y
                              figure enfin : `menu_extras` ne la contient pas (elle
                              n'existe que dans `instruction`), le caissier ne
                              pouvait donc pas vérifier la boisson avant de servir.
                            -->
                            <span
                                v-if="cartBundledExtras(cart, bundled).length > 0"
                                class="pos-v5-cart-item__bundled-extras"
                                data-testid="pos-cart-bundled-extras"
                            >{{ cartBundledExtras(cart, bundled).join(' · ') }}</span>
                            <!-- [GOAL REMARQUES 2026-10-03 · R-041] « Offert » aussi sur les options de
                                 FORMULE (Grande Portion, Cheddar Fondu) — même bouton que les extras. -->
                            <div v-if="addonOfferableExtras(bundled).length > 0" class="pos-v5-cart-item__offer" data-testid="pos-cart-offer-addon-list">
                                <div v-for="extra in addonOfferableExtras(bundled)" :key="'offer-a-' + index + '-' + bi + '-' + extra.id" class="pos-v5-cart-item__offer-row">
                                    <span class="pos-v5-cart-item__offer-name" :class="extra.offered ? 'is-offered' : ''">
                                        {{ extra.name }}
                                        <strong v-if="extra.offered" class="pos-v5-cart-item__offer-badge">{{ $t('pos.offered_badge') }}</strong>
                                    </span>
                                    <button
                                        type="button"
                                        class="pos-v5-cart-item__offer-btn"
                                        :class="extra.offered ? 'is-on' : ''"
                                        :aria-pressed="extra.offered ? 'true' : 'false'"
                                        :aria-label="$t('pos.offer_extra_aria', { name: extra.name })"
                                        data-testid="pos-cart-offer-addon-extra"
                                        @click.stop.prevent="toggleAddonExtraOffered(index, bi, extra)"
                                    >{{ extra.offered ? $t('pos.offer_extra_undo') : $t('pos.offer_extra') }}</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="pos-v5-cart-item__price pos-v5-tabular">
                    {{
                        currencyFormat(cart.total, setting.site_digit_after_decimal_point,
                            setting.site_default_currency_symbol, setting.site_currency_position)
                    }}
                </div>
                <div class="pos-v5-cart-item__qty">
                    <PosV5QtyStepper
                        size="lg"
                        :model-value="cart.quantity"
                        :show-trash="cart.quantity === 1"
                        :aria-label="cart.name"
                        :increment-aria-label="$t('a11y.increase_qty', { item: cart.name })"
                        :decrement-aria-label="$t('a11y.decrease_qty', { item: cart.name })"
                        :remove-aria-label="$t('a11y.remove_item', { item: cart.name })"
                        @increment="cartQuantityIncrement(index)"
                        @decrement="cartQuantityDecrement(index)"
                        @remove="cartQuantityDecrement(index)"
                    />
                </div>
            </article>

            <div v-if="carts.length === 0" class="pos-v5-cart__empty">
                <span class="pos-v5-cart__empty-icon" aria-hidden="true">🍽️</span>
                <p>Aucun article. Sélectionnez un produit dans la grille.</p>
            </div>
        </div>
        <!--
          [POS-V5] Cart footer — discount block + totals (PosV5TotalRow) +
          CTA principal "Encaisser X €" (Q3 plan : montant intégré au bouton).
        -->
        <footer class="pos-v5-cart__foot pos-v4-cart-footer flex-shrink-0">
            <!--
              [T-PANIER-40PX 2026-08-19 · GOAL owner] Déclencheur du bloc remise.
              Replié, il rend 90 px au panier (mesure terrain : le corps du panier
              était réduit à 40 px de haut pour 241 px de contenu).
            -->
            <button
                v-if="carts.length > 0 && !discountPanelOpen"
                type="button"
                data-testid="pos-discount-toggle"
                class="w-full h-8 mb-2 text-[11px] font-bold uppercase tracking-wider rounded-md border border-dashed border-[var(--pos-v5-border)] text-[var(--pos-v5-ink-soft)] hover:border-[var(--pos-v5-brand-red)] hover:text-[var(--pos-v5-brand-red)] transition"
                @click.prevent="discountPanelManual = true"
            >
                🏷 {{ $t('label.discount') }}
            </button>

            <!-- [REMISE EN UN APPUI 2026-11-18 · propriétaire « ça reste toujours complexe de faire une remise »]
                 Avant : ouvrir le bloc, choisir % ou €, taper le montant, taper un motif, « Appliquer » — cinq gestes au
                 clavier devant le client. Maintenant un appui sur « 10 % » (ou « 2 € ») applique la remise, avec le motif
                 présélectionné « Geste commercial » (modifiable d'un appui) ; la saisie libre reste dessous. Le plafond de
                 10 % sans responsable et le motif obligatoire (serveur) ne changent pas. -->
            <div v-if="carts.length > 0 && discountPanelOpen" class="mb-2" data-testid="pos-discount-quick">
                <div class="pos-remise-chips" role="group" aria-label="Remises rapides">
                    <button
                        v-for="r in remisesRapides"
                        :key="r.cle"
                        type="button"
                        class="pos-remise-chip"
                        :class="{ 'is-on': remiseRapideActive === r.cle }"
                        :aria-pressed="remiseRapideActive === r.cle ? 'true' : 'false'"
                        :data-testid="`pos-discount-quick-${r.cle}`"
                        @click.prevent="appliquerRemiseRapide(r)"
                    >{{ r.libelle }}</button>
                    <button
                        v-if="posDiscount"
                        type="button"
                        class="pos-remise-chip pos-remise-chip--retirer"
                        data-testid="pos-discount-clear"
                        @click.prevent="retirerRemise"
                    >✕ Retirer la remise</button>
                </div>
                <div class="pos-remise-chips mt-1" role="group" aria-label="Motif de la remise">
                    <button
                        v-for="m in motifsRemise"
                        :key="m"
                        type="button"
                        class="pos-remise-chip pos-remise-chip--motif"
                        :class="{ 'is-on': (discountReason || '').trim() === m }"
                        :aria-pressed="(discountReason || '').trim() === m ? 'true' : 'false'"
                        :data-testid="`pos-discount-motif-${m}`"
                        @click.prevent="choisirMotifRemise(m)"
                    >{{ m }}</button>
                </div>
            </div>

            <!-- Discount block -->
            <div v-if="carts.length > 0 && discountPanelOpen" class="flex h-9 mb-2">
                <div class="dropdown-group">
                    <button
                        type="button"
                        class="flex items-center justify-start w-[100px] h-full text-xs font-medium rounded-l-md appearance-none border pl-3 text-[var(--pos-v5-ink)] border-[var(--pos-v5-border)] bg-[var(--pos-v5-bg-subtle)] dropdown-btn"
                    >
                        <span class="flex-1 text-start" v-if="discountType === discountTypeEnum.PERCENTAGE">{{
                            $t("label.percentage") }}</span>
                        <span class="flex-1 text-start" v-else>{{ $t("label.fixed") }}</span>
                        <i class="lab lab-arrow-down-2 lab-font-size-17 mx-1"></i>
                    </button>
                    <ul
                        class="p-2 rounded-lg shadow-xl absolute top-10 ltr:right-0 rtl:left-0 z-10 bg-white transition-all duration-300 origin-top scale-y-0 dropdown-list w-full"
                    >
                        <li
                            class="flex items-center gap-2 py-1 px-2.5 rounded-md cursor-pointer hover:bg-[var(--pos-v5-brand-red-soft)]"
                            v-for="option in [
                                { name: $t('label.percentage'), value: discountTypeEnum.PERCENTAGE },
                                { name: $t('label.fixed'), value: discountTypeEnum.FIXED }
                            ]"
                            :key="option.value"
                            @click="selectDiscount(option.value)"
                        >
                            <span class="text-[var(--pos-v5-ink)] capitalize text-sm">{{ option.name }}</span>
                        </li>
                    </ul>
                </div>
                <label for="pos-discount-input" class="sr-only">{{ $t('label.discount') }}</label>
                <input
                    id="pos-discount-input"
                    v-on:keypress="floatNumber($event)"
                    v-model="discount"
                    type="text"
                    inputmode="decimal"
                    autocomplete="off"
                    :placeholder="$t('label.add_discount')"
                    data-testid="pos-discount-input"
                    class="w-full h-full border-t border-b px-3 text-sm border-[var(--pos-v5-border)] focus:outline-none focus:border-[var(--pos-v5-brand-red)] focus-visible:ring-2 focus-visible:ring-[var(--pos-v5-brand-red)]"
                />
                <!--
                  [POS-V4-CASHIER-OPS 2026-05-02] Apply button disabled when a
                  positive discount is set without a 3+ char reason. Backend
                  enforces this (OrderService L2007-2011) — mirror client-side.
                -->
                <button
                    @click.prevent="applyDiscount"
                    type="button"
                    :disabled="!isDiscountApplyable"
                    :aria-disabled="!isDiscountApplyable"
                    data-testid="pos-discount-apply"
                    class="flex-shrink-0 min-w-[72px] px-2 h-full text-xs font-bold uppercase rounded-r-md text-white bg-[var(--pos-v5-info)] disabled:opacity-50 disabled:cursor-not-allowed transition"
                >
                    {{ $t('button.apply') }}
                </button>
            </div>

            <div v-if="carts.length > 0 && discountPanelOpen" class="mb-3">
                <label
                    for="pos-discount-reason"
                    class="flex items-center justify-between mb-1 text-[11px] font-bold uppercase tracking-wider text-[var(--pos-v5-ink-soft)]"
                >
                    <span>
                        {{ $t('label.reason') }}
                        <span
                            v-if="discountReasonRequired"
                            class="ml-1 text-[10px] font-bold text-[var(--pos-v5-danger)] normal-case"
                            data-testid="pos-discount-reason-required-flag"
                        >({{ $t('pos.reason_required_short') }})</span>
                    </span>
                    <span class="text-[10px] font-medium text-[var(--pos-v5-ink-muted)] normal-case">{{ (discountReason || '').length }}/255</span>
                </label>
                <input
                    id="pos-discount-reason"
                    v-model="discountReason"
                    type="text"
                    maxlength="255"
                    :placeholder="$t('pos.reason_required_placeholder')"
                    data-testid="pos-discount-reason"
                    :class="['w-full h-9 text-sm rounded-md border px-3 text-[var(--pos-v5-ink)] transition focus:outline-none focus:border-[var(--pos-v5-brand-red)]', discountReasonInvalid ? 'border-[var(--pos-v5-danger)] bg-[var(--pos-v5-danger-soft)]' : 'border-[var(--pos-v5-border)]']"
                />
                <p
                    v-if="discountReasonInvalid"
                    class="mt-1 text-[11px] font-medium text-[var(--pos-v5-danger)]"
                    role="alert"
                    data-testid="pos-discount-reason-invalid"
                >
                    {{ $t('pos.reason_required_hint') }}
                </p>
            </div>

            <!-- Totals block -->
            <div role="status" aria-live="polite" aria-atomic="true" class="mb-3">
                <!-- [CAISSE GÈRE TOUT 2026-11-22] Le sous-total ne s'affiche que s'il DIFFÈRE du total (remise ou frais de livraison) :
                     identique, il répétait le même nombre et coûtait une ligne au ticket. -->
                <PosV5TotalRow v-if="posDiscount || checkoutProps.form.delivery_charge" :label="$t('label.sub_total')" :value="subtotalDisplay" />
                <PosV5TotalRow
                    v-if="posDiscount"
                    :label="$t('label.discount')"
                    :value="posDiscountDisplay"
                    tone="muted"
                    sign="-"
                />
                <PosV5TotalRow
                    v-if="checkoutProps.form.delivery_charge"
                    :label="$t('label.delivery_charge')"
                    :value="deliveryChargeDisplay"
                    tone="info"
                    sign="+"
                />
                <PosV5TotalRow
                    :label="$t('label.total')"
                    :value="grandTotalDisplay"
                    tone="hero"
                    :class="['pos-v4-total-row', { 'is-flashing': totalFlashing }]"
                    data-testid="pos-grand-total"
                />
            </div>

            <section class="mb-3 rounded-lg border border-dashed border-[var(--pos-v5-border)] bg-[var(--pos-v5-bg-subtle)] p-2" aria-label="Supplément libre">
                <button
                    type="button"
                    class="w-full text-left text-xs font-bold text-[var(--pos-v5-ink)]"
                    data-testid="pos-manual-supplement-toggle"
                    @click="manualSupplement.open = !manualSupplement.open"
                >+ Article ou supplément au prix libre</button>
                <div v-if="manualSupplement.open" class="mt-2 grid grid-cols-[1fr_86px_auto] gap-2">
                    <label class="sr-only" for="pos-manual-supplement-label">Libellé du supplément</label>
                    <input
                        id="pos-manual-supplement-label"
                        v-model="manualSupplement.label"
                        maxlength="80"
                        type="text"
                        placeholder="Ex. assiette, Cayenne double viande"
                        data-testid="pos-manual-supplement-label"
                        class="h-9 min-w-0 rounded-md border border-[var(--pos-v5-border)] bg-white px-2 text-xs"
                    />
                    <label class="sr-only" for="pos-manual-supplement-amount">Montant en euros</label>
                    <input
                        id="pos-manual-supplement-amount"
                        v-model="manualSupplement.amount"
                        type="text"
                        inputmode="decimal"
                        autocomplete="off"
                        placeholder="1,00 €"
                        data-testid="pos-manual-supplement-amount"
                        class="h-9 min-w-0 rounded-md border border-[var(--pos-v5-border)] bg-white px-2 text-xs"
                        @keyup.enter.prevent="saveManualSupplement"
                    />
                    <button type="button" class="h-9 rounded-md bg-[var(--pos-v5-info)] px-3 text-xs font-bold text-white" data-testid="pos-manual-supplement-save" @click="saveManualSupplement">{{ manualSupplement.editIndex === null ? 'Ajouter' : 'Modifier' }}</button>
                </div>
                <p v-if="manualSupplement.error" class="mt-1 text-[11px] font-medium text-[var(--pos-v5-danger)]" role="alert">{{ manualSupplement.error }}</p>
                <!-- [OWNER 2026-11-11] « une facturation spéciale … un produit juste pour la commande » : c'est cette ligne.
                     Le libellé part tel quel en cuisine et sur le ticket (« Supplément — Assiette »). -->
                <p v-else-if="manualSupplement.open" class="mt-1 text-[10px] text-[var(--pos-v5-ink-muted)]">Pour un article hors carte ou une demande spéciale : le libellé part en cuisine et sur le ticket, montant TTC contrôlé par le serveur.</p>
            </section>

            <!-- Action CTAs -->
            <div v-if="carts.length > 0" class="flex flex-col gap-2">
                <PosV5Button
                    variant="primary-pay"
                    size="xl"
                    block
                    @click.prevent="orderSubmit"
                    data-testid="pos-v5-pay"
                    class="pos-v4-action-pay"
                >
                    <template #icon>💳</template>
                    {{ $t('button.order') }} · {{ grandTotalDisplay }}
                </PosV5Button>
                <!-- [C4-CAISSE-TELEPHONE 2026-07-07] Commande prise par téléphone : enregistrée +
                     envoyée en cuisine à l'avance, PAS encaissée maintenant (paiement différé au
                     comptoir à l'arrivée du client). Passe par le chemin counter-collect existant. -->
                <!-- [CAISSE 2026-10-23 · demande propriétaire] « Commande livraison » : la livraison (adresse + téléphone du client)
                     est enregistrée et envoyée en cuisine SANS encaisser maintenant — le livreur encaisse à la porte. Remplace
                     « Commande téléphone » en mode livraison. Marqueur serveur dédié `delivery_door_payment` (≠ phone_order). -->
                <button
                    v-if="checkoutProps.form.order_type === orderTypeEnums.delivery"
                    type="button"
                    class="pos-phone-order-cta pos-delivery-order-cta"
                    :disabled="deliveryOrderSubmitting"
                    data-testid="pos-delivery-order"
                    @click.prevent="deliveryOrderSubmit"
                >
                    <span aria-hidden="true">🛵</span>
                    <!-- [E2E 2026-10-23 C2-004] « paiement à la porte » DANS le libellé : le sous-titre est masqué sous 820 px de haut,
                         or c'est lui qui distingue ce bouton de « Commande » (qui encaisse maintenant). -->
                    <span class="pos-phone-order-cta__label">{{ deliveryOrderSubmitting ? '…' : 'Commande livraison · paiement à la porte' }}</span>
                    <span class="pos-phone-order-cta__hint">Envoyée en cuisine · le livreur encaisse à la porte</span>
                </button>
                <!-- [ÉTAT DES LIEUX 2026-10-23 C-002] Pas proposé en LIVRAISON : phoneOrderSubmit() le refuse toujours
                     (M4-101) — un bouton qui refuse à chaque fois est une impasse. Le refus reste en défense en profondeur. -->
                <button
                    v-if="checkoutProps.form.order_type !== orderTypeEnums.delivery"
                    type="button"
                    class="pos-phone-order-cta"
                    :disabled="phoneOrderSubmitting"
                    data-testid="pos-phone-order"
                    @click.prevent="phoneOrderSubmit"
                >
                    <span aria-hidden="true">📞</span>
                    <span class="pos-phone-order-cta__label">
                        {{ phoneOrderSubmitting ? '…' : $t('label.pos_phone_order_cta') }}
                    </span>
                    <span class="pos-phone-order-cta__hint">{{ $t('label.pos_phone_order_hint') }}</span>
                </button>
                <PosV5Button
                    :variant="confirmingReset ? 'danger' : 'danger-ghost'"
                    size="sm"
                    block
                    @click.prevent="resetCart"
                    class="pos-v4-action-cancel"
                    data-testid="pos-cart-reset"
                    :aria-label="confirmingReset ? ($t('pos.confirm_reset_aria') || 'Confirmer le vidage du panier') : $t('button.cancel')"
                >
                    <template #icon>↻</template>
                    {{ confirmingReset ? ($t('pos.confirm_reset') || 'Confirmer ?') : $t('button.cancel') }}
                </PosV5Button>
            </div>
        </footer>
    </aside>


    <!--====================================
        ADD CUSTOMER MODAL PART START
=====================================-->
    <div id="addCustomer" class="modal">
        <div class="modal-dialog">
            <div class="modal-header pb-3 border-b border-[#D9DBE9]">
                <h3 class="capitalize font-medium">{{ $t('button.add_customer') }}</h3>
                <button type="button" @click="resetCustomer" class="modal-close fa-regular fa-circle-xmark"
                    :aria-label="$t('button.close')"></button>
            </div>
            <div class="modal-body">
                <form @submit.prevent="saveCustomer">
                    <div class="row mb-3">
                        <div class="col-12 sm:col-6">
                            <label for="name" class="db-field-title required">{{ $t("label.name") }}</label>
                            <input type="text" v-model="customerProps.form.name"
                                v-bind:class="errors.name ? 'invalid' : ''" id="name"
                                autocomplete="name"
                                :aria-invalid="errors.name ? 'true' : 'false'"
                                class="w-full h-12 text-sm rounded-lg border px-4 text-heading border-[#D9DBE9] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" />
                            <small class="db-field-alert" v-if="errors.name">{{
                                errors.name[0]
                                }}</small>
                        </div>
                        <div class="col-12 sm:col-6">
                            <label for="phone" class="db-field-title">{{ $t("label.phone") }}</label>
                            <div :class="errors.phone ? 'invalid' : ''"
                                class="w-full h-12 rounded-lg border px-4 flex items-center border-[#D9DBE9]">
                                <div class="w-fit flex-shrink-0 dropdown-group">
                                    <button type="button" class="flex items-center gap-1 dropdown-btn focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="Choisir l’indicatif téléphonique">
                                        {{ flag }}
                                        <span class="whitespace-nowrap flex-shrink-0 text-xs">
                                            {{
                                                customerProps.form.country_code
                                            }}
                                        </span>
                                        <input type="hidden" v-model="customerProps.form.country_code
                                            " />
                                    </button>
                                </div>
                                <input v-model="customerProps.form.phone" v-on:keypress="phoneNumber($event)"
                                    v-bind:class="errors.phone ? 'invalid' : ''" type="tel" id="phone"
                                    autocomplete="tel" inputmode="tel"
                                    :aria-invalid="errors.phone ? 'true' : 'false'"
                                    class="pl-2 text-sm w-full h-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" />
                            </div>
                            <small class="db-field-alert" v-if="errors.phone">
                                {{ errors.phone[0] }}
                            </small>
                        </div>
                        <div class="col-12 sm:col-6">
                            <label for="email" class="db-field-title required">{{ $t("label.email") }}</label>
                            <input type="email" id="email" v-model="customerProps.form.email"
                                v-bind:class="errors.email ? 'invalid' : ''"
                                autocomplete="email"
                                :aria-invalid="errors.email ? 'true' : 'false'"
                                class="w-full h-12 text-sm rounded-lg border px-4 text-heading border-[#D9DBE9] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" />
                            <small class="db-field-alert" v-if="errors.email">{{
                                errors.email[0]
                                }}</small>
                        </div>
                        <div class="col-12 sm:col-6">
                            <label for="password" class="db-field-title required">{{ $t("label.password") }}</label>
                            <!-- [W11 FIX] type="password" to prevent shoulder-surfing on shared POS terminals -->
                            <input v-model="customerProps.form.password" v-bind:class="errors.password ? 'invalid' : ''"
                                type="password" id="password"
                                :aria-invalid="errors.password ? 'true' : 'false'"
                                class="w-full h-12 text-sm rounded-lg border px-4 text-heading border-[#D9DBE9] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                                autocomplete="new-password" />
                            <small class="db-field-alert" v-if="errors.password">{{ errors.password[0] }}</small>
                        </div>
                        <input type="hidden" v-model="customerProps.form.password_confirmation" />
                    </div>
                    <button type="submit"
                        class="rounded-3xl text-base py-3 px-3 font-medium w-full text-white bg-primary">
                        {{ $t('button.add_customer') }}
                    </button>
                </form>
            </div>
        </div>
    </div>
    <!--====================================
          ADD CUSTOMER MODAL PART END
    =====================================-->

    <!--====================================
      PAYMENT MODAL PART START
  =====================================-->
    <ParkedOrdersComponent
        :open="showParkedOrders"
        @close="showParkedOrders = false"
        @restored="applyParkedSnapshot"
    />
    <!--
      [Sprint 1A 2026-05-16] Dialog session caisse.
      Auto-ouvert au démarrage si aucune session OPEN n'existe sur la branche
      du caissier (cf. mounted hook → loadCurrentSession après applyPosBranchScope).
    -->
    <PosCashDrawerSessionDialog
        :open="showCashSessionDialog"
        :initial-mode="cashSessionInitialMode"
        :branch-id="cashSessionBranchId"
        @close="closeCashSessionDialog"
        @session-opened="onCashSessionOpened"
        @session-closed="onCashSessionClosed"
    />
    <PaymentComponent
        :props="checkoutProps"
        @payment-form:patch="patchPaymentForm"
        @payment-form:reset="resetPaymentForm"
        @order:confirmed="triggerSuccessFlash"
    />
    <!-- [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Main-page loyalty
         redeem modal — 2nd surface (canonical surface lives on
         PosOrderShowComponent). Mounted here so the operator-bar CTA can
         open it without the cashier navigating away. Defense in depth:
         backend `pos.redeem-loyalty` permission + PosRedemptionService
         terminal/PAID guards remain authoritative regardless of UI path. -->
    <PosLoyaltyRedeemModal
        :open="loyaltyRedeemMainOpen"
        :order-id="currentLoyaltyOrder ? currentLoyaltyOrder.id : null"
        @close="closeLoyaltyMainModal"
        @applied="onLoyaltyMainApplied"
    />
    <!-- [FIDÉLITÉ COMPTOIR 2026-08-10] Identification du client : téléphone, code, ou QR scanné
         à la caméra de la tablette. C'est le chaînon qui manquait — le crédit et le débit
         existaient, personne ne pouvait dire QUI est le client. -->
    <PosLoyaltyIdentifyModal
        :open="loyaltyIdentifyOpen"
        :order-id="currentLoyaltyOrder ? currentLoyaltyOrder.id : null"
        :cart-has-items="carts.length > 0"
        :cart-subtotal="Number(subtotal) || 0"
        @close="loyaltyIdentifyOpen = false"
        @attached="onLoyaltyAttached"
        @attach-to-cart="onLoyaltyAttachedToCart"
        @use-points="onLoyaltyUsePoints"
    />
    <!-- [POS-V5 WAVE 3] Overlay success flash après confirm payment (700ms) -->
    <div v-if="successFlashing" class="pos-v5-success-flash" aria-hidden="true"></div>
    <!--====================================
          PAYMENT MODAL PART END
      =====================================-->


    <!--====================================
      ADDRESS MODAL PART START
  =====================================-->
    <CreateCustomerAddressComponent :props="address" />
    <!--====================================
          ADDRESS MODAL PART END
      =====================================-->


    <button @click="openCanvas('pos-cart')" type="button"
        class="db-pos-cartBtn pos-v4-mobile-cart fixed md:hidden bottom-0 z-10 left-0 w-full h-14 py-4 text-center flex items-center justify-center shadow-xl-top gap-3 bg-primary">
        <i class="lab lab-bag-2 lab-font-size-13 text-white"></i>
        <span class="text-base font-medium font-rubik text-white">
            {{ totalItems() }} {{ totalItems() > 1 ? $t('label.items') : $t('label.item') }} - {{
                // [BUG-A3 FIX] Include delivery_charge in mobile total (match cart panel)
                currencyFormat((subtotal + checkoutProps.form.delivery_charge) - posDiscount,
                    setting.site_digit_after_decimal_point, setting.site_default_currency_symbol,
                    setting.site_currency_position)
            }}
        </span>
    </button>

    <!-- [GOAL RUPTURE-CARNET 2026-07-15 / W2] Panel rupture (86). La mise à
         jour des tuiles POS passe par le listener Stock86 existant (broadcast
         ItemAvailabilityChanged) — l'événement `changed` ne sert qu'au refetch
         local du panel, aucun double-traitement des tuiles. -->
    <AvailabilityTogglePanel
        :visible="showAvailabilityPanel"
        @close="showAvailabilityPanel = false"
    />

    <!--
        [GOAL CAISSE CONTRÔLE 2026-09-02] Le tiroir de contrôle. Il ne remplace PAS le panneau
        borne ci-dessous (chemin de repli, testids et bancs conservés) : il devient l'entrée
        principale. Zéro requête propre — tout est passé en propriétés depuis l'état que la caisse
        rafraîchit déjà, donc le budget réseau (`tests/e2e/pos-request-budget.spec.js`) est intact.
      -->
    <PosControlDrawer
      :open="controlDrawerOpen"
      :orders="serviceOrders"
      :troncature="serviceOrdersMeta"
      :anciennes-count="anciennesAEncaisser"
      :last-refresh="lastReadyRefresh"
      :tick="_lastRefreshTick"
      :cart-count="cartTotalQuantity"
      :cart-total="grandTotal"
      :initial-tab="controlDrawerTab"
      @close="controlDrawerOpen = false"
      @encaisser="tiroirEncaisser"
      @livrer="tiroirLivrer"
      @prete="tiroirPrete"
      @ouvrir-cuisine="tiroirOuvrirCuisine"
      @annuler="tiroirAnnuler"
      @rafraichir="tiroirRafraichir"
      @ouvrir-suivi="tiroirOuvrirSuiviComplet"
      @ouvrir-encaissement="tiroirOuvrirEncaissement"
    />

    <!-- Panel commandes borne cash (ouvert depuis la barre du haut) -->
    <transition name="slide-panel">
      <div v-if="showKioskCashPanel" class="kiosk-cash-panel-overlay" @click.self="showKioskCashPanel = false">
        <div class="kiosk-cash-panel">
          <div class="kiosk-cash-panel-header">
            <h3>💶 À encaisser au comptoir (borne · caisse · tél · web)</h3>
            <div class="kiosk-cash-panel-header-actions">
                <!--
                  [POS-V4-ORDERS-ACCESS 2026-05-02] Accès direct depuis la caisse vers
                  la liste filtrée historique (status / date / N° / client) sans passer
                  par le menu admin latéral.
                  [POS-V5 HEADER-REORG 2026-07-21] Cible unifiée sur l'historique global
                  admin.historique.list (au lieu de l'ancienne liste pos-orders) pour
                  aligner ce raccourci avec le bouton « Archives » de la barre d'actions.
                -->
                <router-link
                    :to="{ name: 'admin.historique.list' }"
                    class="kiosk-cash-panel-history-link"
                    :title="$t('pos.orders.history_hint')"
                    data-testid="kiosk-cash-panel-history"
                >
                    <i class="fa-solid fa-list-ul" aria-hidden="true"></i>
                    <span>{{ $t('pos.orders.history') }}</span>
                </router-link>
                <button class="kiosk-cash-panel-close" type="button" :aria-label="$t('button.close')" @click="showKioskCashPanel = false">✕</button>
            </div>
          </div>
          <div class="kiosk-cash-panel-body">
            <div v-if="kioskCashLoading" class="kiosk-cash-loading">
              <div class="kiosk-cash-spinner"></div>
            </div>
            <div v-else-if="kioskCashOrders.length === 0" class="kiosk-cash-empty">
              Aucune commande borne en attente.
            </div>
            <div
              v-for="order in kioskCashOrders"
              :key="order.id"
              class="kiosk-cash-order-card"
            >
              <div class="kiosk-cash-order-head">
                <span class="kiosk-cash-order-num">N° {{ order.queue_number || order.order_serial_no }}</span>
                <span v-if="shortcutDateBadge(order)" class="pos-shortcuts__date-badge" :data-testid="`kiosk-cash-date-${order.id}`">{{ shortcutDateBadge(order) }}</span>
                <div class="kiosk-cash-order-head-actions">
                  <button
                    type="button"
                    class="kiosk-cash-expand-btn"
                    :aria-expanded="isKioskCashOrderExpanded(order.id) ? 'true' : 'false'"
                    :data-testid="`kiosk-cash-expand-${order.id}`"
                    @click="toggleKioskCashOrderDetails(order.id)"
                  >
                    <i class="fa-solid fa-chevron-down" :class="{ 'kiosk-cash-expand-btn-rotated': isKioskCashOrderExpanded(order.id) }"></i>
                  </button>
                  <span class="kiosk-cash-order-total">{{ formatKioskPrice(order.total ?? order.order_amount) }}</span>
                </div>
              </div>
              <div class="kiosk-cash-order-items">
                <span v-for="(item, i) in (order.order_items || []).slice(0,3)" :key="i" class="kiosk-cash-item-pill">
                  {{ item.quantity }}× {{ item.item_name || item.name }}
                </span>
                <span v-if="(order.order_items || []).length > 3" class="kiosk-cash-item-pill more">
                  +{{ order.order_items.length - 3 }} autres
                </span>
              </div>
              <div
                v-if="isKioskCashOrderExpanded(order.id)"
                class="kiosk-cash-order-details"
                :data-testid="`kiosk-cash-details-${order.id}`"
              >
                <div
                  v-for="(item, itemIdx) in (order.order_items || [])"
                  :key="item.id || `${order.id}-${itemIdx}`"
                  class="kiosk-cash-order-detail-item"
                >
                  <div class="kiosk-cash-order-detail-title">{{ item.quantity }}× {{ item.item_name || item.name }}</div>
                  <div v-if="Array.isArray(item.item_variations) && item.item_variations.length > 0" class="kiosk-cash-order-detail-line">
                    <strong>Variations:</strong>
                    <span>{{ composedVariations(item) }}</span>
                  </div>
                  <div v-if="Array.isArray(item.item_extras) && item.item_extras.length > 0" class="kiosk-cash-order-detail-line">
                    <strong>Extras:</strong>
                    <span>{{ composedExtras(item) }}</span>
                  </div>
                  <div v-if="item.instruction" class="kiosk-cash-order-detail-line">
                    <strong>Instructions:</strong>
                    <span>{{ item.instruction }}</span>
                  </div>
                  <div v-if="Array.isArray(item.allergens_snapshot) && item.allergens_snapshot.length > 0" class="kiosk-cash-order-detail-line">
                    <strong>Allergenes:</strong>
                    <span>{{ item.allergens_snapshot.join(', ') }}</span>
                  </div>
                </div>
              </div>
              <div class="kiosk-cash-order-foot">
                <span class="kiosk-cash-order-time">{{ formatKioskTime(order.created_at) }}</span>
                <!-- [VG-2026-10-21 M4-002] Livraison : heure de départ réelle de la tournée. -->
                <span
                  v-if="departLivraison(order)"
                  class="kiosk-cash-order-time"
                  :data-testid="`kiosk-cash-depart-${order.id}`"
                >🛵 {{ departLivraison(order) }}</span>
                <!--
                  [POS-V4-ORDERS-ACCESS 2026-05-02] Lien direct vers le détail de la
                  commande (lignes, statut, ticket fiscal) — accessible sans quitter
                  l'écran caisse pour vérification ou réimpression.
                -->
                <router-link
                  :to="{ name: 'admin.pos-orders.show', params: { id: order.id } }"
                  class="kiosk-cash-detail-btn"
                  :title="$t('pos.orders.view_detail')"
                  :data-testid="`kiosk-cash-detail-${order.id}`"
                >
                  <i class="fa-solid fa-eye" aria-hidden="true"></i>
                  {{ $t('pos.orders.detail_short') }}
                </router-link>
                <!--
                  [Wave X X1 P-OWNER 2026-05-21] Encaisser opens the SSOT
                  PosCounterCollectModal (sibling of PaymentComponent) so
                  all collection surfaces (POS direct, borne, future
                  driver) converge to the same visual portal. Wave W
                  picker is replaced by the modal mounted at the section
                  root above.
                -->
                <button
                  class="kiosk-cash-collect-btn"
                  :disabled="order._collecting || order._canceling"
                  :data-testid="`kiosk-cash-collect-${order.id}`"
                  @click="openCounterCollect(order)"
                >
                  {{ order._collecting ? '…' : '✓ Encaisser' }}
                </button>
                <button
                  class="kiosk-cash-cancel-btn"
                  :disabled="order._collecting || order._canceling"
                  data-testid="kiosk-cash-cancel-open"
                  @click="openCancelKioskCashDialog(order)"
                >
                  {{ order._canceling ? '…' : 'Annuler' }}
                </button>
              </div>
            </div>
          </div>
          <div class="kiosk-cash-panel-footer">
            <button class="kiosk-cash-refresh-btn" @click="loadKioskCashOrders">↻ Actualiser</button>
          </div>
        </div>
      </div>
    </transition>

    <!--
      [HEAL B2-P6-F01 2026-05-26] Confirmation dialog before destructive
      cancel of a kiosk-cash counter-collect order. Mirrors the
      PosOrdersTrackerComponent cancel-with-reason pattern (role=dialog
      + aria-modal + required textarea ≥3 chars + danger button) so a
      single-click on the "Annuler" button never reaches the backend
      without operator-typed reason. Owner mandate: "ajouter
      confirmation avant action destructive irréversible".
    -->
    <div
      v-if="cancelKioskCashDialog.open"
      class="pos-kiosk-cash-cancel-overlay"
      role="dialog"
      aria-modal="true"
      aria-labelledby="pos-kiosk-cash-cancel-title"
      data-testid="kiosk-cash-cancel-dialog"
      @click.self="closeCancelKioskCashDialog"
      @keydown.esc="closeCancelKioskCashDialog"
    >
      <div class="pos-kiosk-cash-cancel-card">
        <header class="pos-kiosk-cash-cancel-head">
          <h3 id="pos-kiosk-cash-cancel-title">{{ $t('pos.cancel_kiosk_cash.title') }}</h3>
          <button
            type="button"
            class="pos-kiosk-cash-cancel-close"
            :aria-label="$t('button.close')"
            :disabled="cancelKioskCashDialog.busy"
            @click="closeCancelKioskCashDialog"
          >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
          </button>
        </header>
        <div class="pos-kiosk-cash-cancel-body">
          <p class="pos-kiosk-cash-cancel-warning" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            {{ $t('pos.cancel_kiosk_cash.warning') }}
          </p>
          <p class="pos-kiosk-cash-cancel-target" v-if="cancelKioskCashDialog.order">
            <strong>
              {{ cancelKioskCashDialog.order.queue_number
                ? 'N° ' + cancelKioskCashDialog.order.queue_number
                : '#' + (cancelKioskCashDialog.order.order_serial_no || cancelKioskCashDialog.order.id) }}
            </strong>
            <span> — {{ formatKioskPrice(
              cancelKioskCashDialog.order.total
                ?? cancelKioskCashDialog.order.total_amount_price
                ?? cancelKioskCashDialog.order.order_amount
            ) }}</span>
          </p>
          <label for="pos-kiosk-cash-cancel-reason" class="pos-kiosk-cash-cancel-label">
            {{ $t('pos.cancel_kiosk_cash.reason_prefilled') }}
          </label>
          <textarea
            id="pos-kiosk-cash-cancel-reason"
            ref="cancelKioskCashReasonInput"
            v-model="cancelKioskCashDialog.reason"
            rows="3"
            maxlength="700"
            class="pos-kiosk-cash-cancel-textarea"
            data-testid="kiosk-cash-cancel-reason"
          ></textarea>
          <div
            v-if="cancelKioskCashDialog.error"
            class="pos-kiosk-cash-cancel-error"
            role="alert"
            aria-live="assertive"
          >
            <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
            <span>{{ cancelKioskCashDialog.error }}</span>
          </div>
        </div>
        <footer class="pos-kiosk-cash-cancel-foot">
          <button
            type="button"
            class="pos-kiosk-cash-cancel-btn pos-kiosk-cash-cancel-btn--ghost"
            :disabled="cancelKioskCashDialog.busy"
            data-testid="kiosk-cash-cancel-back"
            @click="closeCancelKioskCashDialog"
          >
            {{ $t('pos.cancel_kiosk_cash.back_btn') }}
          </button>
          <button
            ref="cancelKioskCashConfirmBtn"
            type="button"
            class="pos-kiosk-cash-cancel-btn pos-kiosk-cash-cancel-btn--danger"
            :disabled="cancelKioskCashDialog.busy"
            :aria-busy="cancelKioskCashDialog.busy"
            data-testid="kiosk-cash-cancel-confirm"
            @click="confirmCancelKioskCashOrder"
          >
            <i v-if="cancelKioskCashDialog.busy" class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>
            {{ $t('pos.cancel_kiosk_cash.confirm_btn') }}
          </button>
        </footer>
      </div>
    </div>

    <!--
      [Wave X X1 P-OWNER 2026-05-21] Counter-collect SSOT modal — replaces
      Wave W mode-picker (commit eb43fa180). Same 4-mode parity but with
      hero total + V5 numpad for CASH received amount + rendu calc + visual
      parity with PaymentComponent. Sibling pattern preserves
      PaymentComponent.vue CLAUDE.md §7 frozen state (sentinel
      paymentComponentEmitsJsdocList.spec.js unchanged).
      Multi-tranche split deferred to V1.0.2 — see modal header comment for
      the backend-extension rationale.
    -->
    <PosCounterCollectModal
      :order="counterCollectOrder"
      @confirmed="onCounterCollectConfirmed"
      @cancel="onCounterCollectCancel"
    />
    <!--
      [PRINT-DECISION-COUNTER-COLLECT 2026-09-24 · owner] Même question que la vente
      directe (ReceiptComponent::showPrintDecisionPrompt) — plus jamais d'impression
      automatique du ticket client à l'encaissement d'une commande téléphone/web.
    -->
    <div
      v-if="counterCollectPrintDecisionOrderId"
      class="pos-v5-print-decision"
      role="dialog"
      :aria-label="$t('pos.print_decision_title') || 'Imprimer le ticket ?'"
    >
      <p class="pos-v5-print-decision-title">
        {{ $t('pos.print_decision_title') || 'Imprimer le ticket client ?' }}
      </p>
      <div class="pos-v5-print-decision-actions">
        <button
          type="button"
          @click="confirmCounterCollectPrint"
          data-testid="counter-collect-print-decision-yes"
          class="pos-v5-receipt-btn pos-v5-receipt-btn--client"
        >
          <span aria-hidden="true">🧾</span>
          {{ $t('pos.print_decision_yes') || 'Oui, imprimer' }}
        </button>
        <button
          type="button"
          @click="declineCounterCollectPrint"
          data-testid="counter-collect-print-decision-no"
          class="pos-v5-receipt-btn pos-v5-receipt-btn--ghost"
        >
          {{ $t('pos.print_decision_no') || 'Non merci' }}
        </button>
      </div>
    </div>
    <!--
      [OWNER 2026-08-19] SONNERIE D'ARRIVÉE. La caisse n'avait qu'un sinus de synthèse de
      0,4 s : structurellement inaudible derrière un comptoir en service. On réutilise le
      carillon DÉJÀ livré et éprouvé de l'écran cuisine — aucun fichier de plus à déployer,
      et un seul son à reconnaître dans tout le restaurant. Le bip de synthèse reste en
      repli si le MP3 est refusé (autoplay, fichier absent) : mieux vaut un son faible que
      pas de son.
    -->
    <PosDeliveryBoard v-if="showDeliveryBoard" @close="showDeliveryBoard = false" />
    <audio ref="posNewOrderAudio" preload="auto" class="hidden" src="/sounds/kds-new-order.mp3" />
    </section>
</template>
<script>
import axios from 'axios';
import { typeDAdresse } from "../../../services/typeDAdresse";
// [GOAL REMARQUES 2026-10-03 · R-017] Temps de préparation : mêmes bornes que le serveur.
import { bornerTempsPreparation, TEMPS_PREPARATION_DEFAUT } from '../../../helpers/posTempsPreparation';
// [GOAL REMARQUES 2026-10-03 · R-009] Aperçu de la commande en mots techniques (file « À encaisser »).
import { apercuTechnique } from '../../../helpers/apercuTechniqueCommande';
// [GOAL REMARQUES 2026-10-03 · R-060] Motif pré-rempli de l'annulation d'une commande en attente (même
// motif que la croix de la page Encaissement) — le caissier n'a plus rien à taper.
const MOTIF_ANNULATION_PAR_DEFAUT = 'Client non venu';
// [GOAL REMARQUES 2026-10-03 · R-038] Message unique : ajout du supplément, vente, commande téléphone.
const MESSAGE_SUPPLEMENT_SANS_PRODUIT = 'Ajoutez d\'abord un produit : un supplément libre complète une commande.';
// [ENCAISSEMENT-TICKET 2026-07-01] Impression du ticket client au pont ESC/POS local à l'encaissement.
import { printEscPosViaCaisseBridge } from '../../../helpers/posLocalPrinter';
// [OWNER 2026-08-19] Rythme de la sonnerie d'arrivée — partagé avec le suivi commandes,
// l'écran cuisine et l'écran de statut.
import { creerSequenceurDeSonnerie, creerRappelPeriodique } from '../../../helpers/orderArrivalChime';
// [QA 2026-09-28 P0-18] Règle partagée avec /admin/encaissement — une seule définition.
import { queueNumberDateBadge } from '../../../helpers/queueNumberDateBadge';
import LoadingComponent from "../components/LoadingComponent.vue";
import 'vue3-carousel/dist/carousel.css';
import ItemComponent from "./ItemComponent.vue";
import SkeletonGrid from "./SkeletonGrid.vue";
import sourceEnum from "../../../enums/modules/sourceEnum";
import orderTypeEnum from "../../../enums/modules/orderTypeEnum";
import orderStatusEnum from "../../../enums/modules/orderStatusEnum";
import isAdvanceOrderEnum from "../../../enums/modules/isAdvanceOrderEnum";
import statusEnum from "../../../enums/modules/statusEnum";
import roleEnum from "../../../enums/modules/roleEnum";
import appService from "../../../services/appService";
import PosSyncService from "../../../services/PosSyncService";
import discountTypeEnum from "../../../enums/modules/discountTypeEnum";
import displayModeEnum from "../../../enums/modules/displayModeEnum";
import alertService from "../../../services/alertService";
// [POS-V4-CASHIER-OPS 2026-05-02] No-sale / drawer open passes through the
// hardware bridge wrapper. Returns {ok:true} in dev (no real till) and logs
// hardware_event server-side in production for audit trail.
import { openDrawer as kioskHardwareOpenDrawer } from "../../../services/kioskHardware";
import PaymentComponent from "./PaymentComponent.vue";
import PosDeliveryBoard from "./PosDeliveryBoard.vue";
import PosChoixDelai from "./PosChoixDelai.vue";
import PosLivraisonsPanel from "./PosLivraisonsPanel.vue";
import { partagerAEncaisser } from "../../../support/filesCaisse";
import { EMPLACEMENT_RUBAN, ecranAccepteRubanEntete, rubanDeborde } from "../../../support/rubanCaisse";
import { marquerPreteEnCuisine } from "../../../support/actionsCuisine";
import * as livraison from "../../../helpers/posLivraison";
// [Wave X X1 P-OWNER 2026-05-21] Counter-collect SSOT sibling modal.
// Replaces Wave W mode-picker template-block + methods (eb43fa180).
// PaymentComponent.vue is CLAUDE.md §7 frozen — sibling preserves
// paymentComponentEmitsJsdocList.spec.js sentinel green.
import PosCounterCollectModal from "./PosCounterCollectModal.vue";
import ParkedOrdersComponent from "./ParkedOrdersComponent.vue";
import posPaymentMethodEnum from "../../../enums/modules/posPaymentMethodEnum";
import paymentStatusEnum from "../../../enums/modules/paymentStatusEnum";
import activityEnum from "../../../enums/modules/activityEnum";
import CustomerAddressCreateComponent from "../customers/address/CustomerAddressCreateComponent.vue";
import CreateCustomerAddressComponent from "./CreateCustomerAddressComponent.vue";
import labelEnum from "../../../enums/modules/labelEnum";
// [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Main-page loyalty redeem
// CTA wire-up. The modal already exists and is mounted from
// PosOrderShowComponent (canonical CTA). This adds a 2nd CTA on the POS
// main page so the cashier doesn't need to navigate to order-show to apply
// loyalty for non-CASH orders (CARD/TPE/PARK paths where the order id is
// known post-creation but not yet PAID).
//
// Gating contract:
//   - V1 default (`pos.dine_in_enabled=false`) → CTA replaces the floorplan
//     router-link slot (mutually exclusive render).
//   - Visible only when a non-terminal, non-PAID order has been tracked via
//     the existing `order:confirmed` event chain.
//   - Cleared on resetCart + resetPaymentForm so the next order starts
//     fresh (per owner direction 2026-05-19 — "loyalty applies during this
//     order; on completion → reset").
//
// Server-side `pos.redeem-loyalty` permission + PosRedemptionService
// terminal/PAID guards remain authoritative; this UI gating only hides the
// visual entry point for orders where redeem would always 422/409.
import PosLoyaltyRedeemModal from "./PosLoyaltyRedeemModal.vue";
import PosLoyaltyIdentifyModal from "./PosLoyaltyIdentifyModal.vue";
// [GOAL RUPTURE-CARNET 2026-07-15 / W2] Panel rupture (86) partagé caisse+cuisine.
import AvailabilityTogglePanel from "../shared/AvailabilityTogglePanel.vue";
import {
    extractLoyaltyOrderInfo,
    canShowLoyaltyMainCta as resolveCanShowLoyaltyMainCta,
} from "../../../helpers/posLoyaltyMainCta";
import {
    rowUnitBundled,
    mainOrderLineTotal,
    bundledOrderQuantityAndTotal,
    parsePositiveInt,
} from "../../../helpers/posCartLineMath";
// [POS-CATEGORY-FIRST 2026-06-23 /goal] Category-first browse view — the
// landing screen renders the category grid (the hub); picking a category
// drills into its products. Pure resolvers (unit-tested in
// tests/js/posBrowseView.spec.js) so the view decision stays separate from
// the catalog getters.
import {
    resolvePosBrowseMode,
    browseCategoryTiles,
    activeBrowseCategory,
} from "../../../helpers/posBrowseView";
import {
    normalizeExtraEntries,
    normalizeId,
    normalizeVariationEntries,
} from "../../../helpers/posNormalizeIds";
import ConnectionStatusBanner from "../../common/ConnectionStatusBanner.vue";
import { onEvents } from "../../../services/eventContract";
import { normalizeRealtimeOrderEvent, shouldNotifyPosRealtimeOrder } from "../../../store/modules/posOrder";
import debounce from "lodash/debounce";
import { createBarcodeDetector, createFKeyShortcuts } from "../../../helpers/posBarcode";
import { calculateDeliveryChargeFromDistance } from "../../../helpers/deliveryCharge";
import { serviceDayRange } from "../../../helpers/posServiceDay";
import PosControlDrawer from "./PosControlDrawer.vue";
import { attenteCuisine } from "../../../support/fileCuisine";
import { filesDeControle } from "../../../support/filesControle";
// [POS-V5-DESIGN-CONVERGENCE 2026-05-02] Primitives unifiées POS V5.
// Doc plan : plans/PLAN_POS_V5_DESIGN_CONVERGENCE_2026-05-02.md §4.
import PosV5Button from "./v5/PosV5Button.vue";
import PosV5Card from "./v5/PosV5Card.vue";
import PosV5Pill from "./v5/PosV5Pill.vue";
import PosV5StatChip from "./v5/PosV5StatChip.vue";
import PosV5TotalRow from "./v5/PosV5TotalRow.vue";
import PosV5QtyStepper from "./v5/PosV5QtyStepper.vue";
import PosV5SearchInput from "./v5/PosV5SearchInput.vue";
// [Sprint 1A 2026-05-16] Dialog session caisse (fond de caisse, mouvements, clôture).
import PosCashDrawerSessionDialog from "../cash/PosCashDrawerSessionDialog.vue";
// File locale de reprise : seules les commandes disposant d'un devis serveur
// signé et encore frais sont rejouables. Les anciennes entrées V1 restent
// visibles en quarantaine, sans suppression ni POST automatique.
import { usePosOfflineState } from "../../../composables/usePosOfflineState";
// [CAISSE-ZOOM 2026-06-25] Zoom auto ~67% de la page caisse (réplique le Ctrl+-
// navigateur que l'owner appliquait à la main) — appliqué au montage, retiré au
// démontage. Helper NON-frozen ; le wizard Vanilla frozen n'est pas modifié.
import { applyCaisseZoom, clearCaisseZoom, resolveCaisseZoom } from "../../../helpers/caisseZoom";
// [T-PANIER-COMPACT 2026-08-19 · GOAL owner] Rendu compact de la composition au
// panier (« Salade, Tomate, Oignon » → « STO »), et récupération de la boisson
// que `menu_extras` n'expose pas. Voir helpers/posCartCompactDisplay.js.
import { compactCompositionSegments, compactBundledExtras, compactBundledName } from "../../../helpers/posCartCompactDisplay";
import VoiceOrderAssistantPanel from "./VoiceOrderAssistantPanel.vue";
import { customerDisplay } from "../../../helpers/posCustomerDisplay";

// [Phase-6 / T10–T12] Recherche menu, lecteur code-barres + F-keys, debounce,
// `SkeletonGrid` sur chargement grille — perçu perfo (spinners discrets) ; pas de
// logique prix côté client (SSOT serveur). Voir plan 10 phases, Phase 6.
// [Phase-9 / T18] A11y opérateur : skip link → panier, `#pos-a11y-live`, rôle
// `region` panier — helpers `posA11y` (focus / announce). Pas d’`outline: none` arbitraire.

export default {
    name: "PosComponent",
    components: {
        PosChoixDelai,
        PosDeliveryBoard,
        PosLivraisonsPanel,
        CreateCustomerAddressComponent,
        CustomerAddressCreateComponent,
        ConnectionStatusBanner,
        LoadingComponent,
        ItemComponent,
        SkeletonGrid,
        ParkedOrdersComponent,
        PaymentComponent,
        // [Wave X X1] SSOT counter-collect sibling modal.
        PosCounterCollectModal,
        // [POS-V5-DESIGN-CONVERGENCE 2026-05-02] Primitives V5
        PosV5Button,
        PosV5Card,
        PosV5Pill,
        PosV5StatChip,
        PosV5TotalRow,
        PosV5QtyStepper,
        PosV5SearchInput,
        // [Sprint 1A] Cash drawer session dialog (admin/cash/).
        PosCashDrawerSessionDialog,
        // [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Main-page loyalty
        // redeem modal — co-existing with the canonical CTA on
        // PosOrderShowComponent (defense-in-depth, both paths reachable).
        PosLoyaltyRedeemModal,
        PosLoyaltyIdentifyModal,
        // [GOAL RUPTURE-CARNET 2026-07-15 / W2] Rupture produits (86).
        AvailabilityTogglePanel,
        VoiceOrderAssistantPanel,
        // [GOAL CAISSE CONTRÔLE 2026-09-02] Le tiroir de contrôle des commandes — quatre files
        // (à encaisser / en cuisine / prêtes / livrées) SANS quitter la caisse. Zéro requête
        // propre : il lit `serviceOrders`, que la caisse rafraîchit déjà.
        PosControlDrawer,
    },
    // Composition-API bridge for network state, quarantine and signed replay.
    setup() {
        const {
            isOnline,
            queueDepth,
            quarantineDepth,
            quarantinedEntries,
            isFlushing,
            refresh,
            tryFlush,
            bindAutoFlush,
        } = usePosOfflineState();
        return {
            isOnline,
            queueDepth,
            quarantineDepth,
            quarantinedEntries,
            isFlushing,
            refreshOfflineQueue: refresh,
            tryFlush,
            bindAutoFlush,
        };
    },
    data() {
        return {
            // [FINITION 2026-11-04] Lignes du ticket entièrement sous le bas visible du corps (pastille « ↓ N lignes »).
            lignesCacheesBas: 0,
            // [CAISSE COMPACTE 2026-11-24] Le ruban est-il monté dans la barre du haut ? Faux par défaut : il est
            // rendu dans la page tant qu'on n'a pas MESURÉ qu'il tient dans la barre (cf. evaluerRuban).
            rubanDansEntete: false,
            // L'emplacement de la barre du haut, une fois TROUVÉ dans le document (null tant qu'il ne l'est pas).
            cibleRuban: null,
            loading: {
                isActive: false,
            },
            // [OWNER8-W2 2026-07-06] Dernier catalogue boissons non-vide (cf. computed drinksCatalog).
            drinksCatalogCache: [],
            company: {},
            order: {},
            discount: null,
            // [POS-9.1.1] mandatory motif for any POS discount
            discountReason: '',
            // [T-PANIER-40PX 2026-08-19 · GOAL owner] Le bloc remise (sélecteur +
            // saisie + APPLIQUER + motif) occupait 90 px du pied de page EN
            // PERMANENCE, même sans remise en cours — mesuré en direct — au
            // détriment de la commande elle-même (réduite à 40 px). Il est
            // désormais replié par défaut et ne s'ouvre qu'à la demande. Il se
            // rouvre TOUJOURS automatiquement dès qu'une remise est saisie ou
            // appliquée (voir `discountPanelOpen`), pour qu'une remise active ne
            // puisse jamais devenir invisible.
            discountPanelManual: false,
            // [GOAL WIZARD-CAISSE 2026-08-28 · owner] Sélecteur de JOUR de la commande
            // programmée : replié par défaut. L'heure est le champ principal ; la
            // date ne s'ouvre que si le caissier la demande explicitement.
            // Purement présentationnel — l'état de la programmation reste
            // `checkoutProps.form.scheduled_at`, seul et unique.
            scheduledDatePickerOpen: false,
            // Kiosk cash orders notification
            kioskCashOrders: [],
            // [GOAL #3 2026-10-02] Nombre de commandes d'AVANT la journée de service jamais encaissées (serveur).
            previousPendingCount: 0,
            kioskCashLoading: false,
            showKioskCashPanel: false,
            // [UX-RESET-06 2026-07-22] Confirmation 2-taps du bouton « Annuler » (vider panier) :
            // 1er tap arme (bouton rouge « Confirmer ? » ~3s), 2e tap exécute. Anti-mis-tap en rush.
            confirmingReset: false,
            // [GOAL RUPTURE-CARNET 2026-07-15 / W2] Panel rupture produits (86).
            showAvailabilityPanel: false,
            // [WEB-CAISSE-SYNC 2026-07-13] Commandes WEB en attente (à traiter). Le paiement en
            // ligne étant OFF, les commandes du site arrivent PENDING/UNPAID et ne remontent PAS
            // dans la file borne « à encaisser ». Ce panneau les rend visibles sur l'écran caisse
            // en temps réel (Echo + polling), avec lien vers la page Commandes en ligne pour les
            // traiter (accept via le flux existant — aucun changement de paiement/cuisine ici).
            webOrders: [],
            // [VG-2026-10-21 M9-103] Commandes web NON renvoyées par le serveur (meta.total - meta.returned).
            webOrdersHidden: 0,
            webOrdersLoading: false,
            // [GOAL REMARQUES 2026-10-03 · R-017] Minutes de préparation choisies par commande web (défaut 15).
            webPrepChoice: {},
            lastWebRefresh: null,
            // [WEB-PAYEE-MUETTE 2026-08-10] Commandes du site DÉJÀ PAYÉES, parties seules en
            // cuisine. Liste séparée de `webOrders` à dessein : celles-ci ne s'acceptent pas.
            paidWebOrders: [],
            paidWebOrdersLoading: false,
            lastPaidWebRefresh: null,
            // [C1 2026-07-18 · accept web INLINE] Anti double-submit PAR commande du bouton
            // « Accepter » du panneau « Commandes web ». Map réactive {orderId: true} (idiome
            // immuable du fichier, cf. expandedKioskCashOrders) → le bouton se désactive le temps
            // de l'appel sans que le caissier quitte la caisse.
            webAccepting: {},
            // [C4-CAISSE-TELEPHONE 2026-07-07] Anti double-submit du bouton « Commande téléphone ».
            phoneOrderSubmitting: false,
            deliveryOrderSubmitting: false,
            // [E2E 2026-10-23 C2-001] Options du sélecteur client posées AVANT le choix du client de livraison.
            deliveryCustomerOptions: [],
            manualSupplement: {
                open: false,
                label: '',
                amount: '',
                editIndex: null,
                error: '',
            },
            // Copilot téléphone V1 : le call_id est seulement un contexte de saisie.
            // La commande reste créée exclusivement par phoneOrderSubmit.
            voiceOrderSelectedCallId: null,
            voiceOrderLinkState: { pending: false, error: null, attempts: 0 },
            _voiceOrderLinkTimer: null,
            // [HEAL B2-P6-F01 2026-05-26] Confirm-before-cancel dialog
            // state for kiosk-cash (counter-collect) orders. Mirrors the
            // PosOrdersTrackerComponent cancelDialog pattern so any
            // destructive cancel requires operator-typed reason (≥3
            // chars) before the backend POST fires.
            cancelKioskCashDialog: {
                open: false,
                order: null,
                reason: '',
                error: '',
                busy: false,
            },
            // [Wave X X1 P-OWNER 2026-05-21] Counter-collect SSOT modal trigger.
            //
            // When non-null, PosCounterCollectModal renders with this Order
            // as its `order` prop and runs through the SSOT-flavored mode
            // picker (CASH numpad + CARD/MOBILE/TICKET single-tap). Setting
            // to `null` closes the modal. Replaces Wave W's encaisserModal
            // state object (commit eb43fa180) — the new modal owns its own
            // submitting state.
            counterCollectOrder: null,
            // [PRINT-DECISION-COUNTER-COLLECT 2026-09-24] Commande encaissée en attente
            // d'une réponse "imprimer ou non" — voir onCounterCollectConfirmed.
            counterCollectPrintDecisionOrderId: null,
            // [Wave X X2 P-OWNER 2026-05-21] Ready-to-deliver orders for
            // the POS main-page notification shortcuts (above products grid).
            // Loaded from OSS list + filtered to PREPARED + scoped to KIOSK
            // and TAKEAWAY order_types (DELIVERY is excluded because those
            // belong to the driver flow per Wave O direction). Refreshed
            // by the same poll + Echo wiring as kioskCashOrders so the
            // panels appear/disappear in real-time without manual reload.
            readyOrders: [],
            readyOrdersLoading: false,
            // [Q10 P-OWNER 2026-05-21] Last-refresh timestamps for the X2
            // shortcut panels. Updated at the end of each successful
            // loadReadyOrders()/loadKioskCashOrders() call. Used by the
            // empty-state copy to give the cashier a visible health signal
            // (so a calm period vs a broken WebSocket are distinguishable).
            // _lastRefreshTick is bumped every 5 s by _shortcutsRefreshTicker
            // so the "Mis à jour il y a Xs" label re-renders without a poll.
            lastReadyRefresh: null,
            lastCashRefresh: null,
            _lastRefreshTick: 0,
            _shortcutsRefreshTicker: null,
            showParkedOrders: false,
            // [Sprint 1A 2026-05-16] Cash drawer session dialog state.
            // Auto-opened in mounted() after branch_id is resolved if no OPEN
            // session is found for the current user. Cashier can also manually
            // open via the "Caisse" button in the operator bar header.
            showCashSessionDialog: false,
            cashSessionInitialMode: 'auto', // 'auto' | 'open' | 'active' | 'close' | 'movements'
            _cashSessionAutoChecked: false,
            expandedKioskCashOrders: {},
            // [POS-V4-ORDERS-TRACKER 2026-05-02] Stats discrètes pour le bouton "Suivi
            // commandes" : `active` = ACCEPT+PREPARING+PREPARED (badge), `ready` =
            // PREPARED uniquement (déclencheur du halo vert). Pas de popup, pas de son
            // ici — l'écran tracker dédié et l'OSS client gèrent les notifications fortes.
            activeOrdersStats: { active: 0, ready: 0 },
            // [GOAL CAISSE CONTRÔLE 2026-09-02] Les commandes de la JOURNÉE DE SERVICE, tous
            // canaux confondus (`admin/pos-order`, composition compacte). Source unique des
            // quatre files du tiroir de contrôle ET du compteur cuisine du ticket.
            serviceOrders: [],
            // [GOAL G1 2026-09-03] Ce que le serveur dit de sa propre réponse : total réel de la
            // journée, nombre rendu, et si une borne a mordu. `null` tant qu'aucun chargement
            // n'a abouti. Sert au bandeau du tiroir — une troncature ne doit jamais être muette.
            serviceOrdersMeta: null,
            // Le tiroir : ouvert ou non, et sur quel onglet. Il ne mémorise pas le dernier
            // onglet d'une ouverture à l'autre — en coup de feu, un état persistant invisible
            // fait croire qu'on regarde la file argent alors qu'on regarde les livrées.
            controlDrawerOpen: false,
            controlDrawerTab: 'encaisser',
            // [T-D STOCK-IA 2026-08-16 · GOAL owner] Nombre d'articles en stock faible
            // (StockLevel.on_hand <= threshold_low), même endpoint que
            // StockLowAlertsWidget.vue côté dashboard admin — une seule définition.
            lowStockCount: 0,
            // [POS-V4-CASHIER-OPS 2026-05-02] Guard against double-tap on the
            // no-sale button while the hardware bridge resolves (real till can
            // take ~200-500ms to physically open).
            noSaleBusy: false,
            // [AFFICHEUR-CLIENT 2026-09-30] État du port série de l'afficheur SAGA (Web Serial).
            customerDisplayState: customerDisplay().getState(),
            // [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Main-page loyalty
            // CTA state. `currentLoyaltyOrder` is the latest order object
            // captured from the `order:confirmed` event (PaymentComponent →
            // PosComponent). It carries id + payment_status + status; the
            // computed `canShowLoyaltyMainCta` hides the CTA the moment the
            // order transitions terminal/PAID. Cleared on resetCart +
            // resetPaymentForm so the next cycle starts fresh.
            currentLoyaltyOrder: null,
            // [FIDÉLITÉ COMPTOIR 2026-08-10] Fenêtre d'identification du client au comptoir.
            loyaltyIdentifyOpen: false,
            loyaltyRedeemMainOpen: false,
            // [2026-05-18 F-4] POS first-page filter. False (default) = strip
            // shows only featured categories per `config('pos.featured_category_ids')`.
            // Toggled true via the "Toutes" pill (escape hatch). Persists for
            // the lifetime of the SPA instance only — resets on reload so the
            // cashier always lands on the curated set.
            showAllCategories: false,
            parkingInFlight: false,
            // [POS-V5 WAVE 3 2026-05-02] Flags pour animations cart-bump et
            // total-flash. Toggled via watcher sur totalItems()/subtotal et
            // remis à false après ~320-700ms (durée animation CSS).
            cartBumping: false,
            totalFlashing: false,
            successFlashing: false,
            _cartBumpTimer: null,
            _totalFlashTimer: null,
            _successFlashTimer: null,
            /** [T12] Item grid skeleton while first POS menu fetch is in flight */
            posItemsFetchPending: false,
            _itemListFetchDepth: 0,
            _kioskPollTimer: null,
            _posSyncBranchId: null,
            _eventSub: null,
            _walkInCustomerPromise: null,
            /** [T11] Debounce map itemId → timer id — max one toast / item / second */
            _availabilityToastTimers: null,
            // [iter15-mega-fix D-003 2026-05-10] Persistent availability indicator
            // for cashier — survives page reload (data-driven from itemsRaw) and
            // updates the aria-live region on every broadcast so screen readers
            // announce rupture changes without requiring item-in-cart match.
            availabilityAnnouncement: '',
            availabilityBannerDismissed: false,
            checkoutProps: {
                form: {
                    branch_id: null,
                    subtotal: 0,
                    token: "",
                    customer_id: null,
                    discount: 0,
                    delivery_charge: 0,
                    delivery_distance_km: null,
                    delivery_time: null,
                    total: 0,
                    order_type: orderTypeEnum.TAKEAWAY,
                    is_advance_order: isAdvanceOrderEnum.NO,
                    pos_payment_method: posPaymentMethodEnum.CASH,
                    pos_payment_note: '',
                    pos_customer_name: '',
                    // [C4-CAISSE-TELEPHONE 2026-07-07] Téléphone client + flag « commande téléphone »
                    // (paiement différé au comptoir). Envoyés tels quels au backend via saveForm.
                    pos_customer_phone: '',
                    phone_order: false,
                    // [W4-E5 SCHEDULED 2026-07-20] Commande programmée (optionnel) :
                    // datetime cible "Y-m-d H:i:s", null = ASAP. Flotte tel quel jusqu'au
                    // backend via le spread currentFormSnapshot de PaymentComponent (frozen,
                    // intouché) et via le payload phoneOrderSubmit. Saisi via le computed
                    // les computed scheduledTimeLocal / scheduledDateLocal (saisie
                    // heure-d'abord, cf. GOAL WIZARD-CAISSE 2026-08-28).
                    scheduled_at: null,
                    source: sourceEnum.POS,
                    address_id: null,
                    coupon_id: null,
                    items: [],
                    dining_table_id: null,
                    pos_received_amount: null,
                    loyalty_customer_code: null,
                    // [FIDÉLITÉ CAISSE 2026-08-19] Points que le client dépense sur CETTE vente.
                    // Envoyé au devis ET à la commande (les deux doivent porter les mêmes champs,
                    // sinon le sceau du devis rejette la vente).
                    loyalty_redeem_points: null,
                    // [POS-9.1.1] motif mandatory when discount > 0
                    discount_reason: null,
                }
            },
            selectedCustomerLoyalty: {
                points: null,
                code: null,
                loading: false,
            },
            props: {
                search: {
                    paginate: 0,
                    order_column: "id",
                    order_type: "asc",
                    name: "",
                    item_category_id: "",
                    status: statusEnum.ACTIVE,
                    surface: "pos",
                    branch_id: null
                },
            },
            categoryProps: {
                paginate: 0,
                order_column: 'sort',
                order_type: 'asc',
                status: statusEnum.ACTIVE,
                surface: "pos"
            },

            statusEnum: statusEnum,
            discountTypeEnum: discountTypeEnum,
            discountType: discountTypeEnum.PERCENTAGE,
            posPaymentMethodEnum: posPaymentMethodEnum,
            customerProps: {
                form: {
                    name: "",
                    email: "",
                    phone: "",
                    password: "123456",
                    password_confirmation: "123456",
                    country_code: "",
                    status: statusEnum.ACTIVE,
                },
                search: {
                    paginate: 0,
                    order_column: "id",
                    order_type: "asc",
                    status: statusEnum.ACTIVE
                },
            },
            errors: {},

            flag: "",
            address: {
                form: {
                    address: "",
                    apartment: "",
                    latitude: "",
                    longitude: "",
                    label: "",
                    user_id: "",
                },
                search: {
                    order_column: "id",
                    order_type: "desc",
                },
                status: false,
                switchLabel: "",
                isMap: false,
                vuex: false
            },
            selectedAddress: {},
            orderTypeEnums: {
                dineIn: orderTypeEnum.DINING_TABLE,
                takeAway: orderTypeEnum.TAKEAWAY,
                delivery: orderTypeEnum.DELIVERY,
            },
            location: {
                lat: null,
                lng: null
            },
            clearAddresses: false,
            deliveryGeocodeError: '',
            // [LIVRAISON 2026-10-20] Interrupteur livraison piloté depuis la caisse (null = pas encore lu :
            // on retombe sur le réglage chargé avec la page).
            deliveryLive: null,
            deliveryToggleArmed: false,
            deliveryToggleBusy: false,
            showDeliveryBoard: false,
            // [CAISSE GÈRE TOUT 2026-11-22] Commandes suivies par le panneau Livraisons (elles quittent « Prêt à livrer »)
            // et compteur qui lui demande une relecture immédiate après une action de la caisse.
            livraisonsSuivies: new Set(),
            livraisonsRefreshKey: 0,

            // [P4] Inline delivery form — no separate modal, no map
            deliveryInline: {
                name: '',
                phone: '',
                addressText: '',
                address: '',
                latitude: '',
                longitude: '',
                suggestions: [],
                confirmed: false,
                loading: false,
                activeIdx: -1,
                // [C3 2026-07-05] Repli sans Google Maps : l'opérateur saisit
                // la distance à la main, on confirme l'adresse en texte libre
                // et on calcule le tarif via la MÊME règle SSOT (base+km).
                manual: false,
                manualDistanceKm: '',
                // [LIVRAISON 2026-10-20] Client retrouvé par téléphone + devis serveur de l'adresse choisie.
                apartment: '',
                customerId: null,
                customerName: '',
                emailVerified: null,
                savedAddresses: [],
                quote: null,
            },
            _deliveryAcTimer: null,
            _deliveryAcService: null,
            _deliveryActiveIdx: -1,

        }
    },
    computed: {
        voiceAssistantMode: function () {
            return this.$route?.meta?.voiceAssistant === true;
        },
        voiceAssistantRouteName: function () {
            return String(this.$route?.name || '').includes('.v4')
                ? 'admin.pos.v4.voice-assistant'
                : 'admin.pos.voice-assistant';
        },
        voiceOrderUserId: function () {
            const candidates = [
                this.$store.getters.authInfo,
                this.$store.getters['auth/authInfo'],
                this.$store.state?.auth?.authInfo,
            ];
            for (const candidate of candidates) {
                const id = parseInt(candidate?.id, 10);
                if (Number.isFinite(id) && id > 0) return id;
            }
            return null;
        },
        setting: function () {
            return this.$store.getters['frontendSetting/lists'];
        },
        // [WEB-CAISSE-RBAC 2026-07-13] Le panneau « Commandes web à traiter » ne
        // doit s'afficher qu'aux rôles qui possèdent la permission `online-orders`
        // (Admin, Branch Manager). Le rôle POS Operator a `pos` mais PAS
        // `online-orders` : l'endpoint (can('pos')) lui renvoie bien les commandes,
        // mais le CTA « Traiter » / « Voir les X » redirige vers admin.order.show /
        // admin.order.list — routes gardées par `online-orders` → le router le
        // renvoie au dashboard = bouton mort + confusion. On masque donc le panneau
        // à ces rôles (aucun changement RBAC/seeder — décision owner). Le payload
        // permission liste TOUTES les permissions avec un flag `access` (cf.
        // AppLibrary::permissionWithAccess), donc l'entrée existe toujours ; on
        // exige access===true. Tant que les permissions ne sont pas chargées
        // (liste vide au cold-boot) → masqué (on ne montre jamais un bouton
        // potentiellement mort).
        canProcessWebOrders: function () {
            const raw = this.$store.getters.authPermission;
            const perms = Array.isArray(raw)
                ? raw
                : (raw && Array.isArray(raw.data) ? raw.data : []);
            const entry = perms.find((p) => p && p.url === 'online-orders');
            return !!(entry && entry.access === true);
        },
        // [GOAL RUPTURE-CARNET 2026-07-15 / W2 + W6 heal P1] Bouton « Rupture »
        // visible si le staff porte `availability_toggle` OU `items_edit` —
        // miroir du gate serveur AvailabilityController. Matcher sur p.name
        // (stable, toujours renvoyé par PermissionResource) : la colonne custom
        // `url` était NULL sur les lignes DB préexistantes → bouton invisible
        // pour le caissier (finding adversarial W6).
        // [P1 CAISSE 2026-08-08 · owner « la gestion est-elle fonctionnelle ? »] Le plafond de
        // remise n'était vérifié QU'AU SERVEUR, au moment d'encaisser : le caissier saisissait
        // 20 %, voyait le total baisser, ANNONÇAIT le prix au client, puis le paiement échouait
        // — avec un message en anglais brut. Le refus arrivait au pire moment possible, devant
        // le client. On reflète donc le gate serveur DÈS LA SAISIE (miroir de
        // OrderService::assertDiscountAllowed). Même lecture de permissions que
        // canToggleAvailability : sur `p.name`, la colonne `url` étant NULL sur les lignes
        // préexistantes.
        peutRemiseAuDela10: function () {
            const raw = this.$store.getters.authPermission;
            const perms = Array.isArray(raw)
                ? raw
                : (raw && Array.isArray(raw.data) ? raw.data : []);
            return perms.some((p) => p
                && (p.name === 'pos-discount-over-10-requires-manager' || p.name === 'pos-discount-unlimited')
                && p.access === true);
        },
        canToggleAvailability: function () {
            const raw = this.$store.getters.authPermission;
            const perms = Array.isArray(raw)
                ? raw
                : (raw && Array.isArray(raw.data) ? raw.data : []);
            return perms.some((p) => p
                && (p.name === 'availability_toggle' || p.name === 'items_edit')
                && p.access === true);
        },
        /*
         * [GOAL WIZARD-CAISSE 2026-08-28 · owner] Programmation heure-d'abord.
         *
         * `scheduled_at` reste l'unique état (« Y-m-d H:i:s » ou null) : heure et
         * date n'en sont que deux vues. Aucun état parallèle à resynchroniser,
         * donc `resetPaymentForm` continue de tout vider seul après encaissement.
         */
        // Borne min UX du sélecteur de jour (date locale). Simple garde anti-passé :
        // la borne AUTORITATIVE (now + lead cuisine + max 7 j) est validée côté
        // serveur (PosOrderRequest, message FR explicite).
        scheduledDateMinLocal: function () {
            return this._posLocalDateIso(new Date());
        },
        scheduledDateLocal: {
            get: function () {
                const v = this.checkoutProps.form.scheduled_at;
                return v ? String(v).slice(0, 10) : '';
            },
            set: function (val) {
                if (!val) return;
                const time = this.scheduledTimeLocal || '12:00';
                this.checkoutProps.form.scheduled_at = `${val} ${time}:00`;
            },
        },
        scheduledTimeLocal: {
            get: function () {
                const v = this.checkoutProps.form.scheduled_at;
                return v ? String(v).slice(11, 16) : '';
            },
            set: function (val) {
                if (!val) {
                    this.checkoutProps.form.scheduled_at = null;
                    return;
                }
                // Jour déjà posé → on le respecte. Sinon aujourd'hui, ou DEMAIN si
                // l'heure saisie est déjà passée : sans ce basculement, taper
                // « 00:30 » à 23 h produit une cible au passé que le serveur rejette
                // (PosOrderRequest) sans que le caissier comprenne pourquoi. Le jour
                // retenu est affiché juste à côté — rien n'est deviné en silence.
                const day = this.scheduledDateLocal || this._posResolveScheduledDay(val);
                this.checkoutProps.form.scheduled_at = `${day} ${val}:00`;
            },
        },
        /** Décalages proposés en un clic (minutes). */
        scheduledQuickOffsets: function () {
            return [15, 30, 60];
        },
        /** « aujourd'hui » / « demain » / « 01/09/2026 » — jamais une date muette. */
        scheduledDayLabel: function () {
            const iso = this.scheduledDateLocal;
            if (!iso) return '';
            if (iso === this._posLocalDateIso(new Date())) return "aujourd'hui";
            if (iso === this._posLocalDateIso(new Date(Date.now() + 86400000))) return 'demain';
            const [y, m, d] = iso.split('-');
            return `${d}/${m}/${y}`;
        },
        // [Q10 P-OWNER 2026-05-21] Localized "Mis à jour il y a Xs" labels
        // for the X2 shortcut panels' empty/idle state. Bound to
        // `_lastRefreshTick` so the value re-renders every 5 s without
        // depending on a fresh poll. < 5 s ⇒ "à l'instant"; < 60 s ⇒
        // seconds; otherwise minutes. Returns an empty string before the
        // first successful load so we don't show "il y a 0s" on a cold
        // mount (the loader status itself signals "in flight").
        readyLastRefreshLabel: function () {
            // Reactive dep — DO NOT remove.
            void this._lastRefreshTick;
            return this._formatLastRefresh(this.lastReadyRefresh);
        },
        cashLastRefreshLabel: function () {
            void this._lastRefreshTick;
            return this._formatLastRefresh(this.lastCashRefresh);
        },
        // [Sprint 1A 2026-05-16] Indicateur visuel — bouton "Caisse" en tone "ready"
        // si une session est OPEN pour le caissier courant.
        /* Ces deux-là ne calculent rien : le serveur a déjà tranché (`stale`), l'écran ne fait que
           l'afficher. Recalculer le seuil ici créerait une seconde vérité qui divergerait le jour
           où l'exploitant le change. */
        cashSessionStale: function () {
            try { return !!this.$store.getters['cashDrawer/isStale']; } catch (_e) { return false; }
        },
        cashSessionDays: function () {
            try { return Math.floor((this.$store.getters['cashDrawer/openSinceHours'] || 0) / 24); }
            catch (_e) { return 0; }
        },
        cashSessionActive: function () {
            try {
                return !!this.$store.getters['cashDrawer/isOpen'];
            } catch (_e) {
                return false;
            }
        },
        // [Wave O / O-1 2026-05-20] Branch context propagated to the cash
        // drawer dialog + load-current call. Mirrors the value that
        // `applyPosBranchScope` writes when DefaultAccessService resolves
        // the dropdown-selected filiale (admin) or the staff's own branch
        // (branch-bound users). Falls back to authBranchId so any code path
        // that bypasses applyPosBranchScope still works for staff. Admin
        // without a resolved branch yields null — backend will respond 422
        // which is the correct "select a filiale first" UX signal.
        cashSessionBranchId: function () {
            const candidates = [
                this.checkoutProps?.form?.branch_id,
                this.props?.search?.branch_id,
                this.authBranchId(),
            ];
            for (const candidate of candidates) {
                if (candidate === '' || candidate === null || typeof candidate === 'undefined') {
                    continue;
                }
                const value = parseInt(candidate, 10);
                if (Number.isFinite(value) && value > 0) {
                    return value;
                }
            }
            return null;
        },
        // [iter15-mega-fix D-003 2026-05-10] Reactive list of currently
        // unavailable catalog items used by the persistent rupture banner.
        // Reads from itemsRaw (the canonical POS catalog cache); survives
        // navigation because it's recomputed from /admin/items endpoint payload.
        unavailableCatalogItems: function () {
            const list = Array.isArray(this.itemsRaw) ? this.itemsRaw
                       : (Array.isArray(this.items) ? this.items : []);
            const out = [];
            for (let i = 0; i < list.length; i++) {
                const it = list[i];
                if (!it) continue;
                const flag = it.is_available;
                if (flag === false || flag === 0 || flag === '0') {
                    out.push({ id: it.id, name: it.name, reason: it.availability_reason || null });
                }
            }
            return out;
        },
        availabilityBannerVisible: function () {
            return !this.availabilityBannerDismissed && this.unavailableCatalogItems.length > 0;
        },
        availabilityBannerLabel: function () {
            const list = this.unavailableCatalogItems;
            if (!list.length) return '';
            const names = list.slice(0, 3).map(i => i.name).filter(Boolean).join(', ');
            const more = list.length > 3 ? ` (+${list.length - 3})` : '';
            const head = list.length === 1 ? 'Article indisponible' : `${list.length} articles indisponibles`;
            return names ? `${head} : ${names}${more}` : head;
        },
        // [POS-V4-CASHIER-OPS 2026-05-02] Discount-with-reason UX guards.
        // Backend rule: any positive POS discount requires a reason ≥3 chars
        // (assertPosManualDiscountAllowed). Mirrored client-side so:
        //  - the apply button is greyed out the instant either constraint is
        //    violated (no surprise alert after click);
        //  - the reason field shows a red border + inline hint as soon as the
        //    cashier types a discount value but skips the reason.
        // Empty discount stays applyable so the cashier can clear an existing
        // discount without re-typing a reason.
        discountAmountValue: function () {
            const raw = this.discount;
            if (raw === '' || raw == null) return 0;
            const n = parseFloat(raw);
            return Number.isFinite(n) ? n : 0;
        },
        discountReasonRequired: function () {
            return this.discountAmountValue > 0;
        },
        discountReasonInvalid: function () {
            if (!this.discountReasonRequired) return false;
            return String(this.discountReason || '').trim().length < 3;
        },
        isDiscountApplyable: function () {
            if (this.discountAmountValue <= 0) return true;
            return !this.discountReasonInvalid;
        },
        /**
         * [T-PANIER-40PX 2026-08-19 · GOAL owner] Le bloc remise n'est déplié que
         * sur demande explicite du caissier — OU dès qu'une remise existe, est en
         * cours de saisie, ou porte déjà un motif. Une remise active ne peut donc
         * jamais se retrouver masquée : le repli n'est qu'un gain de place, jamais
         * une dissimulation d'information monétaire.
         */
        /**
         * [PERF-CAISSE 2026-08-19 · GOAL owner] Quantité TOTALE d'articles au panier.
         *
         * Valeur scalaire observée par le watcher `cartTotalQuantity` : c'est elle qui
         * ranime les animations « panier qui rebondit » et « total qui flashe ». Elles
         * étaient mortes parce que l'ancien watcher était `deep` sur `carts` et que le
         * getter `posCart/lists` renvoie `state.lists` lui-même — Vue passait la MÊME
         * référence en ancienne et nouvelle valeur, donc les deux totaux étaient toujours
         * égaux. Sur un nombre, la comparaison redevient vraie.
         */
        /**
         * [GOAL CAISSE CONTRÔLE 2026-09-02] Les quatre files, lues d'une SEULE source partagée
         * avec le tiroir (`resources/js/support/filesControle.js`). Écrire ces prédicats ici en
         * plus du tiroir aurait recréé exactement le défaut d'origine : deux compteurs affichés
         * à 40 px l'un de l'autre, disant tous deux « les commandes en cours », en désaccord.
         */
        filesControle: function () {
            return filesDeControle(this.serviceOrders);
        },
        /**
         * [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] « Les commandes à encaisser de la borne séparément, les autres (téléphone)
         * à part. » Même file serveur ; rangement par `support/filesCaisse.js` (même règle « borne » que CounterCollectQueue).
         */
        /**
         * [CAISSE COMPACTE 2026-11-24] Empreinte des boutons FACULTATIFS du ruban. Quand elle change, le ruban a
         * changé de largeur : on retente de le monter dans la barre du haut (il a pu maigrir), le ResizeObserver
         * se chargeant du cas inverse.
         */
        signatureRuban: function () {
            return [
                this.kioskCashOrders.length > 0,
                this.lowStockCount > 0,
                !!this.canToggleAvailability,
                this.customerDisplayState && this.customerDisplayState.status !== 'unsupported',
                !!this.dineInEnabled,
                this.queueDepth > 0,
                this.quarantineDepth > 0,
            ].join('|');
        },
        groupesAEncaisser: function () {
            const { borne, autres } = partagerAEncaisser(this.kioskCashOrders);
            return [
                { id: 'borne', testid: 'pos-shortcuts-cash', icone: '🖥️', titre: 'Borne — à encaisser', court: 'Borne', liste: borne,
                  vide: 'Aucun client de la borne n\'attend pour payer.' },
                { id: 'telephone', testid: 'pos-shortcuts-phone', icone: '📞', titre: 'Téléphone & comptoir — à encaisser', court: 'Téléphone & comptoir', liste: autres,
                  vide: 'Aucune commande téléphone ou comptoir à encaisser.' },
            ];
        },
        /** « Prêt à livrer » sans nos livraisons : elles vivent dans le panneau Livraisons (départ, remise, encaissement). */
        readyOrdersComptoir: function () {
            const suivies = this.livraisonsSuivies;
            if (!suivies || suivies.size === 0) return this.readyOrders;
            return this.readyOrders.filter((o) => !suivies.has(parseInt(o.id, 10)));
        },
        /**
         * Les commandes à encaisser d'AVANT la journée de service en cours.
         *
         * Elles ne sont pas un détail : l'endpoint d'encaissement n'a aucun filtre de date et
         * trie du plus ancien d'abord, si bien que deux commandes mortes de 20 h 09 occupaient
         * les deux premières lignes du panneau pendant que la commande téléphone du jour était
         * reléguée derrière « Voir plus ». Le tiroir ne les mélange pas aux cartes du jour et ne
         * les cache pas non plus : il les ANNONCE en pied, datées, avec un lien vers la page
         * d'encaissement — qui reste la file de toute la période.
         *
         * Compté sur `kioskCashOrders`, que la caisse charge DÉJÀ : aucune requête de plus.
         */
        anciennesAEncaisser: function () {
            const jour = serviceDayRange();
            const debut = new Date(`${jour.from}T00:00:00`).getTime();
            if (!Number.isFinite(debut)) return 0;
            const dansLaListe = (Array.isArray(this.kioskCashOrders) ? this.kioskCashOrders : [])
                .filter((o) => {
                    const t = Date.parse(o?.created_at ?? '');
                    return Number.isFinite(t) && t < debut;
                }).length;
            // [GOAL #3 2026-10-02] Le compteur serveur fait foi : la liste ne contient plus les anciennes.
            return Math.max(dansLaListe, Number(this.previousPendingCount) || 0);
        },
        /** Profondeur de la file cuisine pour le ticket en cours — mesures, jamais prévision. */
        attenteCuisineTicket: function () {
            // Se raccroche au battement de 5 s pour que « depuis 14 min » avance tout seul.
            void this._lastRefreshTick;
            return attenteCuisine(this.serviceOrders, Date.now());
        },
        phraseAttenteCuisine: function () {
            const a = this.attenteCuisineTicket;
            return this.$t('pos.controle.cuisine_ticket', {
                n: a.total,
                m: a.plusAncienneMinutes,
                rang: a.prochainRang === 1 ? '1ᵉʳ' : `${a.prochainRang}ᵉ`,
            });
        },
        // [FINITION 2026-11-04] Empreinte scalaire « lignes:quantité totale » du ticket (observateur ticketEmpreinte).
        ticketEmpreinte: function () {
            const lignes = Array.isArray(this.carts) ? this.carts : [];
            return `${lignes.length}:${this.cartTotalQuantity}`;
        },
        cartTotalQuantity: function () {
            const lignes = Array.isArray(this.carts) ? this.carts : [];

            return lignes.reduce((somme, ligne) => somme + (parseInt(ligne.quantity, 10) || 0), 0);
        },
        /** Remises en un appui. Au-delà de 10 % seulement pour qui en a le droit (même garde que la saisie libre). */
        remisesRapides: function () {
            const P = discountTypeEnum.PERCENTAGE, F = discountTypeEnum.FIXED;
            const liste = [
                { cle: 'p5', type: P, valeur: 5, libelle: '5 %' },
                { cle: 'p10', type: P, valeur: 10, libelle: '10 %' },
            ];
            if (this.peutRemiseAuDela10) {
                liste.push({ cle: 'p15', type: P, valeur: 15, libelle: '15 %' }, { cle: 'p20', type: P, valeur: 20, libelle: '20 %' });
            }
            liste.push({ cle: 'f1', type: F, valeur: 1, libelle: '1 €' }, { cle: 'f2', type: F, valeur: 2, libelle: '2 €' }, { cle: 'f5', type: F, valeur: 5, libelle: '5 €' });
            return liste;
        },
        /** La remise rapide actuellement APPLIQUÉE (surbrillance), ou null. */
        remiseRapideActive: function () {
            if (!this.posDiscount) return null;
            const v = parseFloat(String(this.discount || '').replace(',', '.'));
            const r = this.remisesRapides.find((x) => x.type == this.discountType && x.valeur === v);
            return r ? r.cle : null;
        },
        motifsRemise: function () {
            return ['Geste commercial', 'Client fidèle', 'Personnel', 'Erreur de commande', 'Retard'];
        },
        discountPanelOpen: function () {
            if (this.discountPanelManual) return true;
            if (this.posDiscount) return true;
            if (this.discountAmountValue > 0) return true;
            return String(this.discountReason || '').trim().length > 0;
        },
        /**
         * [POS-9.1.6] POS dine-in feature flag.
         * Reads `pos_dine_in_enabled` from the frontend settings store;
         * defaults to FALSE so a regressed/empty backend stays safe.
         */
        dineInEnabled: function () {
            const s = this.setting || {};
            const raw = s.pos_dine_in_enabled ?? s['pos.dine_in_enabled'] ?? 0;
            // [V10 #1] Strict typeof guard: reject arrays/objects/functions before
            // coercion (String([1]) === '1' would otherwise activate the flag).
            const t = typeof raw;
            if (t !== 'boolean' && t !== 'number' && t !== 'string') return false;
            return String(raw) === '1' || raw === true;
        },
        /**
         * [ULTRA-AUDIT 2026-09-26 · A18] Le bouton "Livraison" du sélecteur de type de
         * commande n'avait JAMAIS eu de garde de flag (contrairement à "Sur place",
         * gardé par `dineInEnabled` juste au-dessus) — il restait sélectionnable même
         * réglage `order_setup_delivery` sur DISABLE (Réglages > Configuration des
         * commandes > Livraison). `order_setup_delivery` est exposé par SettingResource
         * en valeur brute de `App\Enums\Activity` (ENABLE=5 / DISABLE=10), pas le même
         * conventionnement booléen que `pos_dine_in_enabled` — comparaison numérique
         * explicite, jamais de coercion `String(...) === '1'` qui serait fausse ici.
         */
        deliveryEnabled: function () {
            // [LIVRAISON 2026-10-20] L'état lu auprès du serveur (suspendre / remettre depuis la caisse) prime
            // sur le réglage chargé avec la page, qui peut être périmé de plusieurs heures.
            if (typeof this.deliveryLive === 'boolean') {
                return this.deliveryLive;
            }
            const s = this.setting || {};
            const raw = s.order_setup_delivery;
            return Number(raw) === activityEnum.ENABLE;
        },
        deliveryQuoteText: function () {
            return livraison.describeQuote(this.deliveryInline.quote);
        },
        // [VG-2026-10-21 M4-002] « Tout de suite » peut partir des heures plus tard (tournées) : la caisse le dit
        // AVANT de valider, avec la date si ce n'est pas aujourd'hui (première tournée non pleine du devis serveur).
        deliveryDepartureText: function () {
            return livraison.describeDeparture(this.deliveryInline.quote);
        },
        /**
         * [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Main-page loyalty
         * CTA visibility resolver. Delegates to the pure helper so the gate
         * stays independently unit-testable (see tests/js/posLoyaltyMainPageCta.spec.js).
         *
         * Returns true ONLY when (a) V1 dine-in flag is off, (b) a current
         * order is tracked via the `order:confirmed` event chain, and (c)
         * the order has NOT yet reached a terminal state or PAID. Mirrors
         * the `canShowLoyaltyRedeem` computed on PosOrderShowComponent for
         * convergent semantics across both CTAs.
         */
        canShowLoyaltyMainCta: function () {
            return resolveCanShowLoyaltyMainCta({
                dineInEnabled: this.dineInEnabled,
                currentOrder: this.currentLoyaltyOrder,
                paidStatus: paymentStatusEnum.PAID,
                terminalStatuses: [
                    orderStatusEnum.DELIVERED,
                    orderStatusEnum.CANCELED,
                    orderStatusEnum.REJECTED,
                    orderStatusEnum.RETURNED,
                ],
            });
        },
        categories: function () {
            return this.$store.getters["posCategory/lists"];
        },
        // [2026-05-18 F-4] First-page filter: when `showAllCategories=false`
        // (default), render only categories the backend marked `featured===true`.
        // The 'all-items' sentinel (id=0) carries `featured=true` so it always
        // stays in front. Backend treats an empty allowlist as "no filter" and
        // marks every category featured — strip then renders identical to the
        // legacy unfiltered shape, preserving the safe default.
        displayedCategories: function () {
            const all = this.$store.getters["posCategory/lists"] || [];
            if (this.showAllCategories) return all;
            const featured = all.filter((c) => c && c.featured === true);
            // Defensive fallback — if every entry is unfeatured (misconfig),
            // fall back to showing all so the cashier is never stranded.
            return featured.length > 0 ? featured : all;
        },
        hasNonFeaturedCategories: function () {
            const all = this.$store.getters["posCategory/lists"] || [];
            return all.some((c) => c && c.featured === false);
        },
        items: function () {
            return this.$store.getters["item/lists"];
        },
        // [2026-05-18 F-4] First-page item grid filter — when the cashier
        // is on the "Toutes les ..." sentinel (no explicit category selected)
        // AND `showAllCategories=false`, show ONLY items belonging to
        // featured categories. Search input continues to query the full
        // catalogue (search.name flows through the backend, unaffected).
        // Picking a specific category pill (featured or hidden via Toutes
        // toggle) bypasses this filter — the cashier sees that category's
        // full item list.
        displayedItems: function () {
            const allItems = this.$store.getters["item/lists"] || [];
            const onLanding = (this.props.search.item_category_id === '' || Number(this.props.search.item_category_id) === 0)
                && !this.props.search.name;
            if (!onLanding || this.showAllCategories) return allItems;
            const allCats = this.$store.getters["posCategory/lists"] || [];
            const featuredIds = new Set(
                allCats
                    .filter((c) => c && c.featured === true && Number(c.id) > 0)
                    .map((c) => Number(c.id)),
            );
            if (featuredIds.size === 0) return allItems;
            return allItems.filter((it) => {
                const cid = Number(it && (it.item_category_id != null ? it.item_category_id : it.category_id));
                return featuredIds.has(cid);
            });
        },
        // [iter15-mega-fix Vue-warn-cluster round-7 2026-05-10]
        // Alias `itemsRaw` -> same store-backed catalog list. The D-003 rupture
        // banner + availability broadcast handlers reference `this.itemsRaw` as
        // the canonical POS catalog cache. Without this computed, Vue 3 emits
        // "Property 'itemsRaw' was accessed during render but is not defined on
        // instance" on every render of `unavailableCatalogItems`. Defining it as
        // a 1-liner computed (instead of duplicating data) keeps a single source
        // of truth and silences the warning cleanly.
        itemsRaw: function () {
            return this.$store.getters["item/lists"];
        },
        loadingItems: function () {
            return this.posItemsFetchPending && this.$store.getters["item/lists"].length === 0;
        },
        isLanding: function () {
            return this.props.search.item_category_id === '' && !this.props.search.name;
        },
        // [POS-CATEGORY-FIRST 2026-06-23 /goal] Which region renders in the POS
        // main column. 'categories' on the landing screen (the cashier sees the
        // category grid hub, never the full product dump); 'products' once a
        // real category is picked OR a search is active. Pure resolver →
        // tests/js/posBrowseView.spec.js.
        posBrowseMode: function () {
            return resolvePosBrowseMode({
                categoryId: this.props.search.item_category_id,
                searchName: this.props.search.name,
            });
        },
        showCategoryGrid: function () {
            return this.posBrowseMode === 'categories';
        },
        // Real categories (id>0) rendered as the landing grid tiles. Excludes
        // the id=0 "Toutes" sentinel; keeps non-featured categories (the grid
        // is the full hub, not the featured pill allowlist).
        categoryTiles: function () {
            return browseCategoryTiles(this.$store.getters["posCategory/lists"] || []);
        },
        // The drilled-in category (for the back-bar header), or null on landing.
        activeBrowseCategory: function () {
            return activeBrowseCategory(
                this.$store.getters["posCategory/lists"] || [],
                this.props.search.item_category_id,
            );
        },
        bestSellerItems: function () {
            // [V8 FIX] Use is_featured flag from API as the primary source for best sellers.
            // Falls back to hard-coded name list only when no featured items are configured,
            // so the admin can manage best sellers from the back-office without code changes.
            const allItems = this.$store.getters["item/lists"];
            const featured = allItems.filter(function (item) { return item.is_featured == 1 || item.is_featured === true; });
            if (featured.length > 0) return featured;
            const names = ['cayenne', 'terminator', 'double cheese', 'tacos l', 'tacos m'];
            return allItems.filter(function (item) {
                const n = (item.name || '').toLowerCase();
                return names.some(function (bs) { return n.includes(bs); });
            });
        },
        /**
         * [POS-WIZARD-DRINKS 2026-05-02] Catalogue boissons — symétrie POS↔borne.
         *
         * Source : `posCategory/lists` (déjà branch-scoped) + `item/lists` (déjà branch-scoped
         * par RouteServiceProvider via auth user). Détection catégorie identique à
         * `KioskStepMenuComponent.isDrinkCategory` (regex sur name+slug). Le wizard JS shim
         * reçoit ce catalogue via attribut DOM (`data-pos-drinks-catalog`) sur la modal racine
         * et l'utilise comme priorité 1 pour reconnaître les addons boisson, plus permettre
         * une cross-reference par item_id ou nom — au-delà de la regex keywords legacy.
         *
         * Invariants respectés :
         * - Backend pricing SSOT : aucun prix calculé ici, juste id/name/thumb pour affichage.
         * - branch_id : items et catégories déjà filtrés par le backend selon l'utilisateur.
         * - Pas de mutation, lecture-only.
         */
        drinksCatalog: function () {
            // [OWNER8-W2 2026-07-06] Persistance : `item/lists` est re-fetché PAR CATÉGORIE
            // (clic « Sandwichs » → 0 boisson dans le store) → le catalogue dérivé devenait
            // vide au moment exact où le wizard s'ouvre. On sert le dernier snapshot non-vide
            // (alimenté au landing, rafraîchi à chaque passage sur une catégorie boissons).
            const live = this.drinksCatalogLive;
            if (live.length > 0) return live;
            return this.drinksCatalogCache;
        },
        drinksCatalogLive: function () {
            const allCats = this.$store.getters["posCategory/lists"] || [];
            const drinkCatRegex = /\b(boisson|boissons|drink|drinks|soda|sodas|beverage|beverages)\b/i;
            const drinkCategoryIds = new Set(
                allCats
                    .filter(function (c) {
                        const haystack = String(c.name || '') + ' ' + String(c.slug || '');
                        return drinkCatRegex.test(haystack);
                    })
                    .map(function (c) { return String(c.id); })
            );
            if (drinkCategoryIds.size === 0) return [];
            const allItems = this.$store.getters["item/lists"] || [];
            const seen = new Set();
            const out = [];
            for (let i = 0; i < allItems.length; i++) {
                const it = allItems[i];
                if (!it) continue;
                if (it.is_available === false) continue;
                const status = Number(it.status);
                if (status === 0 || status === 2 || status === 10) continue;
                const catId = String(it.item_category_id != null ? it.item_category_id : (it.category_id != null ? it.category_id : ''));
                if (catId === '' || !drinkCategoryIds.has(catId)) continue;
                const idRaw = it.id != null ? it.id : (it.item_id != null ? it.item_id : null);
                if (idRaw == null) continue;
                const idKey = String(idRaw);
                if (seen.has(idKey)) continue;
                seen.add(idKey);
                out.push({
                    id: typeof idRaw === 'number' ? idRaw : (Number(idRaw) || idRaw),
                    name: String(it.name || it.item_name || ''),
                    thumb: it.thumb || it.image || '',
                    category_id: it.item_category_id != null ? it.item_category_id : (it.category_id != null ? it.category_id : null),
                    is_available: it.is_available !== false,
                });
            }
            return out;
        },
        customers: function () {
            // [WT-R1-F2 2026-05-20] Defensive guard: vue-select internally calls
            // .reduce/.some over options accessing `option.id`. If the Vuex store
            // briefly contains a falsy entry (loading race, deleted customer
            // payload), vendor.js throws `Cannot read properties of undefined
            // (reading 'id')`. Filter to non-null entries with a valid `id`.
            const list = this.$store.getters['user/lists'];
            if (!Array.isArray(list)) return [];
            // [E2E 2026-10-23 C2-001] + les clients de livraison mémorisés AVANT d'être choisis (selectDeliveryCustomer) : seule
            // une option présente un cycle AVANT la valeur évite le plantage de vue-next-select ; l'ajout ci-dessous, dans le
            // même cycle que la valeur, ne suffisait pas (prouvé : tests/js/posSelecteurClientLivraison.spec.js).
            const base = list.filter((u) => u && u.id != null);
            const extra = Array.isArray(this.deliveryCustomerOptions) ? this.deliveryCustomerOptions : [];
            const clients = base.concat(extra.filter((e) => !base.some((u) => u.id === e.id)));
            // [VG-2026-10-21 M4-104] La livraison pose customer_id sur le client retrouvé ou CRÉÉ par téléphone,
            // absent de la liste chargée au démarrage : vue-select cherchait l'option (undefined) puis plantait en
            // la comparant (« reading 'id' » à l'ouverture du paiement). Le client choisi est toujours une option.
            const choisi = this.checkoutProps?.form?.customer_id;
            if (clients.length === 0 || choisi == null || choisi === '' || clients.some((u) => u.id === choisi)) return clients;
            const nom = this.deliveryInline?.customerName || this.deliveryInline?.name || `Client n° ${choisi}`;
            return clients.concat([{ id: choisi, name: String(nom) }]);
        },
        carts: function () {
            return this.$store.getters['posCart/lists'];
        },
        subtotal: function () {
            return this.$store.getters['posCart/subtotal'];
        },
        posDiscount: function () {
            return this.$store.getters['posCart/discount'];
        },
        parkedOrdersCount: function () {
            return Number(this.$store.getters['posParked/count'] || 0);
        },
        // [POS-V5-DESIGN-CONVERGENCE 2026-05-02] Total numérique + display
        // formaté pour CTA "Encaisser X €" (Q3 plan §3.1.6).
        grandTotal: function () {
            const sub = Number(this.subtotal) || 0;
            const delivery = Number(this.checkoutProps?.form?.delivery_charge) || 0;
            const discount = Number(this.posDiscount) || 0;
            return Math.max(0, sub + delivery - discount);
        },
        grandTotalDisplay: function () {
            return this.currencyFormat(
                this.grandTotal,
                this.setting.site_digit_after_decimal_point,
                this.setting.site_default_currency_symbol,
                this.setting.site_currency_position
            );
        },
        subtotalDisplay: function () {
            return this.currencyFormat(
                this.subtotal,
                this.setting.site_digit_after_decimal_point,
                this.setting.site_default_currency_symbol,
                this.setting.site_currency_position
            );
        },
        posDiscountDisplay: function () {
            return this.currencyFormat(
                this.posDiscount,
                this.setting.site_digit_after_decimal_point,
                this.setting.site_default_currency_symbol,
                this.setting.site_currency_position
            );
        },
        deliveryChargeDisplay: function () {
            return this.currencyFormat(
                this.checkoutProps?.form?.delivery_charge || 0,
                this.setting.site_digit_after_decimal_point,
                this.setting.site_default_currency_symbol,
                this.setting.site_currency_position
            );
        },
        // [POS-V5-DESIGN-CONVERGENCE 2026-05-02] Wizard "active category" mirror.
        // Permet de surligner la catégorie courante dans la nouvelle category strip V5.
        currentCategoryId: function () {
            const raw = this.props?.search?.item_category_id;
            return raw === '' || raw === null || raw === undefined ? 0 : Number(raw);
        },
        direction: function () {
            return this.$store.getters['frontendLanguage/show'].display_mode === displayModeEnum.RTL ? 'rtl' : 'ltr';
        },
        diningtables: function () {
            return this.$store.getters["diningTable/lists"];
        },
        filteredCustomerAddresses: function () {
            if (this.clearAddresses) {
                return [];
            }
            return this.customerAddresses;
        },
        customerAddresses: function () {
            return this.$store.getters["user/addressLists"];
        },
    },
    beforeUnmount() {
        window.removeEventListener('resize', this._ticketSurRedimension);
        // [CAISSE COMPACTE 2026-11-24] Le ruban quitte la barre du haut avec la caisse : la langue et le lien
        // « caisse » de la barre reviennent sur les autres pages.
        window.removeEventListener('resize', this._rubanSurRedimension);
        clearTimeout(this._rubanEssai);
        if (this._rubanObservateur) this._rubanObservateur.disconnect();
        if (document.body) document.body.removeAttribute('data-caisse-ruban');
        if (this._ticketObservateur) this._ticketObservateur.disconnect();
        clearTimeout(this._ticketRecompte);
        // [CAISSE-ZOOM 2026-06-25] Retire le zoom caisse pour ne pas rétrécir les
        // autres pages admin (dashboard, rapports, etc.) après navigation.
        clearCaisseZoom(document);
        clearInterval(this._deliveryLiveTimer);
        clearTimeout(this._deliveryPhoneTimer);
        // [CUSTOMER-DISPLAY 2026-06-28] Stoppe le timer de refresh afficheur client.
        if (this._cdTimer) {
            clearTimeout(this._cdTimer);
        }
        // [AFFICHEUR-CLIENT 2026-09-30] Le port reste ouvert (instance unique) ; seul
        // l'abonnement de ce composant est retiré.
        if (this._cdUnsubscribe) {
            this._cdUnsubscribe();
            this._cdUnsubscribe = null;
        }
        // [UX-RESET-06 2026-07-22] Stoppe le timer de confirmation « Annuler ».
        if (this._resetConfirmTimer) {
            clearTimeout(this._resetConfirmTimer);
            this._resetConfirmTimer = null;
        }
        if (this._voiceOrderLinkTimer) {
            clearTimeout(this._voiceOrderLinkTimer);
            this._voiceOrderLinkTimer = null;
        }
        // [T-B ALERTE-WEB 2026-08-16] Annule les bips web programmés en attente.
        if (this._webOrderAlertTimers) {
            this._webOrderAlertTimers.forEach((t) => clearTimeout(t));
            this._webOrderAlertTimers = [];
        }
        // [WT-R1-F2 2026-05-20] Mark instance as destroyed BEFORE any cleanup so
        // late-firing async callbacks (echo/wsService reconnect handlers,
        // in-flight axios resolves, debounced flushers) can early-out instead of
        // mutating reactive state on a half-torn-down component. Without this
        // guard, the Vue 3 patcher hits `shouldUpdateComponent` on a null
        // child vnode and throws `Cannot read properties of null (reading
        // 'emitsOptions')` repeatedly while the route transitions away from
        // /admin/pos.
        this._destroyed = true;
        if (this._debouncedListRefresh && this._debouncedListRefresh.cancel) {
            this._debouncedListRefresh.cancel();
        }
        // [W5-PERF D3 2026-07-06] Annule le refresh de panneaux coalescé en vol
        // (un trailing call post-unmount muterait l'état d'un composant démonté).
        if (this._schedulePanelsRefresh && this._schedulePanelsRefresh.cancel) {
            this._schedulePanelsRefresh.cancel();
        }
        if (this._stopBarcode) {
            this._stopBarcode();
        }
        if (this._stopFKeys) {
            this._stopFKeys();
        }
        // [V14 C-α / FINDING C-2 P2] Clear pending availability toast debounce timers
        // to avoid late-firing toasts on an unmounted component.
        if (this._availabilityToastTimers && typeof this._availabilityToastTimers === 'object') {
            try {
                Object.keys(this._availabilityToastTimers).forEach((k) => {
                    const t = this._availabilityToastTimers[k];
                    if (t) { clearTimeout(t); }
                    delete this._availabilityToastTimers[k];
                });
            } catch (_e) { /* defensive */ }
        }
        // [N-HEAL-04 M-POS-4 G-003 P2 2026-05-24] Self-recursive setTimeout
        // (was setInterval) — clear with clearTimeout to cancel the next
        // queued tick before it can re-arm the timer chain.
        if (this._kioskPollTimer) clearTimeout(this._kioskPollTimer);
        // [Q10 P-OWNER 2026-05-21] Stop the 5 s ticker that re-renders the
        // X2 shortcut panels' "Mis à jour il y a Xs" labels.
        if (this._shortcutsRefreshTicker) {
            clearInterval(this._shortcutsRefreshTicker);
            this._shortcutsRefreshTicker = null;
        }
        // [POS-V5 WAVE 3] Cleanup animations timers
        if (this._cartBumpTimer) { clearTimeout(this._cartBumpTimer); this._cartBumpTimer = null; }
        if (this._totalFlashTimer) { clearTimeout(this._totalFlashTimer); this._totalFlashTimer = null; }
        if (this._successFlashTimer) { clearTimeout(this._successFlashTimer); this._successFlashTimer = null; }
        // [POS-OFFLINE-WIRE 2026-05-17] Stop periodic flush attempt. Window
        // online/offline listeners are owned by the composable and disposed
        // via onScopeDispose() — nothing to clean up here for them.
        if (this._posOfflineFlushTimer) { clearInterval(this._posOfflineFlushTimer); this._posOfflineFlushTimer = null; }
        PosSyncService.stop();
        this._posSyncBranchId = null;
        this._unsubscribeEcho();
        this._unbindWsService();
        // [N-HEAL-03 M-POS-4 G-001+G-002 P3] Clear delivery-autocomplete debounce
        // timer and close the AudioContext used for new-order beep. Both leak over
        // long (5h+) cashier shifts otherwise (Google Maps debounce + Web Audio).
        if (this._deliveryAcTimer) {
            clearTimeout(this._deliveryAcTimer);
            this._deliveryAcTimer = null;
        }
        if (this._audioCtx && typeof this._audioCtx.close === 'function') {
            this._audioCtx.close().catch(() => {});
            this._audioCtx = null;
        }
        // [OWNER 2026-08-19] Annule les sonneries encore programmées : sans ça, une minuterie
        // survit au composant et tente de jouer sur un <audio> démonté.
        if (this._sequenceurSonnerie) {
            this._sequenceurSonnerie.annuler();
            this._sequenceurSonnerie = null;
        }
        try { this._rappelCommandes?.arreter?.(); } catch (e) { /* defensive */ }
        this._rappelCommandes = null;
        if (this._webOrderAlertTimers) {
            this._webOrderAlertTimers.forEach((t) => clearTimeout(t));
            this._webOrderAlertTimers = [];
        }
    },
    mounted() {
        // [FINITION 2026-11-04] La hauteur du ticket change avec la fenêtre : recompter les lignes cachées.
        // Le corps rétrécit aussi sans que la fenêtre bouge (panneau remise déplié, en-tête qui grandit) :
        // un ResizeObserver sur le corps lui-même, la fenêtre restant le secours.
        this._ticketSurRedimension = () => this.mesurerLignesCachees();
        window.addEventListener('resize', this._ticketSurRedimension, { passive: true });
        // [CAISSE COMPACTE 2026-11-24] Le ruban monte dans la barre du haut s'il y tient. La fenêtre qui change
        // de taille relance l'essai ; un ResizeObserver sur le ruban le fait redescendre s'il grandit (bouton
        // « À encaisser » ou « Stock faible » qui apparaît, permissions chargées après le montage).
        this._rubanSurRedimension = () => {
            clearTimeout(this._rubanEssai);
            this._rubanEssai = setTimeout(() => {
                this.evaluerRuban();
                // La bande des catégories change de largeur avec la fenêtre : la catégorie ouverte reste en vue.
                this.montrerCategorieActive();
            }, 120);
        };
        window.addEventListener('resize', this._rubanSurRedimension, { passive: true });
        this.$nextTick(() => {
            this.evaluerRuban();
            if (typeof ResizeObserver === 'function' && this.$refs.ruban) {
                this._rubanObservateur = new ResizeObserver(() => this.verifierRubanEntete());
                this._rubanObservateur.observe(this.$refs.ruban);
            }
        });
        this.$nextTick(() => {
            this.mesurerLignesCachees();
            if (typeof ResizeObserver === 'function' && this.$refs.ticketCorps) {
                this._ticketObservateur = new ResizeObserver(() => this.mesurerLignesCachees());
                this._ticketObservateur.observe(this.$refs.ticketCorps);
            }
        });
        // [CAISSE-ZOOM 2026-06-27] Affiche la caisse en ~90% (0.9) automatiquement
        // (catégories + produits + panier lisibles sur un écran 16"). Le 0.67 testé
        // initialement était trop petit. Surchargeable via localStorage.caisse_zoom.
        applyCaisseZoom(document, resolveCaisseZoom(window.localStorage));
        // [LIVRAISON 2026-10-20] Relit l'état de la livraison auprès du serveur (une autre caisse a pu la
        // suspendre) au démarrage puis chaque minute.
        this.refreshDeliveryLive();
        this._deliveryLiveTimer = setInterval(() => this.refreshDeliveryLive(), 60000);
        // [CUSTOMER-DISPLAY 2026-06-28] Écran client en veille au démarrage (accueil).
        // [AFFICHEUR-CLIENT 2026-09-30] Reprend d'abord, sans geste, le port série déjà
        // autorisé dans ce Chrome, puis affiche le total courant (ou l'accueil).
        this._cdUnsubscribe = customerDisplay().onChange((s) => {
            this.customerDisplayState = s;
        });
        customerDisplay().autoConnect().finally(() => {
            this.pushCustomerDisplay(this.grandTotal);
        });
        if (this.voiceAssistantMode) {
            this.scheduleVoiceOrderLinkRetry(1800);
        }
        this._debouncedListRefresh = debounce(() => {
            this.itemList(1, { overlay: false });
        }, 150);
        // [W5-PERF D3 2026-07-06] Coalesce des 3 refreshs de panneaux commandes
        // (file borne à encaisser + badge tracker + « Prêt à livrer »). Avant :
        // CHAQUE événement Echo (OrderCreated / OrderStatusChanged /
        // OrderPaidAtCounter) déclenchait immédiatement 3 GET complets → en rush
        // (rafale de N événements), N×3 requêtes dont N-1 rafraîchissements
        // identiques. Désormais une rafale entière ne déclenche qu'UN refresh
        // groupé 400 ms après le dernier événement (trailing debounce lodash) —
        // dans la fourchette 300-500 ms validée par verdicts.md D3. Le polling
        // de secours (_startKioskPolling) reste inchangé.
        this._schedulePanelsRefresh = debounce(() => {
            if (this._destroyed) return;
            this.loadKioskCashOrders();
            this.loadActiveOrdersStats();
            this.loadReadyOrders();
            // [WEB-CAISSE-SYNC 2026-07-13] Rafraîchit aussi la file des commandes web à traiter
            // sur chaque rafale d'événements Echo (OrderCreated d'une commande site inclus).
            this.loadWebOrders();
            // [WEB-PAYEE-MUETTE 2026-08-10] Et les web DÉJÀ PAYÉES parties en cuisine.
            this.loadPaidWebOrders();
        }, 400);
        // Signed-replay transport only. Legacy V1 entries are filtered into
        // quarantine before any mount/timer/online POST.
        this.bindAutoFlush(axios.post);
        this._posOfflineFlushTimer = setInterval(() => {
            try { this.tryFlush(axios.post); } catch (_e) { /* defensive */ }
        }, 30000);
        // Initial flush attempt at mount (covers reload-while-offline-queue-pending).
        try { this.refreshOfflineQueue && this.refreshOfflineQueue(); } catch (_e) { /* defensive */ }
        this._stopBarcode = createBarcodeDetector((code) => this.onBarcodeScanned(code));
        // [V14 C-α / FINDING C-5 P2] Disable F-key shortcuts when the parked
        // orders drawer is open (prevents background category switching while
        // the operator interacts with the drawer).
        this._stopFKeys = createFKeyShortcuts(
            (idx) => this.onFKeyShortcut(idx),
            { shouldIntercept: () => !this.showParkedOrders }
        );
        this.closeSidebar();
        this.$refs.takeAway.click();
        this.itemCategories();
        const bootstrapBranchId = this.authBranchId();
        if (bootstrapBranchId) {
            this.applyPosBranchScope(bootstrapBranchId);
            this.itemList();
        } else {
            // [CV1-POS-AVAILABILITY-LIVE-001] Aucun branch_id côté auth (admin global
            // sans DefaultAccess) → ne JAMAIS fetcher un catalogue POS sans branch
            // scope. La projection availability per-branch (item_branch_availability)
            // ne peut s'appliquer qu'avec branch_id côté requête (cf ItemService::
            // applyBranchAvailabilityOverlay early-return $branchId<1). Sinon le store
            // se remplit avec is_available global (col items.is_available toujours
            // true), créant le bug R3-F2 : tile cliquable pour item OOS, rejet 422 au
            // submit. Le defaultAccess/show ci-dessous secourra si branch dispo.
            this.loading.isActive = false;
        }
        this.loadKioskCashOrders();
        this.loadActiveOrdersStats();
        // [Wave X X2 P-OWNER 2026-05-21] Initial fetch for the "Prêt à livrer"
        // shortcut panel above the products grid.
        this.loadReadyOrders();
        // [WEB-CAISSE-SYNC 2026-07-13] Initial fetch de la file commandes web à traiter.
        this.loadWebOrders();
        // [WEB-PAYEE-MUETTE 2026-08-10] Idem pour les web payées déjà en cuisine.
        this.loadPaidWebOrders();
        this._subscribeEcho();
        this._startKioskPolling();
        // [Q10 P-OWNER 2026-05-21] 5 s ticker bumps `_lastRefreshTick` so
        // the X2 shortcut panels' "Mis à jour il y a Xs" labels re-render
        // even when no poll completes (idle / WebSocket-only refresh). The
        // ticker is a single setInterval, cleared on unmount.
        if (!this._shortcutsRefreshTicker) {
            this._shortcutsRefreshTicker = setInterval(() => {
                if (this._destroyed) return;
                this._lastRefreshTick += 1;
            }, 5000);
        }
        this._bindWsService();
        this._startPosSyncFallback();
        try {
            this.loading.isActive = true;
            this.$store.dispatch("defaultAccess/show").then((res) => {
                const previousBranchId = this.props.search.branch_id;
                const branchId = this.resolveDefaultAccessBranchId(res);
                if (branchId) {
                    this.applyPosBranchScope(branchId);
                    this.loadBranchLocation(branchId);
                    this._startPosSyncFallback();
                    // [Sprint 1A 2026-05-16] Auto-check cash drawer session AFTER
                    // branch scope is resolved (controller derives branch_id from
                    // auth user — branch must be in scope before /current fires).
                    this.autoLoadCashSession();
                    if (previousBranchId !== branchId) {
                        this.itemList();
                    } else {
                        this.loading.isActive = false;
                    }
                } else {
                    this.loading.isActive = false;
                }

            }).catch((err) => {
                const previousBranchId = this.props.search.branch_id;
                const fallbackBranchId = this.authBranchId();
                if (fallbackBranchId) {
                    this.applyPosBranchScope(fallbackBranchId);
                    this._startPosSyncFallback();
                    // [Sprint 1A 2026-05-16] Auto-check même en fallback path.
                    this.autoLoadCashSession();
                    if (previousBranchId !== fallbackBranchId) {
                        this.itemList();
                    }
                } else {
                    this.loading.isActive = false;
                }
            });

            this.loading.isActive = true;
            this.$store.dispatch('user/lists', {
                order_column: 'id',
                order_type: 'asc',
                status: statusEnum.ACTIVE,
                role_id: 2,
            }).then((res) => {
                if (res.data.data && res.data.data.length > 0) {
                    // [W4 FIX] Find walking customer by email first, then by name keyword.
                    // Do NOT fall back to res.data.data[0] — that would assign a real customer's
                    // account to an anonymous POS order, leaking order history.
                    const walkingCustomer = this.findWalkInCustomer(res.data.data);
                    if (walkingCustomer) {
                        this.assignWalkInCustomer(walkingCustomer);
                    } else {
                        this.ensureWalkInCustomer();
                    }
                }
                if (!this.checkoutProps.form.customer_id) this.ensureWalkInCustomer();
                this.loading.isActive = false;
            }).catch((err) => {
                this.loading.isActive = false;
            });

            this.loading.isActive = true;
            this.$store
                .dispatch("diningTable/lists", {
                    order_column: 'id',
                    order_type: 'desc',
                    status: statusEnum.ACTIVE,
                })
                .then((res) => {
                    this.loading.isActive = false;
                })
                .catch((err) => {
                    this.loading.isActive = false;
                });

            this.$store
                .dispatch("company/lists")
                .then((companyRes) => {
                    // [BUG-A1 FIX] Populate company data from response
                    this.company.name = companyRes.data.data.company_name;
                    this.company.email = companyRes.data.data.company_email;
                    this.company.phone = companyRes.data.data.company_phone;
                    this.company.address = companyRes.data.data.company_address;
                    this.company.country_code = companyRes.data.data.company_country_code;

                    this.$store
                        .dispatch(
                            "countryCode/show",
                            companyRes.data.data.company_country_code
                        )
                        .then((res) => {
                            if (this.customerProps.form.country_code === "") {
                                this.customerProps.form.country_code =
                                    res.data.data.calling_code;
                                this.country_code = res.data.data.calling_code;
                            }
                            this.flag = res.data.data.flag_emoji;
                        })
                        .catch();
                })
                .catch();

        } catch (err) {
            this.loading.isActive = false;
        }

        // Vérifier si un panier a été restauré depuis localStorage
        const restoredFromStorage = this.$store.getters['posCart/restoredFromStorage'];
        if (restoredFromStorage && this.$store.getters['posCart/lists'].length > 0) {
            // Afficher une notification — utiliser le système d'alerte existant
            // alertService est un import de module, pas une propriété d'instance
            alertService.info(
                this.$t('message.cart_restored') || 'Panier restauré de la session précédente. Vérifiez les articles.'
            );
            this.$store.dispatch('posCart/acknowledgeRestore');
        }

    },
    methods: {
        /**
         * [FINITION 2026-11-04] Compte les lignes du ticket qui commencent sous le bas visible du corps.
         * Mesure en offsetTop/offsetHeight/scrollTop/clientHeight — toutes dans le repère de l'élément,
         * donc justes sous le zoom caisse 0.9 (des getBoundingClientRect mêlés à scrollTop ne le seraient pas).
         */
        /**
         * [CAISSE COMPACTE 2026-11-24 · propriétaire « agrandir au maximum l'espace »]
         * Tente de monter le ruban dans la barre du haut. Deux temps, tous deux avant le prochain affichage (aucun
         * clignotement) : on le monte, puis on MESURE ; s'il déborde de son emplacement, il redescend dans la page.
         * Appelé au montage, au redimensionnement de la fenêtre et quand la liste des boutons change.
         */
        evaluerRuban() {
            if (this._destroyed) return;
            const emplacement = document.getElementById(EMPLACEMENT_RUBAN);
            if (!emplacement || !ecranAccepteRubanEntete(window)) {
                this.poserRuban(false);
                return;
            }
            this.cibleRuban = emplacement;
            this.poserRuban(true);
            this.$nextTick(() => this.verifierRubanEntete());
        },
        /** Ruban dans la barre : s'il ne tient plus (bouton apparu, police chargée, fenêtre rétrécie), il redescend. */
        verifierRubanEntete() {
            if (this._destroyed || !this.rubanDansEntete) return;
            if (rubanDeborde(this.cibleRuban)) {
                this.poserRuban(false);
            }
        },
        /** Pose l'état ET le repère sur <body> (il masque la langue et le lien « caisse » de la barre). */
        poserRuban(dansEntete) {
            this.rubanDansEntete = !!dansEntete;
            if (!document.body) return;
            if (dansEntete) {
                document.body.setAttribute('data-caisse-ruban', 'entete');
            } else {
                document.body.removeAttribute('data-caisse-ruban');
            }
        },
        /**
         * [CAISSE COMPACTE 2026-11-24] Ramène la pastille de la catégorie ouverte au milieu de la bande. On règle le
         * défilement HORIZONTAL de la bande elle-même — jamais `scrollIntoView`, qui ferait aussi défiler la page.
         */
        montrerCategorieActive() {
            const bande = this.$refs.categoryScrollStrip;
            if (!bande || typeof bande.querySelector !== 'function') return;
            const active = bande.querySelector('.pos-v5-category.is-active');
            if (!active) return;
            const cible = active.offsetLeft - (bande.clientWidth - active.offsetWidth) / 2;
            bande.scrollLeft = Math.max(0, Math.round(cible));
        },
        mesurerLignesCachees() {
            const corps = this.$refs.ticketCorps;
            if (!corps) { this.lignesCacheesBas = 0; return; }
            const basVisible = corps.scrollTop + corps.clientHeight;
            const base = (el) => (el.offsetParent === corps ? 0 : corps.offsetTop);
            let n = 0;
            corps.querySelectorAll('.pos-v5-cart-item').forEach((ligne) => {
                // « Cachée » = moins d'un tiers de la ligne à l'écran : une ligne coupée à mi-hauteur se voit déjà.
                if (ligne.offsetTop - base(ligne) + ligne.offsetHeight / 3 > basVisible) n += 1;
            });
            this.lignesCacheesBas = n;
        },
        /**
         * [FINITION 2026-11-04] Fait défiler le ticket (et lui seul — jamais la page) jusqu'à la ligne
         * `index` si elle n'est pas entièrement visible. Mesuré avant : à 1366×768 et 1024×768, le 3ᵉ article
         * ajouté arrivait 70 px sous le bas visible, sans défilement : le caissier ne pouvait relire ni sa
         * viande ni sa sauce sans aller chercher la ligne à la main.
         */
        montrerLigneTicket(index) {
            const corps = this.$refs.ticketCorps;
            const ligne = corps ? corps.querySelectorAll('.pos-v5-cart-item')[index] : null;
            if (!corps || !ligne) return;
            const haut = ligne.offsetTop - (ligne.offsetParent === corps ? 0 : corps.offsetTop);
            const bas = haut + ligne.offsetHeight;
            let cible = null;
            if (bas > corps.scrollTop + corps.clientHeight) cible = Math.min(haut, bas - corps.clientHeight + 4);
            else if (haut < corps.scrollTop) cible = Math.max(0, haut - 4);
            if (cible === null) return;
            let doux = true;
            try { doux = !window.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { /* défaut : doux */ }
            if (typeof corps.scrollTo === 'function') corps.scrollTo({ top: cible, behavior: doux ? 'smooth' : 'auto' });
            else corps.scrollTop = cible;
        },
        onVoiceOrderCallSelected(call) {
            this.voiceOrderSelectedCallId = call?.order_id ? null : (call?.call_id || null);
        },
        applyVoiceOrderCaller(caller) {
            if (!caller || !caller.call_id) return;
            this.voiceOrderSelectedCallId = caller.order_id ? null : caller.call_id;
            this.checkoutProps.form.pos_customer_name = String(caller.caller_name || '').trim();
            this.checkoutProps.form.pos_customer_phone = String(caller.caller_number || '').trim();
        },
        async reviewVoiceOrderItem(line) {
            const itemId = parseInt(line?.item_id, 10);
            const branchId = parseInt(this.cashSessionBranchId, 10);
            if (!Number.isFinite(itemId) || itemId <= 0 || !Number.isFinite(branchId) || branchId <= 0) {
                return alertService.error('Produit ou filiale introuvable.');
            }
            try {
                const response = await this.$store.dispatch('item/details', {
                    id: itemId,
                    surface: 'pos',
                    branch_id: branchId,
                });
                const item = response?.data?.data;
                if (!item || item.is_available === false || item.is_available === 0) {
                    return alertService.error('Ce produit n’est plus disponible.');
                }
                this.$refs.posItemComponent?.variationModalShow(item);
            } catch (error) {
                alertService.error(error?.response?.data?.message || 'Impossible d’ouvrir ce produit.');
            }
        },
        voiceOrderPendingLinkKey(branchId = this.cashSessionBranchId, userId = this.voiceOrderUserId) {
            const branch = parseInt(branchId, 10);
            const user = parseInt(userId, 10);
            if (!Number.isFinite(branch) || branch <= 0 || !Number.isFinite(user) || user <= 0) return null;
            return `voice_order_pending_link:v1:b${branch}:u${user}`;
        },
        persistPendingVoiceOrderLink(callId, orderId) {
            const branchId = parseInt(this.cashSessionBranchId, 10);
            const userId = parseInt(this.voiceOrderUserId, 10);
            const key = this.voiceOrderPendingLinkKey(branchId, userId);
            if (!key || !callId || !orderId) return;
            const now = Date.now();
            const record = {
                call_id: String(callId),
                order_id: parseInt(orderId, 10),
                branch_id: branchId,
                user_id: userId,
                created_at: now,
                expires_at: now + (24 * 60 * 60 * 1000),
                attempts: 0,
            };
            localStorage.setItem(key, JSON.stringify(record));
            this.voiceOrderLinkState = { pending: true, error: null, attempts: 0 };
        },
        loadPendingVoiceOrderLink() {
            const branchId = parseInt(this.cashSessionBranchId, 10);
            const userId = parseInt(this.voiceOrderUserId, 10);
            const key = this.voiceOrderPendingLinkKey(branchId, userId);
            if (!key) return null;
            try {
                const record = JSON.parse(localStorage.getItem(key) || 'null');
                if (!record) return null;
                const validScope = Number(record.branch_id) === branchId && Number(record.user_id) === userId;
                const validShape = record.call_id && Number(record.order_id) > 0 && Number(record.expires_at) > Date.now();
                if (!validScope || !validShape) {
                    localStorage.removeItem(key);
                    this.voiceOrderLinkState = { pending: false, error: null, attempts: 0 };
                    return null;
                }
                return record;
            } catch (_) {
                localStorage.removeItem(key);
                return null;
            }
        },
        scheduleVoiceOrderLinkRetry(delay = 2500) {
            if (!this.voiceAssistantMode || this._destroyed) return;
            if (this._voiceOrderLinkTimer) clearTimeout(this._voiceOrderLinkTimer);
            this._voiceOrderLinkTimer = setTimeout(() => this.retryPendingVoiceOrderLink(), delay);
        },
        async retryPendingVoiceOrderLink() {
            const record = this.loadPendingVoiceOrderLink();
            if (!record) {
                this.voiceOrderLinkState = { pending: false, error: null, attempts: 0 };
                return;
            }
            const key = this.voiceOrderPendingLinkKey(record.branch_id, record.user_id);
            const attempts = Math.max(0, Number(record.attempts) || 0);
            this.voiceOrderLinkState = { pending: true, error: null, attempts };
            try {
                await axios.post(`/admin/voice-order/calls/${encodeURIComponent(record.call_id)}/link-order`, {
                    order_id: record.order_id,
                });
                localStorage.removeItem(key);
                if (this.voiceOrderSelectedCallId === record.call_id) {
                    this.voiceOrderSelectedCallId = null;
                }
                this.voiceOrderLinkState = { pending: false, error: null, attempts: attempts + 1 };
            } catch (error) {
                const nextAttempts = attempts + 1;
                record.attempts = nextAttempts;
                localStorage.setItem(key, JSON.stringify(record));
                this.voiceOrderLinkState = {
                    pending: true,
                    error: error?.response?.data?.message || 'Lien temporairement indisponible',
                    attempts: nextAttempts,
                };
                if (![403, 409, 422].includes(error?.response?.status)) {
                    this.scheduleVoiceOrderLinkRetry(Math.min(60000, 1500 * (2 ** Math.min(nextAttempts, 5))));
                }
            }
        },
        /**
         * [P1-4 AUDIT CAISSIER 2026-08-01] Composition d'une ligne « À encaisser au comptoir ».
         *
         * Le détail affichait « Algérienne: undefined » et « Extras:, , » sur 3375/3413
         * order_items : le caissier encaissait sans pouvoir vérifier ce qu'il vendait. Racine =
         * DEUX formes coexistent selon la source, et le rendu n'en connaissait qu'une :
         *   - lignes DB  `item_variations` : { variation_name: "Sauce…", name: "Algérienne" }
         *   - snapshot NF525 `composition_snapshot.lines` : { attribute_name: "Sauce…",
         *     variation_name: "Algérienne" }
         * On lit donc l'ÉTIQUETTE et la VALEUR par ordre de préférence, et on n'affiche jamais
         * un fragment vide (mieux vaut une valeur seule qu'un « undefined » à côté du prix).
         */
        composedVariations(item) {
            const rows = Array.isArray(item?.item_variations) ? item.item_variations : [];

            return rows
                .map((v) => {
                    const value = v?.name || v?.variation_name || '';
                    const label = v?.name ? (v?.variation_name || v?.attribute_name) : v?.attribute_name;

                    return label && value ? `${label}: ${value}` : (value || '');
                })
                .filter(Boolean)
                .join(', ');
        },

        /** Idem pour les suppléments (l'ancien rendu produisait « Extras:, , »). */
        composedExtras(item) {
            const rows = Array.isArray(item?.item_extras) ? item.item_extras : [];

            return rows
                .map((e) => e?.name || e?.extra_name || e?.item_extra_name || '')
                .filter(Boolean)
                .join(', ');
        },

        /**
         * [CUSTOMER-DISPLAY 2026-06-28] Push the running total to the SAGA pole
         * display (only the total). Debounced + best-effort: a missing display or
         * a network hiccup must NEVER affect the cashier. Empty cart -> welcome.
         */
        pushCustomerDisplay(total) {
            if (this._cdTimer) {
                clearTimeout(this._cdTimer);
            }
            this._cdTimer = setTimeout(() => {
                const t = Number(total) || 0;
                // [AFFICHEUR-CLIENT 2026-09-30] Le serveur (cloud Linux) n'atteint pas l'USB
                // du PC caisse : c'est ce Chrome qui écrit sur le port série de la SAGA.
                // Le POST serveur ne reste qu'en secours (installation Windows mono-poste),
                // et seulement si le port n'est pas déjà tenu ici — sinon conflit « port occupé ».
                const display = customerDisplay();
                display.setWelcome(this.setting?.company_name || '', 'Soyez le bienvenu !');
                if (display.isConnected()) {
                    display.showTotal(t);
                    return;
                }
                const payload = t > 0 ? { mode: 'total', total: t } : { mode: 'welcome' };
                axios.post('admin/pos/customer-display', payload).catch(() => {});
            }, 350);
        },
        /**
         * [AFFICHEUR-CLIENT 2026-09-30] Clic « Afficheur » : appaire le port série de la SAGA.
         * Chrome n'autorise le choix d'un port que sur un geste ; ensuite il s'en souvient et
         * la caisse se reconnecte seule à chaque ouverture (autoConnect au montage).
         */
        async connectCustomerDisplay() {
            const display = customerDisplay();
            display.setWelcome(this.setting?.company_name || '', 'Soyez le bienvenu !');
            const ok = await display.connect();
            if (ok) {
                display.showTotal(this.grandTotal);
            }
        },
        // [Sprint 1A 2026-05-16] Cash drawer session — handlers UI ──────────────
        /**
         * Charge la session OPEN du caissier courant et auto-ouvre le dialog
         * en mode "open" si aucune session n'existe. Appelé après que
         * `applyPosBranchScope` ait résolu le branch_id, garantissant que
         * la requête `/cash-drawer/sessions/current` est authentifiée avec
         * le contexte branche correct.
         */
        autoLoadCashSession() {
            if (this._cashSessionAutoChecked) return;
            this._cashSessionAutoChecked = true;
            try {
                // [Wave O / O-1 2026-05-20] Forward branch context — admin
                // needs an explicit branch_id query for /current to find the
                // open session of the selected filiale.
                this.$store.dispatch('cashDrawer/loadCurrentSession', {
                    branchId: this.cashSessionBranchId,
                }).then((session) => {
                    if (!session) {
                        // No session open → prompt cashier immediately.
                        this.cashSessionInitialMode = 'open';
                        this.showCashSessionDialog = true;
                    }
                }).catch(() => {
                    // Fail-soft: don't block POS bootstrap on a network blip.
                    // Cashier can still open via the header button.
                });
            } catch (_e) {
                /* defensive */
            }
        },
        openCashSessionDialog() {
            this.cashSessionInitialMode = 'auto';
            this.showCashSessionDialog = true;
        },
        closeCashSessionDialog() {
            this.showCashSessionDialog = false;
        },
        onCashSessionOpened(session) {
            // Session OPEN successfully — leave dialog open in "active" view
            // so cashier sees the live stats. They can close manually.
            // (Vuex store already updated by the action.)
        },
        onCashSessionClosed(_result) {
            // Reconciled — refresh store state to reflect "no session" state.
            this._cashSessionAutoChecked = false;
            // Optionally re-load (not auto-open) so badge updates without
            // forcing the cashier into a new "open" flow immediately.
            // [Wave O / O-1 2026-05-20] Forward branch context for admin.
            try {
                this.$store.dispatch('cashDrawer/loadCurrentSession', {
                    branchId: this.cashSessionBranchId,
                }).catch(() => {});
            } catch (_e) { /* defensive */ }
        },
        // ────────────────────────────────────────────────────────────────────
        // [POS-V5 WAVE 3 2026-05-02] Animations triggers ─────────────────────
        triggerCartBump() {
            if (this._cartBumpTimer) clearTimeout(this._cartBumpTimer);
            this.cartBumping = true;
            this._cartBumpTimer = setTimeout(() => {
                this.cartBumping = false;
                this._cartBumpTimer = null;
            }, 360);
        },
        triggerTotalFlash() {
            if (this._totalFlashTimer) clearTimeout(this._totalFlashTimer);
            this.totalFlashing = true;
            this._totalFlashTimer = setTimeout(() => {
                this.totalFlashing = false;
                this._totalFlashTimer = null;
            }, 360);
        },
        triggerSuccessFlash(orderPayload) {
            if (this._successFlashTimer) clearTimeout(this._successFlashTimer);
            this.successFlashing = true;
            this._successFlashTimer = setTimeout(() => {
                this.successFlashing = false;
                this._successFlashTimer = null;
            }, 720);

            // [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Capture the
            // just-confirmed order so the main-page loyalty CTA gates
            // correctly. PaymentComponent emits `order:confirmed` with
            // `this.order` payload (PaymentComponent.vue:994); we extract
            // id + payment_status + status. For CASH-via-wizard flows the
            // order arrives PAID and `canShowLoyaltyMainCta` will hide the
            // CTA — that's intentional (CASH path remains a backend follow-
            // up, see STATUS.md known-limitation). For CARD / TPE / PARK
            // flows that create the order non-PAID, the CTA lights up so
            // the cashier can apply loyalty without navigating away.
            this.currentLoyaltyOrder = extractLoyaltyOrderInfo(orderPayload);
        },
        /**
         * [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Open the
         * main-page loyalty redeem modal from the operator-bar CTA. The
         * computed `canShowLoyaltyMainCta` already gates the button, so
         * this method only flips the open flag.
         */
        openLoyaltyMainModal() {
            if (!this.canShowLoyaltyMainCta) return;
            this.loyaltyRedeemMainOpen = true;
        },
        closeLoyaltyMainModal() {
            this.loyaltyRedeemMainOpen = false;
        },
        /**
         * [FIDÉLITÉ COMPTOIR 2026-08-10] Ouvre l'identification du client.
         *
         * Aucune condition : retrouver un client, l'inscrire ou le rattacher n'exige pas de
         * commande en cours. C'est justement ce qui manquait — l'ancienne entrée n'ouvrait que la
         * remise et restait donc grisée la plupart du temps.
         */
        openLoyaltyIdentifyModal() {
            this.loyaltyIdentifyOpen = true;
        },
        /**
         * Le client vient d'être rattaché à la vente en cours. On rafraîchit la pastille de solde
         * affichée sur l'écran de caisse : sans ça, le caissier voit encore l'ancien chiffre et
         * croit que le rattachement n'a rien fait.
         */
        onLoyaltyAttached(payload) {
            const client = payload && payload.customer ? payload.customer : null;
            if (!client) return;
            this.selectedCustomerLoyalty = {
                ...this.selectedCustomerLoyalty,
                code: client.loyalty_code,
                points: client.balance,
                loading: false,
            };
            /*
             * ON N'ÉCRIT VOLONTAIREMENT PAS `checkoutProps.form.loyalty_customer_code` ICI.
             *
             * Ce chemin-là rattache une commande DÉJÀ VALIDÉE (crédit rétroactif serveur). Le
             * panier, lui, a déjà été vidé par la confirmation : poser le code sur le formulaire
             * ferait hériter la vente SUIVANTE du client précédent — un « jumeau » silencieux qui
             * créditerait un inconnu. Le rattachement du panier a sa propre porte ci-dessous.
             */
        },
        /**
         * [FIDÉLITÉ PANIER 2026-08-19] Le client est identifié PENDANT la saisie de la vente.
         *
         * Rien n'est écrit en base ici : on renseigne le champ que la commande porte déjà
         * (`PosOrderRequest:215` l'accepte, `OrderService:1204` le persiste,
         * `AwardLoyaltyPointsOnDelivery` crédite). PaymentComponent (zone gelée §7) transmet le
         * formulaire tel quel via son spread `currentFormSnapshot` — aucune retouche nécessaire
         * du fichier gelé.
         */
        onLoyaltyAttachedToCart(payload) {
            const client = payload && payload.customer ? payload.customer : null;
            if (!client || !client.loyalty_code) return;
            this.checkoutProps.form.loyalty_customer_code = client.loyalty_code;
            this.selectedCustomerLoyalty = {
                code: client.loyalty_code,
                points: client.balance ?? null,
                loading: false,
            };
        },
        /**
         * Passe le relais à la fenêtre de REMISE existante, qui porte déjà toutes ses gardes.
         * Deux chemins de débit auraient été deux occasions de diverger sur le plancher, le
         * multiple du taux et le plafond de la commande.
         */
        onLoyaltyUsePoints(payload) {
            this.loyaltyIdentifyOpen = false;

            /*
             * [FIDÉLITÉ CAISSE 2026-08-19] LE CAS NORMAL DU COMPTOIR : la vente n'est pas encore
             * validée. On note le rachat sur le formulaire — le devis scellé le prendra en compte,
             * donc le montant affiché ET encaissé sera déjà net de la réduction.
             *
             * C'est le seul ordre possible. L'autre chemin (fenêtre de remise sur une commande
             * existante) travaille APRÈS création, et `PosRedemptionService` refuse tout ce qui
             * est déjà payé : au comptoir, où la vente naît payée, il ne pouvait jamais aboutir.
             */
            if (!this.currentLoyaltyOrder && this.carts.length > 0 && payload) {
                const points = Number(payload.usable_points) || 0;
                if (!payload.loyalty_code || points <= 0) return;

                this.checkoutProps.form.loyalty_customer_code = payload.loyalty_code;
                this.checkoutProps.form.loyalty_redeem_points = points;
                this.selectedCustomerLoyalty = {
                    ...this.selectedCustomerLoyalty,
                    code: payload.loyalty_code,
                    // Le solde vient du serveur avec la réponse d'identification : sans lui la
                    // pastille affichait « 0 pts fidélité » pour un client qui en a 2000.
                    points: payload.balance ?? this.selectedCustomerLoyalty.points,
                    redeemPoints: points,
                    loading: false,
                };
                alertService.success(`Réduction fidélité appliquée : ${points} points seront déduits de cette vente.`);
                return;
            }

            // Commande déjà validée → on passe le relais à la fenêtre de remise, qui porte ses
            // propres gardes. Deux chemins de débit auraient été deux occasions de diverger.
            if (this.canShowLoyaltyMainCta) {
                this.loyaltyRedeemMainOpen = true;
            }
        },
        /**
         * [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Modal `applied`
         * handler. Updates the cached order's payment_status/status from
         * the server payload so the CTA gate re-evaluates next tick. The
         * canonical CTA on PosOrderShowComponent triggers a posOrder/show
         * refresh; here we only need to refresh local computed state since
         * the operator-bar CTA is the only UI surface on this page.
         */
        onLoyaltyMainApplied(payload) {
            this.loyaltyRedeemMainOpen = false;
            if (!payload || typeof payload !== 'object') return;
            const refreshed = payload.order;
            if (refreshed && refreshed.id != null) {
                this.currentLoyaltyOrder = extractLoyaltyOrderInfo(refreshed);
            }
        },
        // ────────────────────────────────────────────────────────────────────

        authBranchId() {
            const authInfo = this.$store.getters['auth/authInfo'] || {};
            const candidates = [
                this.$store.getters['auth/authBranchId'],
                authInfo.branch_id,
                this.$store.getters.authBranchId,
                this.$store.state?.auth?.authBranchId,
                this.$store.state?.auth?.authInfo?.branch_id,
            ];

            for (const candidate of candidates) {
                if (candidate === '' || candidate === null || typeof candidate === 'undefined') {
                    continue;
                }

                const value = parseInt(candidate, 10);
                if (Number.isFinite(value)) {
                    return value;
                }
            }

            return 0;
        },

        resolveDefaultAccessBranchId(response) {
            const raw = response?.data?.data?.branch_id;
            if (raw !== '' && raw !== null && typeof raw !== 'undefined') {
                const value = parseInt(raw, 10);
                if (Number.isFinite(value) && value > 0) {
                    return value;
                }
            }

            return this.authBranchId();
        },

        applyPosBranchScope(branchId) {
            const value = parseInt(branchId, 10);
            if (!Number.isFinite(value) || value <= 0) {
                return null;
            }

            this.checkoutProps.form.branch_id = value;
            this.props.search.branch_id = value;

            try {
                // [W5-PERF B1 2026-07-06] BUGFIX restore panier : le module
                // `auth` n'est PAS namespacé → `getters['auth/authInfo']`
                // renvoyait TOUJOURS undefined → setScope recevait
                // `userId: null` → la clé scopée pos_cart_v3 n'était JAMAIS
                // écrite ni relue (la persistence POS-9.1.9 était morte, le
                // panier ne survivait que via le path vuex-persistedstate
                // retiré par W5). Résolution en cascade — même pattern
                // défensif que authBranchId() ci-dessus.
                const authInfoCandidates = [
                    this.$store.getters['auth/authInfo'],
                    this.$store.getters.authInfo,
                    this.$store.state?.auth?.authInfo,
                ];
                let userId = null;
                for (const candidate of authInfoCandidates) {
                    const id = parseInt(candidate && candidate.id, 10);
                    if (Number.isFinite(id) && id > 0) {
                        userId = id;
                        break;
                    }
                }
                this.$store.dispatch('posCart/setScope', {
                    branchId: value,
                    userId,
                });
            } catch (e) { /* defensive: never block POS bootstrap */ }

            return value;
        },

        loadBranchLocation(branchId) {
            const value = parseInt(branchId, 10);
            if (!Number.isFinite(value) || value <= 0) {
                return;
            }

            this.$store.dispatch("frontendBranch/show", value).then(res => {
                this.location = {
                    lat: res.data.data.latitude,
                    lng: res.data.data.longitude
                };
            }).catch(() => {});
        },

        findWalkInCustomer(customers) {
            const list = Array.isArray(customers) ? customers : [];
            return list.find((user) => String(user.email || '').toLowerCase() === 'walkingcustomer@example.com')
                || list.find((user) => {
                    const haystack = `${user.name || ''} ${user.name_email || ''}`.toLowerCase();
                    return haystack.includes('walking')
                        || haystack.includes('walk-in')
                        || haystack.includes('comptoir')
                        || haystack.includes('client passage');
                })
                || null;
        },

        assignWalkInCustomer(customer) {
            if (!customer || !customer.id) return false;
            // [LIVRAISON 2026-10-20 · relecture adverse P1] On retient QUI est le client de passage : en livraison
            // ce compte partagé ne doit jamais recevoir l'adresse ni la commande d'un vrai client.
            this._walkInCustomerId = customer.id;
            this.checkoutProps.form.customer_id = customer.id;
            this.address.form.user_id = customer.id;
            this.gettingUserAddress(customer.id);
            return true;
        },

        /**
         * Re-fetch customers if the store list is still empty (race: operator taps Pay
         * before mounted()'s user/lists resolves). Avoids orderSubmit stalling on walk-in.
         */
        async ensureCustomersHydratedForCheckout() {
            const have = Array.isArray(this.customers) ? this.customers.length : 0;
            if (have > 0) return true;
            try {
                await this.$store.dispatch('user/lists', {
                    order_column: 'id',
                    order_type: 'asc',
                    status: statusEnum.ACTIVE,
                    role_id: 2,
                });
                return true;
            } catch (e) {
                return false;
            }
        },

        async ensureWalkInCustomer() {
            if (this.checkoutProps.form.customer_id) return true;
            // [W5-PERF bonus 2026-07-06] Single-flight : au mount, user/lists
            // resolve → ensureWalkInCustomer() (ligne walkingCustomer absent)
            // PUIS le garde-fou `!customer_id` re-appelait ensureWalkInCustomer()
            // pendant que le 1er GET était encore en vol → 2× GET
            // /admin/pos/walk-in-customer mesurés à chaque mount (349-589 ms
            // chacun). On partage la promesse en vol ; chaque appelant garde
            // exactement la même sémantique de retour.
            if (this._ensureWalkInInflight) return this._ensureWalkInInflight;
            this._ensureWalkInInflight = this._ensureWalkInCustomerInner().finally(() => {
                this._ensureWalkInInflight = null;
            });
            return this._ensureWalkInInflight;
        },

        async _ensureWalkInCustomerInner() {
            const existing = this.findWalkInCustomer(this.customers);
            if (this.assignWalkInCustomer(existing)) return true;

            try {
                const res = await axios.get('/admin/pos/walk-in-customer');
                const row = res.data?.data;
                if (row && row.id && this.assignWalkInCustomer(row)) {
                    return true;
                }
            } catch (e) {
                /* fall through — operator may lack route access in exotic configs */
            }

            if (this._walkInCustomerPromise) {
                return this._walkInCustomerPromise;
            }

            const countryCode = this.customerProps.form.country_code || this.country_code || '+33';
            this._walkInCustomerPromise = axios.post('/admin/users', {
                name: 'Client Comptoir',
                email: 'walkingcustomer@example.com',
                phone: null,
                password: '123456',
                password_confirmation: '123456',
                status: statusEnum.ACTIVE,
                country_code: countryCode,
            }).then((res) => {
                const customer = res.data?.data || null;
                this.assignWalkInCustomer(customer);
                return true;
            }).catch(() => {
                return this.$store.dispatch('user/lists', {
                    paginate: 0,
                    order_column: 'id',
                    order_type: 'asc',
                    status: statusEnum.ACTIVE,
                    role_id: 2,
                    name: 'Client Comptoir',
                    vuex: true,
                }).then((res) => {
                    const fallback = this.findWalkInCustomer(res.data?.data || []);
                    return this.assignWalkInCustomer(fallback);
                }).catch(() => false);
            }).finally(() => {
                this._walkInCustomerPromise = null;
            });

            return this._walkInCustomerPromise;
        },

        // ── WebSocket state awareness ────────────────────────────────────
        _startPosSyncFallback() {
            const branchId = parseInt(
                this.props.search.branch_id || this.checkoutProps.form.branch_id || this.authBranchId(),
                10,
            );
            if (!Number.isFinite(branchId) || branchId <= 0) {
                return;
            }
            if (this._posSyncBranchId === branchId) {
                return;
            }
            this._posSyncBranchId = branchId;
            PosSyncService.start({
                branchId,
                store: this.$store,
                axios: window.axios || axios,
                webSocketService: window._wsService,
            });
        },
        _bindWsService() {
            const ws = window._wsService;
            if (!ws) return;
            this._onWsConnected = () => {
                // [WT-R1-F2 2026-05-20] Guard against late ws-reconnect firing
                // after PosComponent unmounted (navigation to tracker/KDS).
                if (this._destroyed) return;
                this.loadKioskCashOrders();
                this._restartKioskPolling();
                // [V1.5C R2] Refresh catalogue after reconnect — Echo may have skipped pushes during outage.
                try { this.itemList(1, { overlay: false }); } catch (e) { /* defensive */ }
            };
            this._onWsDisconnected = () => {
                if (this._destroyed) return;
                this._restartKioskPolling();
            };
            ws.on('connected', this._onWsConnected);
            ws.on('disconnected', this._onWsDisconnected);
        },
        _unbindWsService() {
            const ws = window._wsService;
            if (!ws) return;
            if (this._onWsConnected) ws.off('connected', this._onWsConnected);
            if (this._onWsDisconnected) ws.off('disconnected', this._onWsDisconnected);
        },
        _kioskPollingInterval() {
            // [POSPERF-04 2026-07-22] Cadence du poll caisse (kiosk-cash / « Prêt »
            // / commandes web). Contrat corrigé :
            //   • Realtime DOWN (socket ws coupé) → 5 s : le poll est le SEUL
            //     chemin de découverte des nouvelles commandes.
            //   • Realtime UP → 60 s : on fait confiance au push Echo. Une file
            //     « Prêt » VIDE est l'état calme NORMAL du service et NE doit PAS
            //     forcer 5 s.
            //
            // Pourquoi ce revirement de [GOAL-HEAL-SYNC-001 2026-05-23] : l'ancienne
            // heuristique `isEmpty || isStale → 5000` martelait admin/oss-order
            // ~48 req/min MÊME WebSocket sain (POSPERF-04). Deux causes : (1) la
            // file « Prêt » est vide la plupart du service → isEmpty forçait 5 s en
            // permanence ; (2) le seuil isStale 30 s < cadence 60 s + `lastReadyRefresh`
            // ré-estampé à chaque poll ⇒ à chaque tick 60 s la valeur était « périmée »
            // → re-downshift 5 s (oscillation ~32 s jamais résolue). Le secours
            // « Echo tombe » reste couvert par l'event ws 'disconnected'
            // (_restartKioskPolling → 5 s) + le PosSyncService de repli ; le cas
            // résiduel « channel-auth KO alors que la socket reste up » est borné à
            // 60 s (backlog heartbeat sync-engine IMP-2), jamais une famine.
            return window._wsService?.isConnected() ? 60000 : 5000;
        },
        _startKioskPolling() {
            // [N-HEAL-04 M-POS-4 G-003 P2 2026-05-24] Self-recursive setTimeout
            // re-evaluates _kioskPollingInterval() every tick. If Echo silently
            // dies mid-shift (channel-auth fail with persistent ws socket up),
            // cadence downshifts to 5s per call instead of staying stuck at 60s
            // for the life of a setInterval. H-SYNC-001's pure-function fix
            // alone only locked the decision tree; the running-clock integration
            // needed this refactor to actually observe the downshift mid-shift.
            const tick = () => {
                // [WT-R1-F2 2026-05-20] No-op when teardown already started —
                // prevents the trailing tick (queued before clearTimeout) from
                // mutating reactive state on an unmounting component.
                if (this._destroyed) return;
                this.loadKioskCashOrders();
                // [POS-V4-ORDERS-TRACKER 2026-05-02] Polling unifié pour le badge tracker.
                this.loadActiveOrdersStats();
                // [Wave X X2 P-OWNER 2026-05-21] Same polling tick refreshes
                // the "Prêt à livrer" shortcut so a freshly bumped order
                // surfaces within ~15s even if the Echo subscription is down.
                this.loadReadyOrders();
                // [WEB-CAISSE-SYNC 2026-07-13] Même tick rafraîchit la file commandes web
                // (secours si Echo tombe — une commande site apparaît en <15s).
                this.loadWebOrders();
                // [WEB-PAYEE-MUETTE 2026-08-10] Même tick pour les web payées parties en
                // cuisine. En production il n'y a AUCUN temps réel (aucun serveur de sockets,
                // diffusion en journal) : ce tick est donc le seul chemin réel — d'où
                // l'importance qu'il soit ici et pas seulement sur la rafale Echo.
                this.loadPaidWebOrders();
                // [pos-86-propagation-dead-no-poll 2026-07-22] Même tick = filet 86
                // transport-agnostique (self-throttled ~30s) : tuiles/panier 86 à jour
                // même worker down (Echo muet).
                this.loadAvailabilitySnapshotFallback();
                // [T-D STOCK-IA 2026-08-16] Même tick pour le badge stock faible —
                // pas besoin d'un timer dédié, la fraîcheur des commandes suffit
                // largement pour un indicateur qui évolue lentement.
                this.loadLowStockCount();
                const nextIntervalMs = this._kioskPollingInterval();
                this._kioskPollTimer = setTimeout(tick, nextIntervalMs);
            };
            tick();
        },
        _restartKioskPolling() {
            if (this._kioskPollTimer) clearTimeout(this._kioskPollTimer);
            this._startKioskPolling();
        },
        // ── Echo real-time subscription for kiosk cash orders ─────────────
        _subscribeEcho() {
            if (!window.Echo) return;
            const branchId = this.authBranchId();
            if (branchId <= 0) return;
            try {
                this._eventSub = onEvents(branchId, [
                    {
                        broadcastAs: 'OrderCreated',
                        handler: (event) => {
                            // [WT-R1-F2 2026-05-20] Guard: echo events can land
                            // after unmount (unsubscribe is async on socket teardown).
                            if (this._destroyed) return;
                            // [POS-9.1.11] Audible + visual notification for new POS orders.
                            // Audit POS-GA-F-55 — cashier had zero feedback on new
                            // kiosk-cash / online orders, only a silent list refresh.
                            // La notification reste IMMÉDIATE ; seul le refresh des
                            // listes est coalescé (W5-PERF D3).
                            this._notifyNewOrder(event);
                            this._schedulePanelsRefresh();
                        },
                    },
                    {
                        broadcastAs: 'OrderStatusChanged',
                        handler: () => {
                            if (this._destroyed) return;
                            // [Wave X X2 P-OWNER 2026-05-21] OrderStatusChanged is the
                            // primary trigger for a row appearing in / disappearing
                            // from the "Prêt à livrer" shortcut (KDS bumped, cashier
                            // marked Livré, refund returned, …).
                            // [W5-PERF D3] Refresh groupé (fin des 3 GET par événement).
                            this._schedulePanelsRefresh();
                        },
                    },
                    {
                        broadcastAs: 'OrderPaidAtCounter',
                        handler: () => {
                            if (this._destroyed) return;
                            // [Wave X X2] Counter-collect may auto-promote ACCEPT→PREPARING
                            // (Wave S-1). Refresh in case the order skips straight to
                            // PREPARED via KDS soon after.
                            // [W5-PERF D3] Refresh groupé (fin des 3 GET par événement).
                            this._schedulePanelsRefresh();
                        },
                    },
                    // [POS-9.1.10] React live to admin 86 (item availability change)
                    // so freshly out-of-stock tiles grey out without an F5.
                    // Audit POS-GA-F-45 — kiosk already subscribes; POS did not.
                    { broadcastAs: 'ItemAvailabilityChanged', handler: (event) => this._onItemAvailabilityChanged(event) },
                    { broadcastAs: 'CatalogChanged', handler: (event) => this._onCatalogChanged(event) },
                ]);
            } catch (e) {
                // Echo auth failed or Soketi not running — polling fallback handles it
            }
        },
        _onCatalogChanged(event) {
            // [WT-R1-F2 2026-05-20] Echo handler — bail if PosComponent torn down.
            if (this._destroyed) return;
            const payload = (event && event.payload) ? event.payload : event || {};
            const eventBranchId = parseInt(
                event?.branchId ?? payload.branch_id ?? payload.branchId ?? 0,
                10,
            );
            const activeBranchId = this.authBranchId();

            if (
                Number.isFinite(eventBranchId)
                && eventBranchId > 0
                && activeBranchId > 0
                && eventBranchId !== activeBranchId
            ) {
                return;
            }

            try { this.itemList(1, { overlay: false }); } catch (e) { /* defensive */ }
        },
        /**
         * [POS-9.1.10] Apply an ItemAvailabilityChanged broadcast to the POS
         * item list in-place (no full refetch unless type === 'full'). The
         * payload shape is the contract emitted by AvailabilityService /
         * Stock86 listener: { item_id, is_available, type, reason, price }.
         */
        _onItemAvailabilityChanged(event) {
            // [WT-R1-F2 2026-05-20] Echo handler — bail if PosComponent torn down.
            if (this._destroyed) return;
            const payload = (event && event.payload) ? event.payload : event || {};
            const itemId = parseInt(payload.item_id || payload.itemId || 0, 10);
            if (!itemId) return;

            // [F-04bis] Distinguish two emission modes (event contract is now uniform —
            // see app/Listeners/PersistItemAvailabilityChangedToOutbox + ItemAvailabilityChanged):
            //   • Global catalogue update — admin edited item status/price/variations.
            //     `is_available` is null/undefined; `branch_id` is null; type is one of
            //     'status' | 'price' | 'full'. MUST NOT prune the cart (the item is still
            //     available everywhere — we just need to refresh the catalogue if the
            //     change was structural).
            //   • Branch-scoped flip — MENU_86 toggle / auto-86 / release-after-cancel.
            //     `is_available` is explicitly true|false; `branch_id` is set.
            //     Apply normal pruning logic.
            const hasAvailabilitySignal =
                payload.is_available === true || payload.is_available === false ||
                payload.is_available === 1 || payload.is_available === 0 ||
                payload.is_available === '1' || payload.is_available === '0';

            if (!hasAvailabilitySignal) {
                // Global catalogue change — refresh items list silently if structural.
                if (payload.type === 'full') {
                    try { this.itemList(1, { overlay: false }); } catch (e) { /* defensive */ }
                }
                return;
            }

            // Locate item in the cached POS list (this.itemsRaw / this.items).
            const list = Array.isArray(this.itemsRaw) ? this.itemsRaw
                       : (Array.isArray(this.items) ? this.items : null);
            if (list) {
                const idx = list.findIndex(i => parseInt(i.id, 10) === itemId);
                if (idx !== -1) {
                    const isAvailable = payload.is_available === true || payload.is_available === 1 || payload.is_available === '1';
                    const prevName = list[idx].name;
                    list[idx] = Object.assign({}, list[idx], {
                        is_available: isAvailable,
                        availability_reason: payload.reason || null,
                    });
                    // [P12_POS_CART_PRUNE / F-VERIFY-01-02] Mirror kiosk parity:
                    // remove cart lines for this item_id when it becomes unavailable.
                    if (!isAvailable) {
                        try { this.$store.dispatch('posCart/pruneUnavailable', itemId); } catch (e) { /* defensive */ }
                    }
                    // [iter15-mega-fix D-003 2026-05-10] Always toast + announce
                    // on availability flip — not only when the item is in the
                    // cart. A cashier mid-conversation needs the news regardless
                    // of whether the customer happened to add the item already.
                    this._announceAvailabilityChange(itemId, prevName, isAvailable, payload.reason || null);
                    try {
                        const child = this.$refs.posItemComponent;
                        if (child && typeof child.syncItemAvailabilityFromBroadcast === 'function') {
                            child.syncItemAvailabilityFromBroadcast(itemId, isAvailable, payload.reason || null);
                        }
                    } catch (e) { /* defensive */ }
                } else {
                    // [iter15-mega-fix D-003 2026-05-10] Item not in cached list
                    // (catalog paginates) — still announce so the cashier hears it.
                    const isAvailable = payload.is_available === true || payload.is_available === 1 || payload.is_available === '1';
                    this._announceAvailabilityChange(itemId, payload.name || null, isAvailable, payload.reason || null);
                }
            } else {
                // [iter15-mega-fix D-003 2026-05-10] Defensive: even with no
                // cached list yet, surface the broadcast.
                const isAvailable = payload.is_available === true || payload.is_available === 1 || payload.is_available === '1';
                this._announceAvailabilityChange(itemId, payload.name || null, isAvailable, payload.reason || null);
            }

            // If the broadcast signals a structural change (price / variation /
            // category move), reload the catalogue in the background.
            if (payload.type === 'full') {
                try { this.itemList(1, { overlay: false }); } catch (e) { /* defensive */ }
            }
        },
        /**
         * [iter15-mega-fix D-003 2026-05-10] Always-fire availability
         * announcement for the cashier surface. Three layers, in order:
         *  - alertService toast (vue-toastification — visible chip);
         *  - aria-live polite region update (screen reader);
         *  - re-show the persistent banner if previously dismissed.
         * Throttled per item id to ~1s to absorb rapid duplicate broadcasts.
         */
        _announceAvailabilityChange(itemId, itemName, isAvailable, reason) {
            const idKey = String(itemId || '');
            if (!this._availabilityToastTimers) {
                this._availabilityToastTimers = Object.create(null);
            }
            const debounced = idKey && this._availabilityToastTimers[idKey];
            const safeName = itemName || ('#' + itemId);
            // [HEAL-2 V102-03 2026-05-26] i18n FR/EN/AR via pos.* keys
            // (was hardcoded FR — owner clarification "stocks juste configurés
            // par stock ou bien rupture"). reason suffix dropped per spec
            // (owner mission: "Stock épuisé : {item_name}" — clean & translatable).
            let label;
            try {
                label = isAvailable
                    ? this.$t('pos.item_back_available', { name: safeName })
                    : this.$t('pos.stock_rupture_alert', { name: safeName });
            } catch (_e) {
                // Defensive fallback if i18n unavailable mid-init.
                label = isAvailable
                    ? `${safeName} de nouveau disponible`
                    : `Stock épuisé : ${safeName}`;
            }
            // Update the aria-live region every time (no debounce) so screen
            // readers always reflect the latest state.
            this.availabilityAnnouncement = label;
            // Re-show banner if cashier had dismissed it: a fresh rupture is
            // a new event worth resurfacing.
            if (!isAvailable) {
                this.availabilityBannerDismissed = false;
            }
            if (!debounced) {
                if (idKey) {
                    this._availabilityToastTimers[idKey] = true;
                    setTimeout(() => { delete this._availabilityToastTimers[idKey]; }, 1000);
                }
                try {
                    if (isAvailable) {
                        alertService.success(label);
                    } else {
                        alertService.warning(label);
                    }
                } catch (e) { /* defensive */ }
            }
        },
        // [iter15-mega-fix D-003 2026-05-10] Cashier dismiss for the persistent
        // banner. Re-armed on next rupture broadcast (see _announceAvailabilityChange).
        dismissAvailabilityBanner() {
            this.availabilityBannerDismissed = true;
        },
        /**
         * [T11] One toast per item per ~1s (rapid duplicate broadcasts).
         */
        _maybeToastItemUnavailableLost(itemId, itemName) {
            if (!this._availabilityToastTimers) {
                this._availabilityToastTimers = Object.create(null);
            }
            const key = String(itemId);
            if (this._availabilityToastTimers[key]) return;
            this._availabilityToastTimers[key] = true;
            setTimeout(() => {
                delete this._availabilityToastTimers[key];
            }, 1000);
            try {
                const label = this.$t
                    ? this.$t('pos.item_no_longer_available', { name: itemName || ('#' + itemId) })
                    : ((itemName || itemId) + ' indisponible');
                alertService.warning(label);
            } catch (e) {
                alertService.warning(String(itemName || itemId));
            }
        },
        _unsubscribeEcho() {
            this._eventSub?.unsubscribe();
            this._eventSub = null;
        },
        /**
         * [POS-9.1.11] Audible + visual cue when a new order is broadcast on
         * the POS branch channel. Audit POS-GA-F-55.
         *  - Toast (alertService.info) so the cashier sees the order ID;
         *  - Short beep via Web Audio API (no asset to ship); silently
         *    skipped if AudioContext is unavailable or denied by autoplay.
         *  - Honors the `pos_new_order_sound_enabled` frontend setting (defaults true).
         */
        _notifyNewOrder(event) {
            if (!shouldNotifyPosRealtimeOrder(event)) {
                return;
            }

            const normalized = normalizeRealtimeOrderEvent(event);
            const orderId = normalized.orderId;

            // [K09B] Source filter is centralized in posOrder.js and now prefers
            // the backend `_origin` payload key, falling back to legacy order_type.

            // [UX-NOTIF-01 dédup 2026-07-22] Exactement-une-fois entre Echo et poll : si le poll a
            // déjà signalé cette commande (ou l'inverse), on ne re-bippe pas. Set partagé.
            if (orderId != null) {
                if (!this._notifiedOrderIds) this._notifiedOrderIds = new Set();
                const idStr = String(orderId);
                if (this._notifiedOrderIds.has(idStr)) return;
                this._notifiedOrderIds.add(idStr);
            }

            try {
                // [B2-R2-09] Même libellé que le sondage (numéro appelé, sinon série).
                const affiche = this._libelleCommande(normalized.payload, orderId);
                const label = orderId
                    ? (this.$t && this.$t('message.new_pos_order_with_id', { id: affiche })) || ('Nouvelle commande ' + affiche)
                    : (this.$t && this.$t('message.new_pos_order')) || 'Nouvelle commande';
                alertService.info(label);
            } catch (e) { /* defensive */ }

            // Sound — opt-out via setting; default ON.
            try {
                const s = this.setting || {};
                const soundFlag = s.pos_new_order_sound_enabled;
                const soundOn = soundFlag === undefined || soundFlag === null
                    ? true
                    : (String(soundFlag) === '1' || soundFlag === true);
                if (!soundOn) return;
                // [T-B ALERTE-WEB 2026-08-16 · GOAL owner] 3 bips espacés de 10 s pour une
                // commande WEB, façon Uber Eats — 1 seul bip de 0,4 s passait inaperçu.
                // [OWNER 2026-08-19] ÉLARGI À TOUS LES CANAUX. La restriction au web était
                // une limitation assumée du 16/08, pas une règle métier : une commande borne
                // ou téléphone se rate tout aussi bien. Le comptoir ne notifie toujours pas
                // (filtré plus haut) — le caissier vient de la saisir lui-même.
                this._sonnerieArrivee();
            } catch (e) { /* defensive */ }
        },
        /**
         * [OWNER 2026-08-19] Sonnerie d'arrivée : 3 fois, espacées, puis stop.
         *
         * Le RYTHME vit dans `helpers/orderArrivalChime.js` (partagé avec le suivi commandes,
         * l'écran cuisine et l'écran de statut) ; ici on ne fournit que la façon d'émettre UN
         * son. Une nouvelle arrivée REMPLACE la séquence en attente : l'ancienne version
         * empilait ses minuteries sans borne, et cinq commandes en une minute donnaient quinze
         * bips entrelacés — un bruit continu qu'on finit par ignorer.
         */
        _actualiserRappelWeb(n) {
            if (!this._rappelCommandes) {
                this._rappelCommandes = creerRappelPeriodique();
            }
            this._rappelCommandes.actualiser(n, (restantes) => {
                try {
                    alertService.info(`${restantes} commande${restantes > 1 ? 's' : ''} web à traiter`);
                } catch (e) { /* defensive */ }
                try {
                    const s = this.$store.getters['frontendSetting/lists'] || {};
                    const flag = s.pos_new_order_sound_enabled;
                    const son = flag === undefined || flag === null ? true : (String(flag) === '1' || flag === true);
                    if (son) this._emettreSonnerie();
                } catch (e) { /* defensive */ }
            });
        },
        _sonnerieArrivee() {
            if (!this._sequenceurSonnerie) {
                this._sequenceurSonnerie = creerSequenceurDeSonnerie();
            }
            this._sequenceurSonnerie.declencher(() => this._emettreSonnerie());
        },
        /**
         * Émet UNE sonnerie. Le carillon MP3 d'abord — celui de l'écran cuisine, déjà livré et
         * éprouvé — et le bip de synthèse en REPLI, jamais en plus : si le MP3 part, on ne veut
         * pas les deux à la fois. Le repli couvre le fichier absent comme l'autoplay refusé.
         */
        _emettreSonnerie() {
            const el = this.$refs && this.$refs.posNewOrderAudio;
            if (!el || typeof el.play !== 'function') {
                this._playNewOrderBeep();

                return;
            }
            try {
                el.currentTime = 0;
                const p = el.play();
                if (p && typeof p.catch === 'function') {
                    p.catch(() => this._playNewOrderBeep());
                }
            } catch (e) {
                this._playNewOrderBeep();
            }
        },
        _playNewOrderBeep() {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            if (!this._audioCtx) {
                try { this._audioCtx = new Ctx(); } catch (e) { return; }
            }
            const ctx = this._audioCtx;

            // [H.3.4 / H.3.8 F-A15] Browsers suspend the AudioContext
            // until a user gesture has occurred. Resume() is a no-op
            // once the context is already running, and returns a
            // Promise we await via .then(); emitting the beep in the
            // resume callback avoids swallowed plays right after login.
            const emit = () => {
                try {
                    const osc  = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = 'sine';
                    osc.frequency.value = 880; // A5 — short ding
                    gain.gain.setValueAtTime(0.0001, ctx.currentTime);
                    gain.gain.exponentialRampToValueAtTime(0.25, ctx.currentTime + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.35);
                    osc.connect(gain).connect(ctx.destination);
                    osc.start();
                    osc.stop(ctx.currentTime + 0.4);
                } catch (e) { /* autoplay or context blocked */ }
            };

            try {
                if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
                    const p = ctx.resume();
                    if (p && typeof p.then === 'function') {
                        p.then(emit).catch(() => { /* still locked */ });
                        return;
                    }
                }
                emit();
            } catch (e) { /* defensive */ }
        },

        // ── Suivi commandes (badge tracker caisse) ────────────────────────
        // [POS-V4-ORDERS-TRACKER 2026-05-02]
        // Lecture-only. Source : `admin/oss-order` (OSS endpoint déjà branch-scoped
        // côté backend). On compte ACCEPT (4) + PREPARING (7) + PREPARED (8) pour le
        // badge total, et PREPARED seul pour le halo vert. En cas d'erreur on retombe
        // silencieusement à 0/0 — le tracker plein écran reste accessible quand même.
        // [POSPERF-03-dup-oss 2026-07-22] loadActiveOrdersStats + loadReadyOrders
        // both poll the SAME admin/oss-order endpoint (via orderStatusScreenOrder/
        // lists) on every kiosk poll tick AND every debounced Echo burst → TWO
        // identical GETs per cycle. Coalesce them into ONE in-flight request: the
        // first caller starts the dispatch, any concurrent caller awaits the same
        // promise; the shared slot is released once it settles so the next tick
        // fetches fresh. The store commit + both callers' derivations are unchanged
        // — this only dedupes the network round-trip.
        // [POSPERF-03-dup-oss 2026-07-22] loadActiveOrdersStats + loadReadyOrders tapaient le MÊME
        // endpoint à chaque tick ET à chaque rafale Echo → deux GET identiques par cycle. Le
        // coalesceur les fond en une seule requête en vol : le premier appelant lance, les
        // concurrents attendent la même promesse, le créneau est libéré au règlement.
        //
        // [GOAL CAISSE CONTRÔLE 2026-09-02] LA SOURCE CHANGE, la mécanique NON.
        // Avant : `admin/oss-order` (écran de statut client), dont le service filtre par
        // `OrderType` BORNE + À EMPORTER (`OrderStatusScreenOrderService::list()`). Conséquence
        // mesurée en audit : sur neuf commandes semées, ce flux n'en rendait TROIS — une commande
        // COMPTOIR prête était invisible du panneau « Prêt à livrer », et le badge « Suivi 3 »
        // contredisait le suivi qui affichait « 7 actives » à 40 px de là.
        // Après : `admin/pos-order` borné à la journée de service — tous les canaux, avec la
        // composition compacte dont le tiroir de contrôle a besoin. UN GET remplace UN GET :
        // le budget réseau de la caisse est inchangé (`tests/e2e/pos-request-budget.spec.js`).
        _fetchServiceOrdersOnce() {
            if (this._serviceFetchInFlight) {
                return this._serviceFetchInFlight;
            }
            //
            // [GOAL G1 2026-09-03] LA BORNE DE CENT A DISPARU. Cet appel demandait
            // `paginate: 1, per_page: 100` sur `admin/pos-order`. `OrderService::list` trie
            // `id desc` par défaut : au-delà de cent commandes dans le service, ce sont les PLUS
            // ANCIENNES qui tombaient — celles qui traînent, celles qu'il faut voir — et rien ne
            // le signalait. Devenaient faux en silence : les quatre files du tiroir, les deux
            // pastilles de la barre, `activeOrdersStats`, `readyOrders`, et le rang cuisine
            // annoncé au client (« vous êtes le 4ᵉ », sous-estimé).
            //
            // `admin/pos-order/service-day` borne SERVEUR à la journée de service et aux états
            // des quatre files, sans plafond d'affichage, et renvoie `meta.total`. Le serveur
            // calcule lui-même la fenêtre (miroir de `posServiceDay.js`) : plus aucune chance que
            // le client et le serveur ne parlent pas de la même journée. `composition` reste
            // explicite — le contenu compact des lignes ne part que vers les écrans qui l'affichent.
            const p = this.$store.dispatch('posOrder/serviceDay', {
                composition: 1,
                // Pas de commit Vuex : cette liste n'appartient qu'à la caisse, et le store
                // `posOrder/lists` est déjà la liste du tableau de suivi.
                vuex: false,
            });
            this._serviceFetchInFlight = p;
            const release = () => {
                if (this._serviceFetchInFlight === p) {
                    this._serviceFetchInFlight = null;
                }
            };
            p.then(release, release);
            return p;
        },
        /**
         * [GOAL G1 2026-09-03] Retient ce que le serveur DIT de sa propre réponse.
         *
         * Le serveur borne la journée par deux plafonds de sécurité (voir
         * `PosOrderController::serviceDay`). Ils ne mordent pas sur un service réel — mais s'ils
         * mordaient, l'écran doit l'ANNONCER. Un compteur silencieusement faux est pire qu'une
         * borne assumée : c'est très exactement le défaut que ce chantier ferme.
         */
        _retenirMetaService(res) {
            const meta = res?.data?.meta;
            if (!meta || typeof meta !== 'object') {
                this.serviceOrdersMeta = null;
                return;
            }
            const total = parseInt(meta.total, 10);
            const affichees = parseInt(meta.shown, 10);
            this.serviceOrdersMeta = {
                total: Number.isFinite(total) ? total : 0,
                affichees: Number.isFinite(affichees) ? affichees : 0,
                tronquee: meta.truncated === true,
            };
        },
        async loadActiveOrdersStats() {
            try {
                const res = await this._fetchServiceOrdersOnce();
                const list = (res?.data?.data) || [];
                // La liste de la journée de service — source unique des quatre files du tiroir
                // de contrôle. Le tiroir ne fait AUCUNE requête : il lit ceci.
                this.serviceOrders = Array.isArray(list) ? list : [];
                this._retenirMetaService(res);
                let active = 0;
                let ready = 0;
                for (let i = 0; i < list.length; i++) {
                    const s = parseInt(list[i].status ?? list[i].order_status ?? 0, 10);
                    if (s === orderStatusEnum.ACCEPT || s === orderStatusEnum.PREPARING) active += 1;
                    else if (s === orderStatusEnum.PREPARED) { active += 1; ready += 1; }
                }
                this.activeOrdersStats = { active, ready };
            } catch (e) {
                // Silencieux — pas de toast (le caissier n'a pas besoin de bruit ici).
                this.activeOrdersStats = { active: 0, ready: 0 };
            }
        },

        // [test-e2e fix A-002/E-001/E-002/E-006 round-1 2026-08-16] Gate miroir
        // de StockLowAlertsWidget.vue::canFetchAlerts() (dashboard admin) —
        // MÊME endpoint (admin/stock/low-alerts), donc MÊME gate backend
        // (`permission:items_show`, url seedée 'items/show'). Sans ce gate,
        // un rôle sans `items_show` (ex: POS Operator) déclenchait un 403 à
        // CHAQUE tick de polling (~toutes les 5-15s), à vie, sans jamais
        // pouvoir réussir — bruit réseau/console pur, aucune UI ne le
        // signalait (finding adversarial A-002/E-001/E-002, 2 vagues
        // indépendantes). Petit gate dupliqué plutôt qu'extrait en helper
        // partagé : ce fichier + le widget suivent déjà ce patron (voir
        // canProcessWebOrders/canToggleAvailability ci-dessus, chacun avec
        // sa propre lecture de authPermission).
        canFetchLowStockAlerts() {
            const raw = this.$store.getters.authPermission;
            const perms = Array.isArray(raw) ? raw : (raw && Array.isArray(raw.data) ? raw.data : []);
            if (!perms.length) {
                // Perms pas encore hydratées — comportement historique
                // default-allow (même choix que le widget dashboard).
                return true;
            }
            const entry = perms.find((p) => p && p.url === 'items/show');
            if (!entry) {
                return true;
            }
            return entry.access === true;
        },

        // [T-D STOCK-IA 2026-08-16 · GOAL owner] "sur la caisse voir le nombre de
        // stock faible... pour préparer la liste à acheter demain". Même endpoint,
        // même sémantique que StockLowAlertsWidget.vue (dashboard admin) — SSOT
        // StockRuptureDashboardController::lowAlerts(). Silencieux en cas d'erreur,
        // même discipline que loadActiveOrdersStats ci-dessus.
        // [test-e2e fix A-002/E-001/E-002/E-006 round-1 2026-08-16] Gate
        // canFetchLowStockAlerts() AVANT le fetch — un rôle sans `items_show`
        // ne déclenche plus AUCUNE requête (au lieu d'un 403 systématique à
        // chaque tick).
        async loadLowStockCount() {
            if (!this.canFetchLowStockAlerts()) {
                this.lowStockCount = 0;
                return;
            }
            // [PERF-CAISSE 2026-08-19 · GOAL owner] Auto-bridage à 60 s.
            //
            // Ce chargement était accroché au tick de sondage de 5 s, soit 12 requêtes
            // par minute — pour un indicateur de stock faible qui évolue en HEURES.
            // Mesuré : l'écran caisse envoyait 62 requêtes/minute au repos, alors que
            // le plafond par appareil est de 120/min (`API_THROTTLE_PER_MINUTE`) : un
            // seul écran consommait déjà plus de la moitié du budget, sans rien faire.
            // Même motif d'auto-bridage que `loadAvailabilitySnapshotFallback`.
            const maintenant = Date.now();
            if (this._lastLowStockPollAt && (maintenant - this._lastLowStockPollAt) < 60000) {
                return;
            }
            this._lastLowStockPollAt = maintenant;
            try {
                const res = await axios.get('admin/stock/low-alerts');
                this.lowStockCount = (res.data?.alerts ?? []).length;
            } catch (e) {
                this.lowStockCount = 0;
            }
        },

        // [Q10 P-OWNER 2026-05-21] Format helper for the always-rendered
        // X2 shortcut panels' "Mis à jour il y a Xs" timestamp. Used by
        // readyLastRefreshLabel + cashLastRefreshLabel computed getters.
        // Pure — no reactive side effects.
        /**
         * [CAISSE COMPACTE 2026-11-24] Une file vide n'affiche plus « Mis à jour à l'instant » en permanence
         * (six fois la même phrase) : elle ne parle que si le relevé a plus de deux minutes — le sondage est
         * au plus lent toutes les 60 s, donc deux minutes sans relevé est une vraie panne, pas un moment calme.
         * Lu au battement de 5 s (`_lastRefreshTick`) pour apparaître sans attendre un relevé.
         */
        fraicheurPerimee(ts) {
            void this._lastRefreshTick;
            return !!ts && (Date.now() - ts) >= 120000;
        },
        _formatLastRefresh(ts) {
            if (!ts) return '';
            const diffMs = Date.now() - ts;
            const diffSec = Math.max(0, Math.floor(diffMs / 1000));
            if (diffSec < 5) {
                return this.$t('label.pos_shortcut_last_refresh_now');
            }
            if (diffSec < 60) {
                return this.$t('label.pos_shortcut_last_refresh_sec', { seconds: diffSec });
            }
            const diffMin = Math.floor(diffSec / 60);
            return this.$t('label.pos_shortcut_last_refresh_min', { minutes: diffMin });
        },

        // ── Kiosk cash orders ──────────────────────────────────────────────
        // [WEB-CAISSE-SYNC 2026-07-13] Charge les commandes web en attente (read-only) pour
        // les afficher sur l'écran caisse. Mirror de loadKioskCashOrders : silencieux en cas
        // d'échec (pas de bruit pour le caissier), stamp du dernier refresh pour le libellé santé.
        async loadWebOrders() {
            this.webOrdersLoading = true;
            try {
                const res = await axios.get('admin/pos/web-orders/pending');
                const all = res?.data?.data || [];
                this.webOrders = all.sort((a, b) => new Date(a.created_at) - new Date(b.created_at));
                // [VG-2026-10-21 M9-103] meta {total, returned, limit, truncated} (a6dcc5074) : on retient ce qui manque.
                const meta = res?.data?.meta;
                this.webOrdersHidden = meta && meta.truncated ? Math.max(0, (Number(meta.total) || 0) - (Number(meta.returned) || all.length)) : 0;
                this.lastWebRefresh = Date.now();
                // [UX-NOTIF-01/SYNC-W3] Signal nouvelle commande INDÉPENDANT du transport (le beep
                // Echo est mort si le worker/queue est down) — diff des IDs à chaque poll.
                this._notifyPolledNewOrders(all, 'web', 'web');
            } catch (_) {
                // [UX-PANEL-04] Ne PAS vider la liste sur erreur transitoire : garder le dernier état
                // connu. lastWebRefresh non re-stampé → le libellé « Mis à jour il y a X » vieillit =
                // vrai signal de fraîcheur, au lieu d'un faux « Aucune commande » rassurant.
            } finally {
                this.webOrdersLoading = false;
            }
        },
        /**
         * [WEB-PAYEE-MUETTE 2026-08-10 · P0 owner] Charge les commandes du site DÉJÀ PAYÉES,
         * parties seules en cuisine.
         *
         * POURQUOI UN SECOND CHARGEMENT PLUTÔT QU'UN FILTRE
         * -------------------------------------------------
         * `loadWebOrders` ci-dessus interroge la file « à accepter ». Une commande réglée par
         * carte n'y figure à AUCUN instant de sa vie (carte+non-payée pendant PENDING, puis
         * promue en cuisine dès le paiement). Il ne s'agit donc pas de filtrer la même liste
         * autrement : c'est un ensemble que la caisse ne voyait tout simplement jamais.
         *
         * La CLÉ DE SEMIS est distincte ('web_paid') : partager celle de la file « à accepter »
         * ferait taire le bip, puisqu'une commande y a souvent déjà été vue une fraction de
         * seconde avant sa promotion. Deux ensembles, deux mémoires.
         */
        async loadPaidWebOrders() {
            this.paidWebOrdersLoading = true;
            try {
                const res = await axios.get('admin/pos/web-orders/paid');
                const all = res?.data?.data || [];
                this.paidWebOrders = all.sort((a, b) => new Date(a.created_at) - new Date(b.created_at));
                this.lastPaidWebRefresh = Date.now();
                // Le bip : c'est LUI qui manquait le 2026-08-10. Indépendant de tout temps réel
                // (il n'y en a pas en production) — simple différence d'identifiants à chaque
                // sondage, donc ≤ 5 s après l'encaissement en ligne.
                this._notifyPolledNewOrders(all, 'web_paid', 'web');
            } catch (_) {
                // Même discipline que les panneaux voisins : garder le dernier état connu plutôt
                // qu'afficher un « aucune commande » faussement rassurant.
            } finally {
                this.paidWebOrdersLoading = false;
            }
        },
        // [C1 2026-07-18 · accept web INLINE] Accepte une commande web PENDING SANS quitter la
        // caisse. Réutilise le chemin EXISTANT OnlineOrderController::changeStatus (status=ACCEPT) :
        // pour un takeaway COD, le backend bascule PENDING_COUNTER + COUNTER_DEFERRED (visibilité
        // cuisine immédiate + entrée dans la file d'encaissement comptoir). La commande DISPARAÎT du
        // panneau « Commandes web » (plus PENDING) et REMONTE dans le panneau « à encaisser »
        // (counter-collect), où elle s'encaisse inline via confirmCounterPayment → cycle web unifié
        // en caisse (C1 + C2). Aucune logique fiscale nouvelle côté client (allocation NF525 au VRAI
        // encaissement). Idempotent (clé minute-bucket, même formule que counter-collect).
        async acceptWebOrder(o) {
            if (!o || this.webAccepting[o.id]) return;
            this.webAccepting = { ...this.webAccepting, [o.id]: true };
            try {
                const minuteBucket = Math.floor(Date.now() / 60000);
                const idempotencyKey = `web-accept-${o.id}-${minuteBucket}`;
                // [GOAL REMARQUES 2026-10-03 · R-017] Temps de préparation TOUJOURS envoyé (défaut affiché
                // 15) — miroir de PosOrdersTrackerComponent.acceptWebOrder : ce que le caissier voit est
                // ce que le suivi client annonce.
                // [revue vague 3 · P2-3] Ramené dans les bornes du SERVEUR (5-120) : jamais de 422.
                const prep = bornerTempsPreparation(this.webPrepChoice[o.id] ?? TEMPS_PREPARATION_DEFAUT);
                await axios.post(
                    `admin/online-order/change-status/${o.id}`,
                    {
                        status: orderStatusEnum.ACCEPT,
                        ...(Number.isFinite(prep) && prep > 0 ? { preparation_time: prep } : {}),
                    },
                    { headers: { 'X-Idempotency-Key': idempotencyKey } }
                );
                const num = o.queue_number || o.order_serial_no || o.id;
                // FR direct (idiome du panneau web, locale FR ADR-007) — pas de raw-label i18n.
                try {
                    alertService.success(`Commande web N°${num} acceptée — encaissement au comptoir`);
                } catch (_) { /* toast best-effort */ }
                // Rafraîchit les DEUX files : la commande quitte « Commandes web » et apparaît
                // dans « à encaisser » → le cycle web est visible sans quitter le POS (C2).
                try {
                    await this.loadWebOrders();
                    await this.loadKioskCashOrders();
                } catch (_) { /* silencieux — toast déjà levé */ }
            } catch (err) {
                const msg = err?.response?.data?.message || 'Erreur lors de l\'acceptation de la commande web';
                try { alertService.error(msg); } catch (_) { /* defensive */ }
            } finally {
                this.webAccepting = { ...this.webAccepting, [o.id]: false };
            }
        },
        // [WEB-CAISSE-SYNC 2026-07-13][C1 2026-07-18] « Détails » (secondaire) — ouvre la page
        // Commandes en ligne pour la gestion complète (rejet, livreur, historique). L'accept
        // courant se fait INLINE via acceptWebOrder ; ceci reste l'échappatoire « gérer en détail ».
        openWebOrder(o) {
            try {
                this.$router.push({ name: 'admin.order.show', params: { id: o.id } });
            } catch (_) {
                window.location.href = '/admin/online-orders';
            }
        },
        async loadKioskCashOrders() {
            this.kioskCashLoading = true;
            try {
                const res = await axios.get('admin/pos/counter-collect/pending');
                const all = res?.data?.data || [];
                // [GOAL CAISSE/CUISINE #3 2026-10-02] La file ne renvoie plus que la journée de service
                // courante ; les anciennes jamais encaissées sont COMPTÉES à part (meta.previous_count)
                // pour que le pied du tiroir continue d'annoncer « N plus anciennes ».
                this.previousPendingCount = Number(res?.data?.meta?.previous_count || 0);
                this.kioskCashOrders = all
                    .sort((a, b) => new Date(a.created_at) - new Date(b.created_at));
                // [Q10 P-OWNER 2026-05-21] Stamp the successful refresh so
                // the always-rendered shortcut panel can show "Mis à jour
                // il y a Xs" — visible health signal even when the list is
                // empty (calm period vs polling failure).
                this.lastCashRefresh = Date.now();
                // [UX-NOTIF-01/SYNC-W3] Signal transport-agnostique (voir loadWebOrders).
                this._notifyPolledNewOrders(all, 'cash', 'kiosk_cash');
            } catch (_) {
                // [UX-PANEL-04] Garder la dernière liste connue sur erreur transitoire (pas de faux vide).
            } finally {
                this.kioskCashLoading = false;
            }
        },
        /**
         * [pos-86-propagation-dead-no-poll 2026-07-22 / Vague 2 STOCK-HARDENING]
         * Filet de secours 86 INDÉPENDANT DU TRANSPORT. La propagation live des ruptures
         * vers les tuiles/panier caisse ne roule QUE sur le broadcast Echo
         * `ItemAvailabilityChanged` — mort si le worker de queue est down (soketi UP mais
         * 0 event), l'état ACTUEL du box. On calque le pattern poll-fallback de la vague 1
         * (`_notifyPolledNewOrders`) : ~toutes les 30 s, on diffe le snapshot 86 de la
         * branche et on REJOUE l'événement via `_onItemAvailabilityChanged` (bascule tuile
         * + purge panier + annonce caissier). Les tuiles 86 restent donc à jour sans
         * WebSocket. Dédup naturelle avec Echo (le diff n'agit que sur les deltas de
         * snapshot). Seed silencieux au 1er poll (les tuiles reflètent déjà l'overlay branch
         * du fetch catalogue initial). Silencieux sur erreur (UX-PANEL-04 — jamais casser un
         * poll). NB : `_onItemAvailabilityChanged` respecte déjà le flag global (une tuile
         * désactivée globalement n'a pas de ligne branch → jamais dans le snapshot).
         */
        async loadAvailabilitySnapshotFallback() {
            const branchId = this.authBranchId();
            if (!branchId || branchId <= 0) return;
            const now = Date.now();
            // Cadence ~30 s, indépendante du tick order-poll adaptatif (5-60 s).
            if (this._lastAvailabilityPoll && (now - this._lastAvailabilityPoll) < 30000) return;
            let items;
            try {
                const res = await axios.get(`admin/menu/availability/branch/${branchId}`);
                items = res && res.data && res.data.data ? res.data.data.items : null;
            } catch (_) {
                return; // silencieux — jamais casser un poll (permission absente / erreur transitoire)
            }
            this._lastAvailabilityPoll = now;
            if (!Array.isArray(items)) return;

            const next = new Map();
            items.forEach((row) => {
                const id = parseInt(row && (row.item_id != null ? row.item_id : row.itemId), 10);
                if (id) next.set(id, (row && row.reason) || null);
            });

            // Seed silencieux au 1er poll : pas de rafale de toasts au démarrage.
            if (!this._availabilitySnapshotSeeded) {
                this._availabilitySnapshot = next;
                this._availabilitySnapshotSeeded = true;
                return;
            }

            const prev = this._availabilitySnapshot || new Map();
            // Nouvellement 86'd depuis le dernier poll → rejoue is_available:false.
            next.forEach((reason, id) => {
                if (!prev.has(id)) {
                    this._onItemAvailabilityChanged({ payload: { item_id: id, is_available: false, reason } });
                }
            });
            // De retour en stock (sorti du snapshot) → rejoue is_available:true.
            prev.forEach((_reason, id) => {
                if (!next.has(id)) {
                    this._onItemAvailabilityChanged({ payload: { item_id: id, is_available: true } });
                }
            });
            this._availabilitySnapshot = next;
        },
        /**
         * [UX-NOTIF-01 / SYNC-W3 2026-07-22] Notification « nouvelle commande » INDÉPENDANTE DU
         * TRANSPORT. Le beep+toast ne dépendaient QUE du handler Echo (mort si le worker de queue
         * est down → soketi UP mais 0 event). On diffe aussi les IDs à chaque tick de poll : toute
         * commande inédite déclenche le même signal. Dédup exactement-une-fois partagée avec le
         * chemin Echo (`_notifiedOrderIds`) pour éviter le double-bip quand les 2 transports vivent.
         * Seed initial silencieux (pas de rafale au 1er chargement).
         */
        _notifyPolledNewOrders(list, seedKey, origin) {
            try {
                if (!this._notifiedOrderIds) this._notifiedOrderIds = new Set();
                if (!this._pollSeeded) this._pollSeeded = {};
                const ids = (list || [])
                    .map(o => o && (o.id != null ? o.id : o.order_id))
                    .filter(v => v != null)
                    .map(String);
                // [E2E stores · B2-R2-09 · 2026-10-01] Libellé AFFICHÉ de chaque commande : le numéro
                // appelé, sinon la série — jamais l'id en base (un 3ᵉ numéro que rien d'autre n'affiche).
                const libelles = {};
                (list || []).forEach(o => {
                    const id = o && (o.id != null ? o.id : o.order_id);
                    if (id != null) libelles[String(id)] = this._libelleCommande(o, id);
                });
                const firstSeed = !this._pollSeeded[seedKey];
                let fresh = 0; let lastId = null;
                ids.forEach(id => {
                    if (firstSeed) { this._notifiedOrderIds.add(id); return; }
                    if (!this._notifiedOrderIds.has(id)) {
                        this._notifiedOrderIds.add(id);
                        fresh += 1; lastId = libelles[id] || id;
                    }
                });
                this._pollSeeded[seedKey] = true;
                // Garde-fou croissance (mono-restaurant : largement suffisant).
                if (this._notifiedOrderIds.size > 2000) {
                    this._notifiedOrderIds = new Set(ids);
                    this._pollSeeded = { [seedKey]: true };
                }
                if (fresh > 0) this._signalNewOrder(lastId, fresh, origin);
            } catch (_) { /* defensive — jamais casser un poll */ }
        },
        /** « N°A0054 » si la commande a un numéro de file, sinon « #<série> », sinon « #<id> ». */
        _libelleCommande(o, id) {
            if (o && o.queue_number) return 'N°' + o.queue_number;
            if (o && o.order_serial_no) return '#' + o.order_serial_no;
            return '#' + id;
        },
        /** Toast + beep « nouvelle commande » (réutilise le beep WebAudio et le setting d'opt-out). */
        _signalNewOrder(orderId, count, origin) {
            try {
                let label;
                if (count > 1) {
                    label = (this.$t && this.$t('message.new_pos_orders_count', { count })) || (count + ' nouvelles commandes');
                } else {
                    label = orderId
                        ? ((this.$t && this.$t('message.new_pos_order_with_id', { id: orderId })) || ('Nouvelle commande ' + orderId))
                        : ((this.$t && this.$t('message.new_pos_order')) || 'Nouvelle commande');
                }
                alertService.info(label);
            } catch (_) { /* toast best-effort */ }
            try {
                const s = this.setting || {};
                const soundFlag = s.pos_new_order_sound_enabled;
                const soundOn = soundFlag === undefined || soundFlag === null
                    ? true
                    : (String(soundFlag) === '1' || soundFlag === true);
                if (!soundOn) return;
                // [T-B ALERTE-WEB 2026-08-16] Même miroir côté secours polling.
                // [OWNER 2026-08-19] Même séquenceur que le chemin Echo — c'est CE chemin qui
                // sert en production, où il n'y a aucun serveur de sockets et où tout passe
                // par le sondage. Une divergence ici serait invisible en développement.
                this._sonnerieArrivee();
            } catch (_) { /* defensive */ }
        },
        toggleKioskCashOrderDetails(orderId) {
            this.expandedKioskCashOrders = {
                ...this.expandedKioskCashOrders,
                [orderId]: !this.expandedKioskCashOrders[orderId],
            };
        },
        isKioskCashOrderExpanded(orderId) {
            return !!this.expandedKioskCashOrders[orderId];
        },

        // [Wave X X1 P-OWNER 2026-05-21] SSOT counter-collect entry point.
        // Replaces Wave W openEncaisserModal/confirmEncaisser/buildKiosk-
        // CashIdempotencyKey trio (eb43fa180) — those lived inline because
        // the picker was a sub-template of PosComponent. The new flow:
        //   1. openCounterCollect(order) sets `counterCollectOrder = order`
        //      ⇒ PosCounterCollectModal renders with full V5 visual parity
        //      to PaymentComponent (hero total + mode grid + numpad +
        //      rendu calc) and owns its own submitting state.
        //   2. Modal POSTs to /admin/pos/counter-collect/{id}/confirm
        //      with X-Idempotency-Key header (same minute-bucket formula
        //      as Wave W).
        //   3. On success emits `confirmed` → we refresh the lists.
        //      On cancel emits `cancel` → we close + clear per-row guard.
        // Multi-tranche split deferred to V1.0.2 (backend extension required).
        // ─────────────────────────────────────────────────────────────────────
        // [GOAL CAISSE CONTRÔLE 2026-09-02] Le tiroir de contrôle des commandes.
        // Il ne possède aucune action propre : il ÉMET, et la caisse exécute avec les chemins
        // déjà éprouvés (modal d'encaissement SSOT, changement de statut idempotent, dialogue
        // d'annulation avec motif). Aucune règle métier nouvelle n'entre par ce tiroir.
        // ─────────────────────────────────────────────────────────────────────
        ouvrirTiroirControle(onglet) {
            this.controlDrawerTab = onglet || 'encaisser';
            this.controlDrawerOpen = true;
        },
        /**
         * Clic SIMPLE sur « Suivi commandes » → le tiroir, pas une nouvelle page.
         *
         * Laisse passer intacts : clic-milieu, Ctrl/Cmd/Maj-clic (ouvrir dans un onglet) et le
         * clic droit. Le lien reste donc un vrai lien — c'est la condition pour que les bancs
         * qui vérifient son `href` restent verts et que le propriétaire garde l'accès à la page
         * complète, qui offre ce que le tiroir ne fera pas (filtres, recherche, ticket promo,
         * sortie stock, remboursement, écran client).
         */
        interceptSuivi(evenement) {
            if (!evenement) return;
            if (evenement.button && evenement.button !== 0) return;
            if (evenement.metaKey || evenement.ctrlKey || evenement.shiftKey || evenement.altKey) return;
            evenement.preventDefault();
            evenement.stopPropagation();
            this.ouvrirTiroirControle('encaisser');
        },
        tiroirEncaisser(order) {
            this.openCounterCollect(order);
        },
        tiroirLivrer(order) {
            this.markDelivered(order);
        },
        /**
         * [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] « Une commande, je l'ai sortie moi-même, ils ont oublié de la mettre prête. »
         * Même route que l'écran cuisine (`admin/kds-order/change-status`) : mêmes contrôles, mêmes effets (écran client, suivi).
         */
        async tiroirPrete(order) {
            if (!order || order._readying) return;
            order._readying = true;
            try {
                await marquerPreteEnCuisine(axios, order);
                alertService.success(`Commande N°${order.queue_number || order.order_serial_no || order.id} prête`);
                this.onLivraisonChanged();
            } catch (e) {
                alertService.error(e?.response?.data?.message || e?.message || this.$t('message.something_wrong'));
            } finally {
                order._readying = false;
            }
        },
        /** L'écran de la cuisine tel que les cuisiniers le voient, dans un onglet à côté : la caisse reste ouverte. */
        tiroirOuvrirCuisine() {
            try {
                window.open('/admin/kitchen-display-system', '_blank', 'noopener');
            } catch (_) {
                window.location.assign('/admin/kitchen-display-system');
            }
        },
        /** Une action de la caisse sur une commande (prête, partie, livrée) : relire toutes les files et le panneau Livraisons. */
        onLivraisonChanged() {
            this.livraisonsRefreshKey += 1;
            this.tiroirRafraichir();
        },
        tiroirAnnuler(order) {
            this.openCancelKioskCashDialog(order);
        },
        tiroirRafraichir() {
            this.loadActiveOrdersStats();
            this.loadReadyOrders();
            this.loadKioskCashOrders();
        },
        tiroirOuvrirSuiviComplet() {
            this.controlDrawerOpen = false;
            try {
                this.$router.push({ name: 'admin.pos-orders.tracker' });
            } catch (_) {
                window.location.assign('/admin/pos-orders-tracker');
            }
        },
        tiroirOuvrirEncaissement() {
            this.controlDrawerOpen = false;
            try {
                this.$router.push({ name: 'admin.encaissement' });
            } catch (_) {
                window.location.assign('/admin/encaissement');
            }
        },
        openCounterCollect(order) {
            if (!order || order._collecting || order._canceling) return;
            // Flag the row immediately so a second click on the same row
            // (during the brief render-tick) does not re-trigger the modal.
            order._collecting = true;
            this.counterCollectOrder = order;
        },
        async onCounterCollectConfirmed(payload) {
            // payload = { orderId, mode, modeInt, received, total }
            // The modal already toasted the success message + computed
            // the simulation copy. We refresh the lists so the row
            // disappears from both the slide-in panel and the X2
            // shortcut block (both bound to kioskCashOrders).
            this.counterCollectOrder = null;

            // [PRINT-DECISION-COUNTER-COLLECT 2026-09-24 · owner] « je veux pas que ça
            // imprime toujours, c'est du gaspillage de papier » — l'encaissement d'une
            // commande téléphone/web différée imprimait TOUJOURS le ticket client sans
            // demander, contrairement à la vente directe qui pose la question depuis le
            // 2026-09-21 (ReceiptComponent::showPrintDecisionPrompt). Même choix explicite
            // ici : plus d'impression automatique, la question est posée juste en dessous.
            const orderId = payload?.orderId ?? payload?.order_id ?? null;
            if (orderId) {
                this.counterCollectPrintDecisionOrderId = orderId;
            }

            try {
                await this.loadKioskCashOrders();
                await this.loadActiveOrdersStats();
                await this.loadReadyOrders();
            } catch (_) { /* silent — toast already raised */ }
        },
        /** [PRINT-DECISION-COUNTER-COLLECT 2026-09-24] « Oui, imprimer » — réutilise le
         * pipeline d'impression déjà écrit (printAEncaisserTicket : escpos SSOT NF525 +
         * pont caisse + toast résultat), pas de logique dupliquée. */
        confirmCounterCollectPrint() {
            const orderId = this.counterCollectPrintDecisionOrderId;
            this.counterCollectPrintDecisionOrderId = null;
            if (!orderId) return;
            this.printAEncaisserTicket({ id: orderId }, 'client');
        },
        /** [PRINT-DECISION-COUNTER-COLLECT 2026-09-24] « Non merci » — aucune impression. */
        declineCounterCollectPrint() {
            this.counterCollectPrintDecisionOrderId = null;
        },
        // [owner 2026-07-08 #2b] Imprimer le ticket CUISINE ou CLIENT d'une commande
        // « à encaisser » SANS l'encaisser (lancer la prépa avant que le client paie).
        // Même endpoint /escpos (SSOT NF525, n'incrémente PAS le compteur fiscal) + pont
        // caisse que le modal d'encaissement. Best-effort : toast le résultat, ne bloque rien.
        async printAEncaisserTicket(o, type) {
            if (!o || o._printing) return;
            const ticket = type === 'kitchen' ? 'kitchen' : 'client';
            const label = ticket === 'kitchen'
                ? (this.$t('pos.print_ticket_kitchen') || 'Ticket cuisine')
                : (this.$t('pos.print_ticket_client') || 'Ticket client');
            o._printing = ticket;
            try {
                const { data } = await axios.get(`admin/pos/orders/${o.id}/escpos`, { params: { ticket } });
                const b64 = data && data.escpos_b64;
                if (!b64) { alertService.warning(label + ' — indisponible'); return; }
                const r = await printEscPosViaCaisseBridge(b64, { orderRef: o.id });
                if (r && r.ok === false) alertService.warning(label + ' — pont d\'impression indisponible');
                else alertService.success(label + ' envoyé à l\'imprimante');
            } catch (_e) {
                alertService.warning(label + ' — impression impossible (pont ?)');
            } finally {
                o._printing = null;
            }
        },
        onCounterCollectCancel() {
            // Reset per-row guard so the cashier can re-open the modal on
            // the same row if they changed their mind (mid-flow cancel,
            // network hiccup, hardware re-connect, etc.).
            if (this.counterCollectOrder) {
                this.counterCollectOrder._collecting = false;
            }
            this.counterCollectOrder = null;
        },

        // [Wave X X2 P-OWNER 2026-05-21] Ready orders polling for the
        // POS main-page "Prêt à livrer" shortcut.
        //
        // Source: same Vuex action `orderStatusScreenOrder/lists` used by
        // loadActiveOrdersStats (the tracker badge). We filter PREPARED
        // (status=8) AND order_type ∈ {KIOSK, TAKEAWAY} (DELIVERY is the
        // driver flow per Wave O direction — separate driver UI).
        //
        // Polling is piggybacked on _kioskPollTimer (~10-15s) + Echo
        // OrderStatusChanged so the shortcut appears/disappears in
        // near-real-time when an order is bumped on KDS.
        async loadReadyOrders() {
            this.readyOrdersLoading = true;
            try {
                // Partage la requête unique de la journée de service avec loadActiveOrdersStats.
                const res = await this._fetchServiceOrdersOnce();
                const list = (res?.data?.data) || [];
                if (Array.isArray(list)) this.serviceOrders = list;
                this._retenirMetaService(res);
                // [GOAL CAISSE CONTRÔLE 2026-09-02] Le filtre par TYPE de commande a disparu.
                // Il existait parce que le flux amont (borne/à-emporter) n'apportait rien d'autre :
                // le filtre côté client ne retirait donc jamais rien, mais il aurait CACHÉ les
                // commandes comptoir et téléphone du nouveau flux. Une commande prête est une
                // commande prête, quel que soit le canal par lequel elle est entrée. Le
                // remboursement passerelle, lui, reste exclu : il garde souvent son statut cuisine.
                this.readyOrders = list
                    .filter((o) => this.estPretAuComptoir(o))
                    // Plus ancienne d'abord — le caissier écoule d'abord ce qui attend depuis
                    // le plus longtemps. Même tri que kioskCashOrders.
                    .sort((a, b) => new Date(a.created_at) - new Date(b.created_at));
                // [Q10 P-OWNER 2026-05-21] Estampille du rafraîchissement RÉUSSI : le panneau
                // toujours rendu peut dire « Mis à jour il y a Xs ». Liste vide + horodatage frais
                // = période calme ; horodatage qui vieillit = poll mort. Un échec ne réestampille
                // pas, et c'est exactement ce qu'il faut pour que la panne remonte.
                this.lastReadyRefresh = Date.now();
            } catch (_) {
                this.readyOrders = [];
            } finally {
                this.readyOrdersLoading = false;
            }
        },
        // [VG-2026-10-21 M4-106] Livraison non encaissée (paiement à la porte) : la caisse ne la remet pas — le serveur
        // le refuse aussi. Même prédicat que la garde de OrderService::changeStatus.
        livraisonNonEncaissee(order) {
            if (!order || parseInt(order.order_type, 10) !== orderTypeEnum.DELIVERY) return false;
            const paiement = parseInt(order.payment_status ?? 0, 10);
            return paiement === paymentStatusEnum.UNPAID || paiement === paymentStatusEnum.PENDING_COUNTER;
        },
        async markDelivered(order) {
            if (!order || order._delivering) return;
            // [VG-2026-10-21 M4-106] Aussi depuis le tiroir de contrôle (@livrer) : refus avant tout envoi.
            if (this.livraisonNonEncaissee(order)) {
                return alertService.error("Livraison non encaissée : la remise se fait depuis l'écran du livreur, qui encaisse à la porte et enregistre la vente.");
            }
            order._delivering = true;
            try {
                // Reuse the canonical posOrder/changeStatus action — it
                // builds an Idempotency-Key header per (orderId, status)
                // payload hash, so a double-tap within the same minute
                // replays the cached 2xx (CLAUDE.md §9 Idempotency).
                await this.$store.dispatch('posOrder/changeStatus', {
                    id: order.id,
                    status: orderStatusEnum.DELIVERED,
                });
                await this.loadReadyOrders();
                await this.loadActiveOrdersStats();
                alertService.success(
                    this.$t('label.pos_shortcut_delivered_toast', {
                        order: order.queue_number || order.order_serial_no || order.id,
                    })
                );
            } catch (e) {
                const msg = e?.response?.data?.message || this.$t('message.something_wrong');
                alertService.error(msg);
                order._delivering = false;
            }
        },
        // [HEAL B2-P6-F01 2026-05-26] Open confirm-before-cancel dialog
        // instead of firing the destructive POST directly. Mirrors
        // PosOrdersTrackerComponent.openCancelDialog pattern.
        // [GOAL REMARQUES 2026-10-03 · R-060] Propriétaire : « je veux pas […] mettre la justificatif pour
        // pouvoir annuler directement ». La confirmation reste (Annuler puis « Oui ») ; le motif est
        // PRÉ-REMPLI « Client non venu » (même motif que la croix de la page Encaissement) et reste
        // modifiable. Le focus va sur « Oui », pas dans le champ : rien à taper.
        openCancelKioskCashDialog(order) {
            if (!order || order._canceling) return;
            this.cancelKioskCashDialog = {
                open: true,
                order,
                reason: MOTIF_ANNULATION_PAR_DEFAUT,
                error: '',
                busy: false,
            };
            this.$nextTick(() => {
                try { this.$refs.cancelKioskCashConfirmBtn?.focus(); } catch (_) { /* defensive */ }
            });
        },
        closeCancelKioskCashDialog() {
            if (this.cancelKioskCashDialog.busy) return;
            this.cancelKioskCashDialog = {
                open: false,
                order: null,
                reason: '',
                error: '',
                busy: false,
            };
        },
        // [HEAL B2-P6-F01 2026-05-26] Confirm action — fires the actual
        // backend cancel only after operator typed a reason (≥3 chars).
        // Reason is sent on the POST payload (replacing the previous
        // client-side hardcoded string) so the audit trail captures the
        // real operator motive (NF525-friendly even though /cancel is
        // not itself a fiscal write).
        async confirmCancelKioskCashOrder() {
            const dlg = this.cancelKioskCashDialog;
            if (!dlg.open || !dlg.order || dlg.busy) return;
            // [GOAL REMARQUES 2026-10-03 · R-060] Un motif vide ou trop court ne bloque plus : il retombe
            // sur le motif par défaut (la trace d'audit n'est jamais vide).
            const tape = String(dlg.reason || '').trim();
            const reason = tape.length >= 3 ? tape : MOTIF_ANNULATION_PAR_DEFAUT;
            const order = dlg.order;
            if (order._canceling) return;
            this.cancelKioskCashDialog.busy = true;
            this.cancelKioskCashDialog.error = '';
            order._canceling = true;
            try {
                // [Wave W P-OWNER 2026-05-21] X-Idempotency-Key on cancel
                // endpoint too — same Wave K Z7 IdempotencyKeyMiddleware
                // requirement as /confirm (sibling 422 root-cause caught
                // by advisor review). modeInt 0 is a sentinel here (no
                // payment mode for cancel) so the key stays distinct from
                // any /confirm key on the same order.
                // [Wave X X1 2026-05-21] Inlined the idempotency-key formula
                // (was buildKioskCashIdempotencyKey, removed with the Wave W
                // encaisser modal block — the modal moved to
                // PosCounterCollectModal.vue which owns its own keys).
                const minuteBucket = Math.floor(Date.now() / 60000);
                const idempotencyKey = `pos-counter-collect-${order.id}-0-${minuteBucket}`;
                await axios.post(
                    `admin/pos/counter-collect/${order.id}/cancel`,
                    { reason },
                    { headers: { 'X-Idempotency-Key': idempotencyKey } }
                );
                this.cancelKioskCashDialog.busy = false;
                this.closeCancelKioskCashDialog();
                await this.loadKioskCashOrders();
            } catch (err) {
                this.cancelKioskCashDialog.busy = false;
                order._canceling = false;
                const msg = err?.response?.data?.message || 'Erreur lors de l\'annulation';
                this.cancelKioskCashDialog.error = msg;
                try { alertService.error(msg); } catch (_) { /* defensive */ }
            }
        },
        // [VG-2026-10-21 M4-002] Départ réel d'une livraison (delivery_slot_at du serveur), même texte que le devis.
        departLivraison(o) {
            return livraison.describeOrderDeparture(o);
        },
        formatKioskPrice(amount) {
            return new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' }).format(amount || 0);
        },
        // [VG-2026-10-21 M3-005] Le serveur envoie `order_datetime` PRÉFORMATÉ (AppLibrary::datetime = TIME_FORMAT
        // + ', ' + DATE_FORMAT : « 03:39 PM, 21-10-2026 » ici, « 17:10, 22-10-2026 » en H:i) que `new Date` ne lit
        // pas → « Invalid Date » sur chaque carte « À encaisser ». On lit l'heure murale du serveur telle quelle ;
        // l'ISO de created_at passe par Date ; jamais « Invalid Date » : repli sur la valeur brute lisible.
        formatKioskTime(value) {
            if (value == null || value === '') return '';
            const raw = String(value).trim();
            const pad = (n) => String(n).padStart(2, '0');
            if (!/^\d{4}-\d{2}-\d{2}/.test(raw)) {
                const m = raw.match(/^(\d{1,2}):(\d{2})(?::\d{2})?\s*([AaPp][Mm])?(?=[\s,]|$)/);
                if (m) {
                    let h = Number(m[1]);
                    const min = Number(m[2]);
                    if (m[3]) {
                        const pm = m[3].toUpperCase() === 'PM';
                        if (h === 12) h = pm ? 12 : 0;
                        else if (pm) h += 12;
                    }
                    if (h < 24 && min < 60) return `${pad(h)}:${pad(min)}`;
                }
                return raw;
            }
            const d = new Date(raw);
            if (Number.isNaN(d.getTime())) return raw;
            return d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
        },
        /**
         * [ULTRA-AUDIT 2026-09-26 · P0-18/A2] `queue_number` ("N°A0043") est un compteur
         * QUOTIDIEN par branche (OrderService::allocateQueueNumber — remise à zéro chaque
         * business_date, par conception, PAS un bug). Une commande non encaissée depuis
         * plusieurs jours peut donc rester dans CETTE MÊME file "à encaisser" qu'une commande
         * fraîche portant le numéro court IDENTIQUE — les 5 cartes courtes de ce panneau
         * (`pos-shortcuts__num`) n'affichaient QUE ce numéro, sans date, aucun moyen de les
         * distinguer sans ouvrir chaque commande. Retourne '' pour une commande du jour
         * (cas normal, pas de bruit visuel) ; sinon "jj/mm" pour lever l'ambiguïté.
         *
         * [QA 2026-09-28 P0-18] La règle a été EXTRAITE dans
         * `resources/js/helpers/queueNumberDateBadge.js` pour que l'écran dédié
         * `/admin/encaissement` la partage au lieu d'en recopier une 3e version.
         * Comportement inchangé ; cette méthode reste le point d'entrée du
         * gabarit et de `posShortcutDateBadgeAmbiguity.spec.js`.
         */
        shortcutDateBadge(o) {
            return queueNumberDateBadge(o);
        },
        // ──────────────────────────────────────────────────────────────────
        onlyNumber: function (e) {
            return appService.onlyNumber(e);
        },
        floatNumber: function (e) {
            return appService.floatNumber(e);
        },
        currencyFormat: function (amount, decimal, currency, position) {
            return appService.currencyFormat(amount, decimal, currency, position);
        },
        openCanvas: function (id) {
            return appService.openCanvas(id);
        },
        closeCanvas: function (id) {
            return appService.closeCanvas(id);
        },
        currentParkSnapshot() {
            return {
                lists: this.carts,
                subtotal: this.subtotal,
                discount: this.posDiscount,
                total: (this.subtotal + (Number(this.checkoutProps.form.delivery_charge) || 0)) - this.posDiscount,
                checkout_form: {
                    branch_id: this.checkoutProps.form.branch_id,
                    customer_id: this.checkoutProps.form.customer_id,
                    order_type: this.checkoutProps.form.order_type,
                    dining_table_id: this.checkoutProps.form.dining_table_id,
                    address_id: this.checkoutProps.form.address_id,
                    delivery_charge: this.checkoutProps.form.delivery_charge,
                    delivery_distance_km: this.checkoutProps.form.delivery_distance_km,
                    loyalty_customer_code: this.checkoutProps.form.loyalty_customer_code,
                    // [FIDÉLITÉ CAISSE 2026-08-19] Même raison que le coupon juste en dessous : un
                    // rachat de points absent du snapshot serait perdu à la reprise, et le client
                    // paierait le prix plein après qu'on lui a annoncé sa réduction.
                    loyalty_redeem_points: this.checkoutProps.form.loyalty_redeem_points,
                    // [HEAL P2 2026-07-30] coupon_id manquait au snapshot park → remise
                    // perdue à la reprise (le serveur re-dérive la remise depuis coupon_id).
                    // Parité avec loyalty_customer_code (sérialisé ci-dessus, restauré 2× plus bas).
                    coupon_id: this.checkoutProps.form.coupon_id,
                    pos_payment_method: this.checkoutProps.form.pos_payment_method,
                    pos_payment_note: this.checkoutProps.form.pos_payment_note,
                    pos_customer_name: this.checkoutProps.form.pos_customer_name,
                    pos_customer_phone: this.checkoutProps.form.pos_customer_phone,
                    source: this.checkoutProps.form.source,
                },
                selected_address: this.selectedAddress,
                delivery_inline: {
                    ...this.deliveryInline,
                    suggestions: [],
                    loading: false,
                    activeIdx: -1,
                },
            };
        },
        patchPaymentForm(patch) {
            this.checkoutProps.form = {
                ...this.checkoutProps.form,
                ...patch,
            };
        },
        resetPaymentForm() {
            this.checkoutProps.form = {
                ...this.checkoutProps.form,
                token: "",
                subtotal: null,
                discount: 0,
                delivery_time: null,
                delivery_charge: null,
                delivery_distance_km: null,
                total: 0,
                order_type: orderTypeEnum.TAKEAWAY,
                is_advance_order: isAdvanceOrderEnum.NO,
                source: sourceEnum.POS,
                address_id: null,
                dining_table_id: null,
                coupon_id: null,
                items: [],
                pos_payment_method: posPaymentMethodEnum.CASH,
                pos_payment_note: null,
                pos_customer_name: null,
                // [C4-CAISSE-TELEPHONE 2026-07-07] Réinitialise les champs commande téléphone.
                pos_customer_phone: null,
                phone_order: false,
                // [W4-E5 SCHEDULED 2026-07-20] La programmation ne survit JAMAIS à une
                // commande : retour à ASAP pour le client suivant.
                scheduled_at: null,
                pos_received_amount: null,
                quote_token: null,
                quote_signature: null,
                // [FIDÉLITÉ PANIER 2026-08-19] LE CLIENT NE SURVIT JAMAIS À SA VENTE.
                // On vient d'ouvrir une porte qui ÉCRIT ce champ (rattachement au panier) ;
                // ouvrir un écrivain sans ouvrir l'effaceur, c'est créditer le client précédent
                // sur la vente du suivant — silencieusement, et au détriment des deux.
                loyalty_customer_code: null,
                // Et un rachat de points qui survivrait à sa vente déduirait les points d'un
                // client sur la commande d'un autre : la même faute, en pire (c'est de l'argent).
                loyalty_redeem_points: null,
            };
            this.selectedCustomerLoyalty = { points: null, code: null, loading: false };
            // [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Clear any
            // previously tracked order so the next order:confirmed event
            // captures fresh state. PaymentComponent emits payment-form:reset
            // BEFORE order:confirmed in its success path, so the new order
            // payload arrives at triggerSuccessFlash on the next tick.
            this.currentLoyaltyOrder = null;
        },
        openParkedOrders() {
            this.showParkedOrders = true;
            // [QA 2026-09-28 · P1-04] Ce `.catch(() => {})` avalait la panne en
            // SILENCE : une file non chargée s'affichait comme une file vide. Le
            // panneau a désormais son propre état d'erreur exclusif ; on se contente
            // de ne pas laisser une promesse rejetée non gérée, sans masquer le
            // diagnostic (le composant refetch lui-même via son watch `open`).
            this.$store.dispatch('posParked/fetchList').catch((erreur) => {
                if (typeof console !== 'undefined' && console.warn) {
                    console.warn('[POS] chargement des commandes en attente échoué', erreur);
                }
            });
        },
        async promptParkOrder() {
            if (this.parkingInFlight) {
                return;
            }

            if (!Array.isArray(this.carts) || this.carts.length === 0) {
                alertService.info(this.$t('pos.park_requires_items'));
                return;
            }

            const promptLabel = this.$t('pos.park_label_prompt');
            const label = window.prompt(promptLabel, '');

            if (label === null) {
                return;
            }

            this.parkingInFlight = true;

            try {
                await this.$store.dispatch('posParked/park', {
                    label: label.trim() || null,
                    snapshot: this.currentParkSnapshot(),
                });
                await this.$store.dispatch('posCart/resetCart');
                this.checkoutProps.form.token = "";
                this.selectedAddress = {};
                this.resetDeliveryInline();
                alertService.success(this.$t('pos.park_success'));
            } catch (error) {
                alertService.error(this.$t('pos.park_save_error'));
            } finally {
                this.parkingInFlight = false;
            }
        },
        applyParkedSnapshot(payload) {
            const savedForm = payload?.checkout_form || {};
            const savedOrderType = savedForm.order_type ?? orderTypeEnum.TAKEAWAY;
            const savedCustomerId = savedForm.customer_id ?? null;
            const savedSelectedAddress = savedForm.address_id ? (payload?.selected_address || {}) : {};
            const savedDeliveryInline = payload?.delivery_inline && typeof payload.delivery_inline === 'object'
                ? {
                    ...this.deliveryInline,
                    ...payload.delivery_inline,
                    suggestions: [],
                    loading: false,
                    activeIdx: -1,
                }
                : null;

            this.showParkedOrders = false;
            this.checkoutProps.form.token = "";

            this.$nextTick(() => {
                // [ULTRA-AUDIT 2026-09-26 · A18] Une commande parkée AVANT que Livraison
                // ne soit désactivée ne doit pas la restaurer telle quelle — même garde que
                // Dine-In juste en dessous, sinon elle réapparaît sélectionnée hors du
                // sélecteur (qui, lui, la masque déjà via `deliveryEnabled`).
                // Reprise d'une commande en attente : les champs sont restaurés juste après ; aucun report d'identité entre
                // les deux modes ici (le nom en cours de saisie d'un AUTRE client ne doit pas entrer dans la commande reprise).
                this._sansReportIdentite = true;
                try {
                    if (savedOrderType === orderTypeEnum.DELIVERY && this.deliveryEnabled) {
                        this.deliveryOrder();
                    } else if (savedOrderType === orderTypeEnum.DINING_TABLE && this.dineInEnabled) {
                        this.dineInOrder();
                    } else {
                        this.takeAwayOrder();
                    }
                } finally {
                    this._sansReportIdentite = false;
                }

                this.checkoutProps.form.branch_id = savedForm.branch_id ?? this.checkoutProps.form.branch_id;
                this.checkoutProps.form.customer_id = savedCustomerId;
                this.checkoutProps.form.order_type = savedOrderType;
                this.checkoutProps.form.dining_table_id = savedForm.dining_table_id ?? null;
                this.checkoutProps.form.address_id = savedForm.address_id ?? null;
                this.checkoutProps.form.delivery_charge = savedForm.delivery_charge ?? 0;
                this.checkoutProps.form.delivery_distance_km = savedForm.delivery_distance_km ?? null;
                this.checkoutProps.form.loyalty_customer_code = savedForm.loyalty_customer_code ?? null;
                this.checkoutProps.form.loyalty_redeem_points = savedForm.loyalty_redeem_points ?? null;
                // [HEAL P2 2026-07-30] Restaure le coupon à la reprise (cf. snapshot serialize).
                this.checkoutProps.form.coupon_id = savedForm.coupon_id ?? null;
                this.checkoutProps.form.pos_payment_method = savedForm.pos_payment_method ?? posPaymentMethodEnum.CASH;
                this.checkoutProps.form.pos_payment_note = savedForm.pos_payment_note ?? '';
                this.address.form.user_id = savedCustomerId;
                this.selectedAddress = savedSelectedAddress;

                if (savedDeliveryInline) {
                    this.deliveryInline = savedDeliveryInline;
                } else {
                    this.resetDeliveryInline();
                }

                if (savedCustomerId) {
                    this.clearAddresses = false;
                    this.gettingUserAddress(savedCustomerId);
                    this._loadCustomerLoyalty(savedCustomerId);
                } else {
                    this.clearAddresses = true;
                }
            });
        },
        resetName: function () {
            if (this._debouncedListRefresh && this._debouncedListRefresh.cancel) {
                this._debouncedListRefresh.cancel();
            }
            this.props.search.name = "";
            this.itemList(1, { overlay: false });
        },
        onSearchInput: function (event) {
            this.props.search.name = event.target.value;
            this._debouncedListRefresh();
        },
        onBarcodeScanned: function (code) {
            this.$store.dispatch("item/lookupByBarcode", code).then((item) => {
                if (item) {
                    this.$refs.posItemComponent?.variationModalShow(item);
                } else {
                    alertService.error(this.$t("pos.barcode_not_found", { code }));
                }
            }).catch(() => {
                alertService.error(this.$t("pos.barcode_not_found", { code }));
            });
        },
        onFKeyShortcut: function (idx) {
            const cat = this.categories?.[idx - 1];
            if (!cat) {
                return;
            }
            if (cat.id === 0 || cat.id === "") {
                this.allCategory();
            } else {
                this.setCategory(cat.id);
            }
        },
        selectDiscount(value) {
            this.discountType = value;
        },
        /** Un appui = la remise est appliquée (motif présélectionné si aucun n'est saisi). */
        appliquerRemiseRapide(r) {
            if (!r) return;
            if (this.remiseRapideActive === r.cle) { this.retirerRemise(); return; } // second appui sur la même : on la retire
            this.discountType = r.type;
            this.discount = String(r.valeur);
            if (String(this.discountReason || '').trim().length < 3) this.discountReason = this.motifsRemise[0];
            this.applyDiscount();
        },
        /** Changer le motif d'une remise déjà posée la ré-applique : le motif envoyé au serveur suit l'écran. */
        choisirMotifRemise(m) {
            this.discountReason = m;
            if (this.discountAmountValue > 0) this.applyDiscount();
        },
        retirerRemise() {
            this.discount = null;
            this.discountReason = '';
            // Zéro NUMÉRIQUE dans le panier : « 0.00 » (texte) est « vrai » pour le gabarit, et la ligne « Remise − 0,00 € »
            // restait affichée avec le bloc ouvert.
            this.checkoutProps.form.discount = 0;
            this.checkoutProps.form.discount_reason = null;
            this.$store.dispatch('posCart/discount', 0).then().catch();
            this.discountPanelManual = false;
        },
        /**
         * [EMPORTER ⇄ LIVRAISON 2026-11-18 · propriétaire « passer de emporter à livraison efface ce que j'ai écrit »]
         * Le nom et le téléphone vivent dans deux jeux de champs (à emporter : `pos_customer_*` ; livraison :
         * `deliveryInline.*`). Changer de mode montrait des champs vides : le caissier retapait tout. Ce qui a été
         * saisi d'un côté suit de l'autre — sans jamais écraser ce qui s'y trouve déjà.
         */
        reporterIdentiteVersLivraison() {
            if (this._sansReportIdentite) return;
            const f = this.checkoutProps.form;
            if (!String(this.deliveryInline.name || '').trim() && String(f.pos_customer_name || '').trim()) {
                this.deliveryInline.name = String(f.pos_customer_name).trim();
            }
            if (!String(this.deliveryInline.phone || '').trim() && String(f.pos_customer_phone || '').trim()) {
                this.deliveryInline.phone = String(f.pos_customer_phone).trim();
            }
            // Adresse déjà confirmée avant un aller-retour par « À emporter » : son prix de livraison revient avec elle
            // (aperçu ; le serveur recalcule à l'enregistrement).
            const q = this.deliveryInline.quote;
            if (this.deliveryInline.confirmed && q && q.allowed !== false && q.enabled !== false) {
                f.delivery_charge = Number(q.fee) || 0;
                f.delivery_distance_km = q.distance_km ?? null;
            }
        },
        reporterIdentiteVersComptoir() {
            if (this._sansReportIdentite) return;
            const f = this.checkoutProps.form;
            if (!String(f.pos_customer_name || '').trim() && String(this.deliveryInline.name || '').trim()) {
                f.pos_customer_name = String(this.deliveryInline.name).trim().slice(0, 60);
            }
            if (!String(f.pos_customer_phone || '').trim() && String(this.deliveryInline.phone || '').trim()) {
                f.pos_customer_phone = String(this.deliveryInline.phone).trim();
            }
        },
        search: function () {
            this.itemList(1, { overlay: false });
        },
        allCategory: function () {
            this.props.search.name = "";
            this.props.search.item_category_id = "";
            this.itemList(1, { overlay: false });
        },
        // [2026-05-18 F-4] Toggle the "Toutes les catégories" escape hatch.
        // Showing all does NOT auto-clear the active category selection — the
        // cashier can still keep their current pill active or pick a new one.
        toggleShowAllCategories: function () {
            this.showAllCategories = !this.showAllCategories;
        },
        closeSidebar: function () {
            this.$store.dispatch("globalState/set", { topSidebar: false });
            document?.querySelector(".db-sidebar")?.classList?.add("active");
            document?.querySelector(".db-main")?.classList?.add("expand");
        },
        itemCategories: function (page = 1) {
            // No fullscreen overlay — runs in parallel with itemList on mount; overlay was confusing with menu fetch.
            this.props.search.page = page;
            this.$store.dispatch("posCategory/lists", this.categoryProps).then(() => {}).catch(() => {});
        },
        /**
         * Load POS menu items. Use `{ overlay: false }` for category/search/filter changes so the
         * fullscreen spinner is not shown; the previous grid stays visible until the new list arrives.
         */
        itemList: function (page = 1, opts) {
            const options = opts != null && typeof opts === 'object' ? opts : {};
            const showOverlay = options.overlay !== false;

            if (showOverlay) {
                this.loading.isActive = true;
            }

            this._itemListFetchDepth = (this._itemListFetchDepth || 0) + 1;
            this.posItemsFetchPending = true;

            this.props.search.page = page;

            const finish = () => {
                this._itemListFetchDepth = Math.max(0, (this._itemListFetchDepth || 1) - 1);
                if (this._itemListFetchDepth === 0) {
                    this.posItemsFetchPending = false;
                }
                if (showOverlay) {
                    this.loading.isActive = false;
                }
            };

            this.$store.dispatch("item/lists", this.props.search).then(() => {
                finish();
            }).catch(() => {
                finish();
            });
        },
        setCategory: function (id) {
            this.props.search.name = "";
            this.props.search.item_category_id = id;
            this.itemList(1, { overlay: false });
        },
        // [POS-CATEGORY-FIRST 2026-06-23 /goal] After a cart line is taken from
        // a category, auto-return to the category grid hub so the cashier picks
        // the next category fresh ("redirigé directement vers toutes les
        // catégories après chaque prise de commande"). Fired by ItemComponent's
        // `item:added` event — the single add funnel for BOTH simple items and
        // the (frozen) Vanilla wizard. Edits (replaceCartLine) do NOT emit, so
        // editing a line keeps the cashier in place.
        //
        // [W5-PERF §5.2 2026-07-06] SANS refetch systématique : l'ancien
        // `allCategory()` re-GETait `/api/admin/item` COMPLET après CHAQUE
        // article ajouté (mesuré 1 GET + re-render par ajout) alors que le hub
        // n'affiche que les tuiles catégories (`posCategory/lists`) — les items
        // sont déjà dans le store et chaque drill-in de catégorie refetch de
        // toute façon (setCategory). On ne garde qu'un refetch de resync AU
        // PLUS 1/60 s ; les événements stock réels restent servis en push par
        // _onCatalogChanged / _onItemAvailabilityChanged (inchangés).
        onProductAddedReturnToCategories: function () {
            this.props.search.name = "";
            this.props.search.item_category_id = "";
            const now = Date.now();
            if (now - (this._lastPostAddCatalogRefetchAt || 0) >= 60000) {
                this._lastPostAddCatalogRefetchAt = now;
                this.itemList(1, { overlay: false });
            }
        },
        cartQuantityUp: function (id, e) {
            // [V4 FIX] e.target.value is always a string from DOM input; parseInt before storing
            // to avoid string quantity being stored in Vuex (e.g. "3" instead of 3).
            var qty = parseInt(e.target.value, 10);
            if (!isNaN(qty) && qty > 0) {
                this.$store.dispatch('posCart/quantity', { id: id, status: qty }).then().catch();
            }
        },
        cartQuantityIncrement: function (id) {
            this.$store.dispatch('posCart/quantity', { id: id, status: "increment" }).then().catch();
        },
        cartQuantityDecrement: function (id) {
            this.$store.dispatch('posCart/quantity', { id: id, status: "decrement" }).then().catch();
        },
        deleteCartItem: function (id) {
            this.$store.dispatch('posCart/deleteCartItem', { id: id, status: "decrement" }).then().catch();
        },
        // [POS-V4-CASHIER-OPS 2026-05-02] Cancel the most recently added cart line.
        // Reuses the existing deleteCartItem mutation; no new store contract needed.
        cancelLastCartLine: function () {
            const lines = this.$store.getters['posCart/lists'] || [];
            if (lines.length === 0) {
                return;
            }
            const lastIndex = lines.length - 1;
            const lastLine = lines[lastIndex];
            this.$store.dispatch('posCart/deleteCartItem', { id: lastIndex, status: 'decrement' })
                .then(() => {
                    const label = (lastLine && lastLine.name) ? lastLine.name : '';
                    alertService.info(label
                        ? this.$t('pos.cancel_last_line_done_named', { name: label })
                        : this.$t('pos.cancel_last_line_done'));
                })
                .catch(() => {
                    alertService.error(this.$t('pos.cancel_last_line_error'));
                });
        },
        // [POS-V4-CASHIER-OPS 2026-05-02] No-sale / open drawer.
        // No order is created. Backend audit trail comes from the hardware
        // bridge (reportHardwareEvent) — we don't double-log here. We also
        // surface a tiny success/info toast so the cashier sees feedback even
        // when the dev stub returns immediately.
        triggerNoSaleOpenDrawer: async function () {
            if (this.noSaleBusy) {
                return;
            }
            this.noSaleBusy = true;
            try {
                // [P1-1 AUDIT CAISSIER 2026-08-01] L'ouverture « sans vente » du tiroir est LE
                // vecteur de détournement d'une caisse. L'UI promettait « Action tracée » alors
                // que ce geste était 100 % CLIENT : rien n'était écrit (0 mouvement, 0 ligne
                // d'audit). L'endpoint qui trace existait pourtant déjà — POST
                // /admin/pos/cash-drawer/open écrit un mouvement TYPE_DRAWER_OPEN (montant 0)
                // rattaché à la session ouverte, donc à la chaîne d'audit NF525. On l'appelle
                // désormais : la promesse affichée devient vraie.
                //
                // [Root cause 2026-09-17, capture propriétaire "tiroir ouvert mais non
                // enregistré"] Ordre INVERSÉ par rapport à avant : on ouvre le tiroir
                // D'ABORD via le pont local (kioskHardwareOpenDrawer, seul moyen fiable
                // — le serveur Laravel tourne sur un VPS distinct du PC caisse, sa propre
                // tentative TCP directe ne peut jamais aboutir), PUIS on rapporte au
                // serveur ce qui vient d'être réellement constaté. Avant ce correctif, le
                // serveur décidait seul de "traced" via sa sonde matérielle vouée à
                // l'échec sur cette topologie — donc toujours non tracé, même quand le
                // tiroir s'ouvrait vraiment.
                const result = await Promise.resolve(kioskHardwareOpenDrawer());
                const clientOpened = !(result && result.ok === false);
                if (!clientOpened) {
                    alertService.error(this.$t('pos.no_sale_error'));
                    return;
                }

                let traced = false;
                try {
                    // [AUDIT CAISSE 2026-09-29 · P1] `cash-drawer/open` figure dans
                    // config('idempotency.required_routes') : sans en-tête, 422 « Header
                    // X-Idempotency-Key requis » → `traced` restait faux, toast rouge à
                    // CHAQUE ouverture sans vente, et AUCUN CashMovement DRAWER_OPEN écrit —
                    // le vecteur de détournement le plus direct d'une caisse n'était pas
                    // journalisé, alors que le commentaire ci-dessus promettait l'inverse.
                    // Clé FRAÎCHE par geste : chaque ouverture est un événement réel à tracer
                    // (une clé fixe ferait rejouer la première trace au lieu d'en écrire une).
                    const { data } = await axios.post('admin/pos/cash-drawer/open', { client_opened: true }, {
                        headers: { 'X-Idempotency-Key': 'nosale-' + Date.now() + '-' + Math.random().toString(36).slice(2, 8) },
                    });
                    traced = !!(data && (data.status === true || data.success === true));
                } catch (_e) {
                    traced = false;
                }

                if (traced) {
                    alertService.info(this.$t('pos.no_sale_done'));
                } else {
                    // Le tiroir s'est ouvert mais la trace n'est PAS partie : on ne laisse
                    // JAMAIS croire au caissier que le geste est journalisé.
                    alertService.error(this.$t('pos.no_sale_untraced'));
                }
            } catch (e) {
                alertService.error(this.$t('pos.no_sale_error'));
            } finally {
                this.noSaleBusy = false;
            }
        },
        applyDiscount: function () {
            // [POS-9.1.1] Require motif for any non-zero discount; surface server permission gate.
            const hasDiscount = this.discount && parseFloat(this.discount) > 0;
            if (hasDiscount) {
                const reason = (this.discountReason || '').trim();
                if (reason.length < 3) {
                    return alertService.error(this.$t('message.discount_reason_required') || 'A reason is required for any POS discount (min 3 characters).');
                }
                this.checkoutProps.form.discount_reason = reason;
            } else {
                this.checkoutProps.form.discount_reason = null;
            }

            if (this.discountType == discountTypeEnum.FIXED) {
                if (this.subtotal < this.discount) {
                    return alertService.error(this.$t('message.discount_fixed_error_message'));
                } else {
                    this.checkoutProps.form.discount = parseFloat(+this.discount).toFixed(this.setting.site_digit_after_decimal_point);
                    this.$store.dispatch('posCart/discount', this.checkoutProps.form.discount).then().catch();
                }

            } else {
                if (this.discount > 100) {
                    return alertService.error(this.$t('message.discount_error_message'));
                } else if (parseFloat(this.discount) > 10 && !this.peutRemiseAuDela10) {
                    // Miroir du gate serveur : on refuse ICI, avant que le prix soit annoncé.
                    return alertService.error(
                        'Remise au-delà de 10 % : demande la validation d\'un responsable. '
                        + 'Applique au plus 10 %, ou fais valider par un responsable.'
                    );
                } else {

                    this.checkoutProps.form.discount = parseFloat((this.subtotal * this.discount) / 100).toFixed(this.setting.site_digit_after_decimal_point);
                    this.$store.dispatch('posCart/discount', this.checkoutProps.form.discount).then().catch();

                }
            }
        },
        // [AUDIT ABUSIF 2026-11-06 · W1-P1-01 + ADV2] UNE clé d'idempotence par PANIER non encore enregistré, pour chaque voie
        // d'envoi (encaissement, commande téléphone, livraison). Réponse perdue (vente créée et fiscalisée côté serveur, « réseau
        // coupé » en caisse) puis nouvel essai : même clé → le serveur rejoue la première vente ou refuse le doublon (409) ;
        // avant, une clé neuve à chaque essai créait une 2ᵉ vente. Empreinte = lignes + mode + table + client + voie, 15 min.
        // Oubliée dès que le panier se vide (vente réussie ou abandon) : deux clients au même panier ne sont jamais confondus.
        cleStablePourPanier: function (voie, branchId) {
            const f = this.checkoutProps.form;
            const empreinte = JSON.stringify([
                voie,
                (this.carts || []).map((c) => [c.item_id ?? c.id, c.quantity, c.item_variations, c.item_extras, c.item_addons, c.instruction, c.total_price ?? c.price]),
                f.order_type, f.dining_table_id ?? null, f.customer_id ?? null,
            ]);
            // [AUDIT ABUSIF tour 2] Gardée aussi dans le stockage du navigateur, avec la MÊME durée que le panier (2 h,
            // posCart.js) : après un rechargement (F5) suivant une coupure, la clé en mémoire était perdue alors que le
            // panier revenait — une 2ᵉ vente fiscale passait. La fenêtre de 15 min (2ᵉ vente au-delà) est alignée aussi.
            let prec = this._cleEncaissement;
            if (!prec) {
                try { prec = JSON.parse(window.localStorage.getItem('pos.cle-encaissement') || 'null'); } catch (_) { prec = null; }
            }
            const reprise = prec && prec.empreinte === empreinte && (Date.now() - prec.at) < 2 * 60 * 60 * 1000;
            const cle = reprise ? prec.cle : `${Date.now()}_${Math.random().toString(36).substr(2, 9)}_${branchId}`;
            this._cleEncaissement = { empreinte, cle, at: reprise ? prec.at : Date.now() };
            try { window.localStorage.setItem('pos.cle-encaissement', JSON.stringify(this._cleEncaissement)); } catch (_) { /* stockage plein ou interdit : la clé en mémoire suffit */ }
            return cle;
        },
        resetCart: function () {
            // [UX-RESET-06 2026-07-22] Confirmation 2-taps (non bloquante) : vider tout le panier
            // d'un seul tap = perte destructive sans filet. 1er tap arme, 2e tap dans les 3s exécute.
            if (!this.confirmingReset) {
                if (!this.carts || this.carts.length === 0) { this._doResetCart(); return; }
                this.confirmingReset = true;
                if (this._resetConfirmTimer) clearTimeout(this._resetConfirmTimer);
                this._resetConfirmTimer = setTimeout(() => { this.confirmingReset = false; }, 3000);
                return;
            }
            if (this._resetConfirmTimer) { clearTimeout(this._resetConfirmTimer); this._resetConfirmTimer = null; }
            this.confirmingReset = false;
            this._doResetCart();
        },
        _doResetCart: function () {
            this.$store.dispatch('posCart/resetCart').then(res => {
                this.checkoutProps.form.token = "";
                this.resetDeliveryInline();
                // [LOCK_POS_LOYALTY_REDEEM_UI 2026-05-19 wave-E-1] Clear the
                // tracked order so the main-page loyalty CTA hides until the
                // next order:confirmed event. Mirrors the owner direction
                // "loyalty applies during this order; on completion → reset".
                this.currentLoyaltyOrder = null;
                // [FIDÉLITÉ PANIER 2026-08-19] Vider le panier, c'est abandonner CETTE vente —
                // donc aussi le client qu'on y avait rattaché, et le rachat qu'on y avait posé.
                // Miroir exact de resetPaymentForm.
                this.checkoutProps.form.loyalty_customer_code = null;
                this.checkoutProps.form.loyalty_redeem_points = null;
                this.selectedCustomerLoyalty = { points: null, code: null, loading: false };
                alertService.success(this.$t('message.cart_reset') || 'Panier vidé.');
            }).catch();
        },
        /** Délègue au helper (même formule que store / checkout) */
        bundledLineUnitTotal: function (bundled) {
            return rowUnitBundled(bundled);
        },
        cartVariationEntries: function (cart) {
            return normalizeVariationEntries(cart && cart.item_variations);
        },
        cartExtraEntries: function (cart) {
            return normalizeExtraEntries(cart && cart.item_extras);
        },
        /**
         * [T-PANIER-COMPACT 2026-08-19 · GOAL owner] Composition d'une ligne panier
         * repliée en segments courts : « Viandes: Poulet mariné / Pain: Pain /
         * Crudités: Salade, Tomate, Oignon / Sauce: Algérienne » (4 lignes d'écran)
         * devient « Poulet mariné · STO · Algérienne » (1 ligne). Un RETRAIT
         * (« SANS OIGNON ») reste toujours affiché — voir le helper.
         */
        cartCompactSegments: function (cart) {
            return compactCompositionSegments(cart && cart.cart_display);
        },
        /**
         * [T-PANIER-COMPACT 2026-08-19 · GOAL owner] Extras d'une formule, BOISSON
         * COMPRISE. `menu_extras` ne la contient pas (elle n'existe que dans
         * `instruction`), ce qui rendait impossible la vérification de la boisson
         * au comptoir — défaut prouvé en direct le 2026-08-19.
         */
        cartBundledExtras: function (cart, bundled) {
            return compactBundledExtras(bundled, cart && cart.instruction);
        },
        /** [T-PANIER-COMPACT 2026-08-19] « Menu (Frites + Boisson) » → « Menu ». */
        cartBundledName: function (bundled) {
            return compactBundledName(bundled && bundled.name);
        },
        formatCartVariationSummary: function (cart) {
            const entries = this.cartVariationEntries(cart);
            if (entries.length === 0) return '';

            return entries
                .map((variation) => {
                    const quantity = Math.max(1, parseInt(variation.quantity, 10) || 1);
                    const label = variation.name || variation.variation_name || 'Option';
                    return `${quantity}× ${label}`;
                })
                .join(', ');
        },
        formatCartExtraSummary: function (cart) {
            const entries = this.cartExtraEntries(cart);
            if (entries.length === 0) return '';

            return entries
                .map((extra) => {
                    const quantity = Math.max(1, parseInt(extra.quantity, 10) || 1);
                    return quantity > 1 ? `${quantity}× ${extra.name || 'Extra'}` : (extra.name || 'Extra');
                })
                .join(', ');
        },
        parseManualSupplementAmount: function (raw) {
            const normalized = String(raw ?? '').trim().replace(',', '.');
            const value = Number(normalized);
            return Number.isFinite(value) ? Math.round(value * 100) / 100 : NaN;
        },
        resetManualSupplement: function () {
            this.manualSupplement = { open: false, label: '', amount: '', editIndex: null, error: '' };
        },
        openManualSupplement: function (index = null) {
            const existing = index === null ? null : this.carts[index];
            this.manualSupplement = {
                open: true,
                label: existing?.manual_label || '',
                amount: existing?.manual_amount == null ? '' : String(existing.manual_amount).replace('.', ','),
                editIndex: existing ? index : null,
                error: '',
            };
        },
        /** [GOAL REMARQUES 2026-10-03 · R-038] Le panier ne contient-il AUCUN produit catalogue ? */
        panierSansProduit: function () {
            return !(this.carts || []).some((l) => l && l.line_type !== 'manual_supplement');
        },
        saveManualSupplement: function () {
            // [GOAL REMARQUES 2026-10-03 · R-038 · Codex P1-19] Un supplément libre COMPLÈTE une commande :
            // sans aucun produit au panier, il ferait une vente « Supplément — X » toute seule. Refusé.
            if (this.manualSupplement.editIndex === null && this.panierSansProduit()) {
                this.manualSupplement.error = MESSAGE_SUPPLEMENT_SANS_PRODUIT;
                return;
            }
            const amount = this.parseManualSupplementAmount(this.manualSupplement.amount);
            if (!Number.isFinite(amount) || amount <= 0 || amount > 100) {
                this.manualSupplement.error = 'Saisissez un montant entre 0,01 € et 100,00 €.';
                return;
            }
            const line = {
                line_type: 'manual_supplement',
                manual_label: String(this.manualSupplement.label || '').trim(),
                manual_amount: amount,
                name: String(this.manualSupplement.label || '').trim() || 'Supplément',
                item_id: null,
                quantity: 1,
                discount: 0,
                convert_price: amount,
                item_variations: [],
                item_extras: [],
                item_variation_total: 0,
                item_extra_total: 0,
                instruction: '',
                pos_line_addons: [],
                cart_display: 'Supplément libre',
            };
            const editIndex = this.manualSupplement.editIndex;
            const action = editIndex === null
                ? this.$store.dispatch('posCart/lists', [line])
                : this.$store.dispatch('posCart/replaceCartLine', { index: editIndex, item: line });
            action.then(() => this.resetManualSupplement()).catch(() => {
                this.manualSupplement.error = 'Impossible de mettre à jour le supplément.';
            });
        },
        /** 'YYYY-MM-DD' du fuseau LOCAL (toISOString() renverrait la veille en UTC+X). */
        _posLocalDateIso: function (date) {
            const pad = (n) => String(n).padStart(2, '0');
            return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
        },
        /**
         * Jour implicite pour une heure « HH:MM » : aujourd'hui, ou demain si cette
         * heure est déjà passée. Cf. commentaire du setter scheduledTimeLocal.
         */
        _posResolveScheduledDay: function (hhmm) {
            const now = new Date();
            const parts = String(hhmm).split(':');
            const h = parseInt(parts[0], 10) || 0;
            const m = parseInt(parts[1], 10) || 0;
            const target = new Date(now.getFullYear(), now.getMonth(), now.getDate(), h, m, 0, 0);
            if (target.getTime() <= now.getTime()) {
                target.setDate(target.getDate() + 1);
            }
            return this._posLocalDateIso(target);
        },
        /** Raccourci « dans N minutes », arrondi aux 5 min supérieures. */
        scheduleIn: function (minutes) {
            const t = new Date(Date.now() + minutes * 60000);
            t.setSeconds(0, 0);
            const rest = t.getMinutes() % 5;
            if (rest !== 0) t.setMinutes(t.getMinutes() + (5 - rest));
            const pad = (n) => String(n).padStart(2, '0');
            this.checkoutProps.form.scheduled_at =
                `${this._posLocalDateIso(t)} ${pad(t.getHours())}:${pad(t.getMinutes())}:00`;
        },
        /** Repasse en « tout de suite » et referme le sélecteur de jour. */
        clearScheduled: function () {
            this.checkoutProps.form.scheduled_at = null;
            this.scheduledDatePickerOpen = false;
        },
        /**
         * [GOAL WIZARD-CAISSE 2026-08-28 · owner] Duplique une ligne du panier :
         * rouvre le wizard PRÉ-REMPLI avec la composition existante, mais en mode
         * AJOUT — la ligne d'origine est conservée telle quelle et la validation
         * crée une seconde ligne.
         *
         * Cas d'usage donné par le propriétaire : « deux fois le même sandwich,
         * juste la sauce qui change ». Le « + » du panier ne convenait pas : il
         * incrémente la quantité d'UNE ligne, donc les deux exemplaires partagent
         * forcément la même composition.
         *
         * Aucune mécanique nouvelle : `openEditFromCart(line, null)` recharge la
         * composition puis laisse `editingCartIndex` à null, et `addToCart()`
         * bascule alors sur son chemin d'ajout (cf. ItemComponent.addToCart).
         */
        duplicateCartLine: function (index) {
            this.editCartLine(index, { duplicate: true });
        },
        editCartLine: function (index, options) {
            const line = this.carts[index];
            if (!line) return;
            if (line.line_type === 'manual_supplement') {
                this.openManualSupplement(index);
                return;
            }
            const duplicate = !!(options && options.duplicate);
            const doEdit = () => {
                const host = this.$refs.posItemComponent;
                if (host && typeof host.openEditFromCart === 'function') {
                    // index null ⇒ le wizard ajoutera une ligne au lieu de remplacer.
                    // [VG-2026-10-21 C4] { newLine } : cette copie n'est pas fusionnée à l'original (sinon 1 ligne × 2, non ajustable).
                    if (duplicate) {
                        host.openEditFromCart(line, null, { newLine: true });
                    } else {
                        host.openEditFromCart(line, index);
                    }
                    return true;
                }
                return false;
            };
            // Chemin rapide : le wizard-host (ItemComponent) est déjà monté (vue produits).
            if (doEdit()) return;
            // [owner 2026-07-07 FIX #8] Après un ajout, la caisse revient au HUB
            // catégories (onProductAddedReturnToCategories) où ItemComponent n'est PAS
            // monté (showCategoryGrid). `$refs.posItemComponent` était alors undefined →
            // l'ancien editCartLine faisait un `return` silencieux → le bouton « Modifier »
            // « ne faisait rien ». On rebascule sur la catégorie de l'article (ou une
            // recherche par nom en repli) pour MONTER le host, puis on édite dès qu'il
            // est prêt (poll — tolère le fetch itemList / le SkeletonGrid transitoire).
            const catalog = this.$store.getters['item/lists'] || [];
            const item = catalog.find((i) => String(i.id) === String(line.item_id));
            if (item && item.item_category_id) {
                this.setCategory(item.item_category_id);
            } else {
                this.props.search.name = line.name || '';
                this.itemList(1, { overlay: false });
            }
            let tries = 0;
            const tick = () => {
                if (doEdit()) return;
                if (tries++ >= 50) return; // ~5 s garde-fou
                setTimeout(tick, 100);
            };
            this.$nextTick(tick);
        },
        /** Construit un item commande POS (principal ou addon) pour le JSON checkout */
        buildPosCheckoutOrderRow: function (row, quantity, lineTotal) {
            if (row.line_type === 'manual_supplement') {
                return {
                    line_type: 'manual_supplement',
                    manual_label: String(row.manual_label || '').trim(),
                    manual_amount: Number(row.manual_amount),
                    quantity: quantity,
                };
            }
            const item_variations = this.cartVariationEntries(row).map((variation) => ({
                id: normalizeId(variation.id) || variation.id,
                item_id: row.item_id,
                item_attribute_id: normalizeId(variation.item_attribute_id),
                variation_name: variation.variation_name,
                name: variation.name,
                quantity: Math.max(1, parseInt(variation.quantity, 10) || 1),
            }));

            const item_extras = this.cartExtraEntries(row).map((extra) => ({
                id: normalizeId(extra.id) || extra.id,
                item_id: row.item_id,
                name: extra.name || undefined,
                quantity: Math.max(1, parseInt(extra.quantity, 10) || 1),
            }));
            // [GOAL CAISSE/CUISINE #5 2026-10-02] « Offert » : on n'envoie QUE des ids et une quantité.
            // Jamais de prix (le backend ignore tout montant client) : PricingService reste la source de
            // vérité, il ne voit pas ces extras dans `item_extras` donc les facture 0.
            const item_extras_offered = normalizeExtraEntries(row.item_extras_offered).map((extra) => ({
                id: normalizeId(extra.id) || extra.id,
                quantity: Math.max(1, parseInt(extra.quantity, 10) || 1),
            }));
            return {
                item_id: row.item_id,
                item_price: row.convert_price,
                branch_id: this.checkoutProps.form.branch_id,
                instruction: row.instruction || '',
                quantity: quantity,
                discount: row.discount || 0,
                total_price: lineTotal,
                item_variation_total: row.item_variation_total,
                item_extra_total: row.item_extra_total,
                item_variations: item_variations,
                item_extras: item_extras,
                ...(item_extras_offered.length > 0 ? { item_extras_offered: item_extras_offered } : {}),
            };
        },
        /** [GOAL #5 2026-10-02] Extras payants ou offerts d'une ligne, avec leur état « Offert ». */
        cartOfferableExtras: function (cart) {
            const offered = normalizeExtraEntries(cart && cart.item_extras_offered).map((e) => ({ ...e, offered: true }));
            const paid = normalizeExtraEntries(cart && cart.item_extras)
                .filter((e) => parseFloat(e.unit_price) > 0)
                .map((e) => ({ ...e, offered: false }));
            return [...paid, ...offered];
        },
        /** [GOAL REMARQUES 2026-10-03 · R-041] Options payantes ou offertes d'une ligne FORMULE. */
        addonOfferableExtras: function (bundled) {
            return this.cartOfferableExtras(bundled);
        },
        toggleAddonExtraOffered: function (index, addonIndex, extra) {
            this.$store.dispatch('posCart/toggleAddonExtraOffered', { index: index, addonIndex: addonIndex, extraId: extra.id });
        },
        toggleExtraOffered: function (index, extra) {
            this.$store.dispatch('posCart/toggleExtraOffered', { index: index, extraId: extra.id });
        },
        /**
         * [C4-CAISSE-TELEPHONE 2026-07-07] Sérialise le panier (principaux + addons bundle) au
         * format JSON attendu par POST /admin/pos. Extrait d'orderSubmit pour être réutilisé par
         * phoneOrderSubmit sans dupliquer la logique de construction des lignes.
         */
        buildFormItemsJson: function () {
            const rows = [];
            _.forEach(this.carts, (item) => {
                const mainQty = parsePositiveInt(item.quantity, 1);
                const mainLineTotal = mainOrderLineTotal(item, mainQty);
                rows.push(this.buildPosCheckoutOrderRow(item, mainQty, mainLineTotal));

                const addons = Array.isArray(item.pos_line_addons) ? item.pos_line_addons : [];
                _.forEach(addons, (b) => {
                    // [C2 FIX] Skip bundled addons with no resolvable item_id to avoid backend 422
                    if (b.item_id == null) {
                        console.warn('[POS] Bundled addon skipped — item_id is null/undefined:', b);
                        return;
                    }
                    const { orderQty, lineTotal } = bundledOrderQuantityAndTotal(b, mainQty);
                    rows.push(this.buildPosCheckoutOrderRow(b, orderQty, lineTotal));
                });
            });
            return JSON.stringify(rows);
        },
        quotePosCartForPayment: async function () {
            const fresh = {
                ...this.checkoutProps.form,
                discount: Number(this.posDiscount) || 0,
                delivery_charge: Number(this.checkoutProps.form.delivery_charge) || 0,
                items: this.buildFormItemsJson(),
            };
            delete fresh.quote_token;
            delete fresh.quote_signature;
            const response = await axios.post('admin/pos/quote', fresh);
            const quote = response?.data?.data;
            if (!quote || quote.total_ttc === undefined || !quote.quote_token || !quote.signature) {
                throw new Error('Réponse de devis invalide.');
            }
            this.patchPaymentForm({
                items: fresh.items,
                quote_token: quote.quote_token,
                quote_signature: quote.signature,
                subtotal: quote.subtotal,
                discount: quote.discount,
                delivery_charge: quote.delivery_charge,
                total: quote.total_ttc,
            });
            return quote;
        },
        /**
         * [C4-CAISSE-TELEPHONE 2026-07-07] Mode « Commande téléphone ».
         *
         * Le caissier prend une commande par téléphone : elle est ENREGISTRÉE + envoyée en cuisine
         * à l'avance, mais N'EST PAS encaissée maintenant. Le paiement est DIFFÉRÉ jusqu'à ce que le
         * client vienne la chercher (encaissement au comptoir via la file « à encaisser » existante).
         *
         * Contrairement à orderSubmit (qui ouvre la modale de paiement PaymentComponent frozen), on
         * soumet DIRECTEMENT au backend avec les marqueurs différés — aucune saisie de paiement :
         *   - pos_payment_method = COUNTER_DEFERRED (le serveur le confirme de toute façon)
         *   - phone_order = 1  → OrderService pose PENDING_COUNTER + COUNTER_DEFERRED + CASH_ON_DELIVERY,
         *                        source_surface='phone', auto-accept + board-release cuisine, PAS de
         *                        fiscal_sequence_no (alloué à l'encaissement, NF525 §8).
         * Le total/subtotal/discount sont retirés du payload (SSOT serveur, cf. PaymentComponent:896).
         */
        phoneOrderSubmit: async function () {
            if (this.phoneOrderSubmitting) return;
            if (!this.carts || this.carts.length === 0) {
                return alertService.error(this.$t("message.cart_is_empty") || "Le panier est vide.");
            }
            // [GOAL REMARQUES 2026-10-03 · revue vague 3 · P2-4] Même garde que l'ajout (R-038) : un produit
            // supprimé APRÈS le supplément libre laissait partir une commande faite de suppléments seuls.
            if (this.panierSansProduit()) {
                return alertService.error(MESSAGE_SUPPLEMENT_SANS_PRODUIT);
            }
            // [VG-2026-10-21 M4-101] En mode LIVRAISON, ce bouton réécrivait en silence la commande en « à emporter »,
            // client de passage, sans adresse ni frais (#8136 : 1,00 € au lieu de 4,90 €, succès affiché, jamais livrée).
            // Une livraison payée à la porte prise par téléphone n'est pas un parcours prévu (docs/LIVRAISON.md : file
            // « À encaisser », purge « client non venu » et cuisine ne la connaissent pas) → refus AVANT tout envoi.
            if (this.checkoutProps.form.order_type === orderTypeEnum.DELIVERY) {
                return alertService.error("Commande téléphone impossible en livraison : elle partirait « à emporter », sans adresse ni frais. Pour une livraison, utilisez « Commande livraison » (payée à la porte) ou « Commande » (payée à la caisse).");
            }

            this.phoneOrderSubmitting = true;
            this.loading.isActive = true;
            try {
                // Client comptoir (walk-in) requis comme pour un emporter caisse.
                if (!this.checkoutProps.form.customer_id) {
                    await this.ensureCustomersHydratedForCheckout();
                    const walkInReady = await this.ensureWalkInCustomer();
                    if (!walkInReady) {
                        return alertService.error('Client comptoir indisponible. Rechargez la caisse puis réessayez.');
                    }
                }

                const _branchId = this.checkoutProps.form.branch_id;
                if (_branchId == null || _branchId === '' || _branchId === 0) {
                    return alertService.error(this.$t("message.branch_required") || "Branche requise pour valider la commande.");
                }

                // Une commande téléphone est un retrait (emporter) : jamais sur-place/livraison.
                const token = this.checkoutProps.form.token || this.nextDailySequenceToken();
                const itemsJson = this.buildFormItemsJson();
                const discount = Number(this.posDiscount) || 0;
                const couponId = this.checkoutProps.form.coupon_id || null;

                // [SSOT] Un ordre POS DOIT porter un devis scellé (OrderQuoteService::sealForCommit
                // exige quote_token + quote_signature pour la surface 'pos', sinon 401). On demande
                // un devis COURANT pour ce panier (le serveur reste seul maître du prix).
                const quoteRes = await axios.post('admin/pos/quote', {
                    branch_id: _branchId,
                    customer_id: this.checkoutProps.form.customer_id,
                    coupon_id: couponId,
                    discount,
                    order_type: orderTypeEnum.TAKEAWAY,
                    source: sourceEnum.POS,
                    pos_payment_method: posPaymentMethodEnum.COUNTER_DEFERRED,
                    // [FIDÉLITÉ CAISSE 2026-08-19] LE DEVIS ET LA COMMANDE DOIVENT PORTER LES
                    // MÊMES CHAMPS. Le rachat de points change le total ; s'il manque ici, le
                    // devis annonce le prix plein, la création applique la réduction, et le sceau
                    // rejette la vente (« total does not match ») devant un client au téléphone.
                    loyalty_customer_code: this.checkoutProps.form.loyalty_customer_code || null,
                    loyalty_redeem_points: this.checkoutProps.form.loyalty_redeem_points || null,
                    items: itemsJson,
                });
                const quote = quoteRes?.data?.data;
                if (!quote || !quote.quote_token || !quote.signature) {
                    return alertService.error('Impossible de calculer le tarif de la commande. Réessayez.');
                }

                const payload = {
                    token,
                    customer_id: this.checkoutProps.form.customer_id,
                    branch_id: _branchId,
                    discount,
                    discount_reason: this.checkoutProps.form.discount_reason || null,
                    order_type: orderTypeEnum.TAKEAWAY,
                    is_advance_order: isAdvanceOrderEnum.NO,
                    source: sourceEnum.POS,
                    coupon_id: couponId,
                    items: itemsJson,
                    // Différé : aucune saisie paiement. Le serveur force COUNTER_DEFERRED.
                    pos_payment_method: posPaymentMethodEnum.COUNTER_DEFERRED,
                    pos_received_amount: null,
                    pos_customer_name: (this.checkoutProps.form.pos_customer_name || '').trim() || null,
                    pos_customer_phone: (this.checkoutProps.form.pos_customer_phone || '').trim() || null,
                    // [FIDÉLITÉ PANIER 2026-08-19] La commande téléphone construit son PROPRE
                    // payload et omettait ce champ — un habitué qui commande par téléphone ne
                    // pouvait donc JAMAIS cumuler, même une fois la porte du comptoir ouverte.
                    // Le « jumeau oublié » du chemin principal (PaymentComponent le transmet, lui,
                    // par le spread de currentFormSnapshot).
                    loyalty_customer_code: this.checkoutProps.form.loyalty_customer_code || null,
                    loyalty_redeem_points: this.checkoutProps.form.loyalty_redeem_points || null,
                    // [W4-E5 SCHEDULED 2026-07-20] Commande téléphone programmée : datetime
                    // cible "Y-m-d H:i:s" (null = ASAP), validée serveur (min lead cuisine).
                    scheduled_at: this.checkoutProps.form.scheduled_at || null,
                    // Devis scellé (SSOT serveur — total recalculé et comparé au devis).
                    quote_token: quote.quote_token,
                    quote_signature: quote.signature,
                    // Signaux de différé côté serveur (double ceinture).
                    phone_order: true,
                    defer_to_counter: true,
                    // [AUDIT ABUSIF 2026-11-06 · ADV2] même clé stable que l'encaissement (réponse perdue = jamais deux commandes)
                    idempotency_key: this.cleStablePourPanier('telephone', _branchId),
                };

                const orderResponse = await this.$store.dispatch('posOrder/save', payload);
                const createdOrderId = parseInt(orderResponse?.data?.data?.id, 10);
                if (this.voiceOrderSelectedCallId && Number.isFinite(createdOrderId) && createdOrderId > 0) {
                    this.persistPendingVoiceOrderLink(this.voiceOrderSelectedCallId, createdOrderId);
                    this.scheduleVoiceOrderLinkRetry(100);
                }

                // Succès : vider le panier + rafraîchir la file « à encaisser » (la commande y apparaît).
                alertService.success(this.$t('label.pos_phone_order_success'));
                try { await this.$store.dispatch('posCart/resetCart'); } catch (_e) { /* defensive */ }
                this.checkoutProps.form.pos_customer_name = '';
                this.checkoutProps.form.pos_customer_phone = '';
                // [W4-E5 SCHEDULED 2026-07-20] Ne pas laisser fuiter la programmation
                // vers la commande suivante (miroir resetPaymentForm).
                this.checkoutProps.form.scheduled_at = null;
                this.checkoutProps.form.token = '';
                // [FIDÉLITÉ PANIER 2026-08-19] Même règle que resetPaymentForm : le client ne
                // survit pas à sa vente, sinon l'appel téléphonique suivant hérite du précédent.
                this.checkoutProps.form.loyalty_customer_code = null;
                this.checkoutProps.form.loyalty_redeem_points = null;
                this.selectedCustomerLoyalty = { points: null, code: null, loading: false };
                await this.loadKioskCashOrders();
            } catch (err) {
                const msg = err?.response?.data?.message
                    || err?.message
                    || 'Erreur lors de l\'enregistrement de la commande téléphone.';
                alertService.error(msg);
            } finally {
                this.phoneOrderSubmitting = false;
                this.loading.isActive = false;
            }
        },
        /**
         * [CAISSE 2026-10-23 · demande propriétaire] « Commande livraison » : le caissier a pris une livraison par téléphone.
         * Elle est ENREGISTRÉE (adresse + téléphone du client) et envoyée en cuisine, mais PAS encaissée ici : le livreur
         * encaisse à la porte et la remise scelle la vente (OrderService::deliveryBoyOrderChangeStatus, numéro fiscal à ce
         * moment-là). Contrairement à phoneOrderSubmit, la commande RESTE une livraison (adresse, frais) ; le prix, lui,
         * reste calculé par le serveur (devis scellé). Marqueur serveur `delivery_door_payment` — jamais `phone_order`, que
         * la purge « client non venu » annulerait.
         */
        deliveryOrderSubmit: async function () {
            if (this.deliveryOrderSubmitting) return;
            if (!this.carts || this.carts.length === 0) {
                return alertService.error(this.$t("message.cart_is_empty") || "Le panier est vide.");
            }
            if (this.panierSansProduit()) {
                return alertService.error(MESSAGE_SUPPLEMENT_SANS_PRODUIT);
            }
            if (this.checkoutProps.form.order_type !== orderTypeEnum.DELIVERY) {
                return alertService.error('Choisissez d\'abord « Livraison ».');
            }
            // Le livreur appellera le client à la porte : sans téléphone, pas de commande (le serveur le refuse aussi).
            const phone = String(this.deliveryInline.phone || this.checkoutProps.form.pos_customer_phone || '').trim();
            if (phone.replace(/\D/g, '').length < 9) {
                // [E2E 2026-10-23 C2-003] Le champ est souvent hors de vue (en-tête du ticket qui défile) : on y amène le caissier.
                this.focusDeliveryPhoneField();
                return alertService.error('Le téléphone du client est nécessaire : le livreur doit pouvoir l\'appeler à la porte.');
            }

            this.deliveryOrderSubmitting = true;
            this.loading.isActive = true;
            try {
                // Client + adresse enregistrés (ou créés depuis le formulaire) ; message clair sinon.
                const addressReady = await this.ensureDeliveryCustomerAndAddress();
                if (!addressReady) {
                    return;
                }

                const _branchId = this.checkoutProps.form.branch_id;
                if (_branchId == null || _branchId === '' || _branchId === 0) {
                    return alertService.error(this.$t("message.branch_required") || "Branche requise pour valider la commande.");
                }

                const firstName = String(this.deliveryInline.name || '').trim().split(' ')[0];
                const token = this.checkoutProps.form.token || firstName || this.nextDailySequenceToken();
                const itemsJson = this.buildFormItemsJson();
                const discount = Number(this.posDiscount) || 0;
                const couponId = this.checkoutProps.form.coupon_id || null;
                const customerName = String(this.deliveryInline.name || this.checkoutProps.form.pos_customer_name || '').trim() || null;

                // Devis scellé : mêmes champs que la commande (le serveur reste seul maître du prix et des frais).
                const quoteRes = await axios.post('admin/pos/quote', {
                    branch_id: _branchId,
                    customer_id: this.checkoutProps.form.customer_id,
                    address_id: this.checkoutProps.form.address_id,
                    coupon_id: couponId,
                    discount,
                    order_type: orderTypeEnum.DELIVERY,
                    source: sourceEnum.POS,
                    pos_payment_method: posPaymentMethodEnum.COUNTER_DEFERRED,
                    delivery_door_payment: true,
                    loyalty_customer_code: this.checkoutProps.form.loyalty_customer_code || null,
                    loyalty_redeem_points: this.checkoutProps.form.loyalty_redeem_points || null,
                    items: itemsJson,
                });
                const quote = quoteRes?.data?.data;
                if (!quote || !quote.quote_token || !quote.signature) {
                    return alertService.error('Impossible de calculer le tarif de la commande. Réessayez.');
                }

                const payload = {
                    token,
                    customer_id: this.checkoutProps.form.customer_id,
                    address_id: this.checkoutProps.form.address_id,
                    branch_id: _branchId,
                    discount,
                    discount_reason: this.checkoutProps.form.discount_reason || null,
                    order_type: orderTypeEnum.DELIVERY,
                    is_advance_order: isAdvanceOrderEnum.NO,
                    source: sourceEnum.POS,
                    coupon_id: couponId,
                    items: itemsJson,
                    // Différé : aucune saisie de paiement ; le livreur encaisse à la porte.
                    pos_payment_method: posPaymentMethodEnum.COUNTER_DEFERRED,
                    pos_received_amount: null,
                    delivery_door_payment: true,
                    pos_customer_name: customerName,
                    pos_customer_phone: phone,
                    loyalty_customer_code: this.checkoutProps.form.loyalty_customer_code || null,
                    loyalty_redeem_points: this.checkoutProps.form.loyalty_redeem_points || null,
                    // « ⏰ Programmer » reste visible en livraison : il ne doit pas être ignoré en silence (même champ que
                    // phoneOrderSubmit ; validé par le serveur, effacé par resetPaymentForm après la commande).
                    scheduled_at: this.checkoutProps.form.scheduled_at || null,
                    quote_token: quote.quote_token,
                    quote_signature: quote.signature,
                    // [AUDIT ABUSIF 2026-11-06 · ADV2] même clé stable que l'encaissement (réponse perdue = jamais deux livraisons)
                    idempotency_key: this.cleStablePourPanier('livraison', _branchId),
                };

                await this.$store.dispatch('posOrder/save', payload);

                const total = Number(quote.total_ttc);
                alertService.success('Livraison enregistrée'
                    + (Number.isFinite(total) ? ' · ' + total.toFixed(2).replace('.', ',') + ' € à encaisser à la porte par le livreur' : ' · à encaisser à la porte par le livreur'));
                try { await this.$store.dispatch('posCart/resetCart'); } catch (_e) { /* defensive */ }
                // Le client ne survit pas à sa commande (miroir de resetPaymentForm + resetDeliveryInline).
                this.resetPaymentForm();
                this.resetDeliveryInline();
                this.checkoutProps.form.customer_id = this.safeWalkInCustomerId();
                this.checkoutProps.form.order_type = orderTypeEnum.TAKEAWAY;
                await this.loadKioskCashOrders();
            } catch (err) {
                const errors = err?.response?.data?.errors;
                const first = errors && typeof errors === 'object' ? [].concat(...Object.values(errors))[0] : null;
                alertService.error(first || err?.response?.data?.message || err?.message || 'Erreur lors de l\'enregistrement de la livraison.');
            } finally {
                this.deliveryOrderSubmitting = false;
                this.loading.isActive = false;
            }
        },
        /** [C4-CAISSE-TELEPHONE] Compteur séquentiel quotidien N°1, N°2… (reset à minuit), comme orderSubmit. */
        nextDailySequenceToken: function () {
            const today = new Date().toISOString().slice(0, 10);
            const seqKey = 'pos_order_seq_' + today;
            const seq = (parseInt(localStorage.getItem(seqKey) || '0') + 1);
            localStorage.setItem(seqKey, String(seq));
            return String(seq);
        },
        orderSubmit: async function () {
            // [P5-3] Guard: prevent opening payment modal with empty cart
            if (!this.carts || this.carts.length === 0) {
                return alertService.error(this.$t("message.cart_is_empty") || "Le panier est vide.");
            }
            // [GOAL REMARQUES 2026-10-03 · revue vague 3 · P2-4] Suppléments libres seuls : refusé.
            if (this.panierSansProduit()) {
                return alertService.error(MESSAGE_SUPPLEMENT_SANS_PRODUIT);
            }
            this.loading.isActive = true;
            if (this.checkoutProps.form.order_type !== orderTypeEnum.DELIVERY && !this.checkoutProps.form.customer_id) {
                await this.ensureCustomersHydratedForCheckout();
                const walkInReady = await this.ensureWalkInCustomer();
                if (!walkInReady) {
                    this.loading.isActive = false;
                    return alertService.error('Client comptoir indisponible. Rechargez la caisse puis réessayez.');
                }
            }
            // The payment modal must only ever open with the server quote. Previously it
            // displayed client arithmetic first, then PaymentComponent re-quoted after the
            // cashier pressed confirm — the visible €23 → €22,20 jump reported in service.
            // The browser supplies item IDs/quantities and an operator supplement intent only;
            // PricingService remains the sole calculator for catalogue price, VAT and total.
            this.checkoutProps.form.discount = Number(this.posDiscount) || 0;
            this.checkoutProps.form.delivery_charge = Number(this.checkoutProps.form.delivery_charge) || 0;
            this.checkoutProps.form.items = this.buildFormItemsJson();

            // Auto-generate order token (like a fast-food: sequential number for on-site, customer name for delivery)
            if (!this.checkoutProps.form.token) {
                const isDelivery = this.checkoutProps.form.order_type === orderTypeEnum.DELIVERY;
                if (isDelivery && this.deliveryInline.name && this.deliveryInline.name.trim()) {
                    // Use customer first name for delivery orders (easy to call out)
                    this.checkoutProps.form.token = this.deliveryInline.name.trim().split(' ')[0];
                } else {
                    // Sequential daily counter: N°1, N°2 … resets at midnight
                    const today = new Date().toISOString().slice(0, 10); // "YYYY-MM-DD"
                    const seqKey = 'pos_order_seq_' + today;
                    const seq = (parseInt(localStorage.getItem(seqKey) || '0') + 1);
                    localStorage.setItem(seqKey, String(seq));
                    this.checkoutProps.form.token = String(seq);
                }
            }
            if (this.checkoutProps.form.order_type === orderTypeEnum.DINING_TABLE && !this.checkoutProps.form.dining_table_id) {
                this.loading.isActive = false;
                return alertService.error(this.$t("message.table_field_required"));
            }
            if (this.checkoutProps.form.order_type === orderTypeEnum.DELIVERY && !this.checkoutProps.form.address_id) {
                // [P4] Try to create customer+address from inline form before rejecting
                const ok = await this.ensureDeliveryCustomerAndAddress();
                if (!ok) {
                    this.loading.isActive = false;
                    return;
                }
            }

            // [AUDIT-P50-BUG2 + POS-V4 W0+] Generate idempotency key for POS orders to prevent double-submit duplicates
            // This key is unique per checkout attempt and sent in X-Idempotency-Key header.
            // INVARIANT (branch_id isolation): a null branch_id would suffix the key with "_0_" and risk
            // cross-branch collisions on a shared backend key store. We hard-stop here instead of falling back to 0.
            const _branchId = this.checkoutProps.form.branch_id;
            if (_branchId == null || _branchId === '' || _branchId === 0) {
                this.loading.isActive = false;
                return alertService.error(this.$t("message.branch_required") || "Branche requise pour valider la commande.");
            }
            try {
                await this.quotePosCartForPayment();
            } catch (err) {
                this.loading.isActive = false;
                const msg = err?.response?.data?.message || err?.message || 'Impossible de confirmer le tarif serveur. Réessayez.';
                return alertService.error(msg);
            }
            // [AUDIT ABUSIF 2026-11-06 · W1-P1-01] UNE clé par PANIER tant qu'il n'est pas encaissé. Avant : nouvelle clé à
            // chaque ouverture du paiement. Réponse perdue (vente créée et fiscalisée côté serveur, « Network Error » en
            // caisse), le caissier rouvrait le paiement : nouvelle clé → DEUXIÈME vente fiscale pour un seul client.
            // Même panier (mêmes lignes, même mode, même table, même client) dans les 15 min → même clé : le serveur rejoue la
            // première vente ou refuse le doublon (409). La clé est oubliée dès que le panier se vide (vente réussie ou
            // abandon) : deux clients successifs qui commandent la même chose ne sont jamais confondus.
            this.checkoutProps.form.idempotency_key = this.cleStablePourPanier('encaissement', _branchId);

            // [POS-OFFLINE-WIRE 2026-05-17] Pre-modal network gate. If the
            // browser reports offline (navigator.onLine === false), do NOT
            // open the payment modal — server-side capture is impossible and
            // PaymentComponent would loop on its own axios.post failing.
            // [P0 ARGENT 2026-08-08] CETTE DÉRIVATION PRENAIT L'ARGENT POUR UNE COMMANDE QUI
            // N'EXISTERAIT JAMAIS. Deux raisons indépendantes, chacune suffisante :
            //
            // 1) LE REJEU ÉTAIT STRUCTURELLEMENT IMPOSSIBLE. Le contenu mis en file était
            //    `{...checkoutProps.form}`, donc avec ses valeurs par défaut : `pos_received_amount`
            //    à null et AUCUN `quote_token`/`quote_signature` (ils sont forgés par le SERVEUR
            //    dans `PaymentComponent.refreshQuote`, jamais atteint puisque la modale de paiement
            //    ne s'ouvrait pas). Au retour du réseau, le serveur refusait donc TOUJOURS :
            //    `PosOrderRequest` exige `pos_received_amount` en espèces (422) et
            //    `OrderQuoteService` exige le couple jeton/signature sur la surface `pos` (401).
            //    L'entrée n'étant jamais purgée, le bandeau annonçait « retentée plus tard » pour
            //    quelque chose qui ne réussirait jamais. Bilan d'un service hors-ligne : 0 commande,
            //    0 numéro fiscal, 0 mouvement de tiroir, 0 ticket cuisine — et l'argent encaissé.
            //
            // 2) LE DÉCLENCHEUR ÉTAIT FAUX SUR CETTE INSTALLATION. V1 est MONO-POSTE LOCAL :
            //    `navigator.onLine === false` signale la perte du réseau EXTERNE, alors que le
            //    serveur tourne sur la même machine et reste joignable en local. La dérivation
            //    pouvait donc se déclencher alors que la commande aurait parfaitement abouti.
            //
            // On tente désormais le chemin NORMAL. S'il échoue réellement, le caissier reçoit une
            // vraie erreur — un refus franc AVANT de prendre l'argent vaut infiniment mieux qu'une
            // fausse promesse APRÈS. Le signal réseau devient un simple avertissement : il invite à
            // vérifier que la commande est bien passée avant de servir, il ne détourne plus rien.
            // (La file `posOfflineQueue` reste en place, plus aucun appelant ici ; la rebrancher
            // exigerait de faire signer le devis hors-ligne, ce qui est un chantier NF525 à part.)
            if (typeof navigator !== 'undefined' && navigator.onLine === false) {
                alertService.warning('Réseau externe indisponible. Vérifie que la commande est bien enregistrée AVANT de servir et d\'encaisser.');
            }

            this.loading.isActive = false;
            appService.modalShow('#orderpayment');
        },
        // [POS-OFFLINE-WIRE 2026-05-17] Manual flush trigger bound to the
        // banner "Synchroniser" button. Delegates to the composable which
        // is the single source of truth for replay logic + idempotency.
        tryManualFlush: async function () {
            try {
                const res = await this.tryFlush(axios.post);
                if (res && !res.skipped) {
                    if (res.synced > 0) {
                        alertService.success(`${res.synced} commande(s) synchronisée(s).`);
                    }
                    if (res.failed > 0) {
                        alertService.warning(`${res.failed} commande(s) n’ont pas été synchronisées.`);
                    }
                    if (res.quarantined > 0) {
                        alertService.warning(`${res.quarantined} commande(s) locale(s) nécessitent un contrôle responsable.`);
                    }
                }
            } catch (_e) {
                alertService.error('Erreur lors de la synchronisation manuelle.');
            }
        },
        copyOfflineQuarantineDiagnostic: async function () {
            const entries = Array.isArray(this.quarantinedEntries) ? this.quarantinedEntries : [];
            const diagnostic = JSON.stringify({
                generated_at: new Date().toISOString(),
                branch_id: this.checkoutProps?.form?.branch_id || null,
                entries: entries.map((entry) => ({
                    idempotency_key: entry.idempotencyKey,
                    saved_at: entry.savedAt,
                    attempts: entry.attempts,
                    last_failed_at: entry.lastFailedAt,
                    reason: entry.quarantineReason,
                })),
            }, null, 2);
            try {
                if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                    await navigator.clipboard.writeText(diagnostic);
                } else {
                    const textarea = document.createElement('textarea');
                    textarea.value = diagnostic;
                    textarea.setAttribute('readonly', '');
                    textarea.style.position = 'fixed';
                    textarea.style.opacity = '0';
                    document.body.appendChild(textarea);
                    textarea.select();
                    document.execCommand('copy');
                    textarea.remove();
                }
                alertService.success('Diagnostic copié. Transmettez-le au responsable avant toute action.');
            } catch (_e) {
                alertService.error('Impossible de copier le diagnostic. Prévenez le responsable et conservez cet écran ouvert.');
            }
        },
        totalItems: function () {
            if (this.carts.length > 0) {
                let totalItem = 0;
                this.carts.forEach(cart => {
                    totalItem += cart.quantity;
                });
                return totalItem;
            }
            return 0; // [BUG-A5 FIX] Return 0 when cart is empty
        },
        phoneNumber(e) {
            return appService.phoneNumber(e);
        },
        addCustomers: function () {
            appService.modalShow("#addCustomer");
        },
        resetCustomer: function () {
            appService.modalHide("#addCustomer");
            this.$store.dispatch("user/reset").then().catch();
            this.errors = {};
            this.customerProps.form = {
                name: "",
                email: "",
                phone: "",
                password: "123456",
                password_confirmation: "123456",
                status: statusEnum.ACTIVE,
                country_code: this.country_code,
            };
        },
        saveCustomer: function () {
            try {
                this.loading.isActive = true;
                this.$store
                    .dispatch("user/save", this.customerProps)
                    .then((res) => {
                        appService.modalHide("#addCustomer");
                        alertService.successFlip(0, this.$t("menu.customers"));
                        this.$store
                            .dispatch("user/lists", {
                                order_column: "id",
                                order_type: "asc",
                                status: statusEnum.ACTIVE,
                                role_id: 2,
                                vuex: true
                            })
                            .then((customerResponse) => {
                                this.loading.isActive = false;
                                this.checkoutProps.form.customer_id = res.data.data.id;
                                this.address.form.user_id = res.data.data.id;
                                this.selectedAddress = {};
                                this.gettingUserAddress(this.checkoutProps.form.customer_id);
                            })
                            .catch((err) => {
                                this.loading.isActive = false;
                            });

                        this.customerProps.form = {
                            name: "",
                            email: "",
                            phone: "",
                            password: "123456",
                            password_confirmation: "123456",
                            status: statusEnum.ACTIVE,
                            country_code: this.country_code,
                        };
                        this.errors = {};
                    })
                    .catch((err) => {
                        this.loading.isActive = false;
                        this.errors = err.response.data.errors;
                    });
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err);
            }
        },
        dineInOrder: function () {
            this.reporterIdentiteVersComptoir();
            this.checkoutProps.form.address_id = null;
            this.selectedAddress = {};
            this.checkoutProps.form.delivery_charge = 0;
            this.checkoutProps.form.delivery_distance_km = null;
            this.clearDeliveryGeocodeError();

            this.$refs.dineIn.classList.add('active');
            this.$refs.dineInDiv.classList.add('block');
            this.$refs.dineInDiv.classList.remove('hidden');
            this.$refs.takeAway.classList.remove('active');
            this.$refs.deliveryOrderLabel.classList.remove('active');
            this.$refs.deliveryOrderDiv.classList.add('hidden');
            this.$refs.deliveryOrderDiv.classList.remove('block');
        },
        takeAwayOrder: function () {
            this.reporterIdentiteVersComptoir();
            this.checkoutProps.form.dining_table_id = null;
            this.checkoutProps.form.address_id = null;
            this.selectedAddress = {};
            this.checkoutProps.form.delivery_charge = 0;
            this.checkoutProps.form.delivery_distance_km = null;
            this.clearDeliveryGeocodeError();

            this.$refs.takeAway?.classList.add('active');
            this.$refs.dineIn?.classList.remove('active');
            this.$refs.dineInDiv?.classList.add('hidden');
            this.$refs.dineInDiv?.classList.remove('block');
            this.$refs.deliveryOrderLabel?.classList.remove('active');
            this.$refs.deliveryOrderDiv?.classList.add('hidden');
            this.$refs.deliveryOrderDiv?.classList.remove('block');
        },
        deliveryOrder: function () {
            this.checkoutProps.form.dining_table_id = null;
            this.reporterIdentiteVersLivraison();

            this.$refs.deliveryOrderLabel?.classList.add('active');
            this.$refs.deliveryOrderDiv?.classList.add('block');
            this.$refs.deliveryOrderDiv?.classList.remove('hidden');
            this.$refs.dineIn?.classList.remove('active');
            this.$refs.dineInDiv?.classList.add('hidden');
            this.$refs.dineInDiv?.classList.remove('block');
            this.$refs.takeAway?.classList.remove('active');
        },

        _loadCustomerLoyalty: function (customerId) {
            /*
             * [FIDÉLITÉ CAISSE 2026-08-19] CHANGER DE CLIENT ANNULE LE RACHAT EN COURS.
             *
             * Sans cette ligne, le caissier applique « 1000 points » pour Karim, change de client
             * dans la liste, et la vente déduit les points du NOUVEAU compte — de l'argent pris
             * chez quelqu'un qui n'a rien demandé. Le rachat appartient au client qui l'a demandé,
             * jamais au champ « client sélectionné ».
             */
            this.checkoutProps.form.loyalty_redeem_points = null;

            const customer = this.customers.find(c => c.id === customerId);
            if (!customer) {
                this.selectedCustomerLoyalty = { points: null, code: null, loading: false };
                this.checkoutProps.form.loyalty_customer_code = null;
                return;
            }
            // If the customer list already includes loyalty_code (from UserResource), use it directly.
            if (customer.loyalty_code) {
                this.selectedCustomerLoyalty = {
                    points: customer.loyalty_points ?? null,
                    code: customer.loyalty_code,
                    loading: false,
                };
                this.checkoutProps.form.loyalty_customer_code = customer.loyalty_code;
                return;
            }
            // Fallback: fetch from loyalty API (for customers without loyalty_code in list payload)
            this.selectedCustomerLoyalty = { points: null, code: null, loading: true };
            this.checkoutProps.form.loyalty_customer_code = null;
            axios.get('frontend/loyalty/balance', { params: { code: customer.phone || '' } })
                .then(res => {
                    if (res.data?.status && res.data?.data?.loyalty_code) {
                        this.selectedCustomerLoyalty = {
                            points: res.data.data.points ?? 0,
                            code: res.data.data.loyalty_code,
                            loading: false,
                        };
                        this.checkoutProps.form.loyalty_customer_code = res.data.data.loyalty_code;
                    } else {
                        this.selectedCustomerLoyalty = { points: null, code: null, loading: false };
                    }
                })
                .catch(() => {
                    this.selectedCustomerLoyalty = { points: null, code: null, loading: false };
                });
        },

        gettingUserAddress: function (userId) {
            this.$store
                .dispatch("user/addressLists", {
                    id: userId,
                    order_column: "id",
                    order_type: "desc",
                })
                .then()
                .catch();
        },
        openAddressModal: function () {
            this.address.isMap = true;
            appService.modalShow('#addressModal');
        },
        editAddressModal: function (address) {
            appService.modalShow("#addressModal");
            this.loading.isActive = true;
            this.$store
                .dispatch("user/editAddress", address.id)
                .then((res) => {
                    this.loading.isActive = false;
                    this.address.isMap = true;
                    this.address.form = {
                        address: address.address,
                        apartment: address.apartment,
                        latitude: address.latitude,
                        longitude: address.longitude,
                        label: address.label,
                        user_id: address.user_id,
                    };
                    this.checkoutProps.form.address_id = null;
                    this.checkoutProps.form.delivery_charge = 0;
                    this.checkoutProps.form.delivery_distance_km = null;
                    this.selectedAddress = {};
                    if (typeDAdresse(this.address.form.label) === labelEnum.HOME) {
                        this.address.status = false;
                        this.address.switchLabel = labelEnum.HOME;
                    } else if (typeDAdresse(this.address.form.label) === labelEnum.WORK) {
                        this.address.status = false;
                        this.address.switchLabel = labelEnum.WORK;
                    } else {
                        this.address.status = true;
                        this.address.switchLabel = labelEnum.OTHER;
                    }
                })
                .catch((err) => {
                    alertService.error(err.response.data.message);
                });
        },
        /**
         * [GOAL REMARQUES 2026-10-03 · R-015] Retire le client (et sa fidélité) de la vente en cours, sans
         * toucher au panier. Un rachat de points armé tombe avec lui : il déduirait les points d'un client
         * qui n'est plus rattaché. Le reste du nettoyage (pastille, code fidélité, adresse) est celui de
         * changingUser() quand aucun client n'est choisi — une seule définition.
         */
        /**
         * [GOAL REMARQUES 2026-10-03 · R-016] Valider le retrait d'une commande du site prête : même chemin
         * que « Livrée » du panneau Prêt (posOrder/changeStatus → DELIVERED, idempotent). Points de fidélité :
         * pour une commande À EMPORTER, AwardLoyaltyPointsOnDelivery les crédite déjà au passage en PRÊTE
         * (revue de convergence) — ce bouton clôt la commande, sans double crédit. Puis « Web payées » est relu.
         */
        /**
         * Commande à montrer dans « Prêt » : prête, non remboursée — SAUF une commande du SITE payée à
         * emporter, qui se valide dans son panneau séparé « Web payées » ([GOAL REMARQUES 2026-10-03 ·
         * revue vague 3 · P2-5] : « mettre vraiment séparés » ; elle apparaissait dans les deux, avec deux
         * boutons pour la même remise). Une LIVRAISON prête reste ici (circuit livreur).
         */
        estPretAuComptoir(o) {
            const s = parseInt(o.status ?? o.order_status ?? 0, 10);
            const paiement = parseInt(o.payment_status ?? 0, 10);
            if (s !== orderStatusEnum.PREPARED || paiement === paymentStatusEnum.REFUNDED) return false;
            const site = ['web', 'delivery'].includes(String(o.source_surface || '').toLowerCase());
            // [Revue de convergence · P1] … et SEULEMENT si « Web payées » la montre vraiment : ce panneau ne
            // couvre que 8 h (oss.stale_window_hours) ; une commande programmée pour ce soir, absente de
            // « Web payées », disparaissait des DEUX panneaux. Absente là-bas → elle reste ici.
            // [Revue de convergence 2 · P2] « montre » = parmi les 4 lignes RÉELLEMENT affichées (le panneau fait
            // slice(0, 4)) et seulement si le caissier voit ce panneau (canProcessWebOrders).
            if (site && paiement === paymentStatusEnum.PAID && parseInt(o.order_type, 10) !== orderTypeEnum.DELIVERY
                && this.canProcessWebOrders
                && (this.paidWebOrders || []).slice(0, 4).some((p) => p && p.id === o.id)) return false;
            return true;
        },
        estPrete(o) {
            return Number(o && o.status) === orderStatusEnum.PREPARED;
        },
        async validerRetraitWeb(o) {
            await this.markDelivered(o);
            try { await this.loadPaidWebOrders(); } catch (_) { /* le prochain sondage la retirera */ }
        },
        /** [GOAL REMARQUES 2026-10-03 · R-009] Aperçu technique d'une commande de la file « À encaisser ». */
        apercuCommande(o) {
            return apercuTechnique(o);
        },
        /** [CONTENU AVANT ACCEPTATION 2026-11-15] « Nom · téléphone » du client d'une commande web (déjà dans la réponse). */
        webClient(o) {
            if (!o) return '';
            const nom = String(o.pos_customer_name || o.user?.name || '').trim();
            const tel = String(o.pos_customer_phone || o.user?.phone || '').trim();
            return [nom, tel].filter(Boolean).join(' · ');
        },
        /** [CONTENU AVANT ACCEPTATION 2026-11-15] Nombre d'articles + 3 premières lignes « quantité × nom ». */
        webArticles(o) {
            const items = (o && Array.isArray(o.order_items)) ? o.order_items : [];
            const nombre = items.reduce((n, it) => n + (Math.max(1, parseInt(it && it.quantity, 10) || 1)), 0);
            const lignes = items.slice(0, 3).map((it) => `${Math.max(1, parseInt(it && it.quantity, 10) || 1)}× ${String((it && (it.item_name || it.manual_label)) || 'Article').trim()}`);
            return { nombre, lignes, autres: Math.max(0, items.length - lignes.length) };
        },
        /**
         * [CONTENU AVANT ACCEPTATION 2026-11-15] Note du client : le site l'écrit sur sa propre ligne de
         * `instruction`, entre crochets — « [Note : …] » ou « [Note commande : …] ». Seul ce texte est montré ;
         * les lignes techniques (« Boisson menu: », « Sauce frites : », « Viandes en plus : »…) ne le sont jamais.
         * Une même note répétée sur plusieurs lignes n'apparaît qu'une fois.
         */
        webNote(o) {
            const items = (o && Array.isArray(o.order_items)) ? o.order_items : [];
            const notes = [];
            for (const it of items) {
                const texte = it && typeof it.instruction === 'string' ? it.instruction : '';
                if (!texte) continue;
                for (const ligne of texte.split(/\r?\n/)) {
                    const m = /^\s*\[\s*Note(?:\s+commande)?\s*:\s*([^\]]*)\]?\s*$/i.exec(ligne);
                    const note = m ? m[1].trim() : '';
                    if (note && !notes.includes(note)) notes.push(note);
                }
            }
            return notes.join(' — ');
        },
        retirerClientFidelite() {
            const form = this.checkoutProps.form;
            form.loyalty_redeem_points = null;
            // [Revue vague 3 · P2-2 puis revue de convergence · P1] Retirer le client retire TOUT ce qui lui
            // appartient : son adresse et la distance de livraison (sinon adresse orpheline → 422 au paiement),
            // et sa fidélité. Garder le client en livraison ne suffisait pas : le serveur re-déduit le code
            // fidélité du client (OrderService) et lui créditait les points. En livraison, le caissier
            // re-choisit donc le client ou saisit l'adresse ; le panier, lui, ne bouge pas.
            form.customer_id = null;
            form.address_id = null;
            form.delivery_distance_km = null;
            this.changingUser();
        },
        changingUser: function () {
            if (this.checkoutProps.form.customer_id !== null) {
                this.clearAddresses = false;
                this.gettingUserAddress(this.checkoutProps.form.customer_id);
                this._loadCustomerLoyalty(this.checkoutProps.form.customer_id);
            } else {
                this.clearAddresses = true;
                this.selectedCustomerLoyalty = { points: null, code: null, loading: false };
                this.checkoutProps.form.loyalty_customer_code = null;
            }
            this.address.form.user_id = this.checkoutProps.form.customer_id;
            this.selectedAddress = {};
            this.checkoutProps.form.delivery_charge = null;
        },
        updateSelectedAddress: function () {
            const address = this.customerAddresses.find((item) => item.id === this.checkoutProps.form.address_id);
            this.selectedAddress = address || {};
            this.deliveryChargeCalculation();
            if (this.checkoutProps.form.address_id === null) {
                this.checkoutProps.form.delivery_charge = null;
            }
        },
        deliveryChargeCalculation: function () {
            // [C3 2026-07-05] Adresse confirmée manuellement (sans Google) : garder
            // le tarif déjà calculé depuis la distance saisie, ne pas le clobber.
            if (this.deliveryInline && this.deliveryInline.manual && this.deliveryInline.confirmed) {
                this.checkoutProps.form.delivery_charge = calculateDeliveryChargeFromDistance(this.checkoutProps.form.delivery_distance_km);
                this.clearDeliveryGeocodeError();
                return;
            }
            if (this.checkoutProps.form.order_type === orderTypeEnum.DELIVERY && (typeof this.selectedAddress.latitude !== 'undefined' && this.selectedAddress.latitude !== '')) {
                this.applyDeliveryChargeFromCoordinates(this.selectedAddress.latitude, this.selectedAddress.longitude)
                    .catch(() => {});
            } else if (this.checkoutProps.form.order_type === orderTypeEnum.DELIVERY) {
                this.checkoutProps.form.delivery_distance_km = null;
                this.checkoutProps.form.delivery_charge = 0;
                this.showDeliveryGeocodeError();
            } else {
                this.selectedAddress = {};
                this.checkoutProps.form.address_id = null;
                this.checkoutProps.form.delivery_distance_km = null;
                this.checkoutProps.form.delivery_charge = 0;
                this.clearDeliveryGeocodeError();
            }
        },

        async applyDeliveryChargeFromCoordinates(latitude, longitude) {
            const lat = parseFloat(latitude);
            const lng = parseFloat(longitude);
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                this.checkoutProps.form.delivery_distance_km = null;
                this.checkoutProps.form.delivery_charge = 0;
                this.showDeliveryGeocodeError();
                return false;
            }

            try {
                this.clearDeliveryGeocodeError();
                const branchRes = await this.$store.dispatch("branch/showByLatLong", {
                    branch_id: this.checkoutProps.form.branch_id,
                    latitude: lat,
                    longitude: lng
                });
                const distance = appService.distance(lat, lng, parseFloat(branchRes.data.data.latitude), parseFloat(branchRes.data.data.longitude));
                if (!Number.isFinite(distance) || distance < 0) {
                    this.checkoutProps.form.delivery_distance_km = null;
                    this.checkoutProps.form.delivery_charge = 0;
                    this.showDeliveryGeocodeError();
                    return false;
                }
                this.checkoutProps.form.delivery_distance_km = distance;
                // Aperçu seulement (le serveur recalcule) : la commune de l'adresse décide du forfait Hénin-Beaumont.
                this.checkoutProps.form.delivery_charge = calculateDeliveryChargeFromDistance(
                    this.checkoutProps.form.delivery_distance_km,
                    this.selectedAddress && this.selectedAddress.city,
                    this.selectedAddress && this.selectedAddress.postal_code
                );
                return true;
            } catch (err) {
                this.loading.isActive = false;
                this.selectedAddress = {};
                this.checkoutProps.form.address_id = null;
                this.checkoutProps.form.delivery_distance_km = null;
                this.checkoutProps.form.delivery_charge = 0;
                this.showDeliveryGeocodeError();
                alertService.info(err.response?.data?.message || this.deliveryGeocodeError);
                return false;
            }
        },

        clearDeliveryGeocodeError() {
            this.deliveryGeocodeError = '';
        },

        // [Supervision E2E 2026-10-21 · P-6] L'en-tête du ticket défile : quand la liste de suggestions disparaît, il rétrécit
        // sans recaler son défilement et le devis (ou le refus) se retrouvait caché sous son bord (2 px visibles à 1280×720 et
        // 1440×900). On ramène le bloc dans la fenêtre, comme la liste de suggestions.
        revealDeliveryFeedback() {
            const reveal = () => {
                const el = this.$refs.deliveryQuoteBox || this.$refs.deliveryErrorBox;
                const head = el && el.closest ? el.closest('.pos-v5-cart__head') : null;
                if (!el || !head) return;
                // On règle le défilement de l'EN-TÊTE seulement (scrollIntoView aurait aussi fait défiler la page) et on
                // attend la fin du rendu : le champ « complément » apparaît sous le devis et allonge le contenu.
                const e = el.getBoundingClientRect();
                const h = head.getBoundingClientRect();
                // 24 px = le voile collant du bas de l'en-tête (16 px, pos-v5.css) + une marge : sinon le texte du devis est estompé.
                if (e.bottom > h.bottom - 24) head.scrollTop += e.bottom - (h.bottom - 24);
                else if (e.top < h.top) head.scrollTop -= h.top - e.top + 6;
            };
            this.$nextTick(() => { reveal(); setTimeout(reveal, 150); });
        },

        showDeliveryGeocodeError() {
            this.deliveryGeocodeError = 'Adresse non reconnue. Vérifiez l’adresse avant de valider la livraison.';
            this.focusDeliveryAddressField();
        },

        // [E2E 2026-10-23 C2-003] Le focus fait défiler l'en-tête du ticket jusqu'au champ téléphone et l'y place.
        focusDeliveryPhoneField() {
            this.$nextTick(() => {
                const input = this.$el && this.$el.querySelector ? this.$el.querySelector('#pos-delivery-phone') : null;
                if (input && typeof input.focus === 'function') input.focus();
            });
        },
        focusDeliveryAddressField() {
            this.$nextTick(() => {
                const input = this.$refs.deliveryAddressInput;
                if (input && typeof input.focus === 'function') {
                    input.focus();
                }
            });
        },

        // ─── [LIVRAISON 2026-10-20] Adresse de livraison : TOUT passe par le serveur ─────────────────────
        // Suggestions = Base Adresse Nationale via /frontend/delivery/suggest ; prix, commune et distance
        // = devis serveur. Le navigateur ne géocode plus et ne calcule plus aucun prix qui compte.
        onDeliveryAddressInput() {
            this.clearDeliveryGeocodeError();
            this.deliveryInline.confirmed = false;
            this.deliveryInline.manual = false;
            this.deliveryInline.latitude = '';
            this.deliveryInline.longitude = '';
            this.deliveryInline.quote = null;
            this.checkoutProps.form.address_id = null;
            this.checkoutProps.form.delivery_charge = 0;
            this.checkoutProps.form.delivery_distance_km = null;
            clearTimeout(this._deliveryAcTimer);
            const q = (this.deliveryInline.addressText || '').trim();
            if (q.length < 3) { this.deliveryInline.suggestions = []; return; }
            this._deliveryAcTimer = setTimeout(() => this._fetchDeliverySuggestions(q), 300);
        },

        async _fetchDeliverySuggestions(query) {
            this.deliveryInline.loading = true;
            try {
                const list = await livraison.suggestAddresses(axios, query);
                // Réponse périmée (le caissier a continué de taper) : on l'ignore.
                if ((this.deliveryInline.addressText || '').trim() === query) {
                    this.deliveryInline.suggestions = list.slice(0, 6);
                    // [Supervision E2E 2026-10-21 · P-1] « zzzzqqq » ne donnait RIEN : ni liste, ni message. Le caissier doit savoir
                    // que le serveur n'a rien compris, pas croire que l'écran est figé.
                    if (list.length === 0) {
                        this.deliveryGeocodeError = 'Aucune adresse trouvée. Précisez la rue et la ville (ex. « 12 rue Jean Jaurès Oignies »).';
                        this.revealDeliveryFeedback();
                    }
                    // La liste est dans une zone qui défile : on la ramène dans la fenêtre.
                    this.$nextTick(() => {
                        const el = this.$refs.deliverySuggestionList;
                        if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
                    });
                }
            } catch (e) {
                this.deliveryInline.suggestions = [];
                this.deliveryGeocodeError = 'La recherche d\u2019adresse est momentanément indisponible. Réessayez dans un instant.';
            } finally {
                this.deliveryInline.loading = false;
            }
        },

        async selectDeliverySuggestion(suggestion) {
            this.deliveryInline.suggestions = [];
            this.deliveryInline.addressText = suggestion.description;
            this.deliveryInline.loading = true;
            this.clearDeliveryGeocodeError();
            try {
                const q = await livraison.quoteAddress(axios, suggestion.description);
                this.deliveryInline.quote = q;
                this.revealDeliveryFeedback();
                if (q.enabled === false) {
                    this.deliveryGeocodeError = 'La livraison est suspendue.';
                    return;
                }
                if (!q.allowed) {
                    // Au-delà du rayon : on le dit, on propose Uber Eats, on ne facture rien.
                    this.deliveryInline.confirmed = false;
                    this.checkoutProps.form.delivery_charge = 0;
                    return;
                }
                this.deliveryInline.address = suggestion.description;
                this.deliveryInline.confirmed = true;
                // Aperçu seulement : le serveur recalcule le prix depuis l'adresse enregistrée.
                this.checkoutProps.form.delivery_charge = Number(q.fee) || 0;
                this.checkoutProps.form.delivery_distance_km = q.distance_km;
            } catch (e) {
                this.deliveryInline.quote = null;
                this.deliveryInline.confirmed = false;
                this.deliveryGeocodeError = e?.response?.data?.message || 'Adresse non reconnue. Vérifiez la rue, le code postal et la ville.';
            } finally {
                this.deliveryInline.loading = false;
            }
        },

        // Téléphone tapé : dès qu'il est complet, on cherche le client (sans rien créer).
        onDeliveryPhoneInput() {
            clearTimeout(this._deliveryPhoneTimer);
            const digits = String(this.deliveryInline.phone || '').replace(/\D/g, '');
            if (digits.length < 9) {
                this.clearDeliveryKnownCustomer();
                return;
            }
            this._deliveryPhoneTimer = setTimeout(() => this.lookupDeliveryCustomer(), 350);
        },

        async lookupDeliveryCustomer() {
            const phone = String(this.deliveryInline.phone || '').trim();
            try {
                const c = await livraison.lookupCustomer(axios, phone);
                if (String(this.deliveryInline.phone || '').trim() !== phone) return; // périmé
                if (!c) { this.clearDeliveryKnownCustomer(); return; }
                this.deliveryInline.customerId = c.id;
                this.deliveryInline.customerName = c.name;
                this.deliveryInline.emailVerified = c.email_verified;
                this.deliveryInline.savedAddresses = c.addresses || [];
                if (!this.deliveryInline.name) this.deliveryInline.name = c.name;
                await this.selectDeliveryCustomer(c.id, c.name);
            } catch (e) {
                this.clearDeliveryKnownCustomer();
            }
        },

        // Client réellement identifié pour la livraison : celui retrouvé par téléphone, ou celui choisi
        // volontairement dans la liste — JAMAIS le client de passage (compte partagé).
        deliveryCustomerId() {
            if (this.deliveryInline.customerId) return this.deliveryInline.customerId;
            const id = this.checkoutProps.form.customer_id;
            return id && id !== this._walkInCustomerId ? id : null;
        },

        clearDeliveryKnownCustomer() {
            const hadCustomer = !!this.deliveryInline.customerId;
            if (hadCustomer) {
                // Le numéro a changé : le client précédent, son adresse et son prix ne valent plus.
                this.checkoutProps.form.customer_id = this.safeWalkInCustomerId();
                this.checkoutProps.form.address_id = null;
                this.checkoutProps.form.delivery_charge = 0;
                this.checkoutProps.form.delivery_distance_km = null;
                this.deliveryInline.confirmed = false;
                this.deliveryInline.quote = null;
            }
            this.deliveryInline.customerId = null;
            this.deliveryInline.customerName = '';
            this.deliveryInline.emailVerified = null;
            this.deliveryInline.savedAddresses = [];
        },

        // Adresse déjà enregistrée choisie d'un appui : plus rien à saisir.
        pickSavedDeliveryAddress(a) {
            this.clearDeliveryGeocodeError();
            this.deliveryInline.addressText = a.address;
            this.deliveryInline.address = a.address;
            this.deliveryInline.suggestions = [];
            this.deliveryInline.quote = {
                enabled: true, allowed: a.allowed, fee: a.fee, tier: a.tier, suggest_uber_eats: a.suggest_uber_eats,
                distance_km: a.distance_km, address: { city: a.city, postal_code: a.postal_code },
            };
            if (!a.allowed) {
                this.deliveryInline.confirmed = false;
                this.checkoutProps.form.address_id = null;
                this.checkoutProps.form.delivery_charge = 0;
                return;
            }
            this.deliveryInline.confirmed = true;
            this.rememberCustomerOption(this.deliveryInline.customerId, this.deliveryInline.customerName);
            this.checkoutProps.form.customer_id = this.deliveryInline.customerId;
            this.checkoutProps.form.address_id = a.id;
            this.checkoutProps.form.delivery_charge = Number(a.fee) || 0;
            this.checkoutProps.form.delivery_distance_km = a.distance_km;
            this._rafraichirTourneesAdresse(a.address);
        },

        // [VG-2026-10-21 M4-002] Une adresse enregistrée ne porte pas les tournées : on les redemande au devis serveur
        // pour afficher l'heure de départ. Seules les tournées sont reprises (prix et palier restent ceux de l'adresse
        // enregistrée) ; réponse périmée (autre adresse choisie entre-temps) ou échec : rien n'est inventé.
        async _rafraichirTourneesAdresse(texte) {
            if (!texte || String(texte).trim().length < 5) return;
            try {
                const q = await livraison.quoteAddress(axios, texte);
                const courant = this.deliveryInline.quote;
                if (!courant || this.deliveryInline.address !== texte || !Array.isArray(q?.waves)) return;
                this.deliveryInline.quote = { ...courant, waves: q.waves };
            } catch (_) { /* départ inconnu : la ligne « Départ prévu » ne s'affiche pas */ }
        },

        // ─── [LIVRAISON 2026-10-20] Suspendre / remettre la livraison depuis la caisse ────────────────
        async refreshDeliveryLive() {
            try {
                this.deliveryLive = await livraison.fetchDeliveryStatus(axios);
            } catch (e) {
                // Serveur injoignable : on garde l'état connu plutôt que d'inventer un changement.
            }
        },

        async onToggleDelivery() {
            if (!this.deliveryToggleArmed) {
                this.deliveryToggleArmed = true;
                clearTimeout(this._deliveryArmTimer);
                this._deliveryArmTimer = setTimeout(() => { this.deliveryToggleArmed = false; }, 4000);
                return;
            }
            clearTimeout(this._deliveryArmTimer);
            this.deliveryToggleArmed = false;
            this.deliveryToggleBusy = true;
            try {
                const wanted = !this.deliveryEnabled;
                this.deliveryLive = await livraison.setDeliveryEnabled(axios, wanted);
                if (!this.deliveryLive && this.checkoutProps.form.order_type === orderTypeEnum.DELIVERY) {
                    // Livraison suspendue pendant une commande en cours : retour à emporter.
                    this.checkoutProps.form.order_type = orderTypeEnum.TAKEAWAY;
                    this.resetDeliveryInline();
                }
                alertService.success(this.deliveryLive ? 'Livraison réactivée.' : 'Livraison suspendue.');
            } catch (e) {
                alertService.error(e?.response?.data?.message || 'Impossible de changer l\'état de la livraison.');
            } finally {
                this.deliveryToggleBusy = false;
            }
        },

        deliveryNavDown() {
            if (this.deliveryInline.suggestions.length === 0) return;
            this.deliveryInline.activeIdx = Math.min(
                (this.deliveryInline.activeIdx || -1) + 1,
                this.deliveryInline.suggestions.length - 1
            );
        },
        deliveryNavUp() {
            this.deliveryInline.activeIdx = Math.max((this.deliveryInline.activeIdx || 0) - 1, 0);
        },
        deliveryNavSelect() {
            const idx = this.deliveryInline.activeIdx || 0;
            if (this.deliveryInline.suggestions[idx]) {
                this.selectDeliverySuggestion(this.deliveryInline.suggestions[idx]);
            }
        },

        /**
         * [E2E 2026-10-23 C2-001] Choisir le client de livraison SANS faire planter le sélecteur client : vue-next-select
         * lève « Cannot read properties of undefined (reading 'id') » si la valeur arrive avant son option. On mémorise
         * l'option, on laisse un cycle de rendu, puis on pose la valeur.
         */
        async selectDeliveryCustomer(id, name) {
            if (id == null || id === '') {
                this.checkoutProps.form.customer_id = null;
                return;
            }
            this.rememberCustomerOption(id, name);
            await this.$nextTick();
            this.checkoutProps.form.customer_id = id;
        },
        rememberCustomerOption(id, name) {
            if (id == null || id === '') return;
            if (!this.deliveryCustomerOptions.some((o) => o.id === id)) {
                this.deliveryCustomerOptions.push({ id, name: String(name || `Client n° ${id}`) });
            }
        },
        /** Client comptoir seulement s'il est déjà une option du sélecteur ; sinon aucun (orderSubmit le reposera). */
        safeWalkInCustomerId() {
            const id = this._walkInCustomerId;
            return id && this.customers.some((u) => u.id === id) ? id : null;
        },
        resetDeliveryInline() {
            this.deliveryInline.name = '';
            this.deliveryInline.phone = '';
            this.deliveryInline.addressText = '';
            this.deliveryInline.address = '';
            this.deliveryInline.latitude = '';
            this.deliveryInline.longitude = '';
            this.deliveryInline.suggestions = [];
            this.deliveryInline.confirmed = false;
            this.deliveryInline.manual = false;
            this.deliveryInline.manualDistanceKm = '';
            this.deliveryInline.loading = false;
            this.deliveryInline.activeIdx = -1;
            this.deliveryInline.apartment = '';
            this.deliveryInline.quote = null;
            this.clearDeliveryKnownCustomer();
            this.checkoutProps.form.address_id = null;
            this.checkoutProps.form.delivery_distance_km = null;
            this.checkoutProps.form.delivery_charge = 0;
            this.clearDeliveryGeocodeError();
        },

        async ensureDeliveryCustomerAndAddress() {
            // Adresse enregistrée déjà choisie (adresse connue du client) : rien à créer.
            if (this.checkoutProps.form.address_id) return true;
            const deliveryAddress = (this.deliveryInline.address || '').trim();
            if (!deliveryAddress || !this.deliveryInline.confirmed) {
                // [Supervision E2E 2026-10-21 · P-2] Adresse refusée (hors rayon) : le message dit le refus et propose Uber Eats,
                // il ne renvoie pas le caissier chercher dans une liste qui n'existe plus.
                const refused = this.deliveryInline.quote && this.deliveryInline.quote.allowed === false;
                alertService.error(refused
                    ? livraison.describeQuote(this.deliveryInline.quote)
                    // Aucune liste (texte illisible, commune seule, service indisponible) : on répète le message du formulaire.
                    : (this.deliveryGeocodeError || 'Choisissez l\'adresse de livraison dans la liste proposée.'));
                return false;
            }
            // [LIVRAISON 2026-10-20] Le téléphone est la clé du client (même numéro = même compte, adresse
            // retrouvée au prochain appel). Plus de faux e-mail @pos.local ni de mot de passe fixe.
            const phone = String(this.deliveryInline.phone || '').trim();
            let customerId = this.deliveryCustomerId();
            if (!customerId && String(phone).replace(/\D/g, '').length < 9) {
                alertService.error('Le numéro de téléphone du client est nécessaire pour la livraison.');
                return false;
            }
            try {
                this.loading.isActive = true;
                if (!customerId) {
                    const c = await livraison.ensureCustomer(axios, { phone, name: this.deliveryInline.name });
                    customerId = c.id;
                    await this.selectDeliveryCustomer(customerId, c.name || this.deliveryInline.name);
                }
                const saved = await livraison.saveAddress(axios, {
                    customerId,
                    address: deliveryAddress,
                    apartment: this.deliveryInline.apartment,
                });
                if (!saved.allowed) {
                    this.deliveryInline.quote = { enabled: true, allowed: false, suggest_uber_eats: saved.suggest_uber_eats, fee: 0 };
                    this.loading.isActive = false;
                    alertService.error(livraison.describeQuote(this.deliveryInline.quote));
                    return false;
                }
                this.checkoutProps.form.address_id = saved.id;
                this.checkoutProps.form.delivery_charge = Number(saved.fee) || 0;
                this.checkoutProps.form.delivery_distance_km = saved.distance_km;
                this.loading.isActive = false;
                return true;
            } catch (err) {
                this.loading.isActive = false;
                alertService.error(err.message || 'Erreur lors de la sauvegarde de l\'adresse.');
                return false;
            }
        },
        // ─────────────────────────────────────────────────────────────────────────
    },
    watch: {
        // [RAPPEL-COMMANDES 2026-10-19 · revue adverse] Le caissier passe l'essentiel de son temps sur CET
        // écran, pas sur le suivi : le rappel (son + bandeau toutes les 2 min tant qu'il reste une commande
        // web à traiter) doit y sonner aussi. Même mécanisme que le suivi (helpers/orderArrivalChime.js).
        "webOrders.length"(n) {
            this._actualiserRappelWeb(n);
        },
        "customerProps.form.password"(newValue) {
            this.customerProps.form.password_confirmation = newValue;
        },
        // [OWNER8-W2 2026-07-06] Capture chaque snapshot non-vide du catalogue boissons
        // pour survivre aux re-fetch par catégorie (lecture seule, aucun prix).
        drinksCatalogLive(list) {
            if (Array.isArray(list) && list.length > 0) {
                this.drinksCatalogCache = list;
            }
        },
        // [CUSTOMER-DISPLAY 2026-06-28] Refléter le total sur l'afficheur client
        // SAGA à chaque changement (ajout/retrait/remise). Empties -> accueil.
        grandTotal(newVal) {
            this.pushCustomerDisplay(newVal);
        },
        /**
         * [PERF-CAISSE 2026-08-19 · GOAL owner] Les animations « panier qui rebondit »
         * et « total qui flashe » ne se déclenchaient JAMAIS — c'est littéralement la
         * plainte « l'interface n'est pas si dynamique ».
         *
         * Le watcher était `deep: true` sur `carts`, et le getter `posCart/lists` renvoie
         * `state.lists` LUI-MÊME. Vue passe alors la MÊME référence en `newValue` et
         * `oldValue` : les deux `reduce` comptaient donc le même tableau, `newCount` était
         * toujours strictement égal à `oldCount`, et la condition ne pouvait jamais être
         * vraie. Mesuré sur banc (vrai store, vrai module) : watcher déclenché 3 fois,
         * `newCarts === oldCarts` à chaque fois, animation déclenchée 0 fois. Mort depuis
         * son écriture.
         *
         * On observe désormais une VALEUR SCALAIRE dérivée : Vue compare deux nombres, la
         * comparaison redevient vraie, et l'animation vit.
         *
         * Double bénéfice : c'était le SEUL watcher `deep` de tout l'arbre POS. Le retirer
         * supprime la traversée profonde du panier à chaque mutation, et neutralise un
         * risque de récursion réel — le getter `posCart/lists` mute ses propres dépendances
         * (il normalise chaque ligne à la lecture), et un second observateur profond aurait
         * suffi à faire boucler Vue à l'infini. Le garde-fou « Maximum recursive updates »
         * de Vue est compilé HORS du build de production : l'onglet aurait figé sans message.
         */
        signatureRuban() {
            this.$nextTick(() => this.evaluerRuban());
        },
        // [CAISSE COMPACTE 2026-11-24] La catégorie ouverte reste visible dans la bande (elle pouvait être hors vue).
        currentCategoryId() {
            this.$nextTick(() => this.montrerCategorieActive());
        },
        cartTotalQuantity(newCount, oldCount) {
            // [POS-V5 WAVE 3] Ne se déclenche QUE si la quantité totale a augmenté
            // (pas sur retrait ni sur édition). Auto-reset après 320 ms (pos-v5-bump).
            if (newCount > oldCount && newCount > 0) {
                this.triggerCartBump();
                this.triggerTotalFlash();
            }
            // [AUDIT ABUSIF tour 4 · R4-ADV-001] Lignes retirées une à une : le tableau du panier se vide EN PLACE, le
            // watcher `carts` (non profond) ne le voit pas et la clé d'encaissement survivait. Quantité passée à zéro =
            // panier vidé : clé oubliée (jamais au chargement, où la quantité MONTE de 0 à la réhydratation).
            if (oldCount > 0 && Number(newCount) === 0) {
                this._cleEncaissement = null;
                try { window.localStorage.removeItem('pos.cle-encaissement'); } catch (_) { /* rien à faire */ }
            }
        },
        // [FINITION 2026-11-04] La ligne qui vient de grandir (nouvelle ligne en fin de liste, ou quantité
        // augmentée d'une ligne existante) est amenée à l'écran, puis on recompte les lignes cachées.
        // Observateur À PART, sur une empreinte SCALAIRE (aucun observateur profond ajouté — cf.
        // PERF-CAISSE 2026-08-19 : le getter `posCart/lists` mute ses propres lignes).
        ticketEmpreinte(nouvelle, ancienne) {
            const [, totalApres] = String(nouvelle || '0:0').split(':').map(Number);
            const [, totalAvant] = String(ancienne || '0:0').split(':').map(Number);
            const lignes = Array.isArray(this.carts) ? this.carts : [];
            const avant = this._ticketQuantites || [];
            let cible = -1;
            if (totalApres > totalAvant) {
                if (lignes.length > avant.length) cible = lignes.length - 1;
                else cible = lignes.findIndex((l, i) => Number(l && l.quantity) > Number(avant[i] || 0));
            }
            this._ticketQuantites = lignes.map((l) => Number(l && l.quantity) || 0);
            this.$nextTick(() => {
                if (cible >= 0) this.montrerLigneTicket(cible);
                this.mesurerLignesCachees();
                // Le défilement doux dure ~300 ms : recompter une fois arrivé.
                clearTimeout(this._ticketRecompte);
                this._ticketRecompte = setTimeout(() => this.mesurerLignesCachees(), 450);
            });
        },
        carts: {
            handler(newCarts, oldCarts) {
                if (!newCarts || newCarts.length === 0) {
                    // [W1-P1-01] panier VIDÉ (il avait des lignes) = vente terminée ou abandonnée : clé oubliée.
                    // [AUDIT ABUSIF tour 3 · ECR-R3-001] Jamais au premier appel (immediate) ni sur un panier déjà vide :
                    // au chargement le panier est vide AVANT d'être réhydraté (posCart/setScope) — effacer ici perdait la
                    // clé gardée pour un F5 après réponse perdue, et le nouvel essai créait une 2ᵉ vente fiscale.
                    if (Array.isArray(oldCarts) && oldCarts.length > 0) {
                        this._cleEncaissement = null;
                        try { window.localStorage.removeItem('pos.cle-encaissement'); } catch (_) { /* rien à faire */ }
                    }
                    this.discount = null;
                    this.discountType = discountTypeEnum.PERCENTAGE;
                    this.discountReason = '';
                    // [RED-TEAM 2026-08-19] Refermer AUSSI le panneau remise avec le
                    // panier. Sans ça, une seule remise dans la journée le laissait
                    // déplié pour tous les clients suivants : les 90 px rendus à la
                    // commande étaient reperdus définitivement, en silence.
                    this.discountPanelManual = false;
                    this.checkoutProps.form.discount_reason = null;
                    this.$nextTick(() => {
                        if (this.$refs.takeAway) {
                            this.$refs.takeAway.click();
                            this.ensureWalkInCustomer();

                        }
                    });
                }
            },
            // [PERF-CAISSE 2026-08-19] `deep` RETIRÉ : ce bloc ne réagit plus qu'au
            // passage à un panier VIDE (remise/type de commande à réinitialiser), ce qui
            // ne demande aucune traversée profonde. La détection d'ajout est passée sur
            // le watcher scalaire `cartTotalQuantity` ci-dessus.
            immediate: true
        }
    },
}
</script>

<style scoped>
/* [CAISSE 2026-08-13] La pastille d'alerte du bouton « Caisse ».
   Petite, ambrée, et POSÉE SUR le bouton que le caissier a déjà sous les yeux : une alerte qui
   demande d'ouvrir un écran pour être vue n'est pas une alerte. Elle ne bloque rien — clôturer
   suppose de compter l'argent, et aucun logiciel ne peut le faire à la place d'un humain. */
.pos-v4-cash-stale {
    display: inline-grid;
    place-items: center;
    min-width: 18px;
    height: 18px;
    margin-left: 6px;
    padding: 0 5px;
    border-radius: 999px;
    background: #FFB800;
    color: #241a06;
    font-size: 12px;
    font-weight: 900;
    line-height: 1;
}

/* =============================================================================
   PosComponent — POS V5 Design Convergence (refonte 2026-05-02)
   -----------------------------------------------------------------------------
   Mission : CV1-POS-DESIGN-CONVERGENCE-001
   Doc plan : plans/PLAN_POS_V5_DESIGN_CONVERGENCE_2026-05-02.md
   -----------------------------------------------------------------------------
   - Le wizard kiosk (`KioskWizardComponent`) reste FROZEN.
   - Les classes `.pos-v5-*` partagées vivent dans `resources/css/pos-v5.css`
     (importé via app.css). Ce fichier scoped ne contient que :
       1. Neutralisation des anciens styles `.fk-pos-v4` / `.pos-v4-*` qui
          combattraient les nouvelles classes V5 (gradient sombre operator bar,
          tickets head, total row, item tile :deep, etc.).
       2. Styles UNIQUES à PosComponent : kiosk-cash-panel inline drawer,
          add-customer modal inline.
   - Rollback : poser `[data-pos-v4-disabled]` sur le shell désactive tout.
   ============================================================================= */

/* === 1. SHELL — laisser pos-v5-shell prendre le relais === */
.fk-pos-v4.pos-v5-shell {
  /* On supprime l'ancien gradient gris/froid hérité de pos-v4 ; le bg crème
     warm vient de .pos-v5-shell (foundations/pos-v5-tokens.css). */
  background: var(--pos-v5-bg-app);
  color: var(--pos-v5-ink);
  min-height: calc(100dvh - 64px);
  margin: -4px -8px 0 -8px;
  padding: 4px 10px 12px 8px;
  box-sizing: border-box;
  max-width: 100vw;
  overflow-x: hidden;
}

/* Rollback kill-switch (héritage doctrine pos-v4.css §9) */
[data-pos-v4-disabled].fk-pos-v4 { all: revert; }

.pos-v4-main {
  padding: 0 8px 16px 0;
  min-height: 0;
}

/* =============================================================================
   [POS-V5 HEADER-REORG 2026-07-21] Operator-bar action clusters
   -----------------------------------------------------------------------------
   Regroupe la barre d'actions caisse en 2 groupes lisibles (« Commandes » /
   « Caisse ») séparés par un fin séparateur vertical. Chaque cluster = un petit
   libellé eyebrow + une rangée de boutons. PUREMENT visuel : aucun bouton, aucun
   @click, aucun data-testid modifié. Le conteneur `.pos-v5-operator-bar__actions`
   (flex, wrap, justify-end) vit toujours dans resources/css/pos-v5.css ; ici on
   ne style QUE les nouveaux wrappers de cluster.
   ============================================================================= */
.pos-op-cluster {
  display: flex;
  align-items: stretch;
  min-width: 0;
}
/* [CAISSE COMPACTE 2026-11-24] Les intertitres « Commandes » / « Caisse » coûtaient une ligne entière au-dessus
   de chaque rangée. Le nom du groupe reste porté par `aria-label` ; à l'écran, le trait vertical sépare les deux. */
.pos-op-cluster__label {
  display: none;
}
.pos-op-cluster__row {
  display: flex;
  flex-wrap: wrap;
  align-items: stretch;
  gap: 4px;
}
.pos-op-cluster__divider {
  align-self: stretch;
  width: 1px;
  flex-shrink: 0;
  margin: 2px 2px;
  background: var(--pos-v5-border-strong, #d9c9b8);
}

/* Écrans étroits (téléphone) : les groupes passent pleine largeur, le trait vertical n'a plus de sens. */
@media (max-width: 767px) {
  .pos-op-cluster { flex: 1 1 100%; }
  .pos-op-cluster__divider { display: none; }
}

/* === 2. NEUTRALISATION ancien gradient operator bar ===
   La nouvelle classe .pos-v5-operator-bar (pos-v5.css) gère tout. On laisse
   les anciennes classes legacy (.pos-v4-operator-bar, .pos-v4-eyebrow,
   .pos-v4-title, .pos-v4-status-row) en passe-plat — pas de redéfinition. */
.pos-v4-operator-bar {
  /* Reset : le V5 prend le relais */
  background: transparent;
  color: inherit;
  border: 0;
  min-height: 0;
}
.pos-v4-eyebrow,
.pos-v4-title,
.pos-v4-status-row,
.pos-v4-status-row span {
  /* Reset legacy : les V5 classes prennent le relais */
  color: inherit;
  background: transparent;
}

/* === 3. SEARCH — déjà géré par PosV5SearchInput, neutralisation legacy === */
/* [CAISSE COMPACTE 2026-11-24] La recherche vit au bout de la ligne des pastilles (trois classes : la règle doit
   l'emporter sur le style « scoped » de PosV5SearchInput). */
.pos-shortcuts .pos-v4-search {
  order: -1;
  flex: 1 1 190px;
  min-width: 150px;
  height: 32px;
  padding: 0 12px;
  gap: 6px;
  border-radius: 999px;
  box-shadow: none;
}
.pos-shortcuts .pos-v4-search :deep(input) {
  font-size: 13px;
}

/* === 4. CART HEAD — neutralisation legacy === */
.pos-v4-cart-head {
  background: transparent;
}
.pos-v4-cart-table thead {
  background: transparent !important;
}

/* === 5. CART FOOTER — neutralisation legacy === */
.pos-v4-cart-footer {
  background: transparent !important;
  box-shadow: none !important;
}
.pos-v4-total-row {
  /* Le hero V5 prend le relais */
  background: transparent !important;
  border: 0 !important;
  min-height: 0 !important;
}

/* === 6. PRODUCT TILES ===
   [POS-V5 R2 2026-05-02] Les tiles produits (.pos-item-tile / .pos-v5-tile) sont
   désormais entièrement gérées par le styling scoped d'ItemComponent.vue (photo
   hero 4/3, body name+price+add, hover lift+scale image). On supprime les
   :deep() overrides ici pour éviter une bataille de spécificité avec le
   composant enfant — single source of truth = ItemComponent.vue. */

/* === 7. RESPONSIVE === */
@media (max-width: 767px) {
  .fk-pos-v4.pos-v5-shell {
    margin: -8px;
    padding: 10px;
    padding-bottom: 76px;
  }
  .pos-v4-main { padding-right: 0; }
}

/* =============================================================================
   7B. POS MAIN-PAGE SHORTCUTS — [Wave X X2 P-OWNER 2026-05-21]
   -----------------------------------------------------------------------------
   2 compact panels rendered ABOVE the search input + category strip when
   either readyOrders or kioskCashOrders is non-empty. Goal: cashier never
   has to leave /admin/pos to validate a "Prêt à livrer" or "Encaisser borne"
   action — the click-targets are 1-tap inline on the main page.
   - Max 4 rows per panel (slice).
   - "Voir plus" link appears when count > 4 (overflow to tracker or panel).
   - Zero footprint when both lists are empty (v-if root).
   - Compact ~72-88px tall so the products grid stays the primary surface.
   ============================================================================= */
.pos-shortcuts {
  display: flex;
  flex-wrap: wrap;
  /* [FINITION 2026-11-04] Un panneau ne s'étire pas à la hauteur du plus rempli. */
  align-items: flex-start;
  gap: 6px;
  padding: 0 2px;
  margin: 0 0 6px 0;
}
.pos-shortcuts__panel {
  flex: 1 1 320px;
  min-width: 280px;
  background: var(--pos-v5-surface, #fff);
  border: 1px solid var(--pos-v5-border, #eadfd2);
  border-radius: 10px;
  padding: 8px 10px;
  box-shadow: 0 1px 3px rgba(26, 26, 26, 0.05);
}
.pos-shortcuts__panel--ready {
  border-left: 4px solid var(--pos-v5-success, #2c8c4a);
}
.pos-shortcuts__panel--cash {
  border-left: 4px solid var(--pos-v5-brand-red, #cf3a3a);
}
/* [T-B ALERTE-WEB 2026-08-16 · GOAL owner] Accent bleu pâle → rouge vif.
   Owner : « je ne détecte même pas qu'il y a une commande depuis le site web » —
   le bleu discret se fondait dans l'écran. Rouge distinct de --pos-v5-brand-red
   (déjà utilisé par le panneau "cash-pending kiosk" juste au-dessus) pour ne
   pas confondre les deux panneaux au premier coup d'œil. */
.pos-shortcuts__panel--web {
  border-left: 4px solid #d32f2f;
}
/* [GOAL REMARQUES 2026-10-03 · R-012] Dès qu'une commande du site attend, TOUT le panneau passe au rouge
   (fond teinté + bordure pleine) : un liseré de 4 px ne se voyait pas au comptoir. Vide, il reste neutre. */
.pos-shortcuts__panel--web:not(.pos-shortcuts__panel--empty) {
  background: #FEF2F2;
  border: 2px solid #B91C1C;
  border-left-width: 6px;
}
.pos-shortcuts__panel--web:not(.pos-shortcuts__panel--empty) .pos-shortcuts__num {
  color: #991B1B;
}
/* [GOAL REMARQUES 2026-10-03 · R-016] « Valider le retrait » — vert « fait », blanc 5,1:1. */
.pos-shortcuts__cta--pickup {
  background: #15803D;
  color: #FFFFFF;
}
.pos-shortcuts__cta--pickup:hover:not(:disabled) {
  background: #166534;
}
/* [GOAL REMARQUES 2026-10-03 · R-009] Aperçu technique sous le N° (pleine largeur de la ligne). */
.pos-shortcuts__apercu {
  flex-basis: 100%;
  order: 10;
  font-size: 12px;
  font-weight: 700;
  color: #1F2937;
  letter-spacing: 0.2px;
  overflow-wrap: break-word;
  word-break: normal;
}
/* [REMISE EN UN APPUI 2026-11-18] Puces de remise et de motif : cibles de 36 px, lisibles au doigt. */
.pos-remise-chips { display: flex; flex-wrap: wrap; gap: 4px; }
.pos-remise-chip {
  min-height: 36px; padding: 0 10px; border-radius: 8px; border: 1px solid #D9DBE9; background: #FFFFFF;
  color: #1F2937; font-size: 13px; font-weight: 700; cursor: pointer; transition: background-color .12s ease, border-color .12s ease;
}
.pos-remise-chip:hover { border-color: #F4501E; }
.pos-remise-chip.is-on { background: #F4501E; border-color: #F4501E; color: #FFFFFF; }
.pos-remise-chip--motif { font-weight: 600; font-size: 12px; }
.pos-remise-chip--motif.is-on { background: #1A1A1A; border-color: #1A1A1A; }
.pos-remise-chip--retirer { border-style: dashed; color: #B42318; border-color: #F3B4AE; }
/* [CONTENU AVANT ACCEPTATION 2026-11-15] Le panneau garde une hauteur bornée : au-delà de ~2 commandes détaillées
   il défile, pour que la grille des produits ne descende pas pendant le coup de feu. */
.pos-shortcuts__panel--web .pos-shortcuts__list {
  max-height: 300px;
  overflow-y: auto;
  overscroll-behavior: contain;
}
/* [CONTENU AVANT ACCEPTATION 2026-11-15] Client, articles et note sous une commande web (pleine largeur). */
.pos-shortcuts__web-detail {
  flex-basis: 100%;
  order: 11;
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: 12px;
  color: #1F2937;
  min-width: 0;
}
.pos-shortcuts__web-client,
.pos-shortcuts__web-articles {
  overflow-wrap: break-word;
}
/* [CAISSE COMPACTE 2026-11-24] Panneau large (il occupe souvent toute la largeur de la caisse) : le client et les
   articles se rangent SUR la ligne de la commande, entre le numéro et le prix, au lieu de deux lignes dessous —
   une commande web passe de ~94 px à ~44 px de haut. Panneau étroit : inchangé (détail sous la ligne).
   Le conteneur n'est déclaré que sur le panneau REMPLI : vide, c'est une pastille dont la largeur vient du texte. */
.pos-shortcuts__panel--web:not(.pos-shortcuts__panel--empty) {
  container-type: inline-size;
  container-name: fileweb;
}
@container fileweb (min-width: 760px) {
  .pos-shortcuts__item {
    flex-wrap: nowrap;
  }
  .pos-shortcuts__item > * {
    flex-shrink: 0;
  }
  .pos-shortcuts__web-detail {
    order: 1;
    flex: 1 1 0;
    flex-direction: row;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 2px 12px;
  }
  .pos-shortcuts__price {
    order: 2;
    margin-inline-start: 0;
  }
  .pos-shortcuts__actions {
    order: 3;
  }
}
.pos-shortcuts__web-client {
  font-weight: 700;
}
.pos-shortcuts__web-note {
  padding: 2px 6px;
  border-radius: 4px;
  background: #FEF3C7;
  color: #78350F;
  font-weight: 700;
  overflow-wrap: break-word;
}
.pos-shortcuts__heure {
  font-size: 12px;
  font-weight: 700;
  color: #374151;
  font-variant-numeric: tabular-nums;
}
.pos-shortcuts__apercu-plus {
  color: #374151;
  font-weight: 800;
}
/* [GOAL REMARQUES 2026-10-03 · R-017] Minutes de préparation à côté de « Accepter ». */
.pos-shortcuts__prep {
  width: 3.6rem;
  min-height: 36px;
  padding: 0 6px;
  border: 1px solid #B91C1C;
  border-radius: 6px;
  background: #FFFFFF;
  color: #111827;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  text-align: center;
}
.pos-shortcuts__prep-unit {
  margin-inline-end: 4px;
  font-size: 12px;
  font-weight: 700;
  color: #374151;
}
/* [GOAL REMARQUES 2026-10-03 · R-015] ✕ « Retirer le client » sur la pastille fidélité. */
.pos-v5-loyalty__retirer {
  margin-inline-start: auto;
  min-width: 36px;
  min-height: 36px;
  border-radius: 9999px;
  border: 1px solid currentColor;
  background: transparent;
  color: inherit;
  font-weight: 800;
  line-height: 1;
  cursor: pointer;
}
.pos-v5-loyalty__retirer:hover {
  background: rgba(0, 0, 0, 0.08);
}
.pos-shortcuts__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
}
.pos-shortcuts__title {
  margin: 0;
  font-size: 12px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--pos-v5-text, #1a1a1a);
  display: flex;
  align-items: center;
  gap: 6px;
}
.pos-shortcuts__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.pos-shortcuts__item {
  /* [owner 2026-07-08 #2b] flex-wrap au lieu d'une grille 3-col rigide : la ligne
     accueille désormais N°/badge/prix + 2 boutons Imprimer + Encaisser, et passe
     proprement à la ligne si l'espace manque. */
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 8px;
  padding: 4px 6px;
  border-radius: 6px;
  background: var(--pos-v5-surface-2, #faf6f1);
  font-size: 13px;
}
.pos-shortcuts__price { margin-inline-start: auto; }
/* [owner 2026-07-08 #2b] Boutons « Imprimer » (cuisine/client) dans la ligne à encaisser. */
.pos-shortcuts__print-group {
  display: inline-flex;
  gap: 4px;
}
.pos-shortcuts__print-btn {
  padding: 5px 8px;
  border: 1px solid var(--pos-v5-border, #e3d9cc);
  border-radius: 6px;
  background: #fff;
  color: var(--pos-v5-text, #1a1a1a);
  font-size: 11px;
  font-weight: 700;
  white-space: nowrap;
  cursor: pointer;
  font-family: inherit;
  transition: background 120ms ease, transform 80ms ease;
}
.pos-shortcuts__print-btn:hover:not(:disabled) { background: #f4efe8; transform: translateY(-1px); }
.pos-shortcuts__print-btn:active:not(:disabled) { transform: translateY(0); }
.pos-shortcuts__print-btn:disabled { opacity: 0.55; cursor: not-allowed; }
.pos-shortcuts__num {
  font-weight: 700;
  color: var(--pos-v5-text, #1a1a1a);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.pos-shortcuts__price {
  font-variant-numeric: tabular-nums;
  color: var(--pos-v5-muted, #555);
  font-weight: 600;
  text-align: right;
  white-space: nowrap;
}
/* [ULTRA-AUDIT 2026-09-26 · P0-18/A2] Badge date (rouge, alerte) — n'apparaît QUE si une
   commande de la file "à encaisser" n'est pas du jour, pour ne jamais confondre deux
   commandes qui partagent le même N° court (compteur quotidien remis à zéro par branche). */
.pos-shortcuts__date-badge {
  display: inline-flex;
  align-items: center;
  padding: 1px 7px;
  border-radius: 999px;
  background: #fef2f2;
  color: #b91c1c;
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.02em;
  white-space: nowrap;
}
/* [C4-CAISSE-TELEPHONE 2026-07-07] Badge « Tél » dans la file à encaisser (indigo, distinct). */
.pos-shortcuts__badge-phone {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  padding: 1px 7px;
  border-radius: 999px;
  background: #eef2ff;
  color: #4338ca;
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.02em;
  white-space: nowrap;
}
/* [C4-CAISSE-TELEPHONE 2026-07-07] Bouton « Commande téléphone » (secondaire, sous le CTA payer). */
.pos-phone-order-cta {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 1px;
  width: 100%;
  padding: 8px 12px;
  border: 1px solid #c7d2fe;
  border-radius: 12px;
  background: #eef2ff;
  color: #3730a3;
  font-family: inherit;
  cursor: pointer;
  transition: background 120ms ease, transform 80ms ease;
}
.pos-phone-order-cta:hover:not(:disabled) { background: #e0e7ff; transform: translateY(-1px); }
.pos-phone-order-cta:active:not(:disabled) { transform: translateY(0); }
.pos-phone-order-cta:disabled { opacity: 0.6; cursor: not-allowed; }
/* [E2E 2026-10-23 C2-004] « Commande livraison » aux couleurs de la charte Cayenne (sombre #1A1A1A, accent jaune #FFB800),
   distinct du bouton orange « Commande » qui, lui, encaisse maintenant. */
.pos-delivery-order-cta { background: #1A1A1A; border-color: #1A1A1A; color: #fff; }
.pos-delivery-order-cta:hover:not(:disabled) { background: #2b2b2b; }
.pos-delivery-order-cta .pos-phone-order-cta__hint { color: #FFB800; opacity: 1; }
.pos-phone-order-cta__label { font-size: 14px; font-weight: 800; }
.pos-phone-order-cta__hint { font-size: 10px; font-weight: 600; opacity: 0.8; line-height: 1.2; text-align: center; }
/* [GOAL-8AXES V6 2026-08-05] Écrans peu hauts (1366×768 constaté en repro V2) :
   le CTA « Commande téléphone » était clippé ~50px sous la ligne de flottaison.
   On compacte le pied d'actions pour qu'il tienne TOUJOURS à l'écran. */
@media (max-height: 820px) {
  /* [FINITION 2026-11-04] Sous-titre masqué ⇒ l'icône restait seule sur sa ligne (bouton de 60 px à
     1366×768). Icône et libellé côte à côte : ~22 px rendus aux lignes de vente, libellé inchangé. */
  .pos-phone-order-cta { padding: 5px 10px; flex-direction: row; justify-content: center; gap: 8px; }
  .pos-phone-order-cta__hint { display: none; }
  .pos-v4-action-pay { --posv5-btn-h-xl: 44px; }
}
.pos-shortcuts__cta {
  padding: 6px 12px;
  border: 0;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  font-family: inherit;
  transition: background 120ms ease, transform 80ms ease;
}
.pos-shortcuts__cta:hover:not(:disabled) { transform: translateY(-1px); }
.pos-shortcuts__cta:active:not(:disabled) { transform: translateY(0); }
.pos-shortcuts__cta:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}
.pos-shortcuts__cta--ready {
  background: var(--pos-v5-success, #2c8c4a);
  color: #fff;
}
.pos-shortcuts__cta--ready:hover:not(:disabled) {
  background: var(--pos-v5-success-dark, #1f6437);
}
.pos-shortcuts__cta--cash {
  background: var(--pos-v5-brand-red, #cf3a3a);
  color: #fff;
}
.pos-shortcuts__cta--cash:hover:not(:disabled) {
  background: var(--pos-v5-brand-red-dark, #b32f2f);
}
/* [WEB-CAISSE-SYNC 2026-07-13] CTA « Traiter » commande web.
   [GOAL REMARQUES 2026-10-03 · R-012] Propriétaire : « ça doit afficher en rouge parce que le bleu […]
   c'est la détecte même pas ». Le bleu « info » est remplacé par un rouge plein (blanc 6,5:1). */
.pos-shortcuts__cta--web {
  background: #B91C1C;
  color: #FFFFFF;
}
.pos-shortcuts__cta--web:hover:not(:disabled) {
  background: #991B1B;
}
/* [C1 2026-07-18] Accept INLINE (principal, bleu plein) + Détails (secondaire, contour). */
.pos-shortcuts__actions {
  display: inline-flex;
  gap: 6px;
  align-items: center;
}
/* [GOAL REMARQUES 2026-10-03 · R-012] Contour ROUGE (≥ 5,9:1 sur le fond teinté du panneau). */
.pos-shortcuts__cta--web-details {
  background: transparent;
  color: #B91C1C;
  border: 1px solid #B91C1C;
  padding: 5px 10px;
}
.pos-shortcuts__cta--web-details:hover:not(:disabled) {
  background: rgba(185, 28, 28, 0.10);
}
.pos-shortcuts__more {
  display: inline-block;
  margin-top: 6px;
  font-size: 11px;
  font-weight: 700;
  color: var(--pos-v5-muted, #555);
  text-decoration: underline;
  cursor: pointer;
  background: transparent;
  border: 0;
  padding: 0;
  font-family: inherit;
}
.pos-shortcuts__more:hover {
  color: var(--pos-v5-brand-red, #cf3a3a);
}

/* [Q10 P-OWNER 2026-05-21] Empty-state + last-refresh subtleties.
   - .pos-shortcuts__empty : single faint italic line, centered, ~13px so
     it does NOT take more visual space than the 4 filled rows would.
   - .pos-shortcuts__refresh : 11px gray label, anchored under the empty
     copy (or under the list when filled), giving the cashier a visible
     "polling is alive" health signal even on a calm period.
   - .pos-shortcuts__panel--empty : softer left border tint so an empty
     panel is visually less assertive than a filled one (no red/green
     alarm at idle). */
.pos-shortcuts__empty {
  margin: 6px 0 0 0;
  padding: 6px 4px;
  font-size: 13px;
  font-style: italic;
  color: var(--pos-v5-muted, #6b6b6b);
  text-align: center;
  background: transparent;
}
.pos-shortcuts__refresh {
  margin: 4px 0 0 0;
  font-size: 11px;
  color: var(--pos-v5-muted-2, #9a9a9a);
  text-align: center;
  font-variant-numeric: tabular-nums;
}
/* [CAISSE COMPACTE 2026-11-24 · propriétaire] « Agrandir au maximum l'espace. »
   Une file VIDE n'est plus un cadre (≈ 120 px de haut, six cadres sur deux rangées à 1280 px : 583 px mesurés)
   mais une PASTILLE d'une ligne — « Prêt à livrer (0) » — rangée en tête, sur une ligne d'état. Rien n'est
   retiré : la file reste affichée en permanence (décision Q10, on distingue toujours « calme » de « en panne »),
   la phrase « Aucune commande… » reste lue par les lecteurs d'écran, et le relevé périmé s'affiche en ambre.
   Dès qu'une file a quelque chose à traiter, elle redevient un panneau complet, sous la ligne des pastilles. */
.pos-shortcuts__panel--empty {
  order: -1;
  flex: 0 1 auto;
  min-width: 0;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  min-height: 32px;
  padding: 3px 10px;
  border-left-width: 1px;
  border-left-color: var(--pos-v5-border, #eadfd2);
  border-radius: 999px;
  box-shadow: none;
}
.pos-shortcuts__panel--empty .pos-shortcuts__head {
  margin: 0;
}
.pos-shortcuts__titre-court,
.pos-shortcuts__panel--empty .pos-shortcuts__titre-long {
  display: none;
}
.pos-shortcuts__panel--empty .pos-shortcuts__titre-court {
  display: inline;
}
.pos-shortcuts__panel--empty .pos-shortcuts__title {
  font-weight: 700;
  text-transform: none;
  letter-spacing: 0;
  color: var(--pos-v5-ink-soft, #5a5a5a);
  white-space: nowrap;
}
.pos-shortcuts__panel--empty .pos-shortcuts__empty,
.pos-shortcuts__panel--empty .pos-shortcuts__refresh:not(.pos-shortcuts__refresh--perime) {
  position: absolute;
  width: 1px;
  height: 1px;
  margin: -1px;
  padding: 0;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
}
.pos-shortcuts__refresh--perime {
  color: #92400e;
  font-weight: 700;
}
.pos-shortcuts__refresh--perime::before {
  content: "⚠ ";
}
.pos-shortcuts__panel--empty .pos-shortcuts__refresh--perime {
  margin: 0;
  white-space: nowrap;
}
.pos-shortcuts__saut {
  order: -1;
  flex: 0 0 100%;
  height: 0;
  margin-top: -6px;
}

@media (max-width: 640px) {
  .pos-shortcuts { flex-direction: column; }
  .pos-shortcuts__panel { flex: 1 1 auto; }
}

/* =============================================================================
   8. KIOSK CASH PANEL drawer (inline dans PosComponent — restyle V5)
   -----------------------------------------------------------------------------
   Refonte avec tokens V5 — palette warm cohérente, typo Inter, ombres warm.
   ============================================================================= */
.kiosk-cash-panel-overlay {
  position: fixed;
  inset: 0;
  z-index: var(--pos-v5-z-modal);
  background: rgba(26, 26, 26, 0.42);
  display: flex;
  align-items: flex-end;
  justify-content: flex-end;
  backdrop-filter: blur(2px);
}
.kiosk-cash-panel {
  background: var(--pos-v5-bg-panel);
  width: 420px;
  max-width: 100vw;
  height: 100vh;
  display: flex;
  flex-direction: column;
  box-shadow: -20px 0 48px rgba(26, 26, 26, 0.20);
  border-top-left-radius: var(--pos-v5-radius-xl);
  border-bottom-left-radius: var(--pos-v5-radius-xl);
  font-family: var(--pos-v5-font-sans);
}
.kiosk-cash-panel-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: var(--pos-v5-space-4) var(--pos-v5-space-5);
  border-bottom: 1px solid var(--pos-v5-border);
  background: linear-gradient(180deg, var(--pos-v5-brand-red-faint), var(--pos-v5-bg-panel) 70%);
  font-weight: var(--pos-v5-weight-extrabold);
  font-size: var(--pos-v5-text-h6);
  color: var(--pos-v5-ink);
}
.kiosk-cash-panel-header-actions {
  display: inline-flex;
  align-items: center;
  gap: var(--pos-v5-space-2);
}
.kiosk-cash-panel-history-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 5px 10px;
  border-radius: var(--pos-v5-radius-sm);
  border: 1px solid var(--pos-v5-border);
  background: var(--pos-v5-bg-panel);
  color: var(--pos-v5-ink);
  font-size: var(--pos-v5-text-caption);
  font-weight: var(--pos-v5-weight-bold);
  text-decoration: none;
  transition: all var(--pos-v5-duration-fast) var(--pos-v5-ease-standard);
}
.kiosk-cash-panel-history-link:hover {
  background: var(--pos-v5-brand-red-soft);
  border-color: var(--pos-v5-brand-red);
  color: var(--pos-v5-brand-red);
}
.kiosk-cash-panel-close {
  width: 36px;
  height: 36px;
  border: 0;
  border-radius: var(--pos-v5-radius-pill);
  background: var(--pos-v5-bg-subtle);
  color: var(--pos-v5-ink-soft);
  cursor: pointer;
  font-size: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transition: all var(--pos-v5-duration-fast) var(--pos-v5-ease-standard);
}
.kiosk-cash-panel-close:hover {
  background: var(--pos-v5-danger-soft);
  color: var(--pos-v5-danger);
}
.kiosk-cash-detail-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 5px 10px;
  border-radius: var(--pos-v5-radius-sm);
  border: 1px solid var(--pos-v5-border);
  background: var(--pos-v5-bg-panel);
  color: var(--pos-v5-ink);
  font-size: var(--pos-v5-text-caption);
  font-weight: var(--pos-v5-weight-semibold);
  text-decoration: none;
  white-space: nowrap;
  transition: all var(--pos-v5-duration-fast) var(--pos-v5-ease-standard);
}
.kiosk-cash-detail-btn:hover {
  background: var(--pos-v5-brand-red-soft);
  border-color: var(--pos-v5-brand-red);
  color: var(--pos-v5-brand-red);
}
.kiosk-cash-panel-body {
  flex: 1;
  overflow-y: auto;
  padding: var(--pos-v5-space-4);
  display: flex;
  flex-direction: column;
  gap: var(--pos-v5-space-3);
  background: var(--pos-v5-bg-app);
}
.kiosk-cash-loading,
.kiosk-cash-empty {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--pos-v5-space-8);
  color: var(--pos-v5-ink-muted);
  font-size: var(--pos-v5-text-body);
  text-align: center;
}
.kiosk-cash-spinner {
  width: 32px;
  height: 32px;
  border: 3px solid var(--pos-v5-bg-subtle);
  border-top-color: var(--pos-v5-brand-red);
  border-radius: 50%;
  animation: kiosk-cash-spin 0.8s linear infinite;
}
@keyframes kiosk-cash-spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) {
  .kiosk-cash-spinner { animation: none; }
}
.kiosk-cash-order-card {
  background: var(--pos-v5-bg-panel);
  border: 1px solid var(--pos-v5-border);
  border-left: 4px solid var(--pos-v5-brand-red);
  border-radius: var(--pos-v5-radius-md);
  padding: var(--pos-v5-space-3) var(--pos-v5-space-4);
  display: flex;
  flex-direction: column;
  gap: 6px;
  box-shadow: var(--pos-v5-shadow-sm);
  transition: box-shadow var(--pos-v5-duration-fast) var(--pos-v5-ease-standard);
}
.kiosk-cash-order-card:hover {
  box-shadow: var(--pos-v5-shadow-md);
}
.kiosk-cash-order-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.kiosk-cash-order-num {
  font-weight: var(--pos-v5-weight-extrabold);
  font-size: var(--pos-v5-text-body-lg);
  color: var(--pos-v5-ink);
}
.kiosk-cash-order-total {
  font-weight: var(--pos-v5-weight-extrabold);
  color: var(--pos-v5-brand-red);
  font-size: var(--pos-v5-text-body-lg);
  font-feature-settings: "tnum";
  font-variant-numeric: tabular-nums;
}
.kiosk-cash-order-items {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.kiosk-cash-item-pill {
  background: var(--pos-v5-bg-subtle);
  border-radius: var(--pos-v5-radius-pill);
  padding: 2px 8px;
  font-size: 11px;
  font-weight: var(--pos-v5-weight-semibold);
  color: var(--pos-v5-ink-soft);
}
.kiosk-cash-item-pill.more {
  background: var(--pos-v5-brand-red-soft);
  color: var(--pos-v5-brand-red);
}
/* [GAP-25-2] Bouton Encaisser (kiosk-cash) */
.kiosk-cash-collect-btn {
  padding: 8px 14px;
  border-radius: var(--pos-v5-radius-sm);
  border: 0;
  background: var(--pos-v5-success);
  color: var(--pos-v5-ink-on-dark);
  font-size: var(--pos-v5-text-caption);
  font-weight: var(--pos-v5-weight-extrabold);
  cursor: pointer;
  transition: all var(--pos-v5-duration-fast) var(--pos-v5-ease-standard);
  white-space: nowrap;
  box-shadow: var(--pos-v5-shadow-success);
}
.kiosk-cash-collect-btn:hover { background: var(--pos-v5-success-dark); }
.kiosk-cash-collect-btn:disabled,
.kiosk-cash-cancel-btn:disabled { opacity: 0.5; cursor: not-allowed; }
.kiosk-cash-cancel-btn {
  border: 0;
  background: var(--pos-v5-danger-soft);
  color: var(--pos-v5-danger-dark);
  border-radius: var(--pos-v5-radius-pill);
  padding: 6px 12px;
  font-size: 11px;
  font-weight: var(--pos-v5-weight-extrabold);
  cursor: pointer;
  transition: all var(--pos-v5-duration-fast) var(--pos-v5-ease-standard);
}
.kiosk-cash-cancel-btn:hover { background: var(--pos-v5-danger-ghost); }
.kiosk-cash-order-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: var(--pos-v5-text-caption);
  color: var(--pos-v5-ink-muted);
}
.kiosk-cash-order-status {
  color: var(--pos-v5-success-dark);
  font-weight: var(--pos-v5-weight-semibold);
}
.kiosk-cash-panel-footer {
  padding: var(--pos-v5-space-3) var(--pos-v5-space-4);
  border-top: 1px solid var(--pos-v5-border);
  background: var(--pos-v5-bg-panel);
}
.kiosk-cash-refresh-btn {
  width: 100%;
  padding: 10px;
  background: var(--pos-v5-bg-subtle);
  border: 1px solid var(--pos-v5-border);
  border-radius: var(--pos-v5-radius-md);
  font-size: var(--pos-v5-text-body);
  font-weight: var(--pos-v5-weight-semibold);
  cursor: pointer;
  color: var(--pos-v5-ink);
  transition: all var(--pos-v5-duration-fast) var(--pos-v5-ease-standard);
}
.kiosk-cash-refresh-btn:hover {
  background: var(--pos-v5-brand-red-soft);
  border-color: var(--pos-v5-brand-red);
  color: var(--pos-v5-brand-red);
}

/* Slide-in panel transitions */
.slide-panel-enter-active,
.slide-panel-leave-active { transition: opacity var(--pos-v5-duration-base); }
.slide-panel-enter-from,
.slide-panel-leave-to { opacity: 0; }
.slide-panel-enter-active .kiosk-cash-panel,
.slide-panel-leave-active .kiosk-cash-panel { transition: transform var(--pos-v5-duration-slow) var(--pos-v5-ease-standard); }
.slide-panel-enter-from .kiosk-cash-panel,
.slide-panel-leave-to .kiosk-cash-panel { transform: translateX(100%); }

/* =============================================================================
   ENCAISSER MODAL (Wave W) — REMOVED in Wave X X1.
   The mode-picker template + .encaisser-modal-* / .encaisser-mode-* styles
   moved into the standalone PosCounterCollectModal.vue sibling component
   (resources/js/components/admin/pos/PosCounterCollectModal.vue) which
   reuses the same V5 design language with hero total card + PosV5Numpad +
   rendu calc. Visual continuity is preserved; CSS class names changed to
   `.cc-*` (counter-collect) inside the new component, scoped via `<style
   scoped>` so global selectors are clean. Wave W styles intentionally
   deleted — keeping orphan classes would trip dead-CSS sentinels and dilute
   the actual styling surface used by the new SSOT modal.
   ============================================================================= */
.fade-enter-active,
.fade-leave-active { transition: opacity 160ms ease; }
.fade-enter-from,
.fade-leave-to { opacity: 0; }

/* =============================================================================
   POS OFFLINE — banner + queue-depth badge ([POS-OFFLINE-WIRE 2026-05-17])
   -----------------------------------------------------------------------------
   Banner sticks at the top of the POS shell while !isOnline. Yellow (#FFD700)
   matches "warning / degraded" semantics and contrasts the warm cream V5 bg.
   Queue-depth badge is shown discreetly in the operator status row even when
   online if pending replays remain (post-flush trickle).
   ============================================================================= */
.pos-offline-banner {
  position: sticky;
  top: 0;
  z-index: 9999;
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 12px 16px;
  background: #FFD700;
  color: #1A1A1A;
  font-weight: 700;
  font-size: 14px;
  line-height: 1.3;
  border-bottom: 2px solid #B8860B;
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.12);
}
.pos-offline-banner__label { letter-spacing: 0.5px; }
.pos-offline-banner__detail { flex: 1; }
.pos-offline-banner--quarantine {
  background: #FDE8E8;
  color: #7F1D1D;
  border-bottom-color: #B91C1C;
}
.pos-offline-banner__sync {
  padding: 6px 14px;
  background: #1A1A1A;
  color: #FFD700;
  border: 0;
  border-radius: 999px;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  transition: background 120ms ease;
}
.pos-offline-banner__sync:hover:not(:disabled) { background: #333; }
.pos-offline-banner__sync:focus-visible { outline: 3px solid currentColor; outline-offset: 2px; }
.pos-offline-banner__sync:disabled { opacity: 0.5; cursor: not-allowed; }
.pos-offline-banner__sync--secondary {
  background: transparent;
  color: currentColor;
  border: 1px solid currentColor;
}

.pos-queue-depth-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  background: rgba(255, 215, 0, 0.18);
  color: #8B6F00;
  border: 1px solid rgba(184, 134, 11, 0.4);
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  margin-left: 6px;
}
.pos-queue-depth-badge--quarantine {
  background: rgba(185, 28, 28, 0.12);
  color: #991B1B;
  border-color: rgba(185, 28, 28, 0.4);
}

/* [HEAL B2-P6-F01 2026-05-26] Confirm-before-cancel dialog styles for
   the kiosk-cash (counter-collect) destructive-action gate. Style
   tokens mirror PosOrdersTrackerComponent .pos-tracker-cancel-* with a
   distinct .pos-kiosk-cash-cancel-* prefix (scoped style cannot bleed
   the tracker classes here). */
.pos-kiosk-cash-cancel-overlay {
  position: fixed;
  inset: 0;
  z-index: 2500;
  background: rgba(15, 23, 42, 0.5);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
}
.pos-kiosk-cash-cancel-card {
  width: min(480px, 100%);
  background: #fff;
  border-radius: 16px;
  box-shadow: 0 24px 48px rgba(15, 23, 42, 0.24);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.pos-kiosk-cash-cancel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 20px;
  border-bottom: 1px solid #e5e7eb;
}
.pos-kiosk-cash-cancel-head h3 {
  margin: 0;
  font-size: 16px;
  font-weight: 700;
  color: #0f172a;
}
.pos-kiosk-cash-cancel-close {
  width: 32px;
  height: 32px;
  border-radius: 999px;
  border: 1px solid #e5e7eb;
  background: #fff;
  color: #64748b;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease;
}
.pos-kiosk-cash-cancel-close:hover:not(:disabled) {
  background: #fee2e2;
  color: #b91c1c;
}
.pos-kiosk-cash-cancel-close:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
.pos-kiosk-cash-cancel-body {
  padding: 16px 20px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.pos-kiosk-cash-cancel-warning {
  margin: 0;
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 12px 14px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  border-left: 4px solid #dc2626;
  border-radius: 8px;
  color: #991b1b;
  font-size: 13px;
  font-weight: 600;
  line-height: 1.45;
}
.pos-kiosk-cash-cancel-warning i {
  flex-shrink: 0;
  color: #dc2626;
  font-size: 16px;
  line-height: 1.45;
}
.pos-kiosk-cash-cancel-target {
  margin: 0;
  font-size: 13px;
  color: #64748b;
}
.pos-kiosk-cash-cancel-target strong {
  color: #0f172a;
  font-weight: 700;
}
.pos-kiosk-cash-cancel-label {
  font-size: 13px;
  font-weight: 600;
  color: #0f172a;
}
.pos-kiosk-cash-cancel-textarea {
  width: 100%;
  min-height: 84px;
  padding: 10px 12px;
  border: 1px solid #e5e7eb;
  border-radius: 10px;
  font-size: 14px;
  color: #0f172a;
  background: #f9fafb;
  resize: vertical;
  transition: border-color 0.15s ease, background 0.15s ease;
}
.pos-kiosk-cash-cancel-textarea:focus {
  outline: none;
  border-color: #ef4444;
  background: #fff;
}
.pos-kiosk-cash-cancel-error {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin: 0;
  padding: 10px 12px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  border-radius: 8px;
  color: #991b1b;
  font-size: 13px;
  font-weight: 600;
}
.pos-kiosk-cash-cancel-error i {
  flex-shrink: 0;
  color: #dc2626;
}
.pos-kiosk-cash-cancel-foot {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding: 12px 20px;
  border-top: 1px solid #e5e7eb;
  background: #f9fafb;
}
.pos-kiosk-cash-cancel-btn {
  height: 40px;
  padding: 0 18px;
  border-radius: 10px;
  border: 1px solid #e5e7eb;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition: background 0.15s ease, color 0.15s ease, border-color 0.15s ease;
  display: inline-flex;
  align-items: center;
  gap: 8px;
}
.pos-kiosk-cash-cancel-btn--ghost {
  background: #fff;
  color: #0f172a;
}
.pos-kiosk-cash-cancel-btn--ghost:hover:not(:disabled) {
  background: #f1f5f9;
}
.pos-kiosk-cash-cancel-btn--ghost:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
.pos-kiosk-cash-cancel-btn--danger {
  background: #dc2626;
  border-color: #dc2626;
  color: #fff;
}
.pos-kiosk-cash-cancel-btn--danger:hover:not(:disabled) {
  background: #b91c1c;
  border-color: #b91c1c;
}
.pos-kiosk-cash-cancel-btn--danger:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

/* =============================================================================
   [GOAL CAISSE CONTRÔLE 2026-09-02] Bouton « Commandes » + compteur cuisine du ticket
   -----------------------------------------------------------------------------
   Aucune couleur en dur : uniquement des jetons `--pos-v5-*`. À noter pour qui
   éditera les panneaux raccourcis plus bas : ils peignent avec `--pos-v5-surface`,
   `--pos-v5-text` et `--pos-v5-surface-2`, TROIS jetons qui n'existent nulle part
   dans `resources/` — ils tombent donc toujours sur leurs valeurs de repli, qui ne
   sont pas celles de la charte. Ce bloc-ci n'hérite pas de cette dérive.
   ============================================================================= */

/* Deux pastilles côte à côte dans le slot `badge` du bouton — jamais un total :
   « 3 à encaisser » et « 2 prêtes » ne sont pas de même nature, et « 5 » ne
   correspondrait à aucune action. */
.pos-ctrl-pastille {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    padding: 0 5px;
    height: 18px;
    border-radius: 9px;
    font-size: 10px;
    font-weight: 800;
    line-height: 1;
    white-space: nowrap;
}
.pos-ctrl-pastille + .pos-ctrl-pastille { margin-left: 3px; }
.pos-ctrl-pastille--argent {
    background: var(--pos-v5-brand-red, #F4501E);
    color: #fff;
}
.pos-ctrl-pastille--pretes {
    background: var(--pos-v5-success, #1B8A3A);
    color: #fff;
}

/* L'enveloppe qui intercepte le clic simple sur « Suivi commandes ». Elle ne doit
   rien changer à la mise en page du cluster : `display: contents` la rend
   transparente pour le flex parent. */
.pos-op-suivi-intercept {
    display: contents;
}

/* Le compteur cuisine du ticket. `flex-shrink: 0` et placé dans l'en-tête NON
   défilant : à 720 px de haut, l'en-tête du panier chargé cache déjà 54 % de
   lui-même — ajouter la ligne la plus utile de l'écran dans la partie qu'on ne
   voit jamais aurait été un progrès imaginaire. */
.pos-v5-cart__cuisine {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    gap: 6px;
    width: 100%;
    min-height: 32px;
    margin-top: 6px;
    padding: 0 8px;
    text-align: left;
    border: 0;
    border-left: 3px solid var(--pos-v5-info, #2563EB);
    border-radius: 0 var(--pos-v5-radius-md, 12px) var(--pos-v5-radius-md, 12px) 0;
    background: var(--pos-v5-info-soft, #EFF6FF);
    color: var(--pos-v5-info, #2563EB);
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}
/* [FINITION 2026-11-04] Dès qu'une commande est en cuisine, la phrase (« 1 en cuisine · la plus ancienne
   depuis 42 min · vous serez le 2ᵉ ») passe sur 2 lignes à interligne normal (~42 px au lieu de 29) et, à
   1024×600, poussait le champ « Nom du client » sous le pli de l'en-tête (sentinelle goal-caisse-fix2,
   mesuré avec une commande réellement en cuisine). Écrans bas : interligne serré, les 2 lignes tiennent
   dans la hauteur d'une seule, rien n'est tronqué (le rang reste lisible). */
@media (max-height: 820px) {
    .pos-v5-cart__cuisine {
        line-height: 1.15;
        padding-top: 2px;
        padding-bottom: 2px;
    }
}
/* Jamais masqué à zéro : une ligne absente est ambiguë (rien en cuisine, ou bloc
   cassé ?). Elle passe en sourdine, elle ne disparaît pas. */
.pos-v5-cart__cuisine--libre {
    border-left-color: var(--pos-v5-border-strong, #D9C9B8);
    background: var(--pos-v5-bg-subtle, #F7F3EC);
    color: var(--pos-v5-ink-muted, #8A8278);
}
/* [CAISSE GÈRE TOUT 2026-11-22] Titre du ticket et profondeur cuisine sur UNE rangée : une ligne de moins au-dessus du
   nom du client. La pastille cuisine prend la place restante et passe à la ligne si sa phrase est longue. */
.pos-v5-cart__head-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 10px;
}
.pos-v5-cart__head-row .pos-v5-cart__head-titles { margin-bottom: 0; flex: 0 0 auto; }
.pos-v5-cart__head-row .pos-v5-cart__eyebrow { display: none; }
.pos-v5-cart__head-row .pos-v5-cart__cuisine { flex: 1 1 150px; width: auto; margin-top: 0; }
/* Le mot « Programmer » est réservé aux lecteurs d'écran : le ticket fait 400 px au plus, et avec le mot la ligne (⏰, heure,
   +15 / +30 / +1 h) passait à 2 rangées à TOUTES les tailles mesurées (1280 → 1920), rognant l'en-tête de 45 px. L'icône ⏰,
   l'infobulle et le libellé accessible restent. */
.pos-v5-cart__sched-mot { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
/* Compte d'articles + « annuler la dernière ligne », ÉPINGLÉS en haut de la liste qui défile. Pleine largeur du corps
   (marges négatives = son rembourrage) et fond opaque : les lignes passent DESSOUS, jamais à travers. */
.pos-v5-cart__barre {
    position: sticky;
    top: calc(-1 * var(--pos-v5-space-3, 12px));
    z-index: 2;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin: calc(-1 * var(--pos-v5-space-3, 12px)) calc(-1 * var(--pos-v5-space-4, 16px)) var(--pos-v5-space-2, 8px);
    padding: 6px var(--pos-v5-space-4, 16px);
    background: var(--pos-v5-bg-panel, #fff);
    border-bottom: 1px solid var(--pos-v5-border, #EFE7DC);
}

/* [PRINT-DECISION-COUNTER-COLLECT 2026-09-24] Même bandeau que le prompt de
   ReceiptComponent (mêmes tokens --pos-v5-*), mais positionné en overlay fixe
   ici : contrairement à la vente directe, il n'y a pas de modale-hôte encore
   ouverte au moment où la question doit apparaître (le modal d'encaissement
   vient de se fermer). */
.pos-v5-print-decision {
    position: fixed;
    left: 50%;
    bottom: 24px;
    transform: translateX(-50%);
    z-index: 10000;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--pos-v5-space-3, 12px);
    padding: var(--pos-v5-space-4, 16px) 20px;
    background: var(--pos-v5-bg-panel, #fff);
    border: 1px solid var(--pos-v5-border, #e5e5e5);
    border-radius: var(--pos-v5-radius-md, 10px);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.18);
    text-align: center;
}
.pos-v5-print-decision-title {
    font-weight: 700;
    font-size: 1.05rem;
    color: var(--pos-v5-ink, #1a1a1a);
    margin: 0;
}
.pos-v5-print-decision-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: var(--pos-v5-space-3, 12px);
}
.pos-v5-receipt-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 8px 14px;
    border-radius: var(--pos-v5-radius-md, 10px);
    border: 1px solid transparent;
    font-size: 0.85rem;
    font-weight: 700;
    cursor: pointer;
    appearance: none;
    min-height: 36px;
}
.pos-v5-receipt-btn--ghost {
    background: var(--pos-v5-bg-subtle, #f2f2f2);
    color: var(--pos-v5-ink-soft, #555);
    border-color: var(--pos-v5-border, #e5e5e5);
}
.pos-v5-receipt-btn--client {
    background: var(--pos-v5-success, #1a7f37);
    color: #fff;
}
</style>
