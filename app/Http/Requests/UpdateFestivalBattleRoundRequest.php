<?php

namespace App\Http\Requests;

use App\Models\Account;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateFestivalBattleRoundRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $account = $this->route('account');

        return $account instanceof Account && (bool) $this->user()?->can('manageFestivals', $account);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'pairs' => ['required', 'array', 'list', 'min:1'],
            'pairs.*' => ['required', 'array:match_id,entry_a_id,entry_b_id'],
            'pairs.*.match_id' => ['required', 'integer', 'min:1', 'distinct'],
            'pairs.*.entry_a_id' => ['required', 'integer', 'min:1'],
            'pairs.*.entry_b_id' => ['present', 'nullable', 'integer', 'min:1'],
        ];
    }
}
