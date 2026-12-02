<template>
  <LoadingContentComponent :props="loading" />
  <!--
    [iter15-mega-fix B-003/D-002 2026-05-10] Local ws-reconnect-banner removed —
    duplicate of the global ConnectionStatusBanner mounted by the parent
    OrderStatusScreenComponent. Showing two banners simultaneously
    ("Reconnexion en cours…" + "Mode secours actif") was UX clutter flagged
    in iter15 mega-audit Wave B/D. The global banner debounces 5s and is
    hidden in dev via foodkingConfig.appEnv.
  -->

  <!-- [VG-2026-10-21 M6-003] Un sondage en échec (401 jeton expiré/évincé, 5xx, réseau) laissait
       des numéros PÉRIMÉS sans un mot, sous une pastille « Connecté ». Bandeau visible jusqu'au
       prochain `sync` réussi. Position fixe en BAS : hors de la grille à 2 colonnes (un élément
       fixe n'occupe pas de cellule) et sans chevaucher ConnectionStatusBanner (fixé en haut).
       Texte 36 px gras blanc sur rouge foncé : lisible à 3 m sur la TV. -->
  <div
    v-if="ossStale.visible"
    role="alert"
    aria-live="assertive"
    data-testid="oss-stale-banner"
    class="fixed bottom-0 left-0 right-0 z-[9998] flex flex-wrap items-center justify-center gap-6 px-6 py-5 bg-[#991B1B] text-white text-[36px] font-bold leading-tight text-center shadow-lg"
  >
    <span>{{ ossStale.session ? $t('label.oss_stale_session') : $t('label.oss_stale_data') }}</span>
    <button
      v-if="ossStale.session && canRelogin"
      type="button"
      data-testid="oss-stale-relogin"
      class="rounded-lg bg-white text-[#991B1B] px-6 py-3 text-[28px] font-extrabold"
      @click="relogin"
    >{{ $t('label.oss_stale_relogin') }}</button>
  </div>

  <!-- Colonne EN PRÉPARATION -->
  <!--
    [Wave S-3 TV-optim P-OWNER 2026-05-20] Customer wall must be readable from ≥3m.
    - Header bumped text-lg (~18px) → text-[40px] (40px) to surface column intent at distance.
    - Order tokens bumped text-[40px] → text-[56px] for triple-distance comfort margin (>= 40px mandate).
    - Brand colors #B0004D (preparing) / #1AB759 (ready) preserved per CLAUDE.md flat/organized doctrine
      + previous Wave Q-3 attestation (red-600/green-600 hint in spec = intent = already met).
    - Auto-scroll: items.length > 8 toggles `.oss-autoscroll` (pure-CSS keyframe loop, no JS RAF
      to avoid fighting transition-group on enter/leave).
  -->
  <!--
    [MUR COMPACT 2026-11-24 · propriétaire « agrandir au maximum l'espace »] Mesuré à 1920×1080 :
      · la zone des numéros faisait toute la hauteur de l'écran SOUS un titre de 60 px (`h-full`) : elle descendait
        à 1140 px, les 60 derniers pixels — le bas de la liste — étaient coupés ;
      · les numéros s'empilaient sur UNE colonne de ~215 px dans un panneau de 952 px : une dizaine visibles, puis
        défilement automatique dès le 9ᵉ.
    Chaque panneau est maintenant une colonne souple (titre + zone qui prend le reste, rien de coupé) et les numéros
    se rangent sur autant de colonnes que la largeur en offre (3 sur une télé 1920) : une trentaine de numéros
    lisibles sans défilement. Le défilement automatique ne démarre que lorsque la zone est réellement pleine
    (capacité MESURÉE, plus le seuil fixe de 8). Taille des numéros inchangée (56 px, lisible à 3 m).
  -->
  <div
    class="col-span-1 customer-screen db-card rounded-[10px] h-screen md:h-[100dvh] overflow-hidden oss-colonne"
    role="region"
    :aria-label="$t('label.preparing')"
  >
    <h3 class="oss-column-header text-[40px] font-bold text-white p-4 pb-3 bg-[#B0004D] mb-2 rounded-t-[10px] text-center tracking-wide">
      {{ $t("label.preparing") }}
    </h3>
    <div ref="zoneNumeros" class="content-wrapper p-3 overflow-hidden thin-scrolling oss-zone" data-testid="oss-zone-preparing">
      <transition-group name="oss-slide" tag="ul"
        :class="['oss-order-list', preparingItems.length > capaciteColonne ? 'oss-autoscroll' : '',
                 '[&_li]:mb-8 [&_li]:text-[56px] [&_li]:font-extrabold [&_li]:leading-[1.1] w-full text-center text-[#1F1F39]']">
        <li v-for="item in preparingItems" :key="item.id"
          class="oss-order-number"
          :class="item.queue_number ? 'text-[#991B1B]' : 'text-[#1F1F39]'">
          {{ item.ticket_code || (item.queue_number ? 'N°' + item.queue_number : item.token) }}
        </li>
      </transition-group>
      <!-- [AUDIT-R3 2026-08-06] État vide PARLANT : un tiret ne dit rien au client
           qui attend devant l'écran (« l'écran est-il en panne ? »). Phrase explicite,
           lisible de loin. Même traitement pour la colonne « Prêt ». -->
      <p v-if="preparingItems.length === 0"
         class="text-center text-[#A0A3BD] text-[32px] font-semibold mt-12"
         data-testid="oss-empty-preparing">{{ $t('label.oss_empty_preparing') }}</p>
    </div>
  </div>

  <!-- Colonne PRÊT -->
  <div class="col-span-1 customer-screen db-card rounded-[10px] h-screen md:h-[100dvh] overflow-hidden oss-colonne"
    :class="newReadyFlash ? 'oss-ready-flash' : ''"
    role="region"
    :aria-label="$t('label.ready')">
    <h3 class="oss-column-header text-[40px] font-bold text-[#1F1F39] p-4 pb-3 bg-[#1AB759] mb-2 rounded-t-[10px] text-center tracking-wide">
      {{ $t("label.ready") }}
    </h3>
    <div class="content-wrapper p-3 overflow-hidden thin-scrolling oss-zone" data-testid="oss-zone-ready">
      <transition-group name="oss-pop" tag="ul"
        role="status"
        aria-live="polite"
        :aria-label="$t('label.ready')"
        :class="['oss-order-list', preparedItems.length > capaciteColonne ? 'oss-autoscroll' : '',
                 '[&_li]:mb-8 [&_li]:text-[56px] [&_li]:font-extrabold [&_li]:leading-[1.1] w-full text-center text-[#1F1F39]']">
        <li v-for="item in preparedItems" :key="item.id"
          class="oss-order-number text-[#0E7C3A] font-extrabold"
          :class="newReadyIds.has(item.id) ? 'oss-new-ready oss-pulse-ready' : ''">
          {{ item.ticket_code || (item.queue_number ? 'N°' + item.queue_number : item.token) }}
        </li>
      </transition-group>
      <p v-if="preparedItems.length === 0"
         class="text-center text-[#A0A3BD] text-[32px] font-semibold mt-12"
         data-testid="oss-empty-ready">{{ $t('label.oss_empty_ready') }}</p>
    </div>
  </div>
