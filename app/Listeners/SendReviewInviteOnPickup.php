<?php

namespace App\Listeners;

use App\Enums\OrderStatus;
use App\Events\OrderStatusChanged;
use App\Mail\ReviewInviteMail;
use App\Models\User;
use App\Services\Loyalty\ReviewRewardService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * [AVIS GOOGLE 2026-12-02 · propriétaire] À la remise de la commande (retrait confirmé, livraison faite) : une invitation
 * à donner son avis par e-mail — UNE fois à la 1re commande terminée, puis une de plus toutes les 5 commandes tant que
 * l'avis n'est pas fait. La règle et l'idempotence vivent dans `ReviewRewardService::reserveInvite`.
 *
 * Ne bloque JAMAIS le changement de statut : tout échec est journalisé, rien ne remonte.
 */
class SendReviewInviteOnPickup
{
    public function handle(OrderStatusChanged $event): void
    {
        try {
            if ((int) $event->newStatus !== OrderStatus::DELIVERED) {
                return;
            }
            $order = $event->order;
            $service = app(ReviewRewardService::class);
            if (! $service->enabled()) {
                return;
            }

            // Le client : le compte rattaché par code fidélité (borne/caisse) sinon le propriétaire de la commande.
            $user = null;
            if (! empty($order->loyalty_customer_code)) {
                $user = User::where('loyalty_code', $order->loyalty_customer_code)->first();
            }
            if (! $user && $order->user_id) {
                $user = User::find($order->user_id);
            }
            if (! $user) {
                return;
            }

            if (! $service->reserveInvite($user, (int) $order->id)) {
                return;
            }

            Mail::to($user->email)->send(new ReviewInviteMail(
                (string) ($user->name ?? ''),
                $service->points(),
                (string) config('loyalty.review_reward.site_url', 'https://www.lecayenne.fr'),
            ));
        } catch (\Throwable $e) {
            Log::warning('[Avis] invitation non envoyée : ' . $e->getMessage());
        }
    }
}
