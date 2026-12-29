<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Defaults for new in-memory instances, matching the database defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /**
     * @return BelongsToMany<Property, $this>
     */
    public function properties(): BelongsToMany
    {
        return $this->belongsToMany(Property::class, 'property_user');
    }

    /**
     * Whether an active user holds the permission through any of their roles.
     * Each request reads the user's permissions once, so a change to roles takes effect on the next request.
     */
    public function hasPermission(string $key): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return in_array($key, $this->permissionKeys(), true);
    }

    /**
     * Every permission of the user's roles. One request checks several, so the list is kept on the request:
     * one trip to the database instead of one per check. Outside a request nothing is kept.
     *
     * @return list<string>
     */
    private function permissionKeys(): array
    {
        $request = request();
        $attribute = "permission_keys.{$this->getKey()}";

        if ($request->attributes->has($attribute)) {
            return $request->attributes->get($attribute);
        }

        $keys = Permission::query()
            ->whereHas('roles', fn ($query) => $query->whereIn('roles.id', $this->roles()->select('roles.id')))
            ->pluck('key')
            ->all();

        if ($request->route() !== null) {
            $request->attributes->set($attribute, $keys);
        }

        return $keys;
    }

    /**
     * Keeps what the sign-in check already read about this user, for the rest of the request.
     *
     * @param  list<string>  $permissionKeys
     * @param  list<int>  $propertyIds
     */
    public function rememberAccess(array $permissionKeys, array $propertyIds): void
    {
        $request = request();

        if ($request->route() !== null) {
            $request->attributes->set("permission_keys.{$this->getKey()}", $permissionKeys);
            $request->attributes->set("property_ids.{$this->getKey()}", $propertyIds);
        }
    }

    /**
     * Whether the user may work in a property: all properties with
     * properties.access_all, otherwise only assigned ones.
     */
    public function canAccessProperty(Property $property): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->hasPermission('properties.access_all')) {
            return true;
        }

        $assigned = request()->attributes->get("property_ids.{$this->getKey()}");

        if (is_array($assigned)) {
            return in_array((int) $property->getKey(), $assigned, true);
        }

        return $this->properties()->whereKey($property->getKey())->exists();
    }
}
