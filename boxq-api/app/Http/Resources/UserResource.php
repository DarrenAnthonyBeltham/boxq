<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'department' => $this->department,
            'is_active' => $this->is_active !== false,
            'two_factor_enabled' => (bool) ($this->two_factor_enabled ?? false),
            'permissions' => is_array($this->permissions) ? array_values($this->permissions) : [],
            'avatar' => $this->avatar,
            'preferences' => $this->preferences ?? [
                'email_on_status' => true,
                'email_on_new' => true,
            ],
            'delegated_to_id' => $this->delegated_to_id,
            'delegation_start' => $this->delegation_start?->toDateString(),
            'delegation_end' => $this->delegation_end?->toDateString(),
            'last_login_at' => $this->last_login_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
