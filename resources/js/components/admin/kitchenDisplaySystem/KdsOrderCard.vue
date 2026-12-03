<!--
  [kds/sprint-2 V-1] Single canonical KDS card. Replaces the per-source
  column-specific card markup that was duplicated 4× in the legacy
  KitchenDisplaySystemComponent.vue template (lines ~228-940).

  Structure (DESIGN_SPEC_KDS_V2_2026-05-11.md §3.2 ASCII):
    [TOP ACCENT STRIPE 6px — age or brand]
    [HEADER]
      meta row: [shortcut]  STATE pill + SOURCE chip   [ALLERGIE pill]
      main row: N°XX queue number (LEFT)  ATTENTE mm:ss (RIGHT)
    [BODY]
      KdsOrderLine × N (scroll if >5 items)
    [FOOTER]
      Prêt CTA — full width, 52px, brand #111827, with check icon
-->
<template>
  <div
    class="kds-card"
    :class="cardClass"
    :style="cardStyle"
    tabindex="0"
    role="region"
    :aria-label="ariaLabel"
    :data-order-id="order.id"
    @keydown.enter.self="onCardKeydownEnter"
  >
    <!-- TOP ACCENT STRIPE — dominant 2m signal -->
    <div class="kds-card__stripe" :style="{ background: stripeColor }"></div>

    <!-- [Heal-5 / PROPOSAL KDS Archive Undo 2026-05-25 — Path B compensating action]
         RAPPELÉ badge — surfaces when the orchestrator marks this order as
         recalled (chef "Annuler bump" on same station, or websocket fan-out
         from another station of the same branch). Lives ABOVE the header so
         it's the first thing the chef sees on re-injection. aria-live=polite
         announces the recall to screen-reader users. -->
    <div
      v-if="recallActive"
      class="kds-card__recall-badge"
      role="status"
      aria-live="polite"
      :aria-label="$t('label.kds_recall_badge_aria', { queue: order.queue_number || order.id })"
      :data-testid="`kds-card-recall-badge-${order.id}`"
    >
      {{ $t('label.kds_recall_badge') }}
    </div>

    <!-- HEADER -->
    <div class="kds-card__header" :style="{ background: headerBg }">
      <!-- meta row: slot + state/source + allergen -->
      <div class="kds-card__meta">
        <span v-if="shortcut" class="kds-card__shortcut" :title="$t('label.kds_bump_local_only_notice')">[{{ shortcut }}]</span>
        <span v-else class="kds-card__shortcut-spacer"></span>

        <div class="kds-card__state-source">
          <span class="kds-card__state-pill" :style="statePillStyle">
            <span class="kds-card__state-dot" :style="{ background: stateTheme.dot }"></span>
            {{ stateLabel }}
          </span>
          <span class="kds-card__source-chip" :style="sourceChipStyle">
            <span class="kds-card__source-label">{{ sourceLabel }}</span>
          </span>
        </div>

        <span
          v-if="hasAllergen"
          class="kds-card__allergen-pill"
          role="alert"
          aria-live="assertive"
        >
          ⚠ {{ $t('label.kds_allergie') }}
        </span>
        <span v-else class="kds-card__allergen-spacer"></span>
      </div>

      <!-- [CUISSON 2026-08-06 owner] BANDEAU DE CUISSON — au-dessus du numéro de commande,
           la toute première chose que le cuisinier lit. Il agrège TOUTES les viandes de la
           commande entière en une seule ligne symbolique : sa mission est de mettre à cuire,
           puis de préparer pains/sauces/crudités pendant la cuisson. Jumeau STRICT du ticket
           imprimé (OrderReceiptEscPosRenderer::renderKitchenTicket). -->
      <div
        v-if="cuissonTexte"
        class="kds-card__cuisson"
        :data-testid="`kds-card-cuisson-${order.id}`"
      >
        <span class="kds-card__cuisson-label">CUISSON</span>
        <span class="kds-card__cuisson-value keep-latin">{{ cuissonTexte }}</span>
      </div>

      <!-- [PAYÉ / NON PAYÉ + NUMÉRO CLIENT 2026-12-02 · propriétaire] Sur LEUR ligne : dans la ligne du haut, la mention écrasait
           « En ligne » (cassé en deux) et coupait la pastille « Allergie » (constaté à l'écran). Uber est réglé chez Uber. -->
      <div v-if="reglement || order.ticket_code" class="kds-card__infos">
        <span
          v-if="reglement"
          class="kds-card__reglement"
          :class="`kds-card__reglement--${reglement.cle}`"
          :data-testid="`kds-card-reglement-${order.id}`"
        >{{ reglement.texte }}</span>
        <span v-if="order.ticket_code" class="kds-card__ticket-client keep-latin" :data-testid="`kds-card-ticket-${order.id}`">Ticket client {{ order.ticket_code }}</span>
      </div>

      <!-- main row: queue number + elapsed -->
      <div class="kds-card__main">
        <div class="kds-card__queue keep-latin">
          <span class="kds-card__queue-prefix">N°</span>{{ order.queue_number || order.id }}
        </div>
        <div class="kds-card__elapsed-wrap">
          <!-- [KDS-SCHEDULED-CARD-MISLEADS 2026-07-22] Scheduled orders show their
               TARGET time so the chef reads "prévue 12:30" instead of mistaking the
               (now release-relative) ATTENTE timer for a huge overdue delay. -->
          <span
            v-if="scheduledHm"
            class="kds-card__scheduled"
            :data-testid="`kds-card-scheduled-${order.id}`"
          >
            <span aria-hidden="true">🕐</span> {{ scheduledForLabel }}
          </span>
          <span class="kds-card__elapsed-label" :style="{ color: elapsedLabelColor }">
            {{ $t('label.kds_attente') }}
          </span>
          <div
            class="kds-card__elapsed keep-latin"
            :class="bucket === 'critical' ? 'kds-pulse-digit' : ''"
            :style="{ color: elapsedColor }"
          >
            {{ elapsedFormatted }}
          </div>
        </div>
      </div>
    </div>

    <!-- BODY -->
    <!-- KDS-R1-05 heal: tabindex=0 + role=region + aria-label = Safari keyboard accessibility
         on scrollable overflow:auto region (axe-core 'scrollable-region-focusable' serious). -->
    <div
      ref="corps"
      class="kds-card__body"
      tabindex="0"
      role="region"
      :aria-label="$t('label.kds_card_body_aria', { queue: order.queue_number || order.id })"
      @scroll.passive="planifierMesure"
    >
      <!-- [Sprint 2A DEL-3 2026-05-16] Delivery block — only renders when
           the order is destined for delivery AND the backend has populated
           `order_address` (i.e. the eager-load was applied). Without this,
           the livreur sees a token + delivery_time and literally cannot
           deliver. Kept visually quiet (border-left accent, monospace
           latin digits for the phone) so it never out-screams the queue
           number or the elapsed timer. -->
      <div v-if="isDeliveryOrder" class="kds-card__delivery" data-testid="kds-card-delivery">
        <div v-if="deliveryAddressLine" class="kds-card__delivery-row">
          <span class="kds-card__delivery-icon" aria-hidden="true">&#128205;</span>
          <span class="kds-card__delivery-text">{{ deliveryAddressLine }}</span>
        </div>
        <div v-if="customerName" class="kds-card__delivery-row kds-card__delivery-row--muted">
          <span class="kds-card__delivery-icon" aria-hidden="true">&#128100;</span>
          <span class="kds-card__delivery-text">{{ customerName }}</span>
        </div>
        <a
          v-if="customerPhone"
          class="kds-card__delivery-row kds-card__delivery-phone keep-latin"
          :href="`tel:${customerPhone}`"
          :aria-label="$t('label.kds_call_customer_aria', { name: customerName || '', phone: customerPhone })"
        >
          <span class="kds-card__delivery-icon" aria-hidden="true">&#128241;</span>
          <span class="kds-card__delivery-text">{{ customerPhone }}</span>
        </a>
      </div>
      <template v-for="({ item, lines }, idx) in cuisine.produits" :key="item.id || idx">
        <div class="kds-card__item-block">
          <!-- [F-03 AUDIT CUISINIER 2026-08-01 · P1] Produit passé « 86 » PENDANT la
               préparation : le badge existait sur l'écran legacy mais avait disparu du
               board V2 (l'événement arrivait bien, plus personne ne l'affichait) → le
               cuisinier montait un produit en rupture sans le savoir. -->
          <div v-if="isItemOos(item)" class="kds-card__oos-badge" role="alert">
            {{ $t('pos.stock_rupture_alert', { name: item.item_name || item.name || '' }) }}
          </div>
          <KdsOrderLine
            v-for="(line, li) in lines"
            :key="li"
            :line="line"
          />
        </div>
      </template>
      <!-- [BOISSONS EN BAS 2026-12-02 · propriétaire] Comme sur le ticket : boissons et desserts tout en bas, pour ne rien oublier. -->
      <div v-if="cuisine.totaux.length || cuisine.seuls.length" class="kds-card__item-block kds-card__enbas" :data-testid="`kds-card-enbas-${order.id}`">
        <div class="kds-card__enbas-titre">BOISSONS / DESSERTS</div>
        <KdsOrderLine v-for="(t, ti) in cuisine.totaux" :key="`t${ti}`" :line="{ type: 'menu_child', label: t }" />
        <template v-for="({ item, lines }, si) in cuisine.seuls" :key="`s${item.id || si}`">
          <div v-if="isItemOos(item)" class="kds-card__oos-badge" role="alert">
            {{ $t('pos.stock_rupture_alert', { name: item.item_name || item.name || '' }) }}
          </div>
          <KdsOrderLine v-for="(line, li) in lines" :key="li" :line="line" />
        </template>
      </div>
      <div class="kds-card__body-fade"></div>
      <!-- [CARTES COUPÉES 2026-11-22 · owner « corrige les cartes coupées »] Une longue commande
           dépasse la hauteur de la carte : le reste défile DANS la carte, et le seul signal était
           une barre grise de 8 px — invisible à 2 m (et absente sur un écran tactile). Un vrai
           Uber du 21/11 cachait ainsi un Chicken Burger À CUIRE sous le pli. Ce bandeau dit
           combien de produits sont cachés et fait défiler la carte au toucher ; il disparaît
           quand tout est visible. Sticky : il reste collé au bas de la zone visible. -->
      <button
        v-if="produitsCaches > 0"
        type="button"
        class="kds-card__suite"
        :data-testid="`kds-card-suite-${order.id}`"
        @click.stop="voirLaSuite"
      >
        <span aria-hidden="true">▼</span>
        {{ libelleSuite }}
      </button>
    </div>

    <!-- FOOTER — bump CTA + (when awaiting counter encashment) a NON-blocking note -->
    <!-- [GOAL-2026-05-30 D1 — OWNER REVERSAL of Wave S-2 2026-05-20] Owner now wants the
         kitchen to PREPARE an order BEFORE encashment. So for a cash-at-counter order still
         awaiting collection (payment_pending_counter=true) we show a NON-blocking
         "Non encaissé / paiement en attente" note AND keep the bump CTA enabled — the chef can
         advance the order; the cashier collects later in /admin/encaissement. (The earlier
         "MUST NOT bump" gate was UI-only — the server never blocked it; comment was inaccurate.)
         For paid orders the note is hidden and only the CTA shows (unchanged). -->
    <div
      v-if="isCashPending && !tablette"
      class="kds-card__cash-pending kds-card__cash-pending--note"
      role="status"
      :aria-label="$t('label.kds_card_cash_pending_aria')"
      data-testid="kds-card-cash-pending"
    >
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="12" cy="12" r="10" />
        <polyline points="12 6 12 12 16 14" />
      </svg>
      <span>{{ $t('label.kds_card_cash_pending') }}</span>
    </div>
    <!-- FOOTER ROW — Prêt CTA (large) + réimpression ticket cuisine (compact).
         [KDS-REPRINT 2026-07-13] Le bouton 🖨️ émet 'reprint' (réimpression MANUELLE)
         indépendamment du CTA : @click.stop empêche le bubbling vers le CTA / la carte,
         et l'action côté orchestrateur ignore le toggle auto + la dé-dup. -->
    <!-- [KDS-TABLETTE 2026-10-19 · owner] Poste tablette : ni « Prêt » ni réimpression — la
         validation se fait sur le grand écran ; ici, chaque pixel va à la lecture de la commande. -->
    <div v-if="!tablette" class="kds-card__footer">
      <button
        type="button"
        class="kds-card__cta"
        @click.prevent="onCta"
        :aria-label="$t('label.kds_card_cta_ready')"
        data-testid="kds-card-cta-ready"
      >
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M5 12l5 5L20 7" />
        </svg>
        <span>{{ $t('label.kds_card_cta_ready') }}</span>
      </button>
      <button
        type="button"
        class="kds-card__reprint"
        @click.prevent.stop="$emit('reprint')"
        :aria-label="$t('label.kds_reprint')"
        :title="$t('label.kds_reprint')"
        data-testid="kds-card-reprint"
      >
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <polyline points="6 9 6 2 18 2 18 9" />
          <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
          <rect x="6" y="14" width="12" height="8" />
        </svg>
      </button>
      <!-- [REMETTRE-EN-PRÉPARATION 2026-08-13] Le bouton NE VIT PAS ICI, et c'est délibéré.
           La grille active ne contient que les commandes ACCEPTÉE et EN PRÉPARATION : dès qu'une
           commande passe à PRÊTE elle QUITTE la grille pour la bande « Récemment servies ». Un
           bouton posé sur cette carte n'aurait donc jamais pu s'afficher — de l'interface morte,
           vérifié avant de l'écrire. Il vit sur la pastille de la bande servie (KdsV2Grid), là où
           la commande se trouve réellement au moment où le cuisinier s'aperçoit de son erreur. -->
    </div>
  </div>
</template>

<script>
import KdsOrderLine from './KdsOrderLine.vue';
import { orderHasAnyAllergen } from '../../../helpers/kdsCustomization.js';
import { cuissonForOrder, organiserCuisine, renderItemSymbolic } from '../../../helpers/kdsSymbolic.js';
import paymentStatusEnum from '../../../enums/modules/paymentStatusEnum';
// [T-KDS-MENU-DOUBLON 2026-08-19 · GOAL owner] Repli des lignes de formule
// déjà décrites sous leur produit parent — voir helpers/kdsBundledAddons.js.
import { collapseBundledAddonItems } from '../../../helpers/kdsBundledAddons.js';
import {
    getKdsAgeBucket,
    parseOrderCreatedMs,
} from '../../../helpers/kdsDisplay.js';
import {
    KDS_STATE_THEME,
    KDS_STATE_I18N_KEYS,
    kdsStateFromStatus,
} from '../../../helpers/kdsState.js';
import {
    KDS_SOURCE_THEME,
    KDS_SOURCE_I18N_KEYS,
    kdsSourceFromSurface,
} from '../../../helpers/kdsSource.js';
// [UR1-002 V1.0.2 Wave B1] phoneDisplay SSOT — mirrors App\Support\PhoneDisplay::safe
import { safePhone } from '../../../helpers/phoneDisplay.js';

const AGE_HEADER_BG = {
    fresh: '#FFFFFF',
    warning: '#FFEDD5',
    critical: '#FEE2E2',
};
const AGE_ELAPSED_COLOR = {
    fresh: '#111827',
    warning: '#9A3412',
    critical: '#991B1B',
};
const AGE_BORDER = {
    fresh: '#E5E7EB',
    warning: '#EA580C',
    critical: '#DC2626',
};

export default {
    name: 'KdsOrderCard',
    components: { KdsOrderLine },
    props: {
        order: {
            type: Object,
            required: true,
        },
        now: {
            type: Number,
            default: () => Date.now(),
        },
        shortcut: {
            type: String,
            default: null,
        },
        // [Heal-5 / PROPOSAL KDS Archive Undo 2026-05-25 — Path B compensating action]
        // True when this order is in the 60s RAPPELÉ window after a chef
        // recall. Drives the orange overlay badge at the top of the card.
        recallActive: {
            type: Boolean,
            default: false,
        },
        // [KDS-TABLETTE 2026-10-19] Fiche compacte, sans pied (pas de « Prêt », pas de réimpression).
        tablette: {
            type: Boolean,
            default: false,
        },
    },
    emits: ['ready', 'reprint'],
    data() {
        return {
            // Nombre de produits (blocs) entièrement ou partiellement sous le pli de la carte.
            produitsCaches: 0,
        };
    },
    mounted() {
        this.planifierMesure();
        if (typeof ResizeObserver === 'function' && this.$refs.corps) {
            // La hauteur de la carte change avec la grille (4/6/8 colonnes), la fenêtre et les
            // polices qui finissent de charger : on remesure à chaque changement de taille.
            this._observateur = new ResizeObserver(() => this.planifierMesure());
            this._observateur.observe(this.$refs.corps);
        }
    },
    updated() {
        // Une ligne ajoutée / retirée (commande modifiée, rupture) change ce qui dépasse.
        this.planifierMesure();
    },
    beforeUnmount() {
        if (this._observateur) this._observateur.disconnect();
        if (this._mesureRaf && typeof cancelAnimationFrame === 'function') cancelAnimationFrame(this._mesureRaf);
    },
    computed: {
        libelleSuite() {
            const n = this.produitsCaches;
            return `${n} produit${n > 1 ? 's' : ''} de plus`;
        },
        /**
         * [T-KDS-MENU-DOUBLON 2026-08-19 · GOAL owner] Lignes réellement affichées
         * au cuisinier.
         *
         * Une formule est enregistrée deux fois : sous son produit parent (dans
         * l'`instruction`) ET comme `order_item` distinct qui en porte le prix.
         * La cuisine lisait donc « FRITES : MAY » sur le sandwich PUIS « 1× MENU :
         * MAY » juste en dessous — la même consigne écrite deux fois.
         *
         * On replie la seconde ligne À L'AFFICHAGE seulement : aucune écriture,
         * aucun effet sur le prix ni sur la chaîne fiscale. Une formule commandée
         * SEULE n'est jamais masquée (voir helpers/kdsBundledAddons.js).
         */
        displayItems() {
            return collapseBundledAddonItems((this.order && this.order.order_items) || []);
        },
        /** Produits d'abord, boissons et desserts en bas (jumeau du ticket imprimé). */
        cuisine() {
            return organiserCuisine(this.displayItems);
        },
        reglement() {
            if (String(this.order?.source_surface || '').toLowerCase().startsWith('uber')) return null;
            if (this.order?.payment_status === undefined || this.order?.payment_status === null) return null;
            const etat = Number(this.order.payment_status);
            if (etat === paymentStatusEnum.PAID) return { cle: 'paye', texte: 'PAYÉ' };
            // Remboursée ou autre état : ne rien affirmer.
            return etat === paymentStatusEnum.UNPAID || etat === paymentStatusEnum.PENDING_COUNTER ? { cle: 'impaye', texte: 'NON PAYÉ' } : null;
        },
        // [REMETTRE-EN-PRÉPARATION 2026-08-13] Le bouton « remettre en préparation » n'a de sens
        // que sur une commande déjà déclarée prête. On lit l'état dérivé du statut plutôt que le
        // code brut : c'est la même source que le reste de la carte, donc pas de divergence
        // possible entre ce que la carte AFFICHE et ce que le bouton PROPOSE.
        kdsState() {
            return kdsStateFromStatus(this.order.status) || 'NEW';
        },
        kdsSource() {
            return kdsSourceFromSurface(this.order.source_surface);
        },
        stateTheme() {
            return KDS_STATE_THEME[this.kdsState] || KDS_STATE_THEME.NEW;
        },
        sourceTheme() {
            return KDS_SOURCE_THEME[this.kdsSource] || KDS_SOURCE_THEME.POS;
        },
        stateLabel() {
            const k = KDS_STATE_I18N_KEYS[this.kdsState];
            const t = this.$t(k);
            return t === k ? this.kdsState : t;
        },
        sourceLabel() {
            const k = KDS_SOURCE_I18N_KEYS[this.kdsSource];
            const t = this.$t(k);
            return t === k ? this.kdsSource : t;
        },
        statePillStyle() {
            return {
                background: this.stateTheme.bg,
                color: this.stateTheme.text,
                border: this.kdsState === 'NEW' ? `1px solid ${this.stateTheme.border}` : 'none',
            };
        },
        sourceChipStyle() {
            return {
                background: this.sourceTheme.bg,
                color: this.sourceTheme.text,
            };
        },
        hasAllergen() {
            return orderHasAnyAllergen(this.order.order_items || []);
        },
        createdMs() {
            // [KDS-SCHEDULED-CARD-MISLEADS 2026-07-22] For a SCHEDULED order the
            // "ATTENTE" chrono (+ its age bucket/border) must count from the kitchen
            // RELEASE instant — scheduled_at − lead, exposed by the backend as
            // `kitchen_timer_anchor_iso` — NOT created_at. Otherwise an order placed
            // hours ahead shows a false ultra-late timer the moment it's released at
            // T−lead. We take max(anchor, created_at) so a walk-in scheduled INSIDE
            // the lead window still counts from when it actually existed. ASAP orders
            // (no anchor) keep created_at → 100% unchanged.
            const created = parseOrderCreatedMs(this.order);
            const anchorIso = this.order?.kitchen_timer_anchor_iso;
            if (anchorIso) {
                const anchor = Date.parse(anchorIso);
                if (!Number.isNaN(anchor)) {
                    return Math.max(anchor, created);
                }
            }
            return created;
        },
        // [KDS-SCHEDULED-CARD-MISLEADS 2026-07-22] Target time (H:i) for the
        // "🕐 prévue HH:MM" badge — present only on scheduled orders.
        scheduledHm() {
            return this.order?.scheduled_hm || null;
        },
        scheduledForLabel() {
            const hm = this.scheduledHm;
            if (!hm) {
                return '';
            }
            const k = 'label.kds_scheduled_for';
            const t = this.$t(k, { time: hm });
            // vue-i18n returns the key on a miss → FR fallback (ADR-007 FR-lock).
            return t === k ? `prévue ${hm}` : t;
        },
        elapsedSeconds() {
            return Math.max(0, Math.floor((this.now - this.createdMs) / 1000));
        },
        bucket() {
            return getKdsAgeBucket(this.createdMs, this.now);
        },
        headerBg() {
            return AGE_HEADER_BG[this.bucket] || AGE_HEADER_BG.fresh;
        },
        elapsedColor() {
            return AGE_ELAPSED_COLOR[this.bucket] || AGE_ELAPSED_COLOR.fresh;
        },
        elapsedLabelColor() {
            // KDS-R1-02 heal: fixed dark color always (9.5:1 on white, WCAG AA-large) —
            // bucket color stays on the BIG elapsed number for visual hierarchy.
            // Previous bucket-tinted label hit 1.94:1 (axe-confirmed FAIL).
            return '#374151';
        },
        borderColor() {
            // Allergen overrides age — orange regardless of how old.
            if (this.hasAllergen) {
                return '#F97316';
            }
            return AGE_BORDER[this.bucket] || AGE_BORDER.fresh;
        },
        stripeColor() {
            if (this.hasAllergen) {
                return '#F97316';
            }
            if (this.bucket === 'fresh') {
                return this.kdsState === 'PREPARING' ? '#111827' : '#E5E7EB';
            }
            return AGE_BORDER[this.bucket];
        },
        cardStyle() {
            // [KDS-A-01 2026-07-06] Plus de height inline hardcodée (462px, héritage grille
            // 4×2 sprint-2) : elle bloquait `align-items: stretch` de .kds-v2__grid → les 3
            // cartes plafonnaient à 462px sur 2160 (grand vide sous les cartes). La hauteur
            // vient désormais de la rangée 1fr pleine hauteur (KDS-3CARDS) ; le corps interne
            // est déjà flex (kds-card__body flex:1) donc le CTA reste collé en bas.
            return {
                border: `${this.tablette ? 2 : 3}px solid ${this.borderColor}`,
                // [KDS-UI-MULTI 2026-08-07] `container-type` est posé EN LIGNE, pas en CSS :
                // le minifieur de la chaîne de build le SUPPRIME silencieusement de la feuille
                // (vérifié dans le bundle servi : `13cqw` présent, `container-type` absent).
                // Les tailles en `cqw` se résolvaient alors sur l'écran et le numéro restait à
                // 52 px sur une carte de 136 px. Un moteur sans requêtes de conteneur ignore
                // simplement cette propriété et garde les tailles de repli en px.
                'container-type': 'inline-size',
            };
        },
        cardClass() {
            return {
                'kds-card--critical': this.bucket === 'critical',
                'kds-card--ready': this.kdsState === 'READY',
                'kds-card--cancelled': this.kdsState === 'CANCELLED',
                // [K2-KDS 2026-07-05] Owner : fiche en JAUNE dès qu'il y a un supplément payant
                // → le cuisinier repère immédiatement les commandes « à extra ».
                'kds-card--has-supplements': this.hasSupplements,
                'kds-card--tablette': this.tablette,
            };
        },
        /**
         * [CUISSON 2026-08-06 owner] Les viandes de TOUTE la commande, agrégées en une ligne
         * (« 9K 3P 2Cordon »). Chaîne vide = aucune viande → le bandeau ne s'affiche pas.
         * Le calcul vit dans kdsSymbolic.js, jumeau strict du moteur PHP qui alimente aussi le
         * ticket imprimé et la consommation de stock : un seul calcul, jamais trois.
         * Défensif : une charge utile inattendue ne doit jamais faire tomber la carte — le
         * cuisinier perdrait la commande entière pour un bandeau.
         */
        cuissonTexte() {
            try {
                return cuissonForOrder((this.order && this.order.order_items) || []).texte;
            } catch (e) {
                return '';
            }
        },
        // [K2-KDS 2026-07-05] Vrai si au moins un article de la commande porte un supplément
        // payant (ligne symbolique de type « supplement »). Pilote le fond jaune de la fiche.
        hasSupplements() {
            const items = (this.order && this.order.order_items) || [];
            return items.some((item) => {
                try {
                    return renderItemSymbolic(item).lines.some((l) => l && l.type === 'supplement');
                } catch (e) {
                    return false;
                }
            });
        },
        elapsedFormatted() {
            const s = this.elapsedSeconds;
            const m = Math.floor(s / 60);
            const r = s % 60;
            return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`;
        },
        ariaLabel() {
            const m = Math.floor(this.elapsedSeconds / 60);
            const r = this.elapsedSeconds % 60;
            return this.$t('label.kds_card_aria', { queue: this.order.queue_number || this.order.id, source: this.sourceLabel, state: this.stateLabel, minutes: m, seconds: r });
        },
        // [Sprint 2A DEL-3 2026-05-16] Delivery-context computeds.
        // Source-truth precedence: explicit source_surface === 'delivery'
        // (set by Order.php boot creating hook) OR legacy order_type === 5
        // (OrderType::DELIVERY) — backwards-compatible with rows created
        // before the source_surface column was added.
        isDeliveryOrder() {
            const surface = String(this.order?.source_surface || '').toLowerCase();
            if (surface === 'delivery') {
                return true;
            }
            // OrderType::DELIVERY === 5 (app/Enums/OrderType.php).
            return Number(this.order?.order_type) === 5;
        },
        deliveryAddress() {
            return this.order?.order_address || null;
        },
        deliveryAddressLine() {
            const a = this.deliveryAddress;
            if (!a) {
                return '';
            }
            const parts = [];
            if (a.apartment) {
                parts.push(a.apartment);
            }
            if (a.address) {
                parts.push(a.address);
            }
            return parts.join(' — ');
        },
        customerName() {
            return this.order?.customer?.name || '';
        },
        customerPhone() {
            // [Sprint 5A Z9-P1-03 + UR1-002 V1.0.2 Wave B1] Hide Sprint 2B
            // legacy sentinels from the tel: link / on-card display.
            // `PENDING_<id>` / `PENDING_CREATE_*` are placeholders injected
            // by User::creating for legacy paths and produce a broken
            // `tel:PENDING_*` href otherwise. Centralized via phoneDisplay
            // SSOT (mirrors App\Support\PhoneDisplay::safe).
            return safePhone(this.order?.customer?.phone);
        },
        // [GOAL-2026-05-30 D1] `payment_pending_counter` (KDSOrderDetailsResource:44 =
        // payment_status === PENDING_COUNTER) now drives only a NON-blocking "non encaissé"
        // NOTE — NOT a bump gate. Owner reversed the Wave S-2 "must wait for cash" rule: the
        // kitchen prepares before encashment; the cashier collects later in /admin/encaissement.
        isCashPending() {
            return this.order?.payment_pending_counter === true;
        },
    },
    methods: {
        /**
         * [F-03 AUDIT CUISINIER 2026-08-01 · P1] Ce produit vient-il de passer « 86 » ?
         * Le store `kdsInflight` (alimenté par ItemAvailabilityChanged, TTL 10 min) portait
         * déjà l'information et le getter existait — seul le RENDU manquait sur le board V2,
         * si bien que le badge de rupture n'apparaissait plus jamais en cuisine.
         * Défensif : si le module n'est pas monté (tests, écran isolé), on n'affiche rien
         * plutôt que de casser la carte.
         */
        isItemOos(item) {
            try {
                const g = this.$store && this.$store.getters
                    && this.$store.getters['kdsInflight/isItemRecentlyDeavailable'];
                return typeof g === 'function' ? !!g(item) : false;
            } catch (_) {
                return false;
            }
        },
        onCta() {
            // [GOAL-2026-05-30 D1] No payment gate — the chef may bump an unpaid (PENDING_COUNTER)
            // order; the "non encaissé" note stays visible and the cashier collects it later.
            // [#5] Coalesce rapid double-activation (double-click, or click+Enter)
            // into a single 'ready' emit. Non-reactive flag; the parent normally
            // removes the card on success well before the reset fires.
            if (this._ctaInFlight) return;
            this._ctaInFlight = true;
            this.$emit('ready', this.order.id);
            setTimeout(() => { this._ctaInFlight = false; }, 1200);
        },
        /** Une mesure par image au plus : le défilement envoie des dizaines d'événements. */
        planifierMesure() {
            if (this._mesureRaf) return;
            const raf = typeof requestAnimationFrame === 'function'
                ? requestAnimationFrame
                : (fn) => setTimeout(fn, 16);
            this._mesureRaf = raf(() => {
                this._mesureRaf = null;
                this.mesurerProduitsCaches();
            });
        },
        /**
         * Compte les produits dont le BAS dépasse la zone visible de la carte (moins la place du
         * bandeau lui-même, qui recouvre le bas). Un produit coupé à moitié compte : sa sauce ou
         * son supplément peut être justement la partie cachée.
         */
        mesurerProduitsCaches() {
            const corps = this.$refs.corps;
            if (!corps) return;
            const auFond = corps.scrollHeight - corps.scrollTop - corps.clientHeight <= 2;
            if (corps.scrollHeight <= corps.clientHeight + 2 || auFond) {
                this.produitsCaches = 0;
                return;
            }
            const bandeau = corps.querySelector('.kds-card__suite');
            const limite = corps.getBoundingClientRect().bottom - (bandeau ? bandeau.offsetHeight : 0);
            const blocs = corps.querySelectorAll('.kds-card__item-block');
            let caches = 0;
            blocs.forEach((b) => {
                if (b.getBoundingClientRect().bottom > limite + 1) caches += 1;
            });
            // Le contenu dépasse mais aucun bloc n'est compté (dernier bloc coupé de 1 px, bloc
            // livraison) : on signale quand même qu'il reste quelque chose à lire.
            this.produitsCaches = Math.max(caches, 1);
        },
        voirLaSuite() {
            const corps = this.$refs.corps;
            if (!corps) return;
            const reduit = typeof window !== 'undefined' && window.matchMedia
                && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            const pas = Math.max(80, Math.round(corps.clientHeight * 0.8));
            if (typeof corps.scrollBy === 'function') {
                corps.scrollBy({ top: pas, behavior: reduit ? 'auto' : 'smooth' });
            } else {
                corps.scrollTop += pas;
            }
            this.planifierMesure();
        },
        onCardKeydownEnter() {
            // Poste tablette : aucune validation ici (le bouton n'existe pas, la touche non plus).
            if (this.tablette) return;
            this.onCta();
        },
    },
};
</script>

<style scoped>
.kds-card {
    position: relative;
    display: flex;
    flex-direction: column;
    background: #FFFFFF;
    border-radius: 12px;
    overflow: hidden;
    transition: transform 250ms ease-out, box-shadow 150ms ease, opacity 200ms ease;
    box-shadow: 0 1px 2px rgba(17, 24, 39, 0.04);
}
.kds-card:hover {
    transform: translateY(-1px);
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.04);
}
.kds-card:focus-visible {
    outline: 4px solid #EA580C;
    outline-offset: 4px;
}

.kds-card__stripe {
    height: 6px;
    flex-shrink: 0;
}

/* [Heal-5 / PROPOSAL KDS Archive Undo 2026-05-25 — Path B compensating action]
   RAPPELÉ badge — Cayenne orange #F4501E pill positioned over the top stripe
   so it's the dominant 2-3m signal when a card is re-injected post-recall.
   Uses absolute positioning + z-index:5 so it sits over the stripe (z-index:1)
   without disturbing the rest of the card layout. The pulse animation pulls
   peripheral attention; respects `prefers-reduced-motion`. */
.kds-card__recall-badge {
    position: absolute;
    top: 12px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 5;
    background: #F4501E;
    color: #FFFFFF;
    padding: 4px 14px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    box-shadow: 0 2px 8px rgba(244, 80, 30, 0.35);
    animation: kds-recall-pulse 2s ease-in-out infinite;
}
@keyframes kds-recall-pulse {
    0%, 100% { transform: translateX(-50%) scale(1); }
    50% { transform: translateX(-50%) scale(1.05); }
}
@media (prefers-reduced-motion: reduce) {
    .kds-card__recall-badge {
        animation: none;
    }
}

.kds-card__header {
    display: flex;
    flex-direction: column;
    border-bottom: 1px solid #F3F4F6;
}

.kds-card__meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    height: 32px; /* à 26 px la pastille « Allergie » (32 px) débordait sur le bandeau de cuisson */
    padding: 6px 12px 0;
}
.kds-card__shortcut {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    /* KDS-R1-03 heal: stable WCAG AA contrast regardless of bucket-tinted header.
       Previously #6B7280 on rgba(0,0,0,0.04) gave 3.63:1 on critical bucket (red header)
       and 4.43:1 on fresh — both FAIL AA for normal text. Now opaque gray-100 bg + gray-800
       text = ~12.6:1 stable on every bucket. */
    color: #1F2937;
    background: #F3F4F6;
    min-width: 22px;
    height: 18px;
    border-radius: 4px;
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.04em;
}
.kds-card__shortcut-spacer,
.kds-card__allergen-spacer {
    width: 22px;
}

.kds-card__state-source {
    display: flex;
    align-items: center;
    gap: 6px;
}
.kds-card__state-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 8px;
    height: 24px;
    border-radius: 9999px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
}
.kds-card__state-dot {
    display: inline-block;
    width: 6px;
    height: 6px;
    border-radius: 9999px;
}
.kds-card__source-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 10px;
    height: 28px;
    border-radius: 6px;
    font-size: 13px;
    font-weight: 700;
    letter-spacing: 0.1em;
    text-transform: uppercase;
}

/* [AUDIT-F P1-3 2026-08-06 · mesuré] La pastille ALLERGIE était le PLUS PETIT
   texte de la carte (10px / h20px) alors que le n° fait 36-52px : le signal le
   plus critique en sécurité alimentaire était illisible debout à 1-2 m du passe.
   Portée à 17px / h32px (≈4,5 mm de cap) — lisible à 2 m, contraste 5.18:1 inchangé. */
.kds-card__allergen-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 12px;
    height: 32px;
    border-radius: 6px;
    background: #C2410C;
    color: #FFFFFF;
    font-size: 17px;
    font-weight: 800;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    box-shadow: 0 0 0 2px rgba(194, 65, 12, 0.30);
}

/* [Wave T R1 F3 WT-B-R1-002 2026-05-20] Responsive type scale with clamp().
   At 1280px viewport the 4-col grid yields ~300px per card. The previous
   52px queue + 34px elapsed + 26px prefix + 0.15em letter-spaced ATTENTE
   label overflowed and `.kds-card { overflow: hidden }` clipped the seconds
   off the elapsed timer (Wave T R1 evidence: "14:26" rendering as "14:2",
   "ATTENTE" rendering as "ATTEN"). Now sized to fit inside 300px at the
   tightest breakpoint while preserving 2m-readability at ≥1600px. */
/* [CUISSON 2026-08-06 owner] Bandeau de cuisson — lu en PREMIER, avant le numéro.
   Fond sombre plein pour se détacher de l'en-tête (qui change de couleur avec l'âge de la
   commande) et rester lisible à 2 m, la distance de lecture réelle d'un KDS. La valeur est
   dimensionnée entre l'étiquette et le numéro : dominante, sans jamais lui voler la vedette —
   le numéro reste ce qui identifie la commande au passe-plat. */
.kds-card__cuisson {
    display: flex;
    align-items: baseline;
    gap: 10px;
    margin: 0 12px 8px;
    padding: 6px 12px;
    border-radius: 8px;
    background: #111827;
}
.kds-card__cuisson-label {
    flex-shrink: 0;
    color: #F9FAFB;
    font-size: 12px;
    font-size: clamp(9px, 3.4cqw, 16px);
    font-weight: 700;
    letter-spacing: 0.08em;
    opacity: 0.7;
}
.kds-card__cuisson-value {
    color: #FFFFFF;
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    font-size: 24px;
    font-size: clamp(16px, 8.5cqw, 34px);
    font-weight: 800;
    line-height: 1.1;
    letter-spacing: 0.01em;
    font-variant-numeric: tabular-nums;
    /* [KDS-UI-MULTI 2026-08-07] `anywhere` cassait AU MILIEU des symboles quand la carte
       devenait étroite : mesuré à 8 colonnes, « 1P 1F » s'affichait un caractère par ligne
       dans un pavé noir illisible. On n'autorise plus la coupure qu'entre les groupes
       (espaces) — « 2K » et « 0,5P » restent d'un seul tenant, ce que le cuisinier lit. */
    overflow-wrap: normal;
    word-break: keep-all;
}
.kds-card__main {
    display: flex;
    /* [KDS-UI-MULTI 2026-08-07] `wrap` : sur une carte très étroite (8 colonnes en 1366 =
       136 px), le numéro et le compteur d'attente ne tiennent pas côte à côte et se
       CHEVAUCHAIENT — les deux informations vitales, illisibles ensemble. Ils passent
       désormais l'un sous l'autre. Pur flexbox : aucune requête de conteneur, donc rien que
       le minifieur puisse supprimer en silence. */
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 8px; /* tightened from 12px to recover horizontal budget */
    padding: 2px 12px 10px; /* tightened from 16px to recover ~8px */
}
/* [KDS-UI-MULTI 2026-08-07 owner] `flex-shrink: 0` sur les DEUX colonnes garantissait le
   débordement dès que la carte rétrécissait : mesuré au banc, le compteur d'attente sortait
   de la carte et le mot « ATTENTE » était tronqué à « A ». Le numéro de commande reste
   incompressible (c'est l'information vitale) ; c'est le bloc d'attente qui cède, et son
   contenu est aligné à droite pour rester lisible jusqu'au dernier pixel. */
/* L'attente cède la place, alignée à droite — mais ses chiffres restent VISIBLES
   (intention Wave T WT-B-R1-002) : c'est sa taille qui s'adapte, jamais un rognage. */
.kds-card__elapsed-wrap {
    flex: 0 1 auto;
    min-width: 0;
    overflow: visible;
    text-align: right;
}
/* Le NUMÉRO est incompressible — c'est l'information vitale de la carte — mais sa TAILLE
   s'adapte à la largeur de la carte, sinon il chevauche le compteur d'attente. */
.kds-card__queue {
    flex-shrink: 0;
    min-width: 0;
    overflow: visible;
    color: #111827;
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    font-size: 34px;
    font-size: clamp(24px, 13cqw, 52px);
    font-weight: 800;
    line-height: 1;
    letter-spacing: -0.03em;
    font-variant-numeric: tabular-nums;
}
.kds-card__queue-prefix {
    font-size: 16px;
    font-size: clamp(11px, 5cqw, 26px);
    font-weight: 700;
    opacity: 0.55;
    margin-inline-end: 2px;
}
.kds-card__elapsed-wrap {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 2px;
    overflow: visible;
}
/* [KDS-SCHEDULED-CARD-MISLEADS 2026-07-22] "🕐 prévue HH:MM" badge — small info
   pill above the ATTENTE label, right-aligned in the elapsed column. Blue info
   tone (matches KdsScheduledBanner #EFF6FF/#1E40AF) so it reads as context, not
   an alarm. Scheduled orders only (v-if). */
.kds-card__scheduled {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    align-self: flex-end;
    padding: 1px 7px;
    border-radius: 9999px;
    background: #EFF6FF;
    color: #1E40AF;
    border: 1px solid #BFDBFE;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.4;
    white-space: nowrap;
}
.kds-card__elapsed-label {
    font-size: 10px;
    font-size: clamp(8px, 2.8cqw, 14px);
    font-weight: 700;
    /* [Wave T R1 F3 WT-B-R1-002 2026-05-20] letter-spacing reduced 0.15em→0.06em
       so "ATTENTE" fits the elapsed-wrap column without clipping at 1280px.
       Still visually distinct as a small-caps eyebrow above the big timer. */
    letter-spacing: 0.06em;
    text-transform: uppercase;
    white-space: nowrap;
    /* KDS-R1-02 heal: removed opacity:0.75 which dropped contrast below WCAG AA. */
}
.kds-card__elapsed {
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    /* [KDS-UI-MULTI 2026-08-07] Ce compteur restait à 34 px sur une carte étroite et venait
       CHEVAUCHER le numéro de commande — les deux informations vitales, illisibles ensemble. */
    font-size: 22px;
    font-size: clamp(15px, 7.5cqw, 34px);
    font-weight: 800;
    line-height: 1;
    letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.kds-card__body {
    flex: 1 1 auto;
    min-height: 0; /* defensive: keep flex child scrollable if future cardStyle drops fixed height */
    overflow-y: auto;
    overscroll-behavior: contain;
    padding: 4px 16px;
    position: relative;
    /* [Wave U 2026-05-21] Owner-reported bug: chef could not discover scroll
       on long-item orders (Sandwich Cayenne with 4 variations + extras +
       crudités + sauces + supplements). Firefox thin scrollbar hint +
       webkit 8px (was 4px) + darker thumb so the cue is visible at 2m
       chef distance. */
    scrollbar-width: thin;
    scrollbar-color: #6B7280 transparent;
}
.kds-card__body::-webkit-scrollbar {
    width: 8px;
}
.kds-card__body::-webkit-scrollbar-thumb {
    background: #6B7280;
    border-radius: 4px;
}
.kds-card__body::-webkit-scrollbar-thumb:hover {
    background: #4B5563;
}
.kds-card__body::-webkit-scrollbar-track {
    background: rgba(0, 0, 0, 0.04);
    border-radius: 4px;
}
/* [SÉPARATIONS 2026-12-02 · propriétaire] Chaque produit se détache : trait franc entre deux produits. */
.kds-card__item-block {
    border-top: 3px dashed #6B7280;
    padding: 4px 0;
}
.kds-card__enbas { border-top: 4px solid #111827; background: #F3F4F6; border-radius: 0 0 8px 8px; }
.kds-card__enbas-titre { font-size: 15px; font-weight: 900; letter-spacing: .04em; color: #111827; padding: 2px 10px 0; }
.kds-card__reglement { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 6px; font-size: 13px; font-weight: 900; white-space: nowrap; }
.kds-card__reglement--paye { background: #DCFCE7; color: #14532D; }
.kds-card__reglement--impaye { background: #B91C1C; color: #FFFFFF; }
.kds-card__infos { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 4px 10px; }
.kds-card__ticket-client { font-size: 14px; font-weight: 700; color: #374151; white-space: nowrap; }
.kds-card__enbas :deep(.kds-line__menu-child) { font-size: 22px; font-weight: 800; color: #111827; }
.kds-card__item-block:first-child {
    border-top: none;
}

/* [Sprint 2A DEL-3 2026-05-16] Delivery block — sits at the top of the
   card body, quiet teal accent (matches KDS_SOURCE.DELIVERY palette in
   helpers/kdsSource.js). Never out-screams the queue number or timer. */
.kds-card__delivery {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 8px 10px;
    margin: 4px 0 6px;
    border-radius: 8px;
    background: #F0FDFA;
    border-left: 3px solid #0F766E;
}
.kds-card__delivery-row {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    line-height: 1.3;
    color: #0F766E;
    font-weight: 600;
    text-decoration: none;
}
.kds-card__delivery-row--muted {
    color: #115E59;
    font-weight: 500;
}
.kds-card__delivery-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 16px;
    font-size: 14px;
    flex-shrink: 0;
}
.kds-card__delivery-text {
    min-width: 0;
    overflow-wrap: anywhere;
}
.kds-card__delivery-phone {
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    font-weight: 700;
    letter-spacing: 0.02em;
    cursor: pointer;
}
.kds-card__delivery-phone:hover {
    text-decoration: underline;
}
.kds-card__delivery-phone:focus-visible {
    outline: 2px solid #0F766E;
    outline-offset: 2px;
    border-radius: 4px;
}

/* [F-03 AUDIT CUISINIER 2026-08-01 · P1] Rupture « 86 » survenue pendant la préparation :
   rouge plein + majuscules, lisible d'un coup d'œil à 1,5 m dans le bruit d'un rush. */
.kds-card__oos-badge {
    display: block;
    margin: 0 0 6px;
    padding: 6px 10px;
    background: #B91C1C;
    color: #fff;
    border-radius: 8px;
    font-family: var(--font-mono, monospace);
    font-size: 15px;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    line-height: 1.25;
}

.kds-card__body-fade {
    position: sticky;
    bottom: 0;
    height: 0;
    pointer-events: none; /* never intercept scroll wheel / touch */
}
.kds-card__body-fade::before {
    content: '';
    position: absolute;
    bottom: 0;
    left: 0;
    right: 0;
    /* [Wave U 2026-05-21] Reduced 16px → 8px so the fade hints "more content
       below" without masking a full line of text. With the 8px-wide
       scrollbar now visible, the fade is decorative only. */
    height: 8px;
    background: linear-gradient(to top, rgba(255, 255, 255, 0.95), rgba(255, 255, 255, 0));
}

/* [CARTES COUPÉES 2026-11-22] Bandeau « ▼ N produits de plus » : collé au bas de la zone
   visible, pleine largeur, blanc sur noir (17:1), lisible à 2 m. Il ne se confond ni avec un
   supplément (cadre noir étroit) ni avec une note (rouge) : bord supérieur orange Cayenne. */
.kds-card__suite {
    position: sticky;
    /* −4 px = la marge intérieure basse du corps : sans ça, 4 px de la ligne cachée (un
       supplément rouge) dépassaient sous le bandeau. */
    bottom: -4px;
    z-index: 2;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    width: calc(100% + 32px);
    margin: 6px -16px 0;
    min-height: 44px;
    padding: 8px 12px;
    border: 0;
    border-top: 4px solid #F4501E;
    background: #111827;
    color: #FFFFFF;
    font-size: clamp(15px, 6.5cqw, 22px);
    font-weight: 800;
    letter-spacing: 0.01em;
    cursor: pointer;
}
.kds-card__suite:focus-visible {
    outline: 3px solid #FFB800;
    outline-offset: -3px;
}

/* [KDS-REPRINT 2026-07-13] Footer row: le CTA « Prêt » (flex:1) et le bouton
   compact de réimpression 🖨️ (52×52, gabarit du CTA) côte à côte. Le CTA garde
   son style/hauteur ; les marges externes passent au conteneur footer. */
.kds-card__footer {
    display: flex;
    align-items: stretch;
    gap: 6px;
    margin: 4px 8px 8px;
}
.kds-card__footer .kds-card__cta {
    flex: 1 1 auto;
    margin: 0;
}
.kds-card__reprint {
    flex: 0 0 auto;
    width: 52px;
    height: 52px;
    background: #FFFFFF;
    color: #374151;
    border: 2px solid #D1D5DB;
    border-radius: 12px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform 100ms ease, background 120ms ease, border-color 120ms ease;
}
.kds-card__reprint:hover {
    background: #F3F4F6;
    border-color: #9CA3AF;
}
.kds-card__reprint:active {
    transform: translateY(1px);
}
.kds-card__reprint:focus-visible {
    outline: 4px solid #4B5563;
    outline-offset: 2px;
}

.kds-card__cta {
    margin: 4px 8px 8px;
    height: 52px;
    background: #1F2937;
    color: #FFFFFF;
    border: 0;
    border-radius: 12px;
    font-size: 22px;
    font-weight: 700;
    letter-spacing: 0.01em;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 14px;
    transition: transform 100ms ease;
}
.kds-card__cta:active {
    transform: translateY(1px);
}
.kds-card__cta:focus-visible {
    outline: 4px solid #4B5563;
    outline-offset: 2px;
}

/* [Wave S-2 P-OWNER 2026-05-20] Cash-pending passive badge.
   Replaces the CTA when the order is awaiting cashier encaissement.
   Visual contract: amber/orange tones signal "wait", NEVER green-go.
   Same vertical footprint as the CTA (52px tall + 8px margin) so the
   grid card height stays stable. WCAG: #92400E on #FEF3C7 = 7.94:1 AAA. */
.kds-card__cash-pending {
    margin: 4px 8px 8px;
    height: 52px;
    background: #FEF3C7;
    color: #92400E;
    border: 2px dashed #F59E0B;
    border-radius: 12px;
    font-size: 18px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    cursor: default;
}

/* age critical pulse on time digit (1Hz) */
@keyframes kds-card-pulse-digit {
    0%, 100% { opacity: 1; }
    50%      { opacity: 0.55; }
}
.kds-pulse-digit {
    animation: kds-card-pulse-digit 1s ease-in-out infinite;
}

.kds-card--ready {
    /* [GOAL #7 2026-10-02] `opacity: 0.7` délavait TOUT le texte de la fiche (17,7:1 → ~6,5:1) :
       un état « prêt » ne doit pas être moins lisible. Repère conservé par un liseré gris. */
    box-shadow: inset 0 0 0 2px #6B7280;
}
.kds-card--cancelled {
    background: rgba(254, 226, 226, 0.5);
}
/* [GOAL #7 2026-10-02] Fiche à supplément : le FOND JAUNE (#FEF9C3) est retiré — il rendait le
   texte jaune illisible (2,7:1). Les suppléments se lisent désormais en blanc sur noir ; la fiche
   garde un fond blanc et un liseré NOIR épais comme repère. */
.kds-card--has-supplements {
    background: #FFFFFF;
    box-shadow: inset 0 0 0 3px #111827;
}


/* [KDS-TABLETTE 2026-10-19 · owner] FICHE COMPACTE — petite tablette (7-8") en paysage, second poste
   (pain, sauces, crudités). On ne retire AUCUNE information de la commande (produits, suppléments,
   sauces, crudités, notes, allergènes, gras et tailles inchangés) : on retire la mise en page autour.
   Pied supprimé (le composant ne le rend plus), bandeau haut compacté, marges resserrées. */
.kds-card--tablette {
    border-radius: 8px;
}
.kds-card--tablette:hover {
    transform: none;
}
.kds-card--tablette .kds-card__stripe {
    height: 4px;
}
.kds-card--tablette .kds-card__meta {
    height: 24px;
    padding: 4px 8px 0;
}
.kds-card--tablette .kds-card__state-pill {
    height: 20px;
    padding: 0 7px;
    font-size: 10px;
}
.kds-card--tablette .kds-card__source-chip {
    height: 22px;
    padding: 0 8px;
    font-size: 12px;
}
.kds-card--tablette .kds-card__allergen-pill {
    height: 24px;
    padding: 0 8px;
    font-size: 14px;
}
.kds-card--tablette .kds-card__cuisson {
    margin: 2px 8px 2px;
    padding: 3px 8px;
    border-radius: 6px;
}
.kds-card--tablette .kds-card__cuisson-value {
    font-size: 20px;
    font-size: clamp(14px, 6.5cqw, 26px);
}
.kds-card--tablette .kds-card__main {
    flex-wrap: nowrap;
    align-items: center;
    gap: 6px;
    padding: 0 8px 4px;
}
.kds-card--tablette .kds-card__queue {
    font-size: 30px;
    font-size: clamp(22px, 9.5cqw, 40px);
}
.kds-card--tablette .kds-card__queue-prefix {
    font-size: clamp(11px, 3.6cqw, 18px);
}
/* L'attente sur UNE ligne (« ATTENTE 10:46 ») au lieu de deux : ~14 px rendus à la commande. */
.kds-card--tablette .kds-card__elapsed-wrap {
    flex-direction: row;
    align-items: baseline;
    gap: 6px;
}
.kds-card--tablette .kds-card__elapsed {
    font-size: 20px;
    font-size: clamp(15px, 5.8cqw, 28px);
}
.kds-card--tablette .kds-card__elapsed-label {
    font-size: clamp(8px, 2.4cqw, 11px);
}
.kds-card--tablette .kds-card__body {
    padding: 2px 10px 6px;
}
.kds-card--tablette .kds-card__body::-webkit-scrollbar {
    width: 6px;
}

@media (prefers-reduced-motion: reduce) {
    .kds-card,
    .kds-pulse-digit,
    .kds-card__cta,
    .kds-card__reprint {
        transition: none !important;
        animation: none !important;
    }
}
</style>
