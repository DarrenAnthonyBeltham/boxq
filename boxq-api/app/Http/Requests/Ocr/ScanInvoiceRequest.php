<?php

namespace App\Http\Requests\Ocr;

use Illuminate\Foundation\Http\FormRequest;

class ScanInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null
            && ! $this->user()->isVendor();
    }

    public function rules(): array
    {
        return [
            'invoice' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) config('boxq.attachments.max_kb')],
        ];
    }
}
