<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'name' => $this->name,
            'sku' => $this->sku,
            'description' => $this->description,
            'category' => $this->category,
            'price' => (float) $this->price,
            'is_active' => $this->is_active !== false,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
