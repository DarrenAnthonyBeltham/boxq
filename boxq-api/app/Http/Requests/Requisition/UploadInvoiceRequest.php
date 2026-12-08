<?php

namespace App\Http\Requests\Requisition;

use Illuminate\Foundation\Http\FormRequest;

class UploadInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $requisition = $this->route('requisition');

        return $requisition && ($this->user()?->can('uploadInvoice', $requisition) ?? false);
    }

    public function rules(): array
    {
        return [
            'invoice' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) config('boxq.attachments.max_kb')],
            'invoice_amount' => ['required', 'numeric', 'gt:0'],
            'vendor_bank_code' => ['required', 'string', 'max:50'],
            'vendor_account_number' => ['required', 'string', 'max:50'],
            'vendor_account_name' => ['required', 'string', 'max:255'],
        ];
    }
}
