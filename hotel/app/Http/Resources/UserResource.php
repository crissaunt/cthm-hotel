<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Without this, the permissions of each role would be read on their own.
        $this->resource->loadMissing('roles.permissions', 'properties');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at,
            'is_active' => $this->is_active,
            'roles' => $this->roles->pluck('name')->values(),
            'role_ids' => $this->roles->pluck('id')->values(),
            'property_ids' => $this->properties->pluck('id')->values(),
            'permissions' => $this->roles
                ->flatMap(fn ($role) => $role->permissions->pluck('key'))
                ->unique()
                ->sort()
                ->values(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
