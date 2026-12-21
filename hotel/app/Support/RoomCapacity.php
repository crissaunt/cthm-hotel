<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * How many people a room type holds: its adults plus its children. Null when either limit is not set up.
 */
final class RoomCapacity
{
    public static function of(int $roomTypeId): ?int
    {
        $type = DB::table('room_types')->where('id', $roomTypeId)->first(['adults_capacity', 'children_capacity']);

        return $type === null || $type->adults_capacity === null || $type->children_capacity === null
            ? null
            : (int) $type->adults_capacity + (int) $type->children_capacity;
    }
}
