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
     * Rooms of the type that can be sold for every night of the stay.
     */
    public function freeRooms(Property $property, int $roomTypeId, string $checkIn, string $checkOut): int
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
            ->where('check_in_date', '<', $checkOut)
            ->where('check_out_date', '>', $checkIn)
            ->get(['check_in_date', 'check_out_date']);

        $busiestNight = 0;
        $end = CarbonImmutable::parse($checkOut);

        for ($night = CarbonImmutable::parse($checkIn); $night->lessThan($end); $night = $night->addDay()) {
            $date = $night->toDateString();
            $taken = $stays->filter(fn (object $stay): bool => (string) $stay->check_in_date <= $date && (string) $stay->check_out_date > $date)->count();
            $busiestNight = max($busiestNight, $taken);
        }

        return max(0, $usable - $busiestNight);
    }
}
