<?php

namespace App\Http\Requests\Requisition;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRequisitionStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user();
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'in:Approved,Rejected,Processing Payment,Reconciled,Cancelled'],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:status,Rejected'],
            'payment_amount' => ['nullable', 'numeric', 'min:1', 'required_if:status,Processing Payment'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
