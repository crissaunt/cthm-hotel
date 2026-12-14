<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Hotel configuration (room_types). Written only through ConfigController.
 */
class RoomType extends Model
{
    protected $table = 'room_types';

    /**
     * @return BelongsToMany<RoomFeature, $this>
     */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(RoomFeature::class, 'room_type_features');
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
