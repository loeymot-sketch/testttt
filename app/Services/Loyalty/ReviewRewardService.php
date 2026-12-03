<?php

namespace App\Services\Loyalty;

use App\Enums\OrderStatus;
use App\Listeners\AwardLoyaltyPointsOnDelivery;
use App\Models\CustomerReviewReward;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * RÉCOMPENSE « AVIS GOOGLE » — 50 points, une seule fois par client (décision du propriétaire, 2026-12-02).
 *
 * « Il met son avis, ça prend cinq secondes, et il gagne 50 points. Sécurité : attendre 10 secondes — s'il revient
 *   avant, ce n'est pas pris en compte. Faisable une seule fois. »
 *
 * ── CE QU'ON VÉRIFIE, ET CE QU'ON NE PEUT PAS ───────────────────────────────────────────────────────────────────
 * Aucune API publique ne dit qu'une personne précise a publié un avis Google. On vérifie donc deux choses, comme le
 * parcours de la roue (`WheelStepService`) : le lien a été OUVERT, et le client y est resté AU MOINS `dwell_seconds`.
 * Ne pas laisser croire autre chose au propriétaire : le contenu de l'avis n'est pas contrôlé.
 *
 * ── POURQUOI LE CHRONOMÈTRE EST CÔTÉ SERVEUR ───────────────────────────────────────────────────────────────────
 * Un compteur dans le navigateur se contourne. Le serveur pose l'heure à l'ouverture (`open`) et la relit au retour
 * (`claim`) : le client ne peut pas mentir sur l'horloge du serveur. Un retour trop tôt remet le chronomètre à zéro
 * (« pas pris en compte ») : il faudra rouvrir la page d'avis.
 *
 * ── UNE SEULE FOIS ────────────────────────────────────────────────────────────────────────────────────────────
 * `customer_review_rewards.user_id` est UNIQUE ; le crédit se fait sous verrou de ligne, le grand-livre
 * (`loyalty_transactions`) reçoit une ligne `manual_add` décrite « Avis Google ». Deux appels simultanés ne créditent
 * qu'une fois.
 *
 * ── QUI PEUT LA GAGNER ─────────────────────────────────────────────────────────────────────────────────────────
 * Un CLIENT (jamais le personnel ni une borne) avec un code fidélité ET au moins une commande validée par le
 * restaurant : sans cette condition, créer des comptes à la chaîne suffirait à ramasser des points.
 */
final class ReviewRewardService
{
    public const OK = 'credited';
    public const ALREADY = 'already';
    public const NOT_STARTED = 'not_started';
    public const TOO_EARLY = 'too_early';
    public const EXPIRED = 'expired';
    public const NOT_ELIGIBLE = 'not_eligible';
    public const DISABLED = 'disabled';

    public function enabled(): bool
    {
        return (bool) config('loyalty.review_reward.enabled', true) && $this->url() !== '';
    }

    public function url(): string
    {
        $u = trim((string) config('loyalty.review_reward.url', ''));

        return preg_match('#^https://#i', $u) === 1 ? $u : '';
    }

    public function points(): int
    {
        return max(0, (int) config('loyalty.review_reward.points', 50));
    }

    public function dwell(): int
    {
        return max(1, (int) config('loyalty.review_reward.dwell_seconds', 10));
    }

    /** Ce client peut-il gagner la récompense ? (rôle client, code fidélité, au moins une commande validée) */
    public function eligible(User $user): bool
    {
        if (! $user->loyalty_code || ! AwardLoyaltyPointsOnDelivery::estUnClient($user)) {
            return false;
        }

        return DB::table('orders')
            ->where('user_id', $user->id)
            ->whereIn('status', AwardLoyaltyPointsOnDelivery::STATUTS_VALIDES)
            ->exists();
    }

    /**
     * Ce que l'écran du client doit savoir. Ne renvoie le lien que lorsque la récompense est encore à gagner :
     * une fois créditée, plus rien à proposer.
     *
     * @return array{available:bool,claimed:bool,points:int,dwell_seconds:int,url:?string}
     */
    public function status(User $user): array
    {
        $base = ['available' => false, 'claimed' => false, 'points' => $this->points(), 'dwell_seconds' => $this->dwell(), 'url' => null];
        if (! $this->enabled()) {
            return $base;
        }

        $row = CustomerReviewReward::where('user_id', $user->id)->first();
        if ($row && $row->credited_at !== null) {
            return ['claimed' => true] + $base;
        }
        if (! $this->eligible($user)) {
            return $base;
        }

        return ['available' => true, 'url' => $this->url()] + $base;
    }

    /**
     * Le client ouvre la page d'avis : le SERVEUR pose l'heure (à chaque ouverture, tant que rien n'est crédité).
     *
     * @return array{result:string,url:?string,wait_seconds:int}
     */
    public function open(User $user): array
    {
        if (! $this->enabled()) {
            return ['result' => self::DISABLED, 'url' => null, 'wait_seconds' => 0];
        }
        $row = CustomerReviewReward::where('user_id', $user->id)->first();
        if ($row && $row->credited_at !== null) {
            return ['result' => self::ALREADY, 'url' => null, 'wait_seconds' => 0];
        }
        if (! $this->eligible($user)) {
            return ['result' => self::NOT_ELIGIBLE, 'url' => null, 'wait_seconds' => 0];
        }

        $row = CustomerReviewReward::firstOrCreate(['user_id' => $user->id]);
        $row->forceFill(['opened_at' => now(), 'open_count' => (int) $row->open_count + 1])->save();

        return ['result' => 'opened', 'url' => $this->url(), 'wait_seconds' => $this->dwell()];
    }

