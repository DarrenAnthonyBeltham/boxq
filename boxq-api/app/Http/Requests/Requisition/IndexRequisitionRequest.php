<?php

namespace App\Http\Requests\Requisition;

use App\Models\Requisition;
use Illuminate\Foundation\Http\FormRequest;

class IndexRequisitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('boxq.pagination.max_per_page')],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'in:'.implode(',', Requisition::STATUSES)],
            'department' => ['nullable', 'string', 'max:255'],
        ];
    }
}
