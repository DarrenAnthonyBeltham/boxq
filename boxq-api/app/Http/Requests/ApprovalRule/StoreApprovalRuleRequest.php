<?php

namespace App\Http\Requests\ApprovalRule;

use App\Models\ApprovalRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreApprovalRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', ApprovalRule::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'priority' => ['required', 'integer', 'min:1', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
            'auto_approve' => ['nullable', 'boolean'],
            'conditions' => ['required', 'array'],
            'conditions.departments' => ['nullable', 'array'],
            'conditions.departments.*' => ['string', 'max:100'],
            'conditions.categories' => ['nullable', 'array'],
            'conditions.categories.*' => ['string', 'max:100'],
            'conditions.currencies' => ['nullable', 'array'],
            'conditions.currencies.*' => ['string', 'max:10'],
            'conditions.min_amount_usd' => ['nullable', 'numeric', 'min:0'],
            'conditions.max_amount_usd' => ['nullable', 'numeric', 'min:0'],
            'conditions.over_budget_only' => ['nullable', 'boolean'],
            'stages' => ['nullable', 'array'],
            'stages.*.stage_key' => ['nullable', 'string', 'max:100'],
            'stages.*.name' => ['required_with:stages', 'string', 'max:120'],
            'stages.*.mode' => ['required_with:stages', 'string', 'in:serial,parallel'],
            'stages.*.quorum' => ['nullable', 'string', 'in:any,all,count'],
            'stages.*.quorum_count' => ['nullable', 'integer', 'min:1'],
            'stages.*.sla_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'stages.*.skip_if_requester' => ['nullable', 'boolean'],
            'stages.*.approvers' => ['required_with:stages', 'array', 'min:1'],
            'stages.*.approvers.*.type' => ['required', 'string', 'in:department_manager,role,permission,user'],
            'stages.*.approvers.*.value' => ['required', 'string', 'max:120'],
        ];
    }
}
