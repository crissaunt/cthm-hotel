<?php

namespace App\Support;

use App\Models\Property;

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
     * $exceptReservationId, so the room it already holds counts as free for it. To check several stays or room types,
     * load one RoomWindow and ask that instead.
     */
    public function freeRooms(Property $property, int $roomTypeId, string $checkIn, string $checkOut, ?int $exceptReservationId = null): int
    {
        return RoomWindow::load($property, $checkIn, $checkOut, $roomTypeId, $exceptReservationId)->freeRooms($roomTypeId, $checkIn, $checkOut);
    }
}
