<?php

namespace App\Services\Delivery;

use App\Enums\OrderStatus;
use App\Models\DeliveryStop;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Scopes\BranchScope;
use App\Services\OrderService;
use Illuminate\Http\Request;

/**
 * [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] Départ et remise d'un arrêt de livraison — UNE seule écriture, deux appelants :
 * l'écran du livreur (`DeliveryRunController`) et la caisse qui agit pour lui (`PosDeliveryController`).
 *
 * Pourquoi la caisse : « le livreur ne se connecte pas sur son interface ». Une livraison à encaisser à la porte est restée
 * environ dix heures « en cours » : la caisse refusait de la remettre (seul l'écran du livreur le pouvait) et personne
 * ne l'a ouvert. La remise passe TOUJOURS par `OrderService::deliveryBoyOrderChangeStatus` (séquence fiscale NF525,
 * escrow espèces, journal d'audit, notifications) : rien n'est réécrit ici, cette classe ne tient que le journal de
 * parcours (`delivery_stops`).
 *
 * Le corps de `deliver()` est celui de `DeliveryRunController::deliver` (2026-10-20 → 2026-11-06), déplacé sans changement.
 */
final class DeliveryStopActions
{
    public function __construct(private readonly OrderService $orders, private readonly DeliveryWaveService $waves)
    {
    }

    /** Commande annulée ou refusée (en caisse) : plus rien à remettre ni à encaisser. */
    public static function isCancelled(Order $order): bool
    {
        return in_array((int) $order->status, [OrderStatus::CANCELED, OrderStatus::REJECTED], true);
    }

    /** PRÉPARÉE → EN ROUTE par la voie officielle, et heure de départ de l'arrêt. L'appelant a vérifié que la commande est prête. */
    public function depart(DeliveryStop $stop, Order $order): void
    {
        $this->orders->deliveryBoyOrderChangeStatus($order, Request::create('', 'POST', ['status' => OrderStatus::OUT_FOR_DELIVERY]));
        $stop->forceFill(['left_at' => now()])->save();
    }

    /**
     * Remise au client : DELIVERED par la voie officielle (encaissement inclus), puis l'arrêt est fermé avec ce que le serveur a
     * RÉELLEMENT enregistré. `$payments` = règlement en plusieurs moyens (`[{mode, amount}]`) ; null = le mode choisi par le client.
     * L'appelant a vérifié : arrêt parti, non remis, et que l'utilisateur courant est le livreur de la commande.
     */
    public function deliver(DeliveryStop $stop, ?array $payments): DeliveryStop
    {
        $order = Order::query()->withoutGlobalScope(BranchScope::class)->findOrFail($stop->order_id);
        // [VG-2026-10-21 M4-102] Annulée en caisse pendant la tournée : ni remise ni encaissement (500 « transition invalide » avant).
        abort_if(self::isCancelled($order), 422, 'Commande annulée : ne la remettez pas, rapportez-la au restaurant.');
        $due = $this->waves->collectionFor($order); // ce qui restait RÉELLEMENT à encaisser avant la remise
        $tranches = null;
        $deja = null; // tranches DÉJÀ enregistrées à la porte (reprise après un échec survenu après le COMMIT)
        if ($payments !== null) {
            if ((int) $due['amount_due_cents'] <= 0) {
                // [RED-TEAM P2-2] Réglée et remise au serveur, mais l'arrêt n'a pas été fermé (échec après le COMMIT) :
                // un rejeu doit TERMINER l'arrêt avec ce qui a réellement été encaissé, pas rester coincé en 422.
                $deja = $this->tranchesDejaEnregistrees($order);
                abort_if($deja === null, 422, 'Cette commande est déjà payée : il n\'y a rien à encaisser.');
            } else {
                // Contrôle d'emblée (rien n'est écrit) ; OrderService le refait sous verrou avec le total relu en base.
                $tranches = DoorPaymentSplit::normalize($payments, (int) $due['amount_due_cents']);
            }
        }
        if ($deja === null) {
            $this->orders->deliveryBoyOrderChangeStatus($order, Request::create('', 'POST', ['status' => OrderStatus::DELIVERED]), null, $payments);
            // [RED-TEAM P2-1] Un jumeau (QR / ancien écran) a pu livrer la commande entre le contrôle et le verrou : le service
            // rend alors la main sans rien écrire. On n'écrit « réglé en plusieurs moyens » QUE si les lignes existent vraiment.
            if ($tranches !== null && $this->tranchesDejaEnregistrees($order) === null) {
                $tranches = null;
            }
        } else {
            $tranches = $deja;
        }
        $stop->forceFill(['collect_method' => $due['collect_method'], 'amount_due_cents' => $due['amount_due_cents']]);

        $stop->forceFill([
            'arrived_at'             => $stop->arrived_at ?? now(),
            'delivered_at'           => now(),
            // [AUDIT ABUSIF 2026-11-06 · W5-P1-1] Le montant encaissé est ce que le serveur a ENREGISTRÉ (le dû), jamais le chiffre
            // envoyé par le livreur : collected_cents=1 était accepté et faussait la planche de la caisse.
            'amount_collected_cents' => $stop->amount_due_cents > 0 ? $stop->amount_due_cents : 0,
        ]);
        if ($tranches !== null) { // le montant encaissé est la somme VÉRIFIÉE des tranches (jamais le champ client)
            $stop->forceFill([
                'collect_method'         => count($tranches) > 1 ? 'split' : $tranches[0]['mode'],
                'amount_collected_cents' => array_sum(array_column($tranches, 'cents')),
            ]);
        }
        $stop->save();

        return $stop;
    }

    /**
     * Tranches réellement écrites à la porte pour cette commande (lignes `order_payments` de référence « livraison »),
     * ou null s'il n'y en a aucune. Ne se fie jamais à ce que l'écran a envoyé.
     *
     * @return list<array{mode: string, cents: int}>|null
     */
    public function tranchesDejaEnregistrees(Order $order): ?array
    {
        $rows = OrderPayment::query()->withoutGlobalScope(BranchScope::class)
            ->where('order_id', $order->id)->where('reference', 'livraison')->orderBy('id')->get();
        // Statut relu EN BASE : l'objet reçu a été chargé avant l'appel au service et peut être périmé.
        $statut = (int) Order::query()->withoutGlobalScope(BranchScope::class)->whereKey($order->id)->value('status');
        if ($rows->isEmpty() || $statut !== OrderStatus::DELIVERED) {
            return null;
        }

        return $rows->map(fn ($p) => [
            'mode'  => DoorPaymentSplit::modeOfPosMethod((int) $p->mode) ?? 'other',
            'cents' => (int) round((float) $p->amount * 100),
        ])->values()->all();
    }
}