    /**
     * Le client revient : si au moins `dwell_seconds` se sont écoulées depuis l'ouverture, on crédite — une seule fois.
     *
     * @return array{result:string,points:int,balance:?int,wait_seconds:int}
     */
    public function claim(User $user): array
    {
        $vide = ['points' => 0, 'balance' => null, 'wait_seconds' => 0];
        if (! $this->enabled()) {
            return ['result' => self::DISABLED] + $vide;
        }

        try {
            return DB::transaction(function () use ($user, $vide) {
                $row = CustomerReviewReward::where('user_id', $user->id)->lockForUpdate()->first();
                if (! $row) {
                    return ['result' => self::NOT_STARTED] + $vide;
                }
                if ($row->credited_at !== null) {
                    return ['result' => self::ALREADY] + $vide;
                }
                if (! $this->eligible($user)) {
                    return ['result' => self::NOT_ELIGIBLE] + $vide;
                }
                if ($row->opened_at === null) {
                    return ['result' => self::NOT_STARTED] + $vide;
                }

                $ecoule = (int) $row->opened_at->diffInSeconds(now(), false);
                $max = max(1, (int) config('loyalty.review_reward.max_age_minutes', 30)) * 60;

                if ($ecoule < $this->dwell()) {
                    // Retour trop rapide : pas pris en compte, le chronomètre repart de zéro (il faudra rouvrir la page d'avis).
                    $row->forceFill(['opened_at' => null])->save();

                    return ['result' => self::TOO_EARLY, 'points' => 0, 'balance' => null, 'wait_seconds' => max(0, $this->dwell() - max(0, $ecoule))];
                }
                if ($ecoule > $max) {
                    $row->forceFill(['opened_at' => null])->save();

                    return ['result' => self::EXPIRED] + $vide;
                }

                $points = $this->points();
                if ($points <= 0) {
                    return ['result' => self::DISABLED] + $vide;
                }

                User::where('id', $user->id)->increment('loyalty_points', $points);
                $solde = (int) DB::table('users')->where('id', $user->id)->value('loyalty_points');
                DB::table('loyalty_transactions')->insert([
                    'user_id'        => $user->id,
                    'loyalty_code'   => $user->loyalty_code,
                    'order_id'       => null,
                    'type'           => 'manual_add',
                    'points'         => $points,
                    'balance_after'  => $solde,
                    'source_surface' => 'web',
                    'description'    => 'Avis Google',
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]);
                $row->forceFill(['credited_at' => now(), 'points' => $points])->save();

                Log::info("[Avis] +{$points} points pour l'utilisateur #{$user->id} (avis ouvert depuis {$ecoule} s)");

                return ['result' => self::OK, 'points' => $points, 'balance' => $solde, 'wait_seconds' => 0];
            });
        } catch (\Throwable $e) {
            // La contrainte UNIQUE ou un verrou perdu ne doivent jamais se transformer en double crédit ni en erreur visible.
            Log::warning('[Avis] crédit impossible : ' . $e->getMessage());

            return ['result' => self::NOT_STARTED] + $vide;
        }
    }

    // ── E-mail d'invitation ───────────────────────────────────────────────────────────────────────────────────────

    /**
     * Doit-on inviter ce client à donner son avis, à la fin de la commande `$orderId` ? Si oui, réserve l'envoi
     * (idempotent : une même commande n'invite jamais deux fois) et renvoie true.
     *
     * Règle : UN e-mail à la fin de la 1re commande ; ensuite un de plus seulement toutes les `invite_every_orders`
     * commandes terminées, tant que l'avis n'est pas fait — jamais de spam.
     */
    public function reserveInvite(User $user, int $orderId): bool
    {
        if (! $this->enabled() || ! filter_var((string) $user->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if (! $user->loyalty_code || ! AwardLoyaltyPointsOnDelivery::estUnClient($user)) {
            return false;
        }

        $every = max(1, (int) config('loyalty.review_reward.invite_every_orders', 5));

        return (bool) DB::transaction(function () use ($user, $orderId, $every) {
            CustomerReviewReward::firstOrCreate(['user_id' => $user->id]);
            $row = CustomerReviewReward::where('user_id', $user->id)->lockForUpdate()->first();
            if (! $row || $row->credited_at !== null || (int) $row->last_invited_order_id === $orderId) {
                return false;
            }

            $termines = (int) DB::table('orders')
                ->where('user_id', $user->id)
                ->where(function ($q) use ($orderId) {
                    $q->where('status', OrderStatus::DELIVERED)->orWhere('id', $orderId);
                })
                ->count();

            $due = (int) $row->invites_sent === 0 || ($termines - (int) $row->last_invited_orders) >= $every;
            if (! $due) {
                return false;
            }

            $row->forceFill([
                'invites_sent'          => (int) $row->invites_sent + 1,
                'last_invited_at'       => now(),
                'last_invited_orders'   => $termines,
                'last_invited_order_id' => $orderId,
            ])->save();

            return true;
        });
    }
}
