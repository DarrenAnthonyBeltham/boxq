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
            'warehouse_location' => ['nullable', 'string', 'max:150'],
            'delivery_note_number' => ['nullable', 'string', 'max:100'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.line_id' => ['nullable', 'string', 'max:100'],
            'items.*.name' => ['nullable', 'string', 'max:255'],
            'items.*.received_qty' => ['required_with:items', 'numeric', 'min:0'],
            'items.*.rejected_qty' => ['nullable', 'numeric', 'min:0'],
            'items.*.damaged_qty' => ['nullable', 'numeric', 'min:0'],
            'items.*.rejection_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
