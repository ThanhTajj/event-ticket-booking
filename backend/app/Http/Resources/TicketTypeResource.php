<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TicketTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'name' => $this->name,
            'description' => $this->description,
            'price' => $this->price,
            'total_quantity' => $this->total_quantity,
            'reserved_quantity' => $this->reserved_quantity,
            'sold_quantity' => $this->sold_quantity,
            'available_quantity' => $this->total_quantity - $this->reserved_quantity - $this->sold_quantity,
            'sale_start_at' => $this->sale_start_at?->toISOString(),
            'sale_end_at' => $this->sale_end_at?->toISOString(),
            'status' => $this->status->value,
        ];
    }
}