</template>

<script>
// [RED-team R4 V1.0.2 2026-05-17] wakeLock screen for TV wall surfaces.
// Customer TV idles long between order events; without `navigator.wakeLock.request('screen')`
// the OS screen-saver sleeps the display, making the green flash + chime invisible/inaudible
// when a new order moves to PREPARED. Acquire on mount, re-acquire on `visibilitychange`
// (browsers auto-release on tab switch / OS lock), release on unmount. Graceful degrade on
// browsers without API (Safari iOS <16.4); feature-flag `window.foodkingConfig.ossWakeLockEnabled`
// (default true). No external deps — native browser API.
import LoadingContentComponent from "../components/LoadingContentComponent";
import orderStatusEnum from "../../../enums/modules/orderStatusEnum";
import alertService from "../../../services/alertService";
import { onEvents } from "../../../services/eventContract";
import ossSyncService from "../../../services/OssSyncService";
// [OWNER 2026-08-19] Rythme de la sonnerie — partagé avec la caisse, le suivi commandes et
// l'écran cuisine, pour que les quatre surfaces ne puissent pas diverger.
import { creerSequenceurDeSonnerie } from "../../../helpers/orderArrivalChime";
import { capaciteMur } from "../../../support/murStatut";

export default {
  name: "PreparingAndReadyComponent",
  components: { LoadingContentComponent },
  data() {
    return {
      loading: { isActive: false },
      // [MUR COMPACT 2026-11-24] Nombre de numéros qu'un panneau affiche sans défiler (colonnes × rangées), mesuré
      // sur la zone réelle. 8 tant que rien n'est mesurable : l'ancien seuil fixe, jamais moins bien qu'avant.
      capaciteColonne: 8,
      preparedItems: [],
      preparingItems: [],
      enums: { orderStatusEnum },
      wsConnected: !!(window._wsService?.isConnected()),
      _eventSub: null,
      ossSyncUnsubscribers: [],
      // IDs des commandes nouvellement passées à PREPARED (pour animation)
      newReadyIds: new Set(),
      newReadyFlash: false,
      _flashTimer: null,
      // [#14] Per-order "clear highlight" timers — tracked so they are cleared on
      // unmount and replaced on rapid re-marks (the inner 6s setTimeout was
      // previously untracked → post-unmount mutation + timer leak on a 24/7 wall).
      _readyClearTimers: {},
      // [iter15-mega-fix C-034 round-7 2026-05-10] AudioContext is now
      // lazy-initialized on the first user gesture. Prior implementation
      // created a fresh suspended context on EVERY Echo `prepared` event, which
      // flooded the customer screen console with autoplay warnings (~8x per
      // session) because Chrome blocks AudioContext until a user gesture.
      _audioCtx: null,
      _audioInitListener: null,
      // [RED-team R4 V1.0.2 2026-05-17] wakeLock sentinel + visibility handler refs
      _wakeLockSentinel: null,
      _onVisibilityChange: null,
      // [VG-2026-10-21 M6-003] État « données périmées » : levé par l'événement `error`
      // d'OssSyncService, effacé au prochain `sync` (ou list()) réussi.
      ossStale: { visible: false, session: false },
    };
  },
  computed: {
    // [VG-2026-10-21 M6-003] Le bouton de reconnexion n'a de sens que pour une session
    // personnel (le mur public non authentifié n'a pas de compte à reconnecter).
    canRelogin() {
      return !!(this.$store?.getters?.authStatus) && !!this.$router;
    },
  },
  mounted() {
    this.list();
    window.addEventListener('realtime-order-update', this.list);
    this.subscribeEcho();
    this._bindWsService();
    this.startOssSync();
    // [iter15-mega-fix C-034 round-7 2026-05-10] Wire a one-shot user-gesture
    // listener that creates the shared AudioContext. Until the user clicks
    // anywhere on the screen, _playReadySound() is a silent no-op so the
    // browser does not log "AudioContext was not allowed to start" warnings.
    this._audioInitListener = () => {
      try {
        const Ctor = window.AudioContext || window.webkitAudioContext;
        if (Ctor) this._audioCtx = new Ctor();
      } catch (_) { this._audioCtx = null; }
    };
    // [GOAL Round 2 Impl C — P0-OSS-01 2026-05-18] Skip audio-unlock listener
    // wiring on the public customer wall. A public TV wall (`authBranchId() === 0`)
    // never receives a `pointerdown` / `keydown` gesture, so the `{ once: true }`
    // listeners would sit forever and `_playReadySound()` would silently no-op
    // (Agent 4 finding `[OSS-B-02]` — chime dead on the only surface that
    // needs it). Mirror the `subscribeEcho()` early-return idiom (line ~233:
    // `if (branchId <= 0) return`). Operator-attended surfaces (admin /
    // branch staff sessions) keep the original lazy-init pattern: the
    // operator clicks Vue routes on mount, which unlocks AudioContext and
    // allows the 3-tone chime to play on PREPARED transitions. Visual
    // notification (`.oss-ready-flash` + `.oss-new-ready` bounce) remains the
    // sole feedback channel on the public wall and was attested working by
    // Agent 4 §3 — no degradation.
    if (this.authBranchId() > 0) {
      try {
        window.addEventListener('pointerdown', this._audioInitListener, { once: true, passive: true });
        window.addEventListener('keydown', this._audioInitListener, { once: true, passive: true });
      } catch (_) { /* never block mount on listener wiring */ }
    }
    // [RED-team R4 V1.0.2 2026-05-17] Acquire screen wakeLock + re-acquire on visibilitychange.
    this._acquireWakeLock();
    this._onVisibilityChange = () => {
      if (document.visibilityState === 'visible') this._acquireWakeLock();
    };
    try { document.addEventListener('visibilitychange', this._onVisibilityChange); } catch (_) { /* noop */ }
    // [MUR COMPACT 2026-11-24] Capacité d'un panneau (colonnes × rangées), mesurée sur la zone réelle et remesurée
    // si la télé change de taille : le défilement automatique ne démarre que quand la zone est vraiment pleine.
    this._mesurerCapacite = () => this.mesurerCapacite();
    try { window.addEventListener('resize', this._mesurerCapacite, { passive: true }); } catch (_) { /* noop */ }
    this.$nextTick(() => {
      this.mesurerCapacite();
      if (typeof ResizeObserver === 'function' && this.$refs.zoneNumeros) {
        this._capaciteObservateur = new ResizeObserver(() => this.mesurerCapacite());
        this._capaciteObservateur.observe(this.$refs.zoneNumeros);
      }
    });
  },
  beforeUnmount() {
    try { window.removeEventListener('resize', this._mesurerCapacite); } catch (_) { /* noop */ }
    if (this._capaciteObservateur) { try { this._capaciteObservateur.disconnect(); } catch (_) { /* noop */ } }
    window.removeEventListener('realtime-order-update', this.list);
    this.unsubscribeEcho();
    this._unbindWsService();
    this.stopOssSync();
    if (this._flashTimer) clearTimeout(this._flashTimer);
    // [#14] Clear any pending per-order highlight timers so none fire post-unmount.
    Object.values(this._readyClearTimers || {}).forEach((t) => { try { clearTimeout(t); } catch (_) { /* noop */ } });
    this._readyClearTimers = {};
    // [iter15-mega-fix C-034 round-7 2026-05-10] Tear down audio listeners +
    // close the context so the next mount starts clean.
    try {
      if (this._audioInitListener) {
        window.removeEventListener('pointerdown', this._audioInitListener);
        window.removeEventListener('keydown', this._audioInitListener);
      }
    } catch (_) { /* noop */ }
    try { this._audioCtx?.close?.(); } catch (_) { /* noop */ }
    this._audioCtx = null;
    this._audioInitListener = null;
    // [OWNER 2026-08-19] Annule les sonneries encore programmées — sinon une minuterie
    // survit au composant et tente de jouer sur un contexte audio déjà fermé.
    try { this._sequenceurSonnerie?.annuler?.(); } catch (_) { /* noop */ }
    this._sequenceurSonnerie = null;
    // [RED-team R4 V1.0.2 2026-05-17] Release wakeLock + drop visibility listener.
    try {
      if (this._onVisibilityChange) document.removeEventListener('visibilitychange', this._onVisibilityChange);
    } catch (_) { /* noop */ }
    this._onVisibilityChange = null;
    this._releaseWakeLock();
  },
  methods: {
    /** [MUR COMPACT 2026-11-24] Les deux panneaux ont la même taille : on mesure l'un, la règle vaut pour les deux. */
    mesurerCapacite() {
      const zone = this.$refs.zoneNumeros;
      if (!zone) return;
      this.capaciteColonne = capaciteMur(zone.clientWidth, zone.clientHeight);
    },
    authBranchId() {
      const candidates = [
        this.$store.getters['auth/authBranchId'],
        this.$store.getters.authBranchId,
        this.$store.state?.auth?.authBranchId,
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
    // [RED-team R4 V1.0.2 2026-05-17] Best-effort screen wakeLock for TV walls.
    async _acquireWakeLock() {
      const flag = window?.foodkingConfig?.ossWakeLockEnabled;
      if (flag === false) return;
      if (!('wakeLock' in navigator) || typeof navigator.wakeLock?.request !== 'function') return;
      if (this._wakeLockSentinel) return;
      try {
        const sentinel = await navigator.wakeLock.request('screen');
        this._wakeLockSentinel = sentinel;
        try { sentinel.addEventListener?.('release', () => { this._wakeLockSentinel = null; }); } catch (_) { /* noop */ }
      } catch (_) { this._wakeLockSentinel = null; /* graceful degrade */ }
    },
    _releaseWakeLock() {
      const sentinel = this._wakeLockSentinel;
      this._wakeLockSentinel = null;
      if (!sentinel) return;
      try { sentinel.release?.(); } catch (_) { /* noop */ }
    },
    _bindWsService() {
      const ws = window._wsService;
      if (!ws) return;
      this._onWsConnected = () => {
        this.wsConnected = true;
        this.list();
      };
      this._onWsDisconnected = () => {
        this.wsConnected = false;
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
    startOssSync() {
      this.ossSyncUnsubscribers.push(
        ossSyncService.on('sync', ({ rows = [] }) => {
          this._hydrateFromRows(rows);
          // [VG-2026-10-21 M6-003] Données fraîches : le bandeau d'échec s'efface.
          this._clearOssStale();
        })
      );
      // [VG-2026-10-21 M6-003] Le service émet `error` à chaque sondage en échec (401 compris) ;
      // sans cet abonnement l'écran gardait des numéros périmés en silence.
      this.ossSyncUnsubscribers.push(
        ossSyncService.on('error', (info = {}) => {
          this._raiseOssStale(info && info.status);
        })
      );
      this.ossSyncUnsubscribers.push(
        ossSyncService.on('ws_state', ({ state }) => {
          this.wsConnected = String(state || '').toLowerCase() === 'connected';
        })
      );
      // [TRAP-4 2026-06-04] Public/unauth customer status wall: branchId<=0 so
      // subscribeEcho() early-returns (line ~263) and we never join the private
      // branch.{id} channel — zero push reaches this surface. But the WS
      // *transport* still reports 'connected' (Echo/Pusher is up), so
      // OssSyncService picks intervalMsWhenConnected (60_000ms) and the wall lags
      // PRÉPARATION→PRÊT by up to ~1 min, blowing the SYNC-2 8s budget (POS pay →
      // OSS visible). Since this surface is poll-only (no push subscription),
      // override the connected cadence to a snappy 5s for it alone via ctx.options
      // (highest precedence in start()/_runtimeConfig). Bus untouched — no
      // channel/event/payload change, no new broadcast channel, no LOCK needed.
      // Authed staff OSS (branchId>0) is unaffected and keeps 60_000ms.
      const isPublicWall = this.authBranchId() <= 0;
      ossSyncService.start({
        store: this.$store,
        webSocketService: window._wsService,
        ...(isPublicWall ? { options: { intervalMsWhenConnected: 5_000 } } : {}),
      });
    },
    // [VG-2026-10-21 M6-003] 401/403 = session expirée ou évincée (ne se répare pas seule) ;
    // tout autre échec (5xx, réseau = 0) = « données non à jour », le service retente.
    _raiseOssStale(status) {
      const st = Number(status) || 0;
      this.ossStale = { visible: true, session: st === 401 || st === 403 };
    },
    _clearOssStale() {
      if (this.ossStale.visible) this.ossStale = { visible: false, session: false };
    },
    // [VG-2026-10-21 M6-003] Même geste que le gestionnaire 401 global (app.js), qui est
    // volontairement inactif sur cet écran (chemin « public-friendly ») : déconnexion locale
    // puis écran de connexion.
    relogin() {
      const aller = () => { try { this.$router?.push({ name: 'auth.login' })?.catch?.(() => {}); } catch (_) { /* noop */ } };
      let p;
      try { p = this.$store?.dispatch?.('logout'); } catch (_) { p = null; }
      if (p && typeof p.finally === 'function') {
        p.catch(() => {}).finally(aller);
      } else {
        aller();
      }
    },
    stopOssSync() {
      try { ossSyncService.stop(); } catch (_) {}
      (this.ossSyncUnsubscribers || []).forEach((u) => {
        try { u && u(); } catch (_) {}
      });
      this.ossSyncUnsubscribers = [];
    },
    subscribeEcho() {
      if (!window.Echo) return;
      const branchId = this.authBranchId();
      if (branchId <= 0) return;
      // [AUDIT-52-BUG2] Always unsubscribe first to prevent duplicate listeners on re-mount
      this.unsubscribeEcho();
      try {
        this._eventSub = onEvents(branchId, [
          {
            broadcastAs: 'OrderStatusChanged',
            handler: (event) => {
              const data = event.payload || {};
              // [AUDIT-P1] De-duplicate _markNewReady: Echo fires it here, then list() would fire it
              // again because the order is absent from prevPreparedIds (list hasn't refreshed yet).
              // Solution: pre-register the ID in _echoMarkedReady so list() skips it.
              if (parseInt(data.new_status, 10) === orderStatusEnum.PREPARED) {
                const oid = parseInt(data.order_id, 10);
                this._echoMarkedReady = this._echoMarkedReady || new Set();
                this._echoMarkedReady.add(oid);
                this._markNewReady(oid);
              }
              this.list();
            },
          },
          {
            broadcastAs: 'OrderCreated',
            handler: () => { this.list(); },
          },
          // [AUDIT AVAL 2026-09-29 · P1] Le mur filtre sur le paiement (applyBoardRelease-
          // Filter) : c'est l'ENCAISSEMENT comptoir qui rend une commande visible — et il
          // n'était pas écouté ici (le KDS, lui, lie OrderPaidAtCounter). Sans cette liaison,
          // une commande encaissée n'apparaissait qu'au sondage suivant.
          {
            broadcastAs: 'OrderPaidAtCounter',
            handler: () => { this.list(); },
          },
        ]);
        // [P13_LOG_HYGIENE] console.log(`[OSS] Echo subscribed to branch.${branchId}`);
      } catch (e) {
        console.warn('[OSS] Echo subscription failed:', e.message);
      }
    },
    unsubscribeEcho() {
      const branchId = this.authBranchId();
      if (branchId <= 0) return;
      try {
        this._eventSub?.unsubscribe();
        // [P13_LOG_HYGIENE] console.log(`[OSS] Echo unsubscribed from branch.${branchId}`);
      } catch (e) {
        console.warn('[OSS] Echo unsubscribe error:', e.message);
      }
      this._eventSub = null;
    },
    // Mark an order as newly ready: plays sound + triggers flash animation.
    // [Wave S-3 TV-optim P-OWNER 2026-05-20] Window extended 6s → 10s total
    // (4s column-flash + 6s per-card pulse) per owner directive — TV walls
    // are scanned at ≥3m so attention-grabbing needs to persist long enough
    // for a customer who looks up from a 2-3s task to catch the transition.
    // CSS `.oss-pulse-ready` runs `oss-pulse 1.6s ease infinite` while the
    // class is applied (not a fixed-duration keyframe), so the visual cue
    // tracks `newReadyIds` exactly.
    _markNewReady(orderId) {
      if (!orderId) return;
      const id = parseInt(orderId);
      this.newReadyIds = new Set([...this.newReadyIds, id]);
      this._playReadySound();
      // Column-level flash: a single shared 4s timer is fine (the whole column
      // flashes), so re-marking simply restarts the column flash.
      this.newReadyFlash = true;
      if (this._flashTimer) clearTimeout(this._flashTimer);
      this._flashTimer = setTimeout(() => { this.newReadyFlash = false; }, 4000);
      // [#14] Per-order highlight clear (~10s total) tracked INDEPENDENTLY of the
      // shared column-flash timer. Nesting it inside _flashTimer (RED cross-order
      // finding) meant marking a 2nd order <4s later clobbered the shared timer
      // and the 1st order's clear was never registered → it pulsed forever.
      // Replaced on a same-id re-mark; all cleared in beforeUnmount.
      if (this._readyClearTimers[id]) clearTimeout(this._readyClearTimers[id]);
      this._readyClearTimers[id] = setTimeout(() => {
        const ids = new Set(this.newReadyIds);
        ids.delete(id);
        this.newReadyIds = ids;
        delete this._readyClearTimers[id];
      }, 10000);
    },
    // Splash-inspired: 3-tone ascending chime when order is ready
    _playReadySound() {
      // [GOAL Round 2 Impl C — P0-OSS-01 2026-05-18] Public-wall gate.
      // `authBranchId() <= 0` indicates the unauthenticated customer wall
      // (Vuex `authStatus=false` branch in `orderStatusScreenOrder.js`).
      // That surface has no operator and no audio-unlock gesture, so the
      // chime is structurally inaudible — early-return graceful skip
      // (visual `.oss-ready-flash` continues to fire from `_markNewReady()`,
      // which is the documented `[OSS-B-02]` heal path Option C). Operator-
      // attended surfaces (`authBranchId() > 0`) keep full chime behaviour.
      if (this.authBranchId() <= 0) return;

      // [OWNER 2026-08-19] « 3 sonneries espacées, puis stop ».
      //
      // NOTE DE PORTÉE, à ne pas confondre : cet écran n'a PAS d'événement « commande qui
      // arrive » — il annonce les commandes PRÊTES. C'est donc cet événement-là qui prend le
      // nouveau rythme. Et il ne concerne QUE les écrans tenus par le personnel : la garde
      // ci-dessus écarte déjà le mur client, qui n'a ni opérateur ni geste de déblocage audio.
      // Aucun client en salle n'entendra trois carillons.
      if (!this._sequenceurSonnerie) {
        this._sequenceurSonnerie = creerSequenceurDeSonnerie();
      }
      this._sequenceurSonnerie.declencher(() => this._emettreCarillonOss());
    },
    /**
     * Émet UN carillon (accord ascendant 4 tons). Séparé de la cadence : les gardes de contexte
     * audio sont réévaluées à CHAQUE sonnerie, car un contexte peut se suspendre entre deux
     * (veille d'écran, Safari) — les figer à la première rendrait les suivantes muettes.
     */
    _emettreCarillonOss() {
      // [iter15-mega-fix C-034 round-7 2026-05-10] Lazy-init pattern: bail out
      // silently if the user has not yet interacted with the screen. We do
      // NOT create a fresh AudioContext per call (that was flooding the
      // console with `AudioContext was not allowed to start` warnings on the
      // customer screen which never receives user gestures). When _audioCtx
      // exists but is suspended (Safari, screen-saver wake), best-effort
      // resume() before playing.
      const ctx = this._audioCtx;
      if (!ctx) return;
      try {
        if (ctx.state === 'suspended') {
          // resume() returns a Promise — fire-and-forget; if it rejects we
          // skip this chime rather than spam the console.
          ctx.resume?.().catch(() => {});
          if (ctx.state !== 'running') return;
        }
        [523, 659, 784, 1047].forEach((freq, i) => {
          const osc  = ctx.createOscillator();
          const gain = ctx.createGain();
          osc.connect(gain);
          gain.connect(ctx.destination);
          osc.frequency.value = freq;
          osc.type = 'sine';
          gain.gain.setValueAtTime(0.25, ctx.currentTime + i * 0.15);
          gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + i * 0.15 + 0.35);
          osc.start(ctx.currentTime + i * 0.15);
          osc.stop(ctx.currentTime + i * 0.15 + 0.4);
        });
      } catch (_) { /* never throw from chime */ }
    },
    _hydrateFromRows(rows) {
      // [OSS-01 HEAL 2026-07-10] Le mur CLIENT n'affiche que les commandes ayant un identifiant
      // visible (n° de file OU token) : sans ça, une commande à queue_number ET token null peignait
      // un <li> VIDE et restait « zombie » sur le mur. Le client ne peut de toute façon pas
      // récupérer une commande sans numéro affiché.
      const identified = (rows || []).filter(i => i && (i.queue_number || i.token));
      const prevPreparedIds = new Set(this.preparedItems.map(i => i.id));
      this.preparingItems = identified.filter(i => i.status === orderStatusEnum.PREPARING);
      const newPrepared = identified.filter(i => i.status === orderStatusEnum.PREPARED);

      // Detect orders that just moved to PREPARED (not in previous list).
      // [AUDIT-P1] Skip IDs already marked via Echo to prevent double chime/flash.
      // [OSS-FALSE-READY HEAL 2026-07-16] Au TOUT PREMIER chargement (reload de l'écran),
      // preparedItems est vide → SANS garde, TOUTES les commandes déjà PRÊTES seraient traitées
      // comme « viennent de passer prêtes » → carillon + flash de MASSE à chaque reload (fausse
      // notification). On amorce via _primed : au 1er render on peuple la liste SANS notifier ;
      // les vraies nouveautés ne sont détectées qu'aux hydratations suivantes.
      const echoMarked = this._echoMarkedReady || new Set();
      if (this._primed) {
        newPrepared.forEach(item => {
          if (!prevPreparedIds.has(item.id) && !echoMarked.has(item.id)) {
            this._markNewReady(item.id);
          }
        });
      } else {
        this._primed = true;
      }
      // Clear the echo-marked set after list() processes it (one-shot guard)
      this._echoMarkedReady = new Set();

      this.preparedItems = newPrepared;
    },
    list() {
      this.loading.isActive = true;
      this.$store
        .dispatch("orderStatusScreenOrder/lists")
        .then((res) => {
          this._hydrateFromRows(res.data.data || []);
          this.loading.isActive = false;
          // [VG-2026-10-21 M6-003] Une relecture réussie (Echo, realtime-order-update) vaut `sync`.
          this._clearOssStale();
        })
        .catch((err) => {
          this.loading.isActive = false;
          alertService.error(err?.response?.data?.message || this.$t('message.something_wrong'));
        });
    },
  },
};
</script>

<style scoped>
/* [iter15-mega-fix B-003/D-002 2026-05-10] .ws-reconnect-banner CSS removed:
   the only consumer of this class was the duplicate banner deleted from the
   template above. Connection status is owned by ConnectionStatusBanner.vue. */
/* Slide-in for preparing column */
.oss-slide-enter-active { transition: all 0.4s ease; }
.oss-slide-leave-active { transition: all 0.3s ease; }
.oss-slide-enter-from   { opacity: 0; transform: translateX(-20px); }
.oss-slide-leave-to     { opacity: 0; transform: translateX(20px); }

/* Pop-in for ready column */
.oss-pop-enter-active { transition: all 0.5s cubic-bezier(0.34, 1.56, 0.64, 1); }
.oss-pop-leave-active { transition: all 0.3s ease; }
.oss-pop-enter-from   { opacity: 0; transform: scale(0.6); }
.oss-pop-leave-to     { opacity: 0; transform: scale(0.8); }

/* Highlight for newly-ready orders — initial bounce burst */
.oss-new-ready {
  animation: oss-bounce 0.6s ease 2;
}
@keyframes oss-bounce {
  0%, 100% { transform: scale(1); }
  50%       { transform: scale(1.12); }
}

/* [Wave S-3 TV-optim P-OWNER 2026-05-20] Long-tail pulse to attract customer
   attention at ≥3m for the full 10s window while the order ID is in
   newReadyIds. Subtle scale + green halo via text-shadow — does NOT shift
   layout (transform-only) so neighbouring items don't reflow. Pulse runs
   alongside the initial .oss-new-ready bounce (different keyframe names,
   no conflict) and continues as `infinite` until the class is removed by
   the JS timeout in _markNewReady. */
.oss-pulse-ready {
  animation: oss-pulse 1.6s ease-in-out infinite;
}
@keyframes oss-pulse {
  0%, 100% {
    transform: scale(1);
    text-shadow: 0 0 0 rgba(14, 124, 58, 0);
  }
  50% {
    transform: scale(1.04);
    text-shadow: 0 0 24px rgba(14, 124, 58, 0.55);
  }
}

/* Flash the entire ready column green when a new order is ready */
.oss-ready-flash {
  animation: oss-flash 0.8s ease 2;
}
@keyframes oss-flash {
  0%, 100% { background-color: transparent; }
  50%       { background-color: rgba(26, 183, 89, 0.15); }
}

/* [Wave S-3 TV-optim P-OWNER 2026-05-20] Vertical auto-scroll loop for busy
   columns (>8 orders). Pure-CSS keyframe — no JS RAF — so it never fights
   <transition-group> on enter/leave. Loops every 30s with a 2s pause at the
   start so freshly-arrived orders sit visible before scroll begins. We
   translateY a copy-free list and rely on overflow-hidden on the parent;
   when the column drops below the threshold the class is removed and the
   list snaps back to translateY(0) cleanly. Limit applies to either column
   independently. */
/* [MUR COMPACT 2026-11-24] Panneau = titre + zone qui prend le reste : plus rien de coupé en bas. */
.oss-colonne {
  display: flex;
  flex-direction: column;
}
.oss-zone {
  flex: 1 1 0%;
  min-height: 0;
}
/* Les numéros se rangent sur autant de colonnes que la largeur en offre (`auto-fit` : un numéro seul reste centré
   sur toute la largeur, deux numéros occupent deux colonnes, etc.). 270 px = « N°A0043 » en 56 px gras. */
.oss-order-list {
  will-change: transform;
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(270px, 1fr));
  justify-items: center;
  column-gap: 12px;
}
.oss-autoscroll {
  animation: oss-scroll-loop 30s linear infinite;
}
@keyframes oss-scroll-loop {
  0%   { transform: translateY(0); }
  10%  { transform: translateY(0); }
  90%  { transform: translateY(-50%); }
  100% { transform: translateY(0); }
}

/* Respect operator preferences — disable motion for sensitive contexts. */
@media (prefers-reduced-motion: reduce) {
  .oss-pulse-ready,
  .oss-autoscroll,
  .oss-new-ready,
  .oss-ready-flash {
    animation: none !important;
  }
}
</style>
