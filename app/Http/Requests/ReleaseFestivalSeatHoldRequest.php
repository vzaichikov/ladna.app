<?php

namespace App\Http\Requests;

class ReleaseFestivalSeatHoldRequest extends UndoTicketAdmissionRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'reservation_token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }
}
