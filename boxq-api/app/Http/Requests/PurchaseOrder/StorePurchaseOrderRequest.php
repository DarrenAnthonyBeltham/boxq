<?php

namespace App\Http\Requests\PurchaseOrder;

use App\Models\PurchaseOrder;
use Illuminate\Foundation\Http\FormRequest;

class StorePurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', PurchaseOrder::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'requisition_id' => ['required', 'string', 'exists:requisitions,_id'],
            'vendor_id' => ['required', 'string', 'exists:vendors,_id'],
        ];
    }
}
