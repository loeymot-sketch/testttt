<?php

namespace App\Listeners;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Events\OrderStatusChanged;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Smartisan\Settings\Facades\Settings;

/**
 * Auto-award loyalty points when the restaurant VALIDATES an order (2026-11-06, owner decision):
 * first status among ACCEPT / PREPARING / PREPARED / OUT_FOR_DELIVERY / DELIVERED, for every
 * order type. Never on PENDING (order not yet received). POS counter sales are also credited at
 * payment (OrderService → award()). Cancellation/rejection/return claws the points back.
 *
 * Idempotent: uses an atomic sentinel (-1) on orders.loyalty_points_awarded
 * to guarantee exactly-once execution even under concurrent events.
 *
 * Writes an immutable record to loyalty_transactions for full audit trail
 * and multi-surface analytics (kiosk / pos / web / mobile).
 */
class AwardLoyaltyPointsOnDelivery
{
    public function handle(OrderStatusChanged $event): void
    {
        $order = $event->order;

        // [AUDIT-P50-BUG10 · P1 RED-CUMUL 2026-08-04] Never award points for a TERMINAL order.
        // Étendu CANCELED → [CANCELED, REJECTED, RETURNED] : un event DELIVERED différé (bump
        // cuisine dispatché après-commit) arrivant APRÈS un remboursement (RETURNED) ou un rejet
        // (REJECTED) créditait quand même 300 pts sur une commande remboursée, clawback déjà passé.
        $currentStatus = (int) ($order->status ?? $event->newStatus ?? -1);
        if (in_array($currentStatus, [OrderStatus::CANCELED, OrderStatus::REJECTED, OrderStatus::RETURNED], true)) {
            return;
        }

        // [POINTS À LA VALIDATION 2026-11-06 · décision propriétaire] « C'est validé lorsque la commande
        // est en cours » : les points sont crédités dès que le restaurant VALIDE la commande (premier
        // statut au-delà de « en attente »), et non plus seulement à la remise. Tant que la commande est
        // EN ATTENTE (pas encore reçue par le restaurant), rien n'est crédité. Le premier statut validé
        // l'emporte ; la sentinelle atomique `orders.loyalty_points_awarded` empêche tout double crédit
        // quand la commande avance ensuite (en préparation → prête → livrée).
        // Réversible : toute annulation/rejet/retour reprend les points gagnés (OrderService, chemin
        // d'annulation, quel que soit le paiement) ; la purge des impayés des jours précédents aussi.
        if (! in_array((int) $event->newStatus, self::STATUTS_VALIDES, true)) {
            return;
        }

        // [Relecture adverse P0-2 + audit abusif W3-P1-4 · 2026-11-06] Une commande PAS ENCORE PAYÉE (« payer sur
        // place » du site, borne Plan B passée en ACCEPT par le système) ne crédite RIEN sur un simple changement de
        // statut : sinon le client dépensait les points d'une commande qu'il n'a jamais réglée, puis l'annulait (la
        // reprise est plafonnée au solde → points gratuits). Ses points tombent à l'ENCAISSEMENT
        // (PaymentService::confirmCounterPayment → award) ou, au plus tard, à la REMISE (livrée, comme avant).
        // Une commande payée en ligne / en caisse crédite, elle, dès la validation.
        if ((int) ($order->payment_status ?? 0) !== \App\Enums\PaymentStatus::PAID
            && (int) $event->newStatus !== OrderStatus::DELIVERED) {
            return;
        }

        $this->award($order);
    }

    /**
     * Statuts où la commande est VALIDÉE par le restaurant : acceptée, en préparation, prête, partie
     * en livraison, remise. PENDING (en attente) n'y est jamais : une commande pas encore reçue ne
     * rapporte rien.
     */
    public const STATUTS_VALIDES = [
        OrderStatus::ACCEPT,
        OrderStatus::PREPARING,
        OrderStatus::PREPARED,
        OrderStatus::OUT_FOR_DELIVERY,
        OrderStatus::DELIVERED,
    ];

