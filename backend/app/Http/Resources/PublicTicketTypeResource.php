<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicTicketTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'price' => $this->price,
            'sale_start_at' => $this->sale_start_at?->toISOString(),
            'sale_end_at' => $this->sale_end_at?->toISOString(),
            'available_quantity' => $this->total_quantity - $this->reserved_quantity - $this->sold_quantity,
        ];
    }
}
