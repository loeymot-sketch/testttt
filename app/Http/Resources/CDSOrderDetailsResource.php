<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CDSOrderDetailsResource extends JsonResource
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
            'id'           => $this->id,
            'order_serial_no' => $this->order_serial_no,
            'token'        => $this->token,
            'queue_number' => $this->queue_number,
            // [NUMÉRO CLIENT 2026-12-02] Le client en ligne ne connaît que son ticket : c'est lui que le mur appelle (pas une donnée personnelle).
            'ticket_code'  => \App\Services\Orders\CustomerTicketCode::forOrder($this->resource),
            'order_type'   => $this->order_type,
            'status'       => $this->status,
        ];
    }
}