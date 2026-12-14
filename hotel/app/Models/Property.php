<?php

namespace App\Models;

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
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'property_user');
    }
}
