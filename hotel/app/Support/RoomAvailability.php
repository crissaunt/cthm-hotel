<?php

namespace App\Support;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Room availability for one property. A room is taken for each night of a stay, so the free count for a
 * request is the rooms of that type that are usable, minus the busiest night of the requested stay.
 *
 * Only the reservation statuses in NOT_HOLDING leave a room free. Waitlist, inquiry and quote rows
 * are never rooms, so they must not reduce availability.
 */
final class RoomAvailability
{
    /** Reservation statuses that do not hold a room. */
    public const NOT_HOLDING = ['Cancelled', 'Checked Out', 'No Show', 'Waitlist', 'Inquiry', 'Quoted'];

    /**
     * Rooms of the type that can be sold for every night of the stay. An amendment passes its own booking as
     * $exceptReservationId, so the room it already holds counts as free for it.
     */
    public function freeRooms(Property $property, int $roomTypeId, string $checkIn, string $checkOut, ?int $exceptReservationId = null): int
    {
        $usable = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->where('room_type_id', $roomTypeId)
            ->where(fn (Builder $query) => $query->whereNull('housekeeping_status')->orWhere('housekeeping_status', '!=', 'Out of Order'))
            ->count();

        $stays = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('room_type_id', $roomTypeId)
            ->whereNotIn('status', self::NOT_HOLDING)
            ->when($exceptReservationId !== null, fn (Builder $query) => $query->where('id', '!=', $exceptReservationId))
            ->where('check_in_date', '<', $checkOut)
            ->where('check_out_date', '>', $checkIn)
            ->get(['check_in_date', 'check_out_date']);

        // Active room blocks on rooms of the type that are not already out of order (those are left out above).
        $blocks = DB::table('room_blocks')
            ->join('rooms', 'rooms.id', '=', 'room_blocks.room_id')
            ->where('room_blocks.property_id', $property->getKey())
            ->where('rooms.room_type_id', $roomTypeId)
            ->where('room_blocks.block_status', 'Active')
            ->where('room_blocks.from_date', '<', $checkOut)
            ->where('room_blocks.to_date', '>=', $checkIn)
            ->where(fn (Builder $query) => $query->whereNull('rooms.housekeeping_status')->orWhere('rooms.housekeeping_status', '!=', 'Out of Order'))
            ->get(['room_blocks.from_date', 'room_blocks.to_date']);

        $busiestNight = 0;
        $end = CarbonImmutable::parse($checkOut);

        for ($night = CarbonImmutable::parse($checkIn); $night->lessThan($end); $night = $night->addDay()) {
            $date = $night->toDateString();
            $taken = $stays->filter(fn (object $stay): bool => (string) $stay->check_in_date <= $date && (string) $stay->check_out_date > $date)->count();
            $blocked = $blocks->filter(fn (object $block): bool => (string) $block->from_date <= $date && (string) $block->to_date >= $date)->count();
            $busiestNight = max($busiestNight, $taken + $blocked);
        }

        return max(0, $usable - $busiestNight);
    }
}
