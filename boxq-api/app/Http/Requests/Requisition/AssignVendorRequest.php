<?php

namespace App\Http\Requests\Requisition;

use Illuminate\Foundation\Http\FormRequest;

class AssignVendorRequest extends FormRequest
{
    public function authorize(): bool
    {
        $requisition = $this->route('requisition');

        return $requisition && ($this->user()?->can('assignVendor', $requisition) ?? false);
    }

    public function rules(): array
    {
        return [
            'vendor_id' => ['nullable', 'string', 'required_without:vendor_account_name', 'exists:vendors,_id'],
            'vendor_account_name' => ['nullable', 'string', 'max:255', 'required_without:vendor_id'],
            'vendor_email' => ['nullable', 'email', 'max:255', 'required_without:vendor_id'],
            'vendor_address' => ['nullable', 'string', 'max:1000'],
            'vendor_tax_id' => ['nullable', 'string', 'max:100'],
            'vendor_payment_terms' => ['nullable', 'string', 'max:100'],
        ];
    }
}
