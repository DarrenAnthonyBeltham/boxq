<?php

namespace App\Http\Requests\Requisition;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateRequisitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $requisition = $this->route('requisition');

        return $requisition && ($this->user()?->can('update', $requisition) ?? false);
    }

    public function rules(): array
    {
        $isDraft = $this->input('status') === 'Draft';

        return [
            'category' => ['nullable', 'string', 'max:100'],
            'justification' => [$isDraft ? 'nullable' : 'required', 'string', $isDraft ? 'max:2000' : 'min:10', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => [$isDraft ? 'nullable' : 'required', 'string', 'max:255'],
            'items.*.price' => [$isDraft ? 'nullable' : 'required', 'numeric', 'min:0'],
            'items.*.qty' => [$isDraft ? 'nullable' : 'required', 'integer', 'min:1'],
            'currency' => ['required', 'string', 'in:'.implode(',', (array) config('boxq.currency.allowed'))],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'cost_centers' => [$isDraft ? 'nullable' : 'required', 'array', 'min:1'],
            'cost_centers.*.department' => ['required_with:cost_centers', 'string', 'max:255'],
            'cost_centers.*.percentage' => ['required_with:cost_centers', 'numeric', 'min:0', 'max:100'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) config('boxq.attachments.max_kb')],
            'status' => ['required', 'string', 'in:Draft,Pending'],
            'has_tax' => ['nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($this->input('status') !== 'Pending') {
                    return;
                }

                $centers = $this->input('cost_centers');

                if (! is_array($centers) || $centers === []) {
                    return;
                }

                $total = collect($centers)->sum(fn ($center) => (float) ($center['percentage'] ?? 0));

                if (abs($total - 100) > 0.01) {
                    $validator->errors()->add('cost_centers', 'Cost center allocations must total 100%.');
                }
            },
        ];
    }
}
