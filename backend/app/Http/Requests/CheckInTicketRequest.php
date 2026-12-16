<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CheckInTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ticket_code' => ['required', 'string', 'max:100'],
            'user_id' => ['prohibited'],
            'event_id' => ['prohibited'],
            'ticket_id' => ['prohibited'],
            'checked_in_by' => ['prohibited'],
        ];
    }
}
