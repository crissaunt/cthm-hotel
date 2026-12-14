<?php

namespace App\Http\Resources;

use App\Models\RoleProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin RoleProfile
 */
class RoleProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'roles' => $this->roles->pluck('name')->sort()->values(),
        ];
    }
}
