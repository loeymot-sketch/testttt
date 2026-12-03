<?php

namespace App\Models;

use App\Models\Scopes\BranchScope;
use Illuminate\Database\Eloquent\Model;

/**
 * [REMARQUES CLIENTS 2026-11-22] Remarque générale d'un client du site (connecté ou non) — lue par le responsable.
 * Par branche : une remarque appartient au restaurant du site qui l'a reçue. L'écriture publique fixe la branche
 * EXPLICITEMENT (aucune session staff) ; la lecture admin passe par le scope.
 */
class CustomerFeedback extends Model
{
    protected $table = 'customer_feedbacks';

    protected $fillable = ['branch_id', 'order_id', 'user_id', 'message', 'contact', 'page', 'ip_hash'];

    protected $casts = [
        'id' => 'integer',
        'branch_id' => 'integer',
        'order_id' => 'integer',
        'user_id' => 'integer',
    ];

    protected $hidden = ['ip_hash'];

    protected static function booted(): void
    {
        static::addGlobalScope(new BranchScope);
    }
}
