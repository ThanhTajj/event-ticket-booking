<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompleteManualRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'refund_reference' => ['sometimes', 'nullable', 'string', 'max:150'],
            'refund_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