    /**
     * [FIDÉLITÉ 2026-08-19] LE CRÉDIT LUI-MÊME, APPELABLE SANS ÉVÉNEMENT.
     *
     * ── POURQUOI CETTE MÉTHODE A ÉTÉ DÉTACHÉE ────────────────────────────────────────────────
     * Le crédit ne se déclenchait que sur un CHANGEMENT DE STATUT. Or une vente de comptoir naît
     * déjà au statut « en préparation » : aucun changement n'a lieu, donc aucun crédit. Le client
     * paie, s'en va, et n'obtient ses points QUE si la cuisine bumpe sa commande — ce qui
     * n'arrive jamais pour une boisson ou un produit sans étape cuisine. Mesuré sur la base
     * réelle le 2026-08-19 : **307 ventes de caisse immobilisées à ce statut**, dont aucune n'a
     * pu créditer qui que ce soit.
     *
     * Attendre la cuisine pour récompenser un achat est un héritage du modèle « livraison ». Au
     * comptoir, le fait générateur est le PAIEMENT : l'argent est dans le tiroir, la vente est
     * scellée fiscalement. `OrderService` appelle donc cette méthode dès qu'une vente de caisse
     * est payée.
     *
     * C'est sûr parce que l'annulation reprend ce qui a été donné : `clawbackEarnedPoints`
     * (points gagnés) et `refundPoints` (points dépensés) sont tous deux câblés sur le chemin
     * d'annulation. Créditer tôt n'est donc pas créditer à l'aveugle.
     *
     * L'idempotence est portée par la sentinelle atomique `orders.loyalty_points_awarded` : un
     * bump cuisine ultérieur, ou un second appel, ne crédite pas une deuxième fois.
     *
     * @param \App\Models\Order|\App\Models\FrontendOrder $order
     */
    public function award($order): void
    {
        // Re-contrôle défensif : cette méthode est désormais appelable hors événement, elle ne
        // peut donc plus supposer que l'appelant a déjà écarté les états terminaux.
        $statutCourant = (int) ($order->status ?? -1);
        if (in_array($statutCourant, [OrderStatus::CANCELED, OrderStatus::REJECTED, OrderStatus::RETURNED], true)) {
            return;
        }

        $isKiosk = in_array((int) ($order->order_type ?? 0), [OrderType::KIOSK, OrderType::TAKEAWAY], true);

        // Atomic idempotency: only one concurrent process can claim the sentinel.
        // FrontendOrder::$table = "orders" — physical table is always "orders".
        // [AUDIT-P50-BUG10] Also verify order is not cancelled at the moment of awarding
        $updated = DB::table('orders')
            ->where('id', $order->id)
            ->whereNull('loyalty_points_awarded')
            ->whereNotIn('status', [OrderStatus::CANCELED, OrderStatus::REJECTED, OrderStatus::RETURNED])
            ->update(['loyalty_points_awarded' => -1]);

        if ($updated === 0) {
            return;
        }

        // Resolve the loyalty customer.
        // On kiosk orders user_id is the machine account; the real customer is in loyalty_customer_code.
        // On POS/web orders fall back to the order owner if they have a loyalty code.
        $user = null;
        if (!empty($order->loyalty_customer_code)) {
            $user = User::where('loyalty_code', $order->loyalty_customer_code)->first();
            // [Audit abusif tour 2 · P2 · 2026-11-06] Le code d'un compte de l'ÉQUIPE ou d'une BORNE (saisi à la borne
            // par son téléphone, rattaché en caisse) ne reçoit pas les points des ventes des autres.
            if ($user && self::estExcluDuCredit($user)) {
                $user = null;
            }
        }
        if (!$user && $order->user_id) {
            $candidate = User::find($order->user_id);
            // [Audit abusif W2-P1-4 · 2026-11-06] Une commande borne ANONYME porte le compte propriétaire de la borne
            // (l'administrateur) : ses points ne vont à PERSONNE. Seul un CLIENT est crédité par repli — jamais un
            // compte de borne ni un compte du personnel (rôle autre que Client).
            if ($candidate && $candidate->loyalty_code && self::estUnClient($candidate)) {
                $user = $candidate;
            }
        }
        if (!$user) {
            DB::table('orders')
                ->where('id', $order->id)
                ->where('loyalty_points_awarded', -1)
                ->update(['loyalty_points_awarded' => null]);
            return;
        }

        try {
            $rate = (int) Settings::group('loyalty_setup')->get('loyalty_points_per_euro', 10);
            if ($rate <= 0) {
                DB::table('orders')
                    ->where('id', $order->id)
                    ->where('loyalty_points_awarded', -1)
                    ->update(['loyalty_points_awarded' => null]);
                return;
            }

            // [AUDIT-P49-BUG2] FrontendOrder (kiosk) uses 'total', Order (POS) uses 'order_amount'.
            // If we read $order->order_amount and it has a DB default of 0.00, the ?? fallback never triggers.
            // Explicitly check order_type to determine which column to use.
            $isKioskOrder = in_array((int) ($order->order_type ?? 0), [OrderType::KIOSK, OrderType::TAKEAWAY], true);
            if ($isKioskOrder) {
                $orderTotal = (float) ($order->total ?? 0);
            } else {
                $orderTotal = (float) ($order->order_amount ?? $order->total ?? 0);
            }
            $pointsToAward = (int) floor($orderTotal * $rate);

            if ($pointsToAward <= 0) {
                DB::table('orders')
                    ->where('id', $order->id)
                    ->where('loyalty_points_awarded', -1)
                    ->update(['loyalty_points_awarded' => null]);
                return;
            }

            // Determine the surface that generated this order for analytics.
            $surface = $order->source_surface ?? ($isKiosk ? 'kiosk' : 'web');

            DB::transaction(function () use ($user, $pointsToAward, $order, $surface) {
                // Atomic balance increment
                User::where('id', $user->id)->increment('loyalty_points', $pointsToAward);

                // Snapshot balance after increment for the ledger
                $balanceAfter = (int) DB::table('users')
                    ->where('id', $user->id)
                    ->value('loyalty_points');

                // Immutable audit record
                DB::table('loyalty_transactions')->insert([
                    'user_id'        => $user->id,
                    'loyalty_code'   => $user->loyalty_code,
                    'order_id'       => $order->id,
                    'type'           => 'earn',
                    'points'         => $pointsToAward,
                    'balance_after'  => $balanceAfter,
                    'source_surface' => $surface,
                    // [NUMÉRO CLIENT 2026-12-02] Historique de points lu par le client : son numéro de ticket pour une commande en ligne.
                    'description'    => 'Commande #' . (\App\Services\Orders\CustomerTicketCode::forOrder($order) ?? $order->order_serial_no ?? $order->id),
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]);

                // Finalize sentinel with actual points awarded
                DB::table('orders')
                    ->where('id', $order->id)
                    ->update(['loyalty_points_awarded' => $pointsToAward]);
            });

            Log::info(sprintf(
                '[Loyalty] +%d points pour %s via %s (commande #%s, total %.2f€)',
                $pointsToAward,
                $user->name,
                $surface,
                $order->order_serial_no ?? $order->id,
                $orderTotal
            ));
        } catch (\Throwable $e) {
            // Never block order status change for loyalty failure.
            try {
                DB::table('orders')
                    ->where('id', $order->id)
                    ->where('loyalty_points_awarded', -1)
                    ->update(['loyalty_points_awarded' => null]);
            } catch (\Throwable $inner) {
                Log::error('[Loyalty] Failed to revert sentinel: ' . $inner->getMessage());
            }
            Log::error('[Loyalty] AwardLoyaltyPointsOnDelivery: ' . $e->getMessage());
        }
    }

