<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'department' => $this->department,
            'monthly_limit' => (float) $this->monthly_limit,
            'currency' => 'USD',
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
