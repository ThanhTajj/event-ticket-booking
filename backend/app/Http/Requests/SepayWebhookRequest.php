<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SepayWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
            'gateway' => ['required', 'string', 'max:100'],
            'transactionDate' => ['required', 'date_format:Y-m-d H:i:s'],
            'accountNumber' => ['required', 'string', 'max:100'],
            'subAccount' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:150'],
            'content' => ['required', 'string', 'max:1000'],
            'transferType' => ['required', 'string', 'in:in,out'],
            'description' => ['nullable', 'string', 'max:1000'],
            'transferAmount' => ['required', 'integer', 'min:0'],
            'accumulated' => ['nullable', 'integer', 'min:0'],
            'referenceCode' => ['nullable', 'string', 'max:150'],
        ];
    }
}
