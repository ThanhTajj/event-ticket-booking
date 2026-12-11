<?php

namespace App\Http\Requests;

use App\Enums\TicketTypeStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTicketTypeRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'id' => ['prohibited'],
            'event_id' => ['prohibited'],
            'created_at' => ['prohibited'],
            'updated_at' => ['prohibited'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999999999999.99', 'decimal:0,2'],
            'total_quantity' => ['sometimes', 'required', 'integer', 'min:1', 'max:4294967295'],
            'reserved_quantity' => ['prohibited'],
            'sold_quantity' => ['prohibited'],
            'available_quantity' => ['prohibited'],
            'status' => ['sometimes', Rule::enum(TicketTypeStatus::class)],
            'sale_start_at' => ['sometimes', 'nullable', 'date'],
            'sale_end_at' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
