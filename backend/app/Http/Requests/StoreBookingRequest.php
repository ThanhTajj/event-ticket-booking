<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreBookingRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'event_id' => ['required', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.ticket_type_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['prohibited'],
            'items.*.subtotal' => ['prohibited'],
            'items.*.total_amount' => ['prohibited'],
            'items.*.reserved_quantity' => ['prohibited'],
            'items.*.sold_quantity' => ['prohibited'],
            'items.*.available_quantity' => ['prohibited'],
            'unit_price' => ['prohibited'],
            'subtotal' => ['prohibited'],
            'total_amount' => ['prohibited'],
            'reserved_quantity' => ['prohibited'],
            'sold_quantity' => ['prohibited'],
            'available_quantity' => ['prohibited'],
        ];
    }
}
