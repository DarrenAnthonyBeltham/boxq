<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApprovalRuleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'name' => $this->name,
            'description' => $this->description,
            'priority' => (int) $this->priority,
            'is_active' => (bool) $this->is_active,
            'version' => (int) ($this->version ?? 1),
            'auto_approve' => (bool) $this->auto_approve,
            'conditions' => $this->conditions ?? [],
            'stages' => $this->stages ?? [],
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
