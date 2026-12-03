<?php

namespace App\Http\Resources;

use App\Enums\Ask;
use App\Libraries\AppLibrary;
use App\Services\Receipt\ReceiptDataService;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderDetailsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     */
    public function toArray($request): array
    {
        // [NF525 RECEIPT WIRE-IN 2026-05-18] ReceiptDataService is the
        // SSOT for the six fiscal/operator header fields used on the
        // printed POS ticket. Delegating here keeps the HTTP resource
        // and the JS-side receipt builder converged on a single source
        // of truth — see ReceiptDataServiceWireInTest for the contract.
        $receipt = app(ReceiptDataService::class)->buildForOrderModel($this->resource);

        return [
            'id' => $this->id,
            'order_serial_no' => $this->order_serial_no,
            'queue_number' => $this->queue_number,
            // [NUMÉRO CLIENT 2026-12-02] Numéro de ticket tiré au hasard que voit le client en ligne (null pour borne / comptoir).
            'ticket_code' => \App\Services\Orders\CustomerTicketCode::forOrder($this->resource),
            'token' => $this->token,
            // [G5-F-001 / G2-HEAL-01 2026-05-23] Expose refund counter-entry
            // parent FK so ReceiptRemboursementMarker.vue (F2-HEAL-03 /
            // commit 8ebbd057a) can render the REMBOURSEMENT badge on
            // refund tickets (NF525 visual distinction requirement,
            // Loi de Finance France). Marker keys on this exact field.
            'parent_order_id' => $this->parent_order_id,
            // [N-HEAL-02 K.5 NEW-1 2026-05-24] Trace-back line on refund
            // receipt — ReceiptRemboursementMarker.vue:53 falls back to
            // bare parent_order_id when this is null. Order model has no
            // `parent` relation defined (verified 2026-05-24), so lookup
            // via direct value(); withoutGlobalScopes deliberately omitted
            // since parent always lives in same branch as counter-entry.
            'parent_order_serial_no' => $this->parent_order_id
                ? \App\Models\Order::query()->where('id', $this->parent_order_id)->value('order_serial_no')
                : null,
            // Montants numériques (SSOT) pour kiosk / TPE / intégrations — complément des *_currency_price.
            'subtotal' => round((float) ($this->subtotal ?? 0), 2),
            'discount' => round((float) ($this->discount ?? 0), 2),
            'total_tax' => round((float) ($this->total_tax ?? 0), 2),
            'total' => round((float) ($this->total ?? 0), 2),
            // [WT-D-R1-F4 2026-05-20] Raw numeric `delivery_charge` to feed
            // the canonical `formatPrice()` admin renderer (mirrors the
            // sibling subtotal/discount/total_tax/total raw projections).
            'delivery_charge' => round((float) ($this->delivery_charge ?? 0), 2),
            'subtotal_currency_price' => AppLibrary::currencyAmountFormat($this->subtotal),
            'subtotal_without_tax_currency_price' => AppLibrary::currencyAmountFormat($this->subtotal - $this->total_tax),
            'discount_currency_price' => AppLibrary::currencyAmountFormat($this->discount),
            'delivery_charge_currency_price' => AppLibrary::currencyAmountFormat($this->delivery_charge),
            'total_currency_price' => AppLibrary::currencyAmountFormat($this->total),
            'total_tax_currency_price' => AppLibrary::currencyAmountFormat($this->total_tax),
            'order_type' => $this->order_type,
            'created_at' => optional($this->created_at)->toIso8601String(),
            'order_datetime' => AppLibrary::datetime($this->order_datetime),
            'order_date' => AppLibrary::date($this->order_datetime),
            'order_time' => AppLibrary::time($this->order_datetime),
            // [C-003 2026-08-25] `delivery_date` était calculé INCONDITIONNELLEMENT
            // depuis `order_datetime` : les DEUX branches du ternaire rendaient une
            // date non vide, donc le champ FABRIQUAIT un créneau de retrait à partir
            // de la date de saisie — une donnée que personne n'a jamais posée. Le
            // garde `v-if="order.delivery_date || order.delivery_time"` de la fiche
            // (PosOrderShowComponent.vue:54) était par construction toujours vrai, et
            // le commentaire du 2026-07-29 qui promettait « la ligne disparaît si
            // aucun créneau n'est posé » était infaisable. Un champ ne doit jamais
            // inventer sa valeur pour justifier son libellé.
            'delivery_date' => $this->resolvePickupSlotDate(),
            // [E2E stores · F-B2 · 2026-10-01] Heure programmée affichée (« 18:20 ») : la fiche ne
            // montrait aucune heure pour une commande « À l'ouverture ». Voir App\Support\CreneauRetrait.
            'delivery_time' => \App\Support\CreneauRetrait::heure($this),
            // [E4 SCHEDULED-INTAKE 2026-07-20] Heure cible d'une commande programmée
            // (NULL = ASAP). ISO 8601 comme created_at — le client web/app affiche
            // « prévue pour HH:MM » sur le suivi de commande. Projection pure.
            'scheduled_at' => optional($this->scheduled_at)->toIso8601String(),
            // [VG-2026-10-21 M4-002] Départ de tournée d'une LIVRAISON (ISO 8601) et son jour : la
            // caisse ne pouvait pas afficher l'heure de départ (« tout de suite » pris à 17:10 part à
            // 23:00). null hors livraison.
            'delivery_slot_at' => $this->resolveDeliverySlotAt(),
            'prevue_le' => $this->resolvePrevueLe(),
            'payment_method' => $this->payment_method,
            // [CARTE À LA LIVRAISON 2026-10-24] 'card' = payer par carte au livreur (terminal), null sinon (espèces, en ligne…).
            // Lu par le site (api.getOrder) pour annoncer le mode de paiement à la confirmation et au suivi.
            'door_payment_mode' => $this->door_payment_mode,
            'payment_status' => $this->payment_status,
            'payment_pending_counter' => (int) $this->payment_status === \App\Enums\PaymentStatus::PENDING_COUNTER,
            // [TRAP-3 2026-06-04] Cash-trail gap surfacing. When a counter-collect
            // CASH payment succeeds but NO open drawer session existed, the order
            // is PAID + fiscal-seq allocated yet NO cash_movement row was written
            // → end-of-day reconciliation silently under-counts. PaymentService
            // sets the TRANSIENT (never-persisted) `cash_movement_skipped` flag on
            // the in-memory order so the encaissement modal can warn the cashier
            // instead of toasting a plain success, and the gap is no longer
            // confined to a cron log. Default false (flag absent on every other
            // path: CARD, session-OPEN cash, kiosk-paid finalize, etc.).
            'cash_movement_skipped' => (bool) ($this->resource->cash_movement_skipped ?? false),
            'cash_movement_skipped_message' => ($this->resource->cash_movement_skipped ?? false)
                ? 'Aucune session caisse ouverte — mouvement non enregistré'
                : null,
            'is_advance_order' => $this->is_advance_order,
            'preparation_time' => $this->preparation_time,
            'status' => $this->status,
            'status_name' => trans('orderStatus.'.$this->status),
            // [POINTS À LA VALIDATION 2026-11-06] Points RÉELLEMENT crédités pour cette commande (0 tant que rien ne
            // l'est ; la sentinelle « crédit en cours » -1 ne sort jamais). Le suivi l'affiche dès la validation.
            'loyalty_points_awarded' => \App\Services\LoyaltyService::pointsNetsCommande($this->resource), // net : crédit − reprises (relecture adverse tour 2 · P3)
            'reason' => $this->reason,
            // [SEC P3 + PERF P2 2026-07-22] Projection client LÉGÈRE orientée POS —
            // miroir de la minimisation delivery_boy ci-dessous. L'ancienne forme
            // `new OrderUserResource($this->user?->load('roles','media'))` (a) exposait
            // email / username / balance / currency_balance (solde portefeuille =
            // donnée financière) aux files staff POS (counter-collect/pending, show,
            // encaissement) qui n'en lisent RIEN (seul `user.name` est consommé —
            // EncaissementComponent.vue:177), et (b) forçait ~3 requêtes PAR commande
            // (Model::load re-requête TOUJOURS, même si le contrôleur a déjà
            // eager-loadé `user` — cf. OrderService::show/orderDetails). Accès direct
            // sans ->load() : 0 requête supplémentaire quand `user` est eager-loadé.
            'user' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                // [APPS 2026-08-19] `numeroJoignable()` et non `phone` : un compte ouvert
                // par connexion Apple/Google n'a pas de numéro d'identité (il porte une
                // sentinelle) mais a bien un numéro DÉCLARÉ, qui est justement celui qu'il
                // faut composer si la commande pose problème. Masque toujours la sentinelle.
                'phone' => $this->user->numeroJoignable(),
                'loyalty_points' => (int) ($this->user->loyalty_points ?? 0),
            ] : null,
            'order_address' => new AddressResource($this->address),
            'branch' => new BranchResource($this->branch),
            // [SELF-AUDIT R7 P2 2026-07-05 — fuite PII cross-frontière client↔staff] OrderUserResource
            // exposait l'email, le username ET le SOLDE PORTEFEUILLE (users.balance, colonne financière) du
            // LIVREUR. Cette ressource est renvoyée au CLIENT sur /api/frontend/order/show (suivi de sa
            // propre commande) → un client récupérait les données staff du livreur assigné. Un client n'a
            // besoin QUE du nom + téléphone (masqué) pour coordonner la livraison. Miroir de la
            // minimisation déjà appliquée dans KDSOrderDetailsResource.
            'delivery_boy' => $this->deliveryBoy ? [
                'name' => $this->deliveryBoy->name,
                'phone' => \App\Support\PhoneDisplay::safe($this->deliveryBoy->phone),
            ] : null,
            'coupon' => new CouponResource($this->coupon),
            'transaction' => new TransactionResource($this->transaction),
            // [PERF N+1 2026-07-31] loadMissing (au lieu de load) : 0 requete quand le controleur a
            // deja eager-loade orderItems.orderItem (files de polling), 1 requete batch sinon. `load`
            // re-requetait TOUJOURS meme deja charge.
            'order_items' => OrderItemResource::collection($this->orderItems->loadMissing('orderItem')),
            'table_name' => $this->diningTable?->name,
            'pos_payment_method' => $this->pos_payment_method,
            'pos_payment_note' => $this->pos_payment_note,
            // [C2/C4-CAISSE 2026-07-07] Nom + téléphone client saisis en caisse (commande
            // téléphone différée surtout) — affichés dans la file d'encaissement pour rappeler
            // le client, et imprimés sur le ticket. Projection pure de colonnes nullables.
            // [OWNER 2026-07-31] Pour une commande WEB (distante), le client n'a pas saisi ces champs EN
            // CAISSE — son nom + téléphone vivent sur son COMPTE (email VÉRIFIÉ par OTP + téléphone donné à
            // l'inscription). On retombe dessus pour que le caissier VOIE nom + téléphone et puisse
            // CONFIRMER la commande (appeler = vérifier que c'est une vraie commande d'une vraie personne,
            // anti « commande nulle »). Un client consultant SA propre commande voit son propre contact
            // (aucune fuite). La saisie caisse explicite (téléphone/comptoir) reste prioritaire.
            // [LIVRAISON-TICKETS 2026-11-10 · T-1.1.2] `source_surface` vaut 'delivery' (forcé par FrontendOrder::creating)
            // pour toute livraison du site : le test « === 'web' » laissait la caisse AVEUGLE sur le cas le plus utile
            // (appeler le client à livrer). Même périmètre que le ticket : CoordonneesClientTicket::SURFACES_CLIENT_ABSENT.
            'pos_customer_name' => $this->pos_customer_name ?: (\App\Support\CoordonneesClientTicket::clientAbsent($this->resource) ? $this->user?->name : null),
            // [APPS 2026-08-19] `numeroJoignable()` : couvre le numéro déclaré des comptes
            // ouverts par connexion Apple/Google, ET cesse d'exposer au caissier la
            // sentinelle `PENDING_…` — qui s'affichait telle quelle ici, faute d'être
            // passée par le filtre d'affichage.
            'pos_customer_phone' => \App\Support\CoordonneesClientTicket::telephone($this->resource) ?: null,
            'source' => $this->source,
            // [GOAL-CAISSE-UNIFIED W-ENC 2026-05-30] Origin signal for the
            // unified /admin/encaissement queue badge (Borne='kiosk',
            // Caisse='pos'). Pure projection of an existing nullable column.
            'source_surface' => $this->source_surface,
            'pos_received_amount' => $this->pos_received_amount,
            'pos_received_currency_amount' => AppLibrary::currencyAmountFormat($this->pos_received_amount),
            'cash_back_amount' => $this->pos_received_amount - $this->total,
            'cash_back_currency_amount' => AppLibrary::currencyAmountFormat($this->pos_received_amount - $this->total),
            // [POS-9.1.13] Per-rate VAT breakdown for the printed ticket
            // (CGI art. 242 nonies A — every receipt must list HT base
            // and tax per rate). POS-GA-F-20.
            'tax_lines' => $this->buildTaxLines(),
            // [T21 → NF525 RECEIPT WIRE-IN 2026-05-18] Six NF525 fields
            // delegated to ReceiptDataService (SSOT). audit_chain_fingerprint
            // and payments_breakdown stay owned by this resource — they're
            // resource-shaped, not part of the printed-ticket payload.
            'fiscal_sequence_no' => $receipt['fiscal_sequence_no'],
            'audit_chain_fingerprint' => $this->buildAuditFingerprint(),
            'pos_register_id' => $receipt['pos_register_id'],
            'pos_siret' => $receipt['pos_siret'],
            'pos_vat_intra' => $receipt['pos_vat_intra'],
            'pos_legal_footer' => $receipt['pos_legal_footer'],
            'operator_name' => $receipt['operator_name'],
            'payments_breakdown' => $this->buildPaymentsBreakdown(),
        ];
    }

    /**
     * [C-003 2026-08-25] Date du créneau de retrait/livraison — `null` s'il n'y
     * a PAS de créneau.
     *
     * Deux marques, et deux seulement, attestent qu'un créneau a réellement été
     * posé sur une commande :
     *   1. `is_advance_order = YES` — commande prise pour le lendemain ;
     *      la date du créneau est J+1 (comportement historique conservé).
     *   2. `delivery_time` interprétable comme « HH:MM - HH:MM » — créneau
     *      explicite sur la commande du jour ; la date du créneau est celle de
     *      la commande. `AppLibrary::deliveryTime()` rend '' dès que la valeur
     *      n'a pas cette forme : une heure illisible n'est pas un créneau.
     *
     * Hors de ces deux cas — commande borne, caisse, à emporter immédiate, soit
     * la quasi-totalité du parc V1 LOCAL — aucun créneau n'existe, et le champ
     * doit rester vide plutôt que de recopier la date de saisie.
     */
    private function resolvePickupSlotDate(): ?string
    {
        // [E2E stores · F-B2 · 2026-10-01] Une heure programmée fait foi ; sans elle, règle
        // historique inchangée (lendemain si commande anticipée, jour même si créneau saisi).
        return \App\Support\CreneauRetrait::date($this);
    }

    /** [VG-2026-10-21 M4-002] Une livraison seulement. */
    private function estLivraison(): bool
    {
        return (int) ($this->resource->order_type ?? 0) === \App\Enums\OrderType::DELIVERY;
    }

    /** [VG-2026-10-21 M4-002] Départ de tournée (ISO 8601), null hors livraison ou sans tournée. */
    private function resolveDeliverySlotAt(): ?string
    {
        if (! $this->estLivraison()) {
            return null;
        }
        $slot = $this->resource->delivery_slot_at ?? null;

        return $slot instanceof \Carbon\CarbonInterface ? $slot->toIso8601String() : null;
    }

    /**
     * [VG-2026-10-21 M4-002] Jour (Y-m-d) de l'heure annoncée — MÊME définition que le suivi client :
     * on relit `prevue_le` de OrderTrackingService::forOrder (une seule source, jamais un second
     * calcul). Appelé pour les livraisons portant une heure seulement (sinon null, sans requête).
     */
    private function resolvePrevueLe(): ?string
    {
        if (! $this->estLivraison()
            || (($this->resource->delivery_slot_at ?? null) === null && ($this->resource->scheduled_at ?? null) === null)) {
            return null;
        }
        try {
            return app(\App\Services\OrderTrackingService::class)->forOrder($this->resource)['prevue_le'] ?? null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 12-char hex derived from the latest audit chain hash for this order.
     * Never exposes the full HMAC / chain value or any secret.
     */
    /**
     * [VG-2026-10-21 M9-103] Précharge, en DEUX requêtes pour toute une liste, le dernier
     * maillon d'audit de chaque commande (au lieu d'une requête `audit_logs` par commande).
     * Le maillon (ou null) est posé comme relation non persistée : la ressource construit
     * son tableau champ par champ, la relation n'est donc jamais sérialisée.
     */
    public const AUDIT_FINGERPRINT_RELATION = 'latestOrderAuditLogForFingerprint';

    public static function preloadAuditFingerprints(iterable $orders): void
    {
        $orders = collect($orders);
        $ids = $orders->pluck('id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }
        try {
            $lastIds = \App\Models\AuditLog::query()
                ->where('resource', 'order')
                ->whereIn('resource_id', $ids)
                ->groupBy('resource_id')
                ->selectRaw('MAX(id) as id')
                ->pluck('id');
            $logs = $lastIds->isEmpty()
                ? collect()
                : \App\Models\AuditLog::query()->whereIn('id', $lastIds)->get()->keyBy('resource_id');
        } catch (\Throwable $e) {
            return; // repli : lecture unitaire inchangée dans buildAuditFingerprint()
        }
        foreach ($orders as $order) {
            $order->setRelation(self::AUDIT_FINGERPRINT_RELATION, $logs->get($order->id));
        }
    }

    private function buildAuditFingerprint(): ?string
    {
        try {
            $orderId = $this->resource->id ?? $this->id;
            // [VG-2026-10-21 M9-103] Maillon préchargé en lot si la liste l'a fourni.
            if ($this->resource instanceof \Illuminate\Database\Eloquent\Model
                && $this->resource->relationLoaded(self::AUDIT_FINGERPRINT_RELATION)) {
                $log = $this->resource->getRelation(self::AUDIT_FINGERPRINT_RELATION);
                if (! $log || ! $log->current_hash) {
                    return null;
                }

                return substr(hash('sha256', (string) $log->current_hash.'|'.$log->id), 0, 12);
            }
            $log = \App\Models\AuditLog::query()
                ->where('resource', 'order')
                ->where('resource_id', $orderId)
                ->orderByDesc('id')
                ->first();
            if (! $log || ! $log->current_hash) {
                return null;
            }

            return substr(hash('sha256', (string) $log->current_hash.'|'.$log->id), 0, 12);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function buildPaymentsBreakdown(): array
    {
        $order = $this->resource;

        // [SYNC-BORNE 2026-06-30] COUNTER_DEFERRED (6) = commande borne Plan B PAS encore
        // encaissée (received=0, PENDING_COUNTER). Ce n'est pas un règlement : on n'expose
        // AUCUNE ligne de paiement — sinon l'écran/API afficherait « méthode 6 = total »
        // (incohérent avec le ticket papier « A REGLER EN CAISSE » et avec payment_pending_counter).
        // À l'encaissement, confirmCounterPayment() pose le vrai mode → la ventilation réapparaît.
        if ((int) ($order->pos_payment_method ?? 0) === \App\Enums\PosPaymentMethod::COUNTER_DEFERRED) {
            return [];
        }

        if (method_exists($order, 'payments')) {
            try {
                $payments = $order->relationLoaded('payments')
                    ? ($order->payments ?? collect())
                    : $order->payments()->get();

                if ($payments instanceof \Illuminate\Support\Collection && $payments->isNotEmpty()) {
                    return $payments->map(function ($p) {
                        $amount = (float) ($p->amount ?? 0);

                        return [
                            'method' => $p->method ?? $p->payment_method ?? null,
                            'amount' => $amount,
                            'currency_amount' => $p->currency_amount ?? AppLibrary::currencyAmountFormat($amount),
                            'change_amount' => (float) ($p->change_amount ?? 0),
                            'reference' => $p->reference ?? null,
                        ];
                    })->values()->all();
                }
            } catch (\Throwable $e) {
                // Single-tender synthetic fallback below.
            }
        }

        if ($order->pos_payment_method !== null && $order->pos_payment_method !== '') {
            $received = (float) ($order->pos_received_amount ?? 0);
            $total = (float) ($order->total ?? 0);
            $change = max(0.0, $received - $total);
            $amountForLine = $received > 0 ? $received : $total;

            return [[
                'method' => $order->pos_payment_method,
                'amount' => $amountForLine,
                'currency_amount' => AppLibrary::currencyAmountFormat($order->pos_received_amount ?? $amountForLine),
                'change_amount' => $change,
                'reference' => null,
            ]];
        }

        return [];
    }

    /**
     * [POS-9.1.13] Group order_items by (tax_name, tax_rate, tax_type),
     * summing tax_amount and computing the HT base per group.
     *
     * Assumes total_price is TTC at the line level (which matches how
     * OrderService::posOrderStore stores items; tax_amount is also
     * persisted line by line). Returns an array of associative arrays
     * suitable for receipt rendering AND fiscal exports.
     */
    private function buildTaxLines(): array
    {
        $items = $this->orderItems ?? collect();
        $groups = [];
        foreach ($items as $oi) {
            // DECIMAL columns may surface as "10.000000" on MySQL — normalise so
            // receipt JSON keys match SQLite / test expectations (e.g. "10").
            $rate = (string) (0 + (float) ($oi->tax_rate ?? 0));
            $name = (string) ($oi->tax_name ?? '');
            $type = (int) ($oi->tax_type ?? 0);
            $key = $type.'|'.$rate.'|'.$name;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'tax_name' => $name,
                    'tax_rate' => $rate,
                    'tax_type' => $type,
                    'tax_amount_raw' => 0.0,
                    'base_ht_raw' => 0.0,
                ];
            }
            $taxAmount = (float) ($oi->tax_amount ?? 0);
            $totalTtc = (float) ($oi->total_price ?? 0);
            $groups[$key]['tax_amount_raw'] += $taxAmount;
            $groups[$key]['base_ht_raw'] += max(0.0, $totalTtc - $taxAmount);
        }

        // [SUPERVISOR A2-P1 2026-07-31] Prorata de la remise sur la ventilation TVA — MIROIR EXACT de
        // OrderReceiptEscPosRenderer::taxLines (AUDIT P2-1) + ZReportService::taxBreakdownForOrders.
        // Sans ça, le reçu ÉCRAN (ReceiptComponent) affichait la TVA BRUTE non nettée → Σ(base+TVA) ≠
        // total payé pour TOUTE commande remisée (coupon web / remise manuelle POS), et divergeait du
        // ticket imprimé + du Z. On aligne les 3 surfaces. (CGI art. 242 nonies A : ventilation cohérente.)
        $discount = (float) ($this->discount ?? 0);
        if ($discount > 0 && ! empty($groups)) {
            $gross = 0.0;
            foreach ($groups as $g) {
                $gross += $g['base_ht_raw'] + $g['tax_amount_raw'];
            }
            if ($gross > 0) {
                $ratio = max(0.0, ($gross - $discount) / $gross);
                foreach ($groups as &$g) {
                    $g['base_ht_raw'] *= $ratio;
                    $g['tax_amount_raw'] *= $ratio;
                }
                unset($g);
            }
        }

        $out = [];
        foreach ($groups as $g) {
            $out[] = [
                'tax_name' => $g['tax_name'],
                'tax_rate' => $g['tax_rate'],
                'tax_type' => $g['tax_type'],
                'base_ht' => round($g['base_ht_raw'], 2),
                'base_ht_currency' => AppLibrary::currencyAmountFormat($g['base_ht_raw']),
                'tax' => round($g['tax_amount_raw'], 2),
                'tax_currency' => AppLibrary::currencyAmountFormat($g['tax_amount_raw']),
            ];
        }

        return $out;
    }
}
