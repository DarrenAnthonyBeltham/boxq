<?php

namespace App\Http\Requests\Budget;

use App\Models\Budget;
use Illuminate\Foundation\Http\FormRequest;

class StoreBudgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Budget::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'department' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'period_type' => ['nullable', 'string', 'in:'.implode(',', Budget::PERIOD_TYPES)],
            'period_key' => ['nullable', 'string', 'max:20'],
            'currency' => ['nullable', 'string', 'in:USD,IDR'],
            'monthly_limit' => ['required_without:allocated_amount', 'nullable', 'numeric', 'min:0'],
            'allocated_amount' => ['required_without:monthly_limit', 'nullable', 'numeric', 'min:0'],
            'rollover_amount' => ['nullable', 'numeric', 'min:0'],
            'soft_threshold_pct' => ['nullable', 'numeric', 'min:1', 'max:100'],
            'hard_threshold_pct' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'enforcement_mode' => ['nullable', 'string', 'in:hard_block,warn_only'],
        ];
    }
}
