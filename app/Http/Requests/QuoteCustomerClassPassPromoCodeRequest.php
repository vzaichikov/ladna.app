<?php

namespace App\Http\Requests;

use App\Models\Account;
use App\Models\ClassPassPlan;
use App\Support\ScheduleKindRegistry;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class QuoteCustomerClassPassPromoCodeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $account = $this->route('account');

        return $account instanceof Account && ($this->user()?->can('issueCustomerClassPasses', $account) ?? false);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'class_pass_plan_id' => [
                'required',
                'integer',
                Rule::exists((new ClassPassPlan)->getTable(), 'id')
                    ->where('account_id', $this->route('account')?->id)
                    ->where('is_active', true)
                    ->whereIn('schedule_kind', ScheduleKindRegistry::classPassEligibleValues()),
            ],
            'promo_code' => ['required', 'string', 'min:3', 'max:64'],
        ];
    }
}
