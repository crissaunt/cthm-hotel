<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Property extends Model
{
    protected $fillable = [
        'property_name', 'short_code', 'legal_name', 'property_kind', 'phone', 'email',
        'address_line', 'city', 'state', 'country', 'pincode', 'timezone', 'currency',
        'checkin_time', 'checkout_time', 'locale', 'business_date',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['business_date' => 'date'];
    }

    /**
     * The hotels the user can see, by name: all with properties.access_all, otherwise the assigned ones.
     *
     * @return Builder<Property>
     */
    public static function visibleTo(User $user): Builder
    {
        $query = self::query()->orderBy('property_name');

        if (! $user->hasPermission('properties.access_all')) {
            $query->whereIn('id', $user->properties()->select('properties.id'));
        }

        return $query;
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'property_user');
    }
}
