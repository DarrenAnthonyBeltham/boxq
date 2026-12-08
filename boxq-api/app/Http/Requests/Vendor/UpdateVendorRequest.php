<?php

namespace App\Http\Requests\Vendor;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateVendorRequest extends FormRequest
{
    public function authorize(): bool
    {
        $vendor = $this->route('vendor');

        return $vendor && ($this->user()?->can('update', $vendor) ?? false);
    }

    public function rules(): array
    {
        $vendor = $this->route('vendor');

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'tax_id' => ['sometimes', 'string', 'max:100'],
            'payment_terms' => ['sometimes', 'string', 'max:100'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('vendors', 'email')->ignore($vendor?->getKey(), '_id')],
            'address' => ['sometimes', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
