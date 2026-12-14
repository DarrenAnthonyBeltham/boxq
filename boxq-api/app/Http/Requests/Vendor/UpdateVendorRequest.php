<?php

namespace App\Http\Requests\Vendor;

use App\Models\Vendor;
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
            'tax_id' => [
                'sometimes',
                'string',
                'max:100',
                function (string $attribute, mixed $value, \Closure $fail) use ($vendor): void {
                    $normalized = Vendor::normalizeTaxId(is_string($value) ? $value : null);

                    if ($normalized === null) {
                        return;
                    }

                    $exists = Vendor::query()
                        ->where('_id', '!=', $vendor?->getKey())
                        ->where(function ($query) use ($normalized, $value) {
                            $query->where('tax_id_normalized', $normalized)
                                ->orWhere('tax_id', $value);
                        })
                        ->exists();

                    if ($exists) {
                        $fail('A vendor with this tax ID already exists.');
                    }
                },
            ],
            'payment_terms' => ['sometimes', 'string', 'max:100'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('vendors', 'email')->ignore($vendor?->getKey(), '_id')],
            'address' => ['sometimes', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
