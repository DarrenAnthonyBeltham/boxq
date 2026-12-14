<?php

namespace App\Http\Requests\Vendor;

use App\Models\Vendor;
use Illuminate\Foundation\Http\FormRequest;

class StoreVendorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Vendor::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'tax_id' => [
                'required',
                'string',
                'max:100',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $normalized = Vendor::normalizeTaxId(is_string($value) ? $value : null);

                    if ($normalized === null) {
                        return;
                    }

                    $exists = Vendor::query()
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
            'payment_terms' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', 'unique:vendors,email'],
            'address' => ['required', 'string', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
