<?php

namespace App\Http\Resources;


use App\Libraries\AppLibrary;
use Illuminate\Http\Resources\Json\JsonResource;

class UserOrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id'                             => $this->id,
            'order_serial_no'                => $this->order_serial_no,
            // [E2E stores · vague B · O-B6 · 2026-10-01] Numéro APPELÉ au comptoir et sur l'écran
            // client (« N°A0051 ») : l'application l'affiche au suivi ouvert depuis « Mes commandes ».
            'queue_number'                   => $this->queue_number,
            // [NUMÉRO CLIENT 2026-12-02] Numéro de ticket tiré au hasard que voit le client en ligne (null pour borne / comptoir).
            'ticket_code'                   => \App\Services\Orders\CustomerTicketCode::forOrder($this->resource),
            'user_id'                        => $this->user_id,
            'branch_id'                      => $this->branch_id,
            'branch_name'                    => optional($this->branch)->name,
            'order_items'                    => optional($this->orderItems)->count(),
            // [test-e2e stores F-002] Nombre d'ARTICLES (quantités), comme le panier : « 3 articles », pas « 2 lignes ».
            'order_items_quantity'           => (int) optional($this->orderItems)->sum('quantity'),
            "total_currency_price"           => AppLibrary::currencyAmountFormat($this->total),
            "total_tax_currency_price"       => AppLibrary::currencyAmountFormat($this->total_tax),
            "total_amount_price"             => AppLibrary::flatAmountFormat($this->total),
            "discount_currency_price"        => AppLibrary::currencyAmountFormat($this->discount),
            "delivery_charge_currency_price" => AppLibrary::currencyAmountFormat($this->delivery_charge),
            'payment_method'                 => $this->payment_method,
            'payment_status'                 => $this->payment_status,
            'preparation_time'               => $this->preparation_time,
            'order_type'                     => $this->order_type,
            'order_datetime'                 => AppLibrary::datetime($this->order_datetime),
            'status'                         => $this->status,
            'is_advance_order'               => $this->is_advance_order,
            // [E4 SCHEDULED-INTAKE 2026-07-20] Heure cible programmée (NULL = ASAP)
            // — liste « mes commandes » côté client. Projection pure.
            'scheduled_at'                   => optional($this->scheduled_at)->toIso8601String(),
            // [POINTS À LA VALIDATION 2026-11-06] Points RÉELLEMENT crédités pour cette commande (0 tant que rien
            // ne l'est : en attente, annulée, crédit en cours). Le client voit ce que ses commandes lui ont
            // rapporté — jamais un total de ce qu'il a dépensé.
            'loyalty_points_awarded'         => \App\Services\LoyaltyService::pointsNetsCommande($this->resource), // net : crédit − reprises (relecture adverse tour 2 · P3)
            'status_name'                    => trans('orderStatus.' . $this->status)
        ];
    }
}
