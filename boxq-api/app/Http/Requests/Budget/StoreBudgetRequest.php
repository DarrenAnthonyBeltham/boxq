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
            'monthly_limit' => ['required', 'numeric', 'min:0'],
        ];
    }
}
