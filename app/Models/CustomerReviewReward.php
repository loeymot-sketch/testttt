<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Où en est UN client de la récompense « avis Google » (voir `ReviewRewardService`).
 *
 * Pas de `branch_id` à dessein : la ligne appartient à un compte client (non isolé par branche) et n'est jamais lue
 * hors de l'utilisateur authentifié.
 */
class CustomerReviewReward extends Model
{
    protected $table = 'customer_review_rewards';

    protected $guarded = [];

    protected $casts = [
        'opened_at'        => 'datetime',
        'credited_at'      => 'datetime',
        'last_invited_at'  => 'datetime',
    ];
}