    /**
     * Vrai pour un compte CLIENT au sens du projet (`CustomerAccount::isCustomer` : rôle « Customer » par NOM, ou
     * invité fidélité), qui n'est pas propriétaire d'une borne. Critère POSITIF : un compte technique
     * sans rôle (« uber-eats-system ») n'est pas un client [relecture adverse tour 2 · P2].
     */
    public static function estUnClient(User $u): bool
    {
        // `isCustomer` seul : un compte de l'équipe ou technique ne porte pas le rôle client. On n'ajoute PAS « et pas
        // de l'équipe » : l'inscription attribue le rôle par IDENTIFIANT (2 = « Customer » en production, « Chef » dans
        // le harnais) — la double condition écartait un vrai client inscrit.
        if (! app(\App\Services\Identity\CustomerAccount::class)->isCustomer($u)) {
            return false;
        }

        return ! \App\Models\KioskMachine::withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->where('user_id', $u->id)->exists();
    }

    /**
     * Compte qui ne reçoit JAMAIS de points par le code fidélité : propriétaire d'une borne, ou membre de l'équipe qui
     * n'est pas AUSSI client. Règle d'EXCLUSION (et non critère positif) : un ancien client sans rôle ni statut
     * invité reste crédité. « Équipe mais aussi client » reste crédité : l'inscription donne le rôle client par
     * identifiant (2), qui se nomme « Chef » dans le harnais de test.
     */
    public static function estExcluDuCredit(User $u): bool
    {
        if (\App\Models\KioskMachine::withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->where('user_id', $u->id)->exists()) {
            return true;
        }
        $comptes = app(\App\Services\Identity\CustomerAccount::class);

        return $comptes->isStaff($u) && ! $comptes->isCustomer($u);
    }
}
