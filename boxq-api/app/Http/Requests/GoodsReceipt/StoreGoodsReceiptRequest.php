<?php

namespace App\Http\Requests\GoodsReceipt;

use App\Models\GoodsReceipt;
use Illuminate\Foundation\Http\FormRequest;

class StoreGoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', GoodsReceipt::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'requisition_id' => ['required', 'string', 'exists:requisitions,_id'],
            'delivery_notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
